<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VpsHealthSample;
use App\Models\VpsHealthDiskHourlyRollup;
use App\Services\VpsHealth\VpsHealthSampleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VpsHealthController extends Controller
{
    public function index(Request $request, VpsHealthSampleService $sampleService): JsonResponse
    {
        $validated = $request->validate([
            'hours' => ['sometimes', 'integer', 'in:1,6,24,72,168,720'],
        ]);
        $hours = (int) ($validated['hours'] ?? 24);
        $now = now();
        $nowEpoch = (float) $now->format('U.u');
        $since = $now->copy()->subHours($hours);
        $currentHour = $now->copy()->startOfHour();
        $firstHour = $currentHour->copy()->subHours($hours - 1);
        $latest = VpsHealthSample::query()
            ->orderByDesc('sampled_at')
            ->first(['sampled_at', 'status', 'issues', 'metrics']);
        if ($latest) {
            $metrics = $latest->metrics ?? [];
            if (is_array($metrics) && array_key_exists('lido_status', $metrics)) {
                $safeLido = $sampleService->normalizeLidoStatus($metrics['lido_status']);
                $metrics['lido_status'] = $this->refreshLidoStatus($safeLido, $nowEpoch);
                $latest->setAttribute('metrics', $metrics);
            }
        }
        if ($hours <= 72) {
            $samples = VpsHealthSample::query()->where('sampled_at', '>=', $since)
                ->orderBy('sampled_at')->get(['sampled_at', 'status', 'issues', 'metrics']);
            $samples->each(function (VpsHealthSample $sample) use ($sampleService): void {
                $metrics = $sample->metrics ?? [];
                $lido = is_array($metrics) && array_key_exists('lido_status', $metrics) ? $metrics['lido_status'] : null;
                $lido = $sampleService->normalizeLidoStatus($lido);
                $supervisors = is_array($lido['snapshot'] ?? null) ? ($lido['snapshot']['supervisors'] ?? []) : [];
                $lido['supervisor_count'] = ($lido['availability'] ?? null) === 'available' && is_array($lido['snapshot'] ?? null) ? count($supervisors) : null;
                $lido['lifecycle_counts'] = [];
                foreach (is_array($supervisors) ? $supervisors : [] as $supervisor) {
                    $lifecycle = is_array($supervisor) ? ($supervisor['lifecycle'] ?? null) : null;
                    if (is_string($lifecycle)) $lido['lifecycle_counts'][$lifecycle] = ($lido['lifecycle_counts'][$lifecycle] ?? 0) + 1;
                }
                $lido['snapshot'] = null;
                if (! is_array($metrics)) $metrics = [];
                $metrics['lido_status'] = $lido;
                $sample->setAttribute('metrics', $metrics);
            });
            $granularity = 'minute';
        } else {
            // Long history is a sparse series of hour buckets. Include at most
            // the current bucket plus the preceding hours - 1 buckets.
            $samples = VpsHealthDiskHourlyRollup::query()->whereBetween('hour_start', [$firstHour, $currentHour])
                ->orderBy('hour_start')->get(['sampled_at', 'metrics'])
                ->map(fn ($row) => ['sampled_at' => $row->sampled_at, 'status' => null, 'issues' => [], 'metrics' => $row->metrics]);
            $granularity = 'hour';
        }

        return response()->json([
            'data' => [
                'range_hours' => $hours,
                'history_granularity' => $granularity,
                'latest' => $latest,
                'sample_count' => $samples->count(),
                'samples' => $samples,
                'last_sample_age_seconds' => $latest?->sampled_at?->diffInSeconds(now()),
                'evaluated_at' => $nowEpoch,
            ],
        ]);
    }

    /** Expire normalized evidence on every API reuse; refresh never extends its source deadlines. */
    private function refreshLidoStatus(mixed $status, float $now): array
    {
        $unavailable = ['schema_version' => 3, 'availability' => 'unavailable', 'observed_at' => null,
            'service_state' => 'unknown', 'boot_state' => 'unknown', 'reconciliation_state' => 'unknown',
            'last_success_fresh' => false, 'release_identity_state' => 'unknown', 'service_cycle_state' => 'unknown',
            'process_liveness' => 'unknown', 'snapshot' => null];
        if (! is_array($status) || ($status['availability'] ?? null) !== 'available' ||
            ! is_numeric($status['evaluated_at'] ?? null) || $now < $status['evaluated_at'] ||
            ! is_numeric($status['valid_until'] ?? null) || $now > $status['valid_until']) return $unavailable;
        $expired = false;
        foreach ([['service_state', 'service_fresh', 'service_valid_until'], ['boot_state', 'boot_fresh', 'boot_valid_until']] as [$state, $fresh, $deadline]) {
            if (! is_numeric($status[$deadline] ?? null) || $now > $status[$deadline]) {
                $status[$state] = 'unknown'; $status[$fresh] = false; $expired = true;
            }
        }
        if (! is_numeric($status['reconciliation_valid_until'] ?? null) || $now > $status['reconciliation_valid_until']) {
            $status['reconciliation_state'] = 'unknown'; $status['reconciliation_fresh'] = false;
            $status['last_success_fresh'] = false; $status['release_identity_state'] = 'unknown';
            $status['service_cycle_state'] = 'unknown'; $expired = true;
        }
        if (($status['last_success_fresh'] ?? false) && (! is_numeric($status['last_success_valid_until'] ?? null) || $now > $status['last_success_valid_until'])) {
            $status['last_success_fresh'] = false;
            if (($status['reconciliation_state'] ?? null) === 'healthy') $status['reconciliation_state'] = 'unknown';
            $status['service_cycle_state'] = 'unknown'; $expired = true;
        }
        if (($status['service_cycle_state'] ?? null) === 'healthy' && (! is_numeric($status['service_cycle_valid_until'] ?? null) || $now > $status['service_cycle_valid_until'])) {
            $status['service_cycle_state'] = 'unknown'; $expired = true;
        }
        if (! ($status['service_fresh'] ?? false)) {
            $status['service_cycle_state'] = 'unknown';
            $status['release_identity_state'] = 'unknown';
        } elseif (in_array($status['service_state'], ['inactive', 'failed'], true)) {
            $status['service_cycle_state'] = $status['service_state'];
        }
        if ($expired) {
            $status['display_snapshot'] = $this->projectFreshLidoEvidence($status['snapshot'], $status, $now);
            $status['snapshot'] = null;
        }
        $status['evaluated_at'] = $now;
        $status['process_liveness'] = 'unknown';
        return $status;
    }

    /** Keep independently fresh display evidence while removing expired source values. */
    private function projectFreshLidoEvidence(array $snapshot, array $status, float $now): array
    {
        foreach ([['service', 'service_fresh', 'service_valid_until'], ['boot', 'boot_fresh', 'boot_valid_until'], ['reconciliation', 'reconciliation_fresh', 'reconciliation_valid_until']] as [$section, $fresh, $deadline]) {
            if (! ($status[$fresh] ?? false) || $now > $status[$deadline]) {
                $snapshot[$section]['state'] = 'unknown';
                $snapshot[$section]['observed_at'] = null;
                $snapshot[$section]['age_seconds'] = null;
                $snapshot[$section]['freshness'] = 'unknown';
                if ($section === 'service') $snapshot[$section]['restart_count'] = null;
                if ($section === 'reconciliation') {
                    $snapshot[$section]['last_success_at'] = null;
                    $snapshot[$section]['cycle_count'] = null;
                    $snapshot[$section]['version'] = null;
                }
            }
        }
        if (! ($status['last_success_fresh'] ?? false) || $now > $status['last_success_valid_until']) $snapshot['reconciliation']['last_success_at'] = null;
        return $snapshot;
    }
}
