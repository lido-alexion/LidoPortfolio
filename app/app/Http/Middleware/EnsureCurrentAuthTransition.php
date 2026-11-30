<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Rejects an older session cookie if its Set-Cookie response arrives late. */
class EnsureCurrentAuthTransition
{
    public function handle(Request $request, Closure $next): Response
    {
        // Personal bearer tokens have their own authentication and ability
        // contract; a coincident browser cookie must not change that flow.
        if ($request->bearerToken() !== null || ! $request->hasSession()) return $next($request);
        if (app(\App\Services\LegacyAuthCredentialMigration::class)->isRetiredSession(
            $request->session()->getId(), (string) $request->attributes->get('auth_session_context', 'investor')
        )) {
            $request->session()->forget(\Illuminate\Support\Facades\Auth::guard('web')->getName());
        }
        if ($this->isTransitionEndpoint($request)) return $next($request);
        $stamp = $request->session()->get('_stox_auth_transition');
        if (! is_array($stamp) || ! isset($stamp['id'], $stamp['generation'], $stamp['role'], $stamp['lease_expires'], $stamp['lease_signature'])) return $next($request);
        $expectedLease = hash_hmac('sha256', 'stox-auth-lease-v1|'.$stamp['role'].'|'.$stamp['id'].'|'.$stamp['lease_expires'], (string) config('app.key'));
        if ((int) $stamp['lease_expires'] <= now()->timestamp || ! hash_equals($expectedLease, (string) $stamp['lease_signature'])) {
            return response()->json(['message' => 'This authentication namespace lease expired. Please sign in again.'], 401);
        }
        $key = hash('sha256', (string) $stamp['id']);
        $state = DB::table('auth_transition_generations')->where('context_hash', $key)
            ->where('role_context', $request->attributes->get('auth_session_context'))->first();
        $current = $state?->active_generation;
        if ($stamp['role'] !== $request->attributes->get('auth_session_context')
            || ! $state || strtotime($state->expires_at) <= now()->timestamp || strtotime($state->expires_at) !== (int) $stamp['lease_expires']
            || (int) $current !== (int) $stamp['generation']) {
            return response()->json(['message' => 'This authentication session was superseded. Please sign in again.'], 401);
        }
        return $next($request);
    }

    private function isTransitionEndpoint(Request $request): bool
    {
        return $request->is(
            'api/auth/transition', 'api/auth/login', 'api/auth/logout',
            'api/auth/google/challenge', 'api/auth/google/login',
        );
    }
}
