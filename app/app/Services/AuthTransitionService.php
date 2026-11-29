<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** Serializes browser authentication transitions across tabs and requests. */
class AuthTransitionService
{
    /** Selectors live long enough for ordinary remembered sessions, then require a fresh login. */
    // Laravel's default remember recaller is 576000 minutes (400 days).
    // Keep the namespace lease one day longer so every issued recaller expires
    // before its selector namespace can be pruned and recreated.
    public const LEASE_DAYS = 401;

    public function advance(Request $request): array
    {
        $data = $request->validate(['transition_id' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/']]);
        $role = $request->attributes->get('auth_session_context');
        if (! in_array($role, ['investor', 'admin'], true)) {
            throw ValidationException::withMessages(['transition_id' => ['Invalid authentication context.']]);
        }
        $key = hash('sha256', $data['transition_id']);
        // Expired namespaces are retained through their credential grace window,
        // then pruned opportunistically. The browser's next selector carries a
        // signed expiry and cookie aliases include that expiry, so recreating a
        // client ID can never select credentials issued under its old lease.
        DB::table('auth_transition_generations')
            ->where('expires_at', '<', now()->subDay())
            ->delete();
        $expiresAt = now()->addDays(self::LEASE_DAYS)->startOfSecond();
        $generation = DB::transaction(function () use ($key, $role, $expiresAt) {
            DB::table('auth_transition_generations')->insertOrIgnore([
                'context_hash' => $key, 'role_context' => $role, 'generation' => 0, 'active_generation' => 0,
                'expires_at' => $expiresAt, 'updated_at' => now(),
            ]);
            $row = DB::table('auth_transition_generations')->where('context_hash', $key)->where('role_context', $role)->lockForUpdate()->first();
            if (! $row) throw new \RuntimeException('Unable to establish transition state.');
            $effectiveExpiry = strtotime($row->expires_at) > now()->timestamp ? $row->expires_at : $expiresAt;
            $next = (int) $row->generation + 1;
            DB::table('auth_transition_generations')->where('context_hash', $key)->where('role_context', $role)->update(['generation' => $next, 'expires_at' => $effectiveExpiry, 'updated_at' => now()]);
            return [$next, $effectiveExpiry];
        });
        [$generation, $expiresAt] = $generation;
        $leaseExpiry = is_numeric($expiresAt) ? (int) $expiresAt : strtotime($expiresAt);
        return [
            'transition_id' => $data['transition_id'],
            'transition_generation' => $generation,
            'transition_lease_expires' => $leaseExpiry,
            'transition_lease_signature' => $this->leaseSignature($data['transition_id'], $role, $leaseExpiry),
        ];
    }

    public function assertCurrent(Request $request): void
    {
        if (! $this->hasTicket($request)) return; // Headerless legacy native login.
        $data = $request->validate([
            'transition_id' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'transition_generation' => ['required', 'integer', 'min:1'],
            'transition_lease_expires' => ['required', 'integer'],
            'transition_lease_signature' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $this->assertLease($data, (string) $request->attributes->get('auth_session_context'));
        $key = hash('sha256', $data['transition_id']);
        $row = DB::table('auth_transition_generations')->where('context_hash', $key)
            ->where('role_context', $request->attributes->get('auth_session_context'))->first();
        if (! $row || strtotime($row->expires_at) <= now()->timestamp || strtotime($row->expires_at) !== (int) $data['transition_lease_expires'] || (int) $row->generation !== (int) $data['transition_generation']) {
            abort(409, 'This authentication attempt was superseded. Start again.');
        }
    }

    /** Commit an intentional logout only if no newer auth transition superseded it. */
    public function activate(Request $request): void
    {
        if (! $this->hasTicket($request)) return; // Preserve legacy native logout.
        $data = $request->validate([
            'transition_id' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'transition_generation' => ['required', 'integer', 'min:1'],
            'transition_lease_expires' => ['required', 'integer'],
            'transition_lease_signature' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $this->assertLease($data, (string) $request->attributes->get('auth_session_context'));
        $key = hash('sha256', $data['transition_id']);
        $role = $request->attributes->get('auth_session_context');
        $accepted = DB::transaction(function () use ($data, $key, $role): bool {
            $row = DB::table('auth_transition_generations')->where('context_hash', $key)
                ->where('role_context', $role)->lockForUpdate()->first();
            if (! $row || strtotime($row->expires_at) <= now()->timestamp || strtotime($row->expires_at) !== (int) $data['transition_lease_expires'] || (int) $row->generation !== (int) $data['transition_generation']) return false;
            DB::table('auth_transition_generations')->where('context_hash', $key)->where('role_context', $role)
                ->update(['active_generation' => (int) $data['transition_generation'], 'updated_at' => now()]);
            return true;
        });
        if (! $accepted) abort(409, 'This authentication attempt was superseded. Start again.');
    }

    public function stampSession(Request $request): void
    {
        if (! $this->hasTicket($request)) return; // Legacy sessions remain unstamped.
        $data = $request->validate([
            'transition_id' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'transition_generation' => ['required', 'integer', 'min:1'],
            'transition_lease_expires' => ['required', 'integer'],
            'transition_lease_signature' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
        ]);
        $this->assertLease($data, (string) $request->attributes->get('auth_session_context'));
        $key = hash('sha256', $data['transition_id']);
        $role = $request->attributes->get('auth_session_context');
        $accepted = DB::transaction(function () use ($request, $data, $key, $role): bool {
            $row = DB::table('auth_transition_generations')->where('context_hash', $key)
                ->where('role_context', $role)->lockForUpdate()->first();
            if (! $row || strtotime($row->expires_at) <= now()->timestamp || strtotime($row->expires_at) !== (int) $data['transition_lease_expires'] || (int) $row->generation !== (int) $data['transition_generation']) return false;
            $request->session()->put('_stox_auth_transition', [
                'id' => $data['transition_id'], 'generation' => (int) $data['transition_generation'], 'role' => $role,
                'lease_expires' => (int) $data['transition_lease_expires'], 'lease_signature' => $data['transition_lease_signature'],
            ]);
            DB::table('auth_transition_generations')->where('context_hash', $key)->where('role_context', $role)
                ->update(['active_generation' => (int) $data['transition_generation'], 'updated_at' => now()]);
            return true;
        });
        if (! $accepted) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Auth::forgetGuards();
            abort(409, 'This authentication attempt was superseded. Start again.');
        }
    }

    private function hasTicket(Request $request): bool
    {
        $hasId = $request->exists('transition_id');
        $hasGeneration = $request->exists('transition_generation');
        if ($hasId !== $hasGeneration) {
            throw ValidationException::withMessages(['transition_id' => ['Incomplete authentication transition ticket.']]);
        }
        return $hasId;
    }

    public function leaseSignature(string $id, string $role, int $expires): string
    {
        return hash_hmac('sha256', "stox-auth-lease-v1|{$role}|{$id}|{$expires}", (string) config('app.key'));
    }

    private function assertLease(array $data, string $role): void
    {
        if (! in_array($role, ['investor', 'admin'], true)
            || (int) $data['transition_lease_expires'] <= now()->timestamp
            || ! hash_equals($this->leaseSignature($data['transition_id'], $role, (int) $data['transition_lease_expires']), $data['transition_lease_signature'])) {
            abort(409, 'This authentication namespace lease expired. Sign in again.');
        }
    }
}
