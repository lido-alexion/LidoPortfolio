<?php

namespace App\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Auth\Recaller;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Support\Facades\DB;

class ContextualSessionGuard extends SessionGuard
{
    public function user()
    {
        $user = parent::user();
        if ($user !== null && is_string($this->request?->attributes->get('auth_remember_selector'))) {
            $this->bindRememberCredentialToCurrentSession();
        }
        return $user;
    }

    protected function ensureRememberTokenIsSet(AuthenticatableContract $user)
    {
        // Remember credentials are device scoped below; never mint a shared
        // portfolio_users.remember_token recaller on the upgraded guard.
    }

    protected function cycleRememberToken(AuthenticatableContract $user)
    {
        DB::table('auth_remember_credentials')->where('user_id', $user->getAuthIdentifier())
            ->where('session_hash', hash('sha256', $this->request->session()->getId()))
            ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
        $recaller = $this->recaller();
        if ($recaller && $recaller->valid()) {
            $parts = $recaller->segments();
            if (count($parts) >= 3 && str_starts_with($parts[1], 'd1.')) {
                $device = explode('.', $parts[1]);
                if (count($device) === 3) {
                    DB::table('auth_remember_credentials')->where('selector', $device[1])
                        ->where('user_id', $user->getAuthIdentifier())
                        ->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
                }
                return;
            }
            if (isset($parts[0]) && DB::table('auth_legacy_remember_retirements')->where('user_id', $parts[0])->exists()) return;
        }

        if (DB::table('auth_legacy_remember_retirements')->where('user_id', $user->getAuthIdentifier())->exists()) return;

        // Preserve Laravel's legacy headerless logout behavior until that
        // account has opted into the one-time migration.
        parent::cycleRememberToken($user);
    }

    protected function queueRecallerCookie(AuthenticatableContract $user)
    {
        $selector = bin2hex(random_bytes(32));
        $secret = bin2hex(random_bytes(32));
        $role = $this->request->attributes->get('auth_session_context', 'investor');
        DB::table('auth_remember_credentials')->insert([
            'selector' => $selector,
            'user_id' => $user->getAuthIdentifier(),
            'role_context' => $role,
            'secret_hash' => hash('sha256', $secret),
            'created_at' => now(), 'last_used_at' => now(),
            'expires_at' => now()->addMinutes($this->getRememberDuration()),
            'revoked_at' => null, 'updated_at' => now(),
        ]);
        $this->request->attributes->set('auth_remember_selector', $selector);
        $this->getCookieJar()->queue($this->createRecaller(
            $user->getAuthIdentifier().'|d1.'.$selector.'.'.$secret.'|'.$this->hashPasswordForCookie($user->getAuthPassword())
        ));
    }

    public function bindRememberCredentialToCurrentSession(?string $sessionId = null): void
    {
        $selector = $this->request?->attributes->get('auth_remember_selector');
        if (is_string($selector)) {
            DB::table('auth_remember_credentials')->where('selector', $selector)
                ->whereNull('revoked_at')->update(['session_hash' => hash('sha256', $sessionId ?? $this->request->session()->getId()), 'updated_at' => now()]);
        }
    }

    protected function userFromRecaller($recaller)
    {
        if (! $recaller->valid() || $this->recallAttempted) return;
        $this->recallAttempted = true;
        $parts = $recaller->segments();
        if (count($parts) !== 3 || ! str_starts_with($parts[1], 'd1.')) {
            // Legacy account-wide recallers remain readable only until the
            // first successful versioned migration rotates the account token.
            if (isset($parts[0]) && DB::table('auth_legacy_remember_retirements')->where('user_id', $parts[0])->exists()) return;
            return parent::userFromRecaller($recaller);
        }
        $device = explode('.', $parts[1]);
        if (count($device) !== 3 || ! ctype_xdigit($device[1]) || ! ctype_xdigit($device[2])) return;
        $role = $this->request->attributes->get('auth_session_context', 'investor');
        $credential = DB::table('auth_remember_credentials')->where('selector', $device[1])
            ->where('user_id', $parts[0])->where('role_context', $role)->whereNull('revoked_at')
            ->where('expires_at', '>', now())->first();
        if (! $credential || ! hash_equals($credential->secret_hash, hash('sha256', $device[2]))) return;
        $user = $this->provider->retrieveById($parts[0]);
        if (! $user || ! hash_equals($this->hashPasswordForCookie($user->getAuthPassword()), $parts[2])) return;

        $nextSecret = bin2hex(random_bytes(32));
        $updated = DB::table('auth_remember_credentials')->where('selector', $device[1])
            ->where('user_id', $parts[0])->where('role_context', $role)
            ->where('secret_hash', hash('sha256', $device[2]))->whereNull('revoked_at')
            ->where('expires_at', '>', now())->update([
                'secret_hash' => hash('sha256', $nextSecret), 'last_used_at' => now(), 'updated_at' => now(),
            ]);
        if ($updated !== 1) return;
        $this->request->attributes->set('auth_remember_selector', $device[1]);
        $this->viaRemember = true;
        $this->getCookieJar()->queue($this->createRecaller(
            $parts[0].'|d1.'.$device[1].'.'.$nextSecret.'|'.$parts[2]
        ));
        return $user;
    }

    /**
     * Keep Laravel's existing investor session key so sessions issued by the
     * framework guard remain readable after the guard is upgraded.
     */
    public function getName()
    {
        if ($this->request->attributes->get('auth_session_context', 'investor') !== 'admin') {
            return 'login_'.$this->name.'_'.sha1(SessionGuard::class);
        }

        return parent::getName();
    }

    public function getRecallerName()
    {
        $context = $this->request->attributes->get('auth_session_context', 'investor');

        // Keep the exact Laravel SessionGuard recaller cookie for existing
        // investor remember-me sessions; only the new admin context is namespaced.
        $guardClass = $context === 'admin' ? static::class : \Illuminate\Auth\SessionGuard::class;

        $name = $context === 'admin'
            ? 'remember_admin_'.$this->name.'_'.sha1($guardClass)
            : 'remember_'.$this->name.'_'.sha1($guardClass);

        $namespace = $this->request->attributes->get('auth_session_namespace_hash');
        $generation = $this->request->attributes->get('auth_session_generation');
        if (is_string($namespace) && preg_match('/\A[a-f0-9]{20}\z/', $namespace)
            && is_int($generation) && $generation > 0) {
            return $name.'_v2_'.$namespace.'_g'.$generation;
        }

        return $name;
    }
}
