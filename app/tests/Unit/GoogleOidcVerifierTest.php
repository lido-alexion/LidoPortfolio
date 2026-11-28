<?php

namespace Tests\Unit;

use App\Services\GoogleOidcVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class GoogleOidcVerifierTest extends TestCase
{
    public function test_it_verifies_a_mocked_rsa_google_token_and_rejects_wrong_nonce_without_provider_access(): void
    {
        config(['google_oidc.enabled' => true, 'google_oidc.client_id' => 'fixture-client', 'google_oidc.jwks_url' => 'https://www.googleapis.com/oauth2/v3/certs', 'app.url' => 'https://stox.test']);
        Cache::flush();
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        $details = openssl_pkey_get_details($key);
        $jwk = ['kid' => 'fixture-kid', 'kty' => 'RSA', 'n' => $this->base64Url($details['rsa']['n']), 'e' => $this->base64Url($details['rsa']['e'])];
        Http::fake(['www.googleapis.com/*' => Http::response(['keys' => [$jwk]], 200)]);

        $now = time();
        $claims = [
            'iss' => 'https://accounts.google.com', 'aud' => 'fixture-client', 'sub' => 'stable-subject',
            'email' => 'person@example.test', 'email_verified' => true, 'nonce' => 'one-use-nonce',
            'iat' => $now, 'exp' => $now + 300,
        ];
        $token = $this->signedToken($claims, $privateKey);

        $verified = app(GoogleOidcVerifier::class)->verify($token, 'one-use-nonce');
        $this->assertSame('stable-subject', $verified['sub']);
        $this->assertSame('person@example.test', $verified['email']);
        $this->assertTrue($verified['email_verified']);
        foreach ([
            [$claims, 'different-nonce'],
            [array_replace($claims, ['aud' => 'attacker-client']), 'one-use-nonce'],
            [array_replace($claims, ['azp' => 'attacker-client']), 'one-use-nonce'],
            [array_replace($claims, ['email_verified' => false]), 'one-use-nonce'],
            [array_replace($claims, ['exp' => $now - 1]), 'one-use-nonce'],
            [array_replace($claims, ['exp' => $now + 3601]), 'one-use-nonce'],
        ] as [$invalidClaims, $nonce]) {
            try {
                app(GoogleOidcVerifier::class)->verify($this->signedToken($invalidClaims, $privateKey), $nonce);
                $this->fail('An invalid OIDC token was accepted.');
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
        [$tokenHeader, $tokenPayload, $tokenSignature] = explode('.', $token);
        $tokenSignature[0] = $tokenSignature[0] === 'A' ? 'B' : 'A';
        $tampered = $tokenHeader.'.'.$tokenPayload.'.'.$tokenSignature;
        try {
            app(GoogleOidcVerifier::class)->verify($tampered, 'one-use-nonce');
            $this->fail('A token with a tampered signature was accepted.');
        } catch (RuntimeException) {
            $this->assertTrue(true);
        }
    }

    public function test_incomplete_https_configuration_fails_before_any_jwks_request(): void
    {
        config(['google_oidc.enabled' => true, 'google_oidc.client_id' => 'fixture-client', 'app.url' => 'http://localhost']);
        Http::fake();
        try {
            app(GoogleOidcVerifier::class)->verify('not-a-token', 'nonce');
            $this->fail('Incomplete configuration was accepted.');
        } catch (RuntimeException $error) {
            $this->assertSame('Google sign-in is unavailable.', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function signedToken(array $claims, string $privateKey): string
    {
        $header = $this->base64Url(json_encode(['alg' => 'RS256', 'kid' => 'fixture-kid'], JSON_THROW_ON_ERROR));
        $payload = $this->base64Url(json_encode($claims, JSON_THROW_ON_ERROR));
        openssl_sign($header.'.'.$payload, $signature, $privateKey, OPENSSL_ALGO_SHA256);
        return $header.'.'.$payload.'.'.$this->base64Url($signature);
    }
}
