<?php

namespace App\Services\VpsHealth;

use App\Models\VpsHealthSample;
use App\Models\VpsHealthDiskHourlyRollup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;

class VpsHealthSampleService
{
    /** @param array<string, mixed> $payload */
    public function record(array $payload): VpsHealthSample
    {
        $validated = Validator::make($payload, [
            'time' => ['required', 'date'],
            'status' => ['required', 'in:ok,warning,critical'],
            'issues' => ['present', 'array', 'max:20'],
            'issues.*' => ['string', 'max:240'],
            'metrics' => ['required', 'array'],
        ])->validate();

        $metrics = $this->metrics($validated['metrics']);
        $sampledAt = CarbonImmutable::parse($validated['time'])->utc();
        $sample = VpsHealthSample::query()->create([
            'sampled_at' => $sampledAt,
            'status' => $validated['status'],
            'issues' => array_values($validated['issues']),
            'metrics' => $metrics,
        ]);

        $diskMetrics = array_intersect_key($metrics, array_flip([
            'root_total_bytes', 'root_used_bytes', 'root_available_bytes', 'root_used_percent',
            'root_available_percent', 'root_inode', 'disk_io', 'disk_iowait_percent', 'directory_breakdown',
        ]));
        if ($diskMetrics) {
            $hour = $sampledAt->startOfHour();
            VpsHealthDiskHourlyRollup::query()->updateOrCreate(
                ['hour_start' => $hour->toDateTimeString()],
                ['sampled_at' => $sampledAt, 'metrics' => $diskMetrics],
            );
        }

        if ($sampledAt->minute === 0) {
            VpsHealthSample::query()->where('sampled_at', '<', now()->subHours(96))->delete();
            VpsHealthDiskHourlyRollup::query()->where('hour_start', '<', now()->subDays(30)->startOfHour())->delete();
        }

        return $sample;
    }

    /** @param array<string, mixed> $metrics
     *  @return array<string, mixed>
     */
    private function metrics(array $metrics): array
    {
        $result = [];
        foreach ([
            'load1', 'load5', 'load15', 'cpus', 'load_per_core', 'ram_available_percent',
            'ram_available_bytes', 'swap_used_percent', 'root_total_bytes', 'root_used_bytes',
            'root_available_bytes', 'root_used_percent', 'root_available_percent', 'root_disk_critical_percent',
        ] as $key) {
            if (is_numeric($metrics[$key] ?? null)) {
                $result[$key] = $metrics[$key] + 0;
            }
        }

        $inode = is_array($metrics['root_inode'] ?? null) ? $metrics['root_inode'] : [];
        $result['root_inode'] = [];
        foreach (['total', 'used', 'available', 'used_percent'] as $key) {
            if (is_numeric($inode[$key] ?? null)) {
                $result['root_inode'][$key] = $inode[$key] + 0;
            }
        }
        $io = is_array($metrics['disk_io'] ?? null) ? $metrics['disk_io'] : [];
        $result['disk_io'] = [
            'status' => ($io['status'] ?? null) === 'available' ? 'available' : 'unavailable',
            'read_bytes_per_second' => is_numeric($io['read_bytes_per_second'] ?? null) ? $io['read_bytes_per_second'] + 0 : null,
            'write_bytes_per_second' => is_numeric($io['write_bytes_per_second'] ?? null) ? $io['write_bytes_per_second'] + 0 : null,
        ];
        $result['disk_iowait_percent'] = is_numeric($metrics['disk_iowait_percent'] ?? null) ? $metrics['disk_iowait_percent'] + 0 : null;
        $breakdown = is_array($metrics['directory_breakdown'] ?? null) ? $metrics['directory_breakdown'] : [];
        $paths = [];
        $knownPaths = ['/var/log', '/var/lib', '/var/cache', '/var/tmp', '/tmp', '/home', '/opt'];
        foreach (array_slice(is_array($breakdown['paths'] ?? null) ? $breakdown['paths'] : [], 0, 7) as $path) {
            if (!is_array($path) || !in_array($path['path'] ?? null, $knownPaths, true)) {
                continue;
            }
            $pathBytes = $path['shallow_file_bytes'] ?? $path['direct_file_bytes'] ?? null;
            if (is_numeric($pathBytes) || $pathBytes === null) {
                $pathStatus = in_array($path['status'] ?? null, ['available', 'partial', 'unavailable'], true) ? $path['status'] : 'unavailable';
                if ($pathBytes === null) $pathStatus = 'unavailable';
                if ($pathStatus === 'unavailable') $pathBytes = null;
                $paths[] = [
                    'path' => $path['path'],
                    'shallow_file_bytes' => is_numeric($pathBytes) ? $pathBytes + 0 : null,
                    'status' => $pathStatus,
                ];
            }
        }
        $result['directory_breakdown'] = [
            'status' => in_array($breakdown['status'] ?? null, ['available', 'partial'], true) ? $breakdown['status'] : 'unavailable',
            'scanned_at' => is_string($breakdown['scanned_at'] ?? null) ? $breakdown['scanned_at'] : null,
            'entries_scanned' => is_numeric($breakdown['entries_scanned'] ?? null) ? (int) $breakdown['entries_scanned'] : 0,
            'paths' => $paths,
            'reclaimable_candidates' => array_values(array_map(static function ($candidate) {
                $status = in_array($candidate['status'] ?? null, ['available', 'partial', 'unavailable'], true) ? $candidate['status'] : 'unavailable';
                $bytes = $status !== 'unavailable' && is_numeric($candidate['bytes'] ?? null) ? $candidate['bytes'] + 0 : null;
                return [
                    'kind' => in_array($candidate['kind'] ?? null, ['cache_files', 'rotated_log_files'], true) ? $candidate['kind'] : 'unknown',
                    'bytes' => $bytes,
                    'status' => $bytes === null ? 'unavailable' : $status,
                    'guaranteed_safe_to_delete' => false,
                ];
            }, array_slice(array_filter(is_array($breakdown['reclaimable_candidates'] ?? null) ? $breakdown['reclaimable_candidates'] : [], 'is_array'), 0, 4))),
            'visibility' => [
                'home' => 'unavailable: ProtectHome=yes',
                'tmp' => 'unavailable: PrivateTmp=yes; service-private namespace',
            ],
        ];

        foreach (['fpm', 'nginx', 'nginx_minute'] as $section) {
            $values = is_array($metrics[$section] ?? null) ? $metrics[$section] : [];
            if ($section === 'fpm') {
                $result[$section] = array_intersect_key($values, array_fill_keys([
                    'listen queue', 'active processes', 'idle processes', 'max active processes',
                    'max children reached', 'max children',
                ], true));
                $result[$section] = array_filter($result[$section], 'is_numeric');
            } else {
                $result[$section] = [];
                foreach (['499', '502', '503', '504'] as $code) {
                    if (is_numeric($values[$code] ?? null)) {
                        $result[$section][$code] = (int) $values[$code];
                    }
                }
            }
        }

        $result['lido_status'] = $this->normalizeLidoStatus($metrics['lido_status'] ?? null);

        return $result;
    }

    /** Validate and retain only the complete, exact schema-v3 contract. */
    public function normalizeLidoStatus(mixed $value): array
    {
        $unavailable = ['schema_version' => 3, 'availability' => 'unavailable', 'observed_at' => null,
            'service_state' => 'unknown', 'boot_state' => 'unknown', 'reconciliation_state' => 'unknown',
            'last_success_fresh' => false, 'release_identity_state' => 'unknown',
            'service_cycle_state' => 'unknown', 'process_liveness' => 'unknown', 'snapshot' => null];
        try {
            if (! is_array($value) || ($value['availability'] ?? null) !== 'available') return $unavailable;
            $outer = ['schema_version', 'availability', 'observed_at', 'evaluated_at', 'valid_until',
                'service_state', 'service_fresh', 'service_valid_until', 'boot_state', 'boot_fresh', 'boot_valid_until',
                'reconciliation_state', 'reconciliation_fresh', 'reconciliation_valid_until', 'last_success_fresh',
                'last_success_valid_until', 'release_identity_state', 'service_cycle_state', 'service_cycle_valid_until',
                'process_liveness', 'snapshot'];
            if (! $this->lidoExactKeys($value, $outer) || $value['schema_version'] !== 3 ||
                ! $this->lidoNumber($value['observed_at']) || ! $this->lidoNumber($value['evaluated_at']) ||
                ! $this->lidoNumber($value['valid_until']) || $value['process_liveness'] !== 'unknown') return $unavailable;
            foreach (['service_valid_until', 'boot_valid_until', 'reconciliation_valid_until', 'last_success_valid_until', 'service_cycle_valid_until'] as $key) {
                if (! $this->lidoNumber($value[$key])) return $unavailable;
            }
            foreach (['service_fresh', 'boot_fresh', 'reconciliation_fresh', 'last_success_fresh'] as $key) if (! is_bool($value[$key])) return $unavailable;
            if (! in_array($value['service_state'], ['active', 'inactive', 'failed', 'unknown'], true) ||
                ! in_array($value['boot_state'], ['healthy', 'inactive', 'unknown'], true) ||
                ! in_array($value['reconciliation_state'], ['healthy', 'failed', 'unknown'], true) ||
                ! in_array($value['release_identity_state'], ['verified', 'unknown'], true) ||
                ! in_array($value['service_cycle_state'], ['healthy', 'failed', 'inactive', 'unknown'], true)) return $unavailable;
            $snapshot = $value['snapshot'];
            if (! is_array($snapshot) || ! $this->lidoExactKeys($snapshot, ['schema_version', 'observed_at', 'service', 'boot', 'reconciliation', 'database', 'pending_counts', 'supervisors', 'event_integration', 'errors']) ||
                $snapshot['schema_version'] !== 3 || ! $this->lidoNumber($snapshot['observed_at'])) return $unavailable;
            $sectionKeys = [
                'service' => ['state', 'observed_at', 'age_seconds', 'freshness', 'boot_enabled', 'restart_count'],
                'boot' => ['state', 'observed_at', 'age_seconds', 'freshness', 'enabled'],
                'reconciliation' => ['state', 'observed_at', 'age_seconds', 'freshness', 'last_success_at', 'cycle_count', 'version'],
            ];
            $stateSets = ['service' => ['active', 'inactive', 'failed', 'unknown'], 'boot' => ['healthy', 'inactive', 'failed', 'unknown'], 'reconciliation' => ['healthy', 'failed', 'unknown']];
            foreach ($sectionKeys as $section => $keys) {
                $item = $snapshot[$section] ?? null;
                if (! is_array($item) || ! $this->lidoExactKeys($item, $keys) || ! in_array($item['state'], $stateSets[$section], true) ||
                    ! in_array($item['freshness'], ['fresh', 'stale', 'unknown'], true) ||
                    ! $this->lidoNumber($item['observed_at'], true) || ! $this->lidoInteger($item['age_seconds'], true)) return $unavailable;
            }
            $service = $snapshot['service']; $boot = $snapshot['boot']; $rec = $snapshot['reconciliation'];
            if (($service['boot_enabled'] !== null && ! is_bool($service['boot_enabled'])) || ! $this->lidoInteger($service['restart_count'], true) ||
                ($boot['enabled'] !== null && ! is_bool($boot['enabled'])) || ! $this->lidoNumber($rec['last_success_at'], true) ||
                ! $this->lidoInteger($rec['cycle_count'], true) || ($rec['version'] !== null && ! $this->lidoIdentifier($rec['version']))) return $unavailable;
            if (! is_array($snapshot['database']) || ! $this->lidoExactKeys($snapshot['database'], ['last_mutation_at', 'last_mutation_age_seconds']) ||
                ! $this->lidoNumber($snapshot['database']['last_mutation_at'], true) || ! $this->lidoInteger($snapshot['database']['last_mutation_age_seconds'], true)) return $unavailable;
            $counts = $snapshot['pending_counts'];
            if (! is_array($counts) || count($counts) > 8192) return $unavailable;
            foreach ($counts as $key => $count) if (! is_string($key) || ! $this->lidoIdentifier($key) || ! $this->lidoInteger($count)) return $unavailable;
            $supervisors = $snapshot['supervisors'];
            if (! is_array($supervisors) || count($supervisors) > 500) return $unavailable;
            $workTotal = 0;
            foreach ($supervisors as $supervisor) {
                $keys = ['supervisor_id', 'project', 'generation', 'lifecycle', 'heartbeat_age_seconds', 'legacy_unmapped', 'legacy_inventory', 'responsibilities', 'task_evidence'];
                if (! is_array($supervisor) || ! $this->lidoExactKeys($supervisor, $keys) || ! $this->lidoIdentifier($supervisor['supervisor_id']) ||
                    ($supervisor['project'] !== null && ! $this->lidoIdentifier($supervisor['project'])) ||
                    ! $this->lidoInteger($supervisor['generation'], true) || ! $this->lidoInteger($supervisor['heartbeat_age_seconds'], true) ||
                    ! in_array($supervisor['lifecycle'], ['active', 'stale', 'inactive', 'orphaned', 'suspended', 'completed', 'deboarded', 'unknown'], true) ||
                    ($supervisor['legacy_unmapped'] !== null && ! is_bool($supervisor['legacy_unmapped'])) ||
                    ! in_array($supervisor['legacy_inventory'], ['declared', 'unmapped', 'reviewed', 'unavailable', 'unknown'], true) ||
                    ! is_array($supervisor['responsibilities']) || count($supervisor['responsibilities']) > 2000) return $unavailable;
                $workTotal += count($supervisor['responsibilities']); if ($workTotal > 2000) return $unavailable;
                foreach ($supervisor['responsibilities'] as $work) {
                    if (! is_array($work) || ! in_array($work['kind'] ?? null, ['issue', 'work'], true)) return $unavailable;
                    $keys = $work['kind'] === 'issue' ? ['kind', 'generation', 'conflict', 'repository', 'issue'] : ['kind', 'generation', 'conflict', 'project', 'work_id'];
                    if (! $this->lidoExactKeys($work, $keys) || ! $this->lidoInteger($work['generation']) || ! is_bool($work['conflict'])) return $unavailable;
                    if ($work['kind'] === 'issue') {
                        $repo = $work['repository'];
                        if (! is_string($repo) || strlen($repo) > 512 || ! preg_match('~^[a-z0-9.-]+(?::[0-9]{1,5})?/[a-z0-9._/-]+$~D', $repo) || preg_match('~(?:^|/)\.\.?(/|$)~', $repo) || ! $this->lidoInteger($work['issue']) || $work['issue'] < 1) return $unavailable;
                    } elseif (! $this->lidoIdentifier($work['project']) || ! $this->lidoIdentifier($work['work_id'])) return $unavailable;
                }
                $e = $supervisor['task_evidence'];
                if (! is_array($e) || ! $this->lidoExactKeys($e, ['running', 'attempted', 'dispatch_intents', 'pending_counts', 'process_liveness']) || $e['process_liveness'] !== 'unknown') return $unavailable;
                foreach (['running', 'attempted', 'dispatch_intents'] as $key) if (! $this->lidoInteger($e[$key], true)) return $unavailable;
                if ($e['pending_counts'] !== null) {
                    if (! is_array($e['pending_counts']) || ! $this->lidoExactKeys($e['pending_counts'], ['ready', 'awaiting_approval', 'needs_review'])) return $unavailable;
                    foreach ($e['pending_counts'] as $count) if (! $this->lidoInteger($count)) return $unavailable;
                }
            }
            if (! in_array($snapshot['event_integration'], ['unknown', 'not_implemented'], true) || ! is_array($snapshot['errors']) || count($snapshot['errors']) > 4096) return $unavailable;
            foreach ($snapshot['errors'] as $error) if (! is_string($error) || ! preg_match('/^[a-z0-9_]{1,80}$/D', $error)) return $unavailable;
            $observed = $snapshot['observed_at']; $evaluated = $value['evaluated_at']; $validUntil = $observed + 120;
            if ($value['observed_at'] != $observed || $evaluated < $observed || $value['valid_until'] != $validUntil) return $unavailable;
            $fresh = function (array $item, int $limit) use ($observed, $evaluated): bool {
                $at = $item['observed_at'];
                return $this->lidoNumber($at) && $at <= $observed && $at <= $evaluated && $evaluated - $at <= $limit &&
                    $item['freshness'] === 'fresh' && is_int($item['age_seconds']) && $item['age_seconds'] === (int) ($observed - $at);
            };
            $serviceFresh = $fresh($service, 120); $bootFresh = $fresh($boot, 120); $recFresh = $fresh($rec, 450);
            $serviceState = $serviceFresh && in_array($service['state'], ['active', 'inactive', 'failed', 'unknown'], true) ? $service['state'] : 'unknown';
            $bootState = 'unknown';
            if ($bootFresh && is_bool($boot['enabled'])) {
                if ($boot['state'] === 'healthy' && $boot['enabled']) $bootState = 'healthy';
                elseif ($boot['state'] === 'inactive' && ! $boot['enabled']) $bootState = 'inactive';
            }
            $success = $rec['last_success_at'];
            $successFresh = $recFresh && $this->lidoNumber($success) && $success <= $evaluated && $success <= $observed &&
                $success <= $rec['observed_at'] && $evaluated - $success <= 450;
            $recState = $recFresh && in_array($rec['state'], ['healthy', 'failed'], true) ? $rec['state'] : 'unknown';
            if ($recState === 'healthy' && ! $successFresh) $recState = 'unknown';
            $identityErrors = ['service_release_identity_unavailable', 'service_release_attestation_invalid', 'service_release_attestation_mismatch'];
            $identity = $serviceFresh && $recFresh && $serviceState === 'active' && $rec['version'] === 'c8007328dd5429d2ee4a6d9fd667866baca5031c' && ! array_intersect($snapshot['errors'], $identityErrors);
            $cycle = in_array($serviceState, ['inactive', 'failed'], true) ? $serviceState :
                ($serviceState === 'active' && $recState === 'failed' ? 'failed' :
                    ($serviceState === 'active' && $recState === 'healthy' && $successFresh && is_int($service['restart_count']) &&
                        is_int($rec['cycle_count']) && $rec['cycle_count'] > 0 && $identity ? 'healthy' : 'unknown'));
            $serviceUntil = min($validUntil, $this->lidoNumber($service['observed_at'], true) && $service['observed_at'] !== null ? $service['observed_at'] + 120 : $validUntil);
            $bootUntil = min($validUntil, $this->lidoNumber($boot['observed_at'], true) && $boot['observed_at'] !== null ? $boot['observed_at'] + 120 : $validUntil);
            $recUntil = min($validUntil, $this->lidoNumber($rec['observed_at'], true) && $rec['observed_at'] !== null ? $rec['observed_at'] + 450 : $validUntil);
            $successUntil = min($validUntil, $this->lidoNumber($success, true) && $success !== null ? $success + 450 : $validUntil);
            $expected = ['service_state' => $serviceState, 'service_fresh' => $serviceFresh, 'service_valid_until' => $serviceUntil,
                'boot_state' => $bootState, 'boot_fresh' => $bootFresh, 'boot_valid_until' => $bootUntil,
                'reconciliation_state' => $recState, 'reconciliation_fresh' => $recFresh, 'reconciliation_valid_until' => $recUntil,
                'last_success_fresh' => $successFresh, 'last_success_valid_until' => $successUntil,
                'release_identity_state' => $identity ? 'verified' : 'unknown', 'service_cycle_state' => $cycle,
                'service_cycle_valid_until' => min($serviceUntil, $recUntil, $successUntil)];
            foreach ($expected as $key => $expectedValue) if ($value[$key] != $expectedValue) return $unavailable;
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR, 33);
            if (strlen($encoded) > 2 * 1024 * 1024) return $unavailable;
            return $value;
        } catch (\Throwable) {
            return $unavailable;
        }
    }

    private function lidoExactKeys(array $value, array $expected): bool
    {
        $actual = array_keys($value); sort($actual); sort($expected);
        return $actual === $expected;
    }

    private function lidoNumber(mixed $value, bool $nullable = false): bool
    {
        return ($nullable && $value === null) || (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private function lidoInteger(mixed $value, bool $nullable = false): bool
    {
        return ($nullable && $value === null) || (is_int($value) && $value >= 0);
    }

    private function lidoIdentifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,199}$/D', $value) === 1;
    }

}
