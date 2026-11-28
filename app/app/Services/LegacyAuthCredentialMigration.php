<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Retires only the canonical legacy credentials presented by this browser. */
class LegacyAuthCredentialMigration
{
    public function retireSession(string $sessionId, string $role): void
    {
        if ($sessionId === '' || ! in_array($role, ['investor', 'admin'], true)) return;
        DB::transaction(fn () => $this->retireSessionRecord($sessionId, $role));
    }

    public function retirePresentedLegacyCredentials(Request $request, ?string $activeSessionId = null): void
    {
        DB::transaction(fn () => $this->retirePresented($request, $activeSessionId, true));
    }

    public function migrateSuccessfulLogin(Request $request, string $activeSessionId, int $userId): void
    {
        DB::transaction(function () use ($request, $activeSessionId, $userId): void {
            $this->retirePresented($request, $activeSessionId, true);
            $this->retireAccountLegacyRemember($userId);
        });
    }

    public function retireLogoutCredentials(Request $request, string $activeSessionId, ?int $userId, bool $migrateLegacyRemember): void
    {
        DB::transaction(function () use ($request, $activeSessionId, $userId, $migrateLegacyRemember): void {
            $this->retirePresented($request, $activeSessionId, $migrateLegacyRemember);
            $this->retireSessionRecord($activeSessionId, (string) $request->attributes->get('auth_session_context', 'investor'));
            if ($migrateLegacyRemember && $userId !== null) $this->retireAccountLegacyRemember($userId);
        });
    }

    public function retireAccountLegacyRemember(int $userId): void
    {
        DB::transaction(function () use ($userId): void {
            $user = DB::table('portfolio_users')->where('id', $userId)->lockForUpdate()->first();
            if (! $user) return;
            $inserted = DB::table('auth_legacy_remember_retirements')->insertOrIgnore([
                'user_id' => $userId, 'retired_at' => now(),
            ]);
            if ($inserted === 1) {
                DB::table('portfolio_users')->where('id', $userId)->update([
                    'remember_token' => Str::random(60), 'updated_at' => now(),
                ]);
            }
        });
    }

    private function retirePresented(Request $request, ?string $activeSessionId, bool $migrateLegacyRemember): void
    {
        $role = (string) $request->attributes->get('auth_session_context', 'investor');
        $base = (string) app('stox.base_session_cookie');
        $legacySessionId = (string) $request->cookies->get($base.($role === 'admin' ? '-admin' : ''), '');
        if ($legacySessionId !== '' && $legacySessionId !== $activeSessionId) {
            $this->retireSession($legacySessionId, $role);
        }

        if (! $migrateLegacyRemember) return;
        $legacyRecallerName = $role === 'admin'
            ? 'remember_admin_web_'.sha1(\App\Auth\ContextualSessionGuard::class)
            : 'remember_web_'.sha1(\Illuminate\Auth\SessionGuard::class);
        $value = (string) $request->cookies->get($legacyRecallerName, '');
        $parts = explode('|', $value);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || str_starts_with($parts[1], 'd1.')) return;
        $user = DB::table('portfolio_users')->where('id', $parts[0])->lockForUpdate()->first();
        if (! $user || ! is_string($user->remember_token) || ! hash_equals($user->remember_token, $parts[1])
            || ! hash_equals(hash_hmac('sha256', (string) $user->password, (string) config('app.key')), $parts[2])) return;

        $this->retireAccountLegacyRemember((int) $parts[0]);
    }

    private function retireSessionRecord(string $sessionId, string $role): void
    {
        $hash = hash_hmac('sha256', 'legacy-session|'.$role.'|'.$sessionId, (string) config('app.key'));
        DB::table('auth_retired_sessions')->insertOrIgnore([
            'session_hash' => $hash, 'role_context' => $role, 'retired_at' => now(),
            'expires_at' => now()->addDays(401),
        ]);
        DB::table(config('session.table', 'sessions'))->where('id', $sessionId)->delete();
    }

    public function isRetiredSession(string $sessionId, string $role): bool
    {
        if ($sessionId === '') return false;
        $hash = hash_hmac('sha256', 'legacy-session|'.$role.'|'.$sessionId, (string) config('app.key'));
        return DB::table('auth_retired_sessions')->where('session_hash', $hash)
            ->where('role_context', $role)->exists();
    }
}
