<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ChatgptSupervisorService
{
    public function ownerId(): int
    {
        return (int) config('chatgpt_supervisor.owner_id');
    }

    public function configured(): bool
    {
        return $this->ownerId() > 0 && strlen((string) config('chatgpt_supervisor.service_token')) >= 32
            && preg_match('#^http://127\.0\.0\.1:[0-9]{2,5}$#', (string) config('chatgpt_supervisor.companion_url')) === 1;
    }

    public function url(string $url): string
    {
        $url = trim($url);
        if (! preg_match('#^https://chatgpt\.com/c/[A-Za-z0-9-]{8,80}$#D', $url)) {
            throw ValidationException::withMessages(['chat_url' => 'Use an exact https://chatgpt.com/c/<conversation-id> URL.']);
        }
        return $url;
    }

    public function companion(string $path, array $body = [], int $timeout = 8): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('Private browser companion is not configured.');
        }
        $response = Http::withHeaders([
            'X-Stox-Companion-Token' => config('chatgpt_supervisor.service_token'),
            'X-Stox-Owner-Id' => (string) $this->ownerId(),
        ])
            ->timeout($timeout)->post(config('chatgpt_supervisor.companion_url').$path, $body);
        if (! $response->successful()) {
            throw new RuntimeException('Private browser companion returned HTTP '.$response->status().'.');
        }
        return $response->json() ?: [];
    }

    public function schedules(int $ownerId): array
    {
        return DB::table('chatgpt_schedules')->where('owner_id', $ownerId)->orderBy('id')->get()
            ->map(fn ($row) => $this->present($row))->all();
    }

    public function present(object $row): array
    {
        return [
            'id' => $row->id, 'name' => $row->name, 'chat_url' => $row->chat_url,
            'message' => Crypt::decryptString($row->message_cipher),
            'interval_seconds' => $row->interval_seconds, 'enabled' => (bool) $row->enabled,
            'manual_due' => (bool) $row->manual_due, 'uncertain' => (bool) $row->uncertain,
            'next_run_at' => $row->next_run_at, 'last_run_at' => $row->last_run_at,
            'last_status' => $row->last_status, 'last_error' => $row->last_error,
        ];
    }

    public function history(int $ownerId): array
    {
        return DB::table('chatgpt_schedule_runs')->where('owner_id', $ownerId)
            ->orderByDesc('id')->limit(100)->get()->all();
    }

    public function claim(): ?array
    {
        if (! $this->configured() || ! DB::table('portfolio_users')->where('id', $this->ownerId())->where('is_admin', true)->exists()) return null;
        return DB::transaction(function () {
            $row = DB::table('chatgpt_schedules')->where('owner_id', $this->ownerId())
                ->where('uncertain', false)
                ->where(function ($q) {
                    $q->where('manual_due', true)->orWhere(function ($q) {
                        $q->where('enabled', true)->where('next_run_at', '<=', now());
                    });
                })->orderBy('next_run_at')->orderBy('id')->lockForUpdate()->first();
            if (! $row || DB::table('chatgpt_control_sessions')->where('owner_id', $row->owner_id)->where('expires_at', '>', now())->exists()) return null;
            // A single browser/account must never have overlapping runs, including a crashed run.
            if (DB::table('chatgpt_schedule_runs')->where('owner_id', $row->owner_id)->where('status', 'uncertain')->exists()) return null;
            $trigger = $row->manual_due ? 'manual' : 'scheduled';
            $runId = DB::table('chatgpt_schedule_runs')->insertGetId([
                'schedule_id' => $row->id, 'owner_id' => $row->owner_id, 'revision' => $row->revision,
                'trigger' => $trigger, 'status' => 'uncertain', 'started_at' => now(),
            ]);
            DB::table('chatgpt_schedules')->where('id', $row->id)->update([
                'manual_due' => false, 'uncertain' => true, 'last_status' => 'uncertain',
                'last_error' => 'Run in progress or send outcome unknown; reconcile before retry.',
                'next_run_at' => $row->enabled ? now()->addSeconds($row->interval_seconds) : null,
                'updated_at' => now(),
            ]);
            return ['run_id' => $runId, 'schedule_id' => $row->id, 'revision' => $row->revision,
                'chat_url' => $row->chat_url, 'message' => Crypt::decryptString($row->message_cipher)];
        });
    }

    public function finish(array $run, array $result): void
    {
        $status = in_array($result['status'] ?? '', ['sent', 'skipped', 'uncertain'], true) ? $result['status'] : 'uncertain';
        $detail = substr((string) ($result['detail'] ?? ''), 0, 255);
        DB::transaction(function () use ($run, $status, $detail) {
            $row = DB::table('chatgpt_schedules')->where('id', $run['schedule_id'])->lockForUpdate()->first();
            DB::table('chatgpt_schedule_runs')->where('id', $run['run_id'])->where('status', 'uncertain')->update([
                'status' => $status, 'detail' => $detail, 'finished_at' => now(),
            ]);
            if ($row) DB::table('chatgpt_schedules')->where('id', $row->id)->update([
                'uncertain' => $status === 'uncertain', 'last_status' => $status,
                'last_error' => $status === 'sent' ? null : $detail,
                'last_run_at' => now(), 'updated_at' => now(),
            ]);
        });
    }
}
