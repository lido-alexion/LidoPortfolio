<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SessionManagementService
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId, string $currentSessionId): array
    {
        return DB::table(config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->orderByDesc('last_activity')
            ->get()
            ->map(function ($row) use ($currentSessionId) {
                $loggedInAt = $this->extractLoggedInAt($row->payload);

                return [
                    'id' => $row->id,
                    'ip_address' => $row->ip_address,
                    'device' => $this->describeUserAgent($row->user_agent),
                    'user_agent' => $row->user_agent,
                    'is_current' => $row->id === $currentSessionId,
                    'last_activity' => Carbon::createFromTimestamp((int) $row->last_activity)->toIso8601String(),
                    'login_time' => $loggedInAt?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    public function destroyOtherSessions(int $userId, string $currentSessionId): int
    {
        return DB::transaction(function () use ($userId, $currentSessionId): int {
            $ids = DB::table(config('session.table', 'sessions'))->where('user_id', $userId)
                ->where('id', '!=', $currentSessionId)->pluck('id')->all();
            $deleted = DB::table(config('session.table', 'sessions'))->whereIn('id', $ids)->delete();
            $this->revokeRememberCredentialsForSessions($userId, $ids);
            return $deleted;
        });
    }

    public function destroyAllSessions(int $userId): int
    {
        return DB::transaction(function () use ($userId): int {
            $ids = DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->pluck('id')->all();
            $deleted = DB::table(config('session.table', 'sessions'))->where('user_id', $userId)->delete();
            $this->revokeRememberCredentialsForSessions($userId, $ids);
            DB::table('auth_remember_credentials')->where('user_id', $userId)
                ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            return $deleted;
        });
    }

    public function destroyTargetSession(int $userId, string $sessionId): bool
    {
        return $this->destroySession($userId, $sessionId, '');
    }

    public function destroySession(int $userId, string $sessionId, string $currentSessionId): bool
    {
        if ($sessionId === $currentSessionId) {
            return false;
        }

        return DB::transaction(function () use ($userId, $sessionId): bool {
            $deleted = DB::table(config('session.table', 'sessions'))
                ->where('user_id', $userId)->where('id', $sessionId)->delete() > 0;
            if ($deleted) $this->revokeRememberCredentialsForSessions($userId, [$sessionId]);
            return $deleted;
        });
    }

    /**
     * PD-006: revoke every database session except the surviving one, and rotate
     * the user remember_token so other devices cannot re-authenticate via the
     * remember-me cookie. Laravel stores a single remember_token per user; rotating
     * it invalidates all outstanding remember cookies for that account.
     *
     * The surviving session (current password-change session, or newly established
     * reset-accept session) must remain authenticated via its session cookie.
     */
    public function revokeOtherSessionsForCredentialChange(User $user, string $survivingSessionId): int
    {
        $deleted = $this->destroyOtherSessions($user->id, $survivingSessionId);
        $this->invalidateRememberToken($user);

        return $deleted;
    }

    /**
     * Rotate remember_token so existing remember-me cookies stop working.
     */
    public function invalidateRememberToken(User $user): void
    {
        $user->setRememberToken(Str::random(60));
        $user->save();
        DB::table('auth_remember_credentials')->where('user_id', $user->id)
            ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    /** Revoke only device recallers bound to the sessions being removed. */
    private function revokeRememberCredentialsForSessions(int $userId, array $sessionIds): void
    {
        if ($sessionIds === []) return;
        $hashes = array_map(static fn (string $id): string => hash('sha256', $id), $sessionIds);
        DB::table('auth_remember_credentials')->where('user_id', $userId)->whereIn('session_hash', $hashes)
            ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    protected function describeUserAgent(?string $userAgent): string
    {
        if (! $userAgent) {
            return 'Unknown device';
        }

        $ua = strtolower($userAgent);
        $device = str_contains($ua, 'mobile') || str_contains($ua, 'android') || str_contains($ua, 'iphone')
            ? 'Mobile'
            : 'Desktop';

        $browser = match (true) {
            str_contains($ua, 'edg') => 'Edge',
            str_contains($ua, 'chrome') => 'Chrome',
            str_contains($ua, 'firefox') => 'Firefox',
            str_contains($ua, 'safari') => 'Safari',
            default => 'Browser',
        };

        $os = match (true) {
            str_contains($ua, 'windows') => 'Windows',
            str_contains($ua, 'mac os') || str_contains($ua, 'macintosh') => 'macOS',
            str_contains($ua, 'android') => 'Android',
            str_contains($ua, 'iphone') || str_contains($ua, 'ipad') => 'iOS',
            str_contains($ua, 'linux') => 'Linux',
            default => 'OS',
        };

        return "{$device} · {$browser} · {$os}";
    }

    protected function extractLoggedInAt(string $payload): ?Carbon
    {
        $decoded = json_decode($payload, true);
        if (is_array($decoded) && isset($decoded['logged_in_at'])) {
            return Carbon::createFromTimestamp((int) $decoded['logged_in_at']);
        }

        try {
            $legacy = @unserialize(base64_decode($payload));
            if (is_array($legacy) && isset($legacy['logged_in_at'])) {
                return Carbon::createFromTimestamp((int) $legacy['logged_in_at']);
            }
        } catch (\Throwable) {
            // ignore legacy decode errors
        }

        return null;
    }
}
