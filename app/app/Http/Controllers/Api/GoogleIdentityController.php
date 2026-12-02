<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuthAuditService;
use App\Services\GoogleOidcVerifier;
use App\Services\PortfolioProfileService;
use App\Services\UserInviteService;
use App\Services\AuthTransitionService;
use App\Telemetry\LidoTelemetry;
use App\Telemetry\LidoTelemetryCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use RuntimeException;

class GoogleIdentityController extends Controller
{
    public function __construct(
        private GoogleOidcVerifier $verifier,
        private AuthAuditService $audit,
        private PortfolioProfileService $portfolios,
        private UserInviteService $invites,
        private AuthTransitionService $transitions,
    ) {}

    public function config(): JsonResponse
    {
        return response()->json(['enabled' => $this->ready(), 'client_id' => $this->ready() ? config('google_oidc.client_id') : null]);
    }

    public function challenge(Request $request): JsonResponse
    {
        if (! $this->ready()) return response()->json(['enabled' => false]);
        // Each challenge is a shared database record, so concurrent requests
        // cannot both consume it through stale session snapshots.
        $challengeId = Str::random(40);
        $nonce = Str::random(64);
        $user = $request->user();
        $role = $request->attributes->get('auth_session_context');
        if (! in_array($role, ['investor', 'admin'], true) || ($user && (bool) $user->is_admin !== ($role === 'admin'))) {
            return response()->json(['enabled' => false], 400);
        }
        $linkAuthorization = null;
        if ($user) {
            $input = $request->validate(['link_authorization' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/']]);
            $linkAuthorization = DB::table('google_link_authorizations')->where('authorization_hash', hash('sha256', $input['link_authorization']))
                ->where('user_id', $user->id)->where('session_hash', hash('sha256', $request->session()->getId()))
                ->where('role_context', $role)->where('password_hash', $this->passwordVersion($user))->whereNull('challenge_hash')->where('expires_at', '>', now())->first();
            if (! $linkAuthorization) return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
        }
        $transition = null;
        if (! $user) {
            $transition = $request->validate([
                'transition_id' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
                'transition_generation' => ['required', 'integer', 'min:1'],
                'transition_lease_expires' => ['required', 'integer'],
                'transition_lease_signature' => ['required', 'string', 'size:64'],
            ]);
            $this->transitions->assertCurrent($request);
        }
        try {
            DB::table('google_oidc_challenges')->where('expires_at', '<', now())->delete();
            DB::table('google_link_authorizations')->where('expires_at', '<', now())->delete();
            DB::table('google_oidc_challenges')->insert([
                'challenge_hash' => hash('sha256', $challengeId),
                'session_hash' => hash('sha256', $request->session()->getId()),
                'role_context' => $role,
                'user_id' => $user?->id,
                'purpose' => $user ? 'link' : 'login',
                'transition_id' => $transition['transition_id'] ?? null,
                'transition_generation' => $transition['transition_generation'] ?? null,
                'nonce_ciphertext' => Crypt::encryptString($nonce),
                'expires_at' => now()->addMinutes(5),
            ]);
            if ($user) {
                $bound = DB::table('google_link_authorizations')->where('authorization_hash', $linkAuthorization->authorization_hash)
                    ->whereNull('challenge_hash')->where('expires_at', '>', now())
                    ->update(['challenge_hash' => hash('sha256', $challengeId), 'nonce_hash' => hash('sha256', $nonce)]);
                if ($bound !== 1) {
                    DB::table('google_oidc_challenges')->where('challenge_hash', hash('sha256', $challengeId))->delete();
                    return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
                }
            }
        } catch (\Throwable) {
            return response()->json(['enabled' => false], 503);
        }
        return response()->json(['enabled' => true, 'client_id' => config('google_oidc.client_id'), 'nonce' => $nonce, 'challenge_id' => $challengeId] + ($transition ?? []));
    }

    public function login(Request $request): JsonResponse
    {
        $this->transitions->assertCurrent($request);
        $validated = $request->validate([
            'credential' => ['required', 'string', 'max:10000'],
            'password' => ['nullable', 'string', 'max:1024'],
            'remember' => ['sometimes', 'boolean'],
            'challenge_id' => ['required', 'string', 'size:40'],
            'transition_id' => ['required', 'string', 'size:64'],
            'transition_generation' => ['required', 'integer', 'min:1'],
        ]);
        $boundTransition = DB::table('google_oidc_challenges')
            ->where('challenge_hash', hash('sha256', $validated['challenge_id']))
            ->where('transition_id', $validated['transition_id'])
            ->where('transition_generation', $validated['transition_generation'])
            ->exists();
        if (! $boundTransition) return response()->json(['message' => 'Google sign-in could not be verified.'], 401);
        try { $claims = $this->consumeAndVerify($request, $validated['credential'], $validated['challenge_id'], 'login'); }
        catch (RuntimeException $error) { $this->audit->logSuspicious($request, 'Google sign-in token rejected'); return response()->json(['message' => 'Google sign-in could not be verified.'], 401); }

        $identity = DB::table('google_identities')->where('issuer', 'https://accounts.google.com')->where('subject', $claims['sub'])->first();
        if ($identity) {
            $user = User::find($identity->user_id);
            if (! $user) return response()->json(['message' => 'Google sign-in could not be verified.'], 401);
            // A linked Google subject resolves to the existing StoX account.
            // Its current provider email may have changed since linking, so
            // pending-invite policy must follow the canonical local identity.
            $inviteEmail = $user->email;
        } else {
            // Before a subject has been linked, the verified provider email is
            // the only account identity available to match invite policy.
            $inviteEmail = $claims['email'];
        }

        // Match native password login: an outstanding invite is not an
        // authentication route, even when legacy data contains a conflicting
        // user or identity row.
        if ($this->invites->pendingForEmail($inviteEmail) !== null) {
            return response()->json([
                'message' => 'An invitation is pending for this email. Please use the invitation link provided by your administrator.',
                'invite_setup_required' => true,
            ], 422);
        }

        if (! $identity) {
            // Match the application's case-insensitive email identity policy
            // without applying provider-specific alias normalization.
            $matches = User::whereRaw('LOWER(email) = ?', [$claims['email']])->limit(2)->get();
            if ($matches->isEmpty()) return response()->json(['message' => 'This account is not approved for sign-in.'], 403);
            if ($matches->count() !== 1) {
                $this->audit->logSuspicious($request, 'Google sign-in email matched multiple StoX accounts');
                return response()->json(['message' => 'This Google account cannot be linked automatically. Contact an administrator.'], 409);
            }
            $user = $matches->first();
            if (! is_string($validated['password'] ?? null) || ! Hash::check($validated['password'], $user->password)) {
                return response()->json(['message' => 'Sign in with your password once to securely link this Google account.'], 409);
            }
            if ((bool) $user->is_admin !== ($request->attributes->get('auth_session_context') === 'admin')) {
                return response()->json(['message' => 'Use the matching sign-in context for this account.'], 403);
            }
            try {
                DB::transaction(fn () => DB::table('google_identities')->insert([
                    'user_id' => $user->id, 'issuer' => 'https://accounts.google.com', 'subject' => $claims['sub'],
                    'email_at_link' => $claims['email'], 'created_at' => now(), 'updated_at' => now(),
                ]));
                $this->audit->logGoogleIdentity($user, $request, 'linked_during_sign_in');
            } catch (QueryException) { return response()->json(['message' => 'This Google account or StoX account is already linked.'], 409); }
        }
        if ((bool) $user->is_admin !== ($request->attributes->get('auth_session_context') === 'admin')) {
            $this->audit->logSuspicious($request, 'Google sign-in role context mismatch');
            return response()->json(['message' => 'Use the matching sign-in context for this account.'], 403);
        }
        if ($request->header('X-Stox-Session-Selector') !== null) {
            app(\App\Services\LegacyAuthCredentialMigration::class)->migrateSuccessfulLogin(
                $request, $request->session()->getId(), (int) $user->getAuthIdentifier(),
            );
        }
        Auth::guard('web')->login($user, $request->boolean('remember'));
        Auth::shouldUse('web');
        $request->session()->put('logged_in_at', now()->timestamp);
        $request->session()->regenerate();
        Auth::guard('web')->bindRememberCredentialToCurrentSession($request->session()->getId());
        $this->transitions->stampSession($request);
        app(AuthAuditService::class)->logLoginSuccess($user, $request);
        app(LidoTelemetry::class)->recordBusinessEvent(LidoTelemetryCatalog::BUSINESS_AUTH_LOGIN_SUCCEEDED, [
            'role' => $user->is_admin ? 'admin' : 'investor',
        ]);
        $userPayload = $user->toArray();
        $userPayload['default_portfolio_id'] = $this->portfolios->defaultForUser($user)?->id;
        $userPayload['totp_enabled'] = $user->totpIsActive();
        $userPayload['automated_execution_entitled'] = $user->automatedExecutionEntitled();

        return response()->json(['user' => $userPayload]);
    }

    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:10000'], 'link_authorization' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'], 'challenge_id' => ['required', 'string', 'size:40']]);
        $user = $request->user();
        $role = $request->attributes->get('auth_session_context');
        $authHash = hash('sha256', $data['link_authorization']);
        $proof = DB::table('google_link_authorizations')->where('authorization_hash', $authHash)->where('user_id', $user->id)
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('role_context', $role)
            ->where('password_hash', $this->passwordVersion($user))
            ->where('challenge_hash', hash('sha256', $data['challenge_id']))->where('expires_at', '>', now())->first();
        if (! $proof || (bool) $user->is_admin !== ($role === 'admin')) return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
        $challengeNonce = DB::table('google_oidc_challenges')->where('challenge_hash', hash('sha256', $data['challenge_id']))
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('role_context', $role)
            ->where('user_id', $user->id)->where('purpose', 'link')->where('expires_at', '>', now())->value('nonce_ciphertext');
        if (! is_string($challengeNonce) || ! hash_equals((string) $proof->nonce_hash, hash('sha256', Crypt::decryptString($challengeNonce)))) {
            return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
        }
        try { $claims = $this->consumeAndVerify($request, $data['credential'], $data['challenge_id'], 'link'); }
        catch (RuntimeException) { return response()->json(['message' => 'Google sign-in could not be verified.'], 401); }
        $claimed = DB::table('google_link_authorizations')->where('authorization_hash', $authHash)->where('user_id', $user->id)
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('role_context', $role)
            ->where('challenge_hash', hash('sha256', $data['challenge_id']))->where('expires_at', '>', now());
        if (! $claimed->exists()) return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
        if (! hash_equals(mb_strtolower($user->email), $claims['email'])) {
            // A valid but mismatched provider account consumes its challenge,
            // while preserving the short-lived password proof for a fresh one.
            $released = DB::table('google_link_authorizations')->where('authorization_hash', $authHash)->where('user_id', $user->id)
                ->where('session_hash', hash('sha256', $request->session()->getId()))->where('role_context', $role)
                ->where('challenge_hash', hash('sha256', $data['challenge_id']))->where('expires_at', '>', now())
                ->update(['challenge_hash' => null, 'nonce_hash' => null]);
            if ($released !== 1) return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
            return response()->json(['message' => 'The verified Google email must match this StoX account.'], 422);
        }
        $consumed = DB::table('google_link_authorizations')->where('authorization_hash', $authHash)->where('user_id', $user->id)
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('role_context', $role)
            ->where('challenge_hash', hash('sha256', $data['challenge_id']))->where('expires_at', '>', now())->delete();
        if ($consumed !== 1) return response()->json(['message' => 'Password verification expired. Verify your password again.'], 409);
        try {
            DB::transaction(fn () => DB::table('google_identities')->insert([
                'user_id' => $user->id, 'issuer' => 'https://accounts.google.com', 'subject' => $claims['sub'],
                'email_at_link' => $claims['email'], 'created_at' => now(), 'updated_at' => now(),
            ]));
        } catch (QueryException) { return response()->json(['message' => 'This Google account or StoX account is already linked.'], 409); }
        $this->audit->logGoogleIdentity($user, $request, 'linked');
        return response()->json(['linked' => true, 'email' => $claims['email']]);
    }

    public function verifyLinkPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:1024']]);
        $user = $request->user();
        $role = $request->attributes->get('auth_session_context');
        if (! in_array($role, ['investor', 'admin'], true) || (bool) $user->is_admin !== ($role === 'admin')) return response()->json(['message' => 'Use the matching sign-in context for this account.'], 403);
        $sessionHash = hash('sha256', $request->session()->getId());
        DB::transaction(function () use ($user, $role, $sessionHash) {
            $pending = DB::table('google_link_authorizations')->where('user_id', $user->id)->where('session_hash', $sessionHash)->where('role_context', $role)->get(['challenge_hash']);
            foreach ($pending as $authorization) if ($authorization->challenge_hash) {
                DB::table('google_oidc_challenges')->where('challenge_hash', $authorization->challenge_hash)->where('user_id', $user->id)->where('purpose', 'link')->delete();
            }
            DB::table('google_link_authorizations')->where('user_id', $user->id)->where('session_hash', $sessionHash)->where('role_context', $role)->delete();
        });
        if (! Hash::check($data['password'], $user->password)) return response()->json(['message' => 'Password does not match the current account.'], 422);
        $token = bin2hex(random_bytes(32));
        DB::table('google_link_authorizations')->where('expires_at', '<', now())->delete();
        DB::table('google_link_authorizations')->insert([
            'authorization_hash' => hash('sha256', $token), 'user_id' => $user->id,
            'password_hash' => $this->passwordVersion($user),
            'session_hash' => $sessionHash, 'role_context' => $role,
            'expires_at' => now()->addMinutes(5),
        ]);
        return response()->json(['authorization' => $token, 'expires_in' => 300]);
    }

    public function cancelLink(Request $request): JsonResponse
    {
        $data = $request->validate(['link_authorization' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'], 'challenge_id' => ['nullable', 'string', 'size:40']]);
        $authorization = DB::table('google_link_authorizations')->where('authorization_hash', hash('sha256', $data['link_authorization']))
            ->where('user_id', $request->user()->id)->where('session_hash', hash('sha256', $request->session()->getId()))
            ->where('role_context', $request->attributes->get('auth_session_context'))->first(['challenge_hash']);
        if ($authorization?->challenge_hash) DB::table('google_oidc_challenges')->where('challenge_hash', $authorization->challenge_hash)
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('user_id', $request->user()->id)->where('purpose', 'link')->delete();
        DB::table('google_link_authorizations')->where('authorization_hash', hash('sha256', $data['link_authorization']))
            ->where('user_id', $request->user()->id)->where('session_hash', hash('sha256', $request->session()->getId()))
            ->where('role_context', $request->attributes->get('auth_session_context'))->delete();
        if (! empty($data['challenge_id'])) DB::table('google_oidc_challenges')->where('challenge_hash', hash('sha256', $data['challenge_id']))
            ->where('session_hash', hash('sha256', $request->session()->getId()))->where('user_id', $request->user()->id)->where('purpose', 'link')->delete();
        return response()->json(['cancelled' => true]);
    }

    public function unlink(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:1024']]);
        $user = $request->user();
        if (! Hash::check($data['password'], $user->password)) return response()->json(['message' => 'Current password is incorrect.'], 422);
        $deleted = DB::table('google_identities')->where('user_id', $user->id)->delete();
        if ($deleted) $this->audit->logGoogleIdentity($user, $request, 'unlinked');
        return response()->json(['linked' => false]);
    }

    public function status(Request $request): JsonResponse
    {
        $identity = DB::table('google_identities')->where('user_id', $request->user()->id)->first();
        return response()->json(['linked' => (bool) $identity, 'email' => $identity?->email_at_link]);
    }

    private function consumeAndVerify(Request $request, string $token, string $challengeId, string $purpose): array
    {
        $user = $request->user();
        $role = $request->attributes->get('auth_session_context');
        if (! in_array($role, ['investor', 'admin'], true) || ($user && (bool) $user->is_admin !== ($role === 'admin'))) {
            throw new RuntimeException('Challenge context mismatch.');
        }
        try {
            $query = DB::table('google_oidc_challenges')
                ->where('challenge_hash', hash('sha256', $challengeId))
                ->where('session_hash', hash('sha256', $request->session()->getId()))
                ->where('role_context', $role)
                ->where('purpose', $purpose)
                ->where('expires_at', '>', now());
            $user ? $query->where('user_id', $user->id) : $query->whereNull('user_id');
            $record = $query->first();
            if (! $record) throw new RuntimeException('Missing or expired OIDC challenge.');
            // DELETE is the atomic claim operation: exactly one worker can
            // delete the matching row; all others fail closed.
            $deleted = DB::table('google_oidc_challenges')
                ->where('challenge_hash', $record->challenge_hash)
                ->where('session_hash', $record->session_hash)
                ->where('role_context', $record->role_context)
                ->where('user_id', $record->user_id)
                ->where('purpose', $record->purpose)
                ->where('expires_at', '>', now())
                ->delete();
            if ($deleted !== 1) throw new RuntimeException('Challenge already consumed.');
            $nonce = Crypt::decryptString($record->nonce_ciphertext);
            return $this->verifier->verify($token, $nonce);
        } catch (RuntimeException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new RuntimeException('Challenge storage unavailable.', 0, $error);
        }
    }

    private function ready(): bool
    {
        $appUrl = (string) config('app.url');
        $parts = parse_url($appUrl);
        $secureOrigin = filter_var($appUrl, FILTER_VALIDATE_URL) !== false
            && is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && is_string($parts['host'] ?? null) && $parts['host'] !== ''
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']);

        return config('google_oidc.enabled') === true
            && is_string(config('google_oidc.client_id')) && trim(config('google_oidc.client_id')) !== ''
            && $secureOrigin;
    }

    private function passwordVersion(User $user): string
    {
        return hash_hmac('sha256', (string) $user->password, (string) config('app.key'));
    }
}
