<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Verifies Google Identity Services ID tokens. Network access occurs only when the feature is configured and used. */
class GoogleOidcVerifier
{
    /** @return array{sub:string,email:string,email_verified:bool,name?:string} */
    public function verify(string $token, string $nonce): array
    {
        $appUrl = (string) config('app.url');
        $urlParts = parse_url($appUrl);
        $secureOrigin = filter_var($appUrl, FILTER_VALIDATE_URL) !== false
            && is_array($urlParts) && ($urlParts['scheme'] ?? null) === 'https'
            && is_string($urlParts['host'] ?? null) && $urlParts['host'] !== ''
            && ! isset($urlParts['user']) && ! isset($urlParts['pass'])
            && ! isset($urlParts['query']) && ! isset($urlParts['fragment']);
        if (config('google_oidc.enabled') !== true
            || ! is_string(config('google_oidc.client_id')) || trim(config('google_oidc.client_id')) === ''
            || ! $secureOrigin) {
            throw new RuntimeException('Google sign-in is unavailable.');
        }
        $parts = explode('.', $token);
        if (count($parts) !== 3) throw new RuntimeException('Invalid identity token.');
        [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
        $header = $this->decodeJson($encodedHeader);
        $claims = $this->decodeJson($encodedClaims);
        if (($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)
            || isset($header['crit']) || (isset($header['b64']) && $header['b64'] !== true)) {
            throw new RuntimeException('Invalid token algorithm or unsupported JOSE header.');
        }
        $keys = Cache::remember('google_oidc_jwks_v1', 3600, fn (): array => $this->fetchKeys());
        $jwk = collect($keys)->first(fn ($key) => ($key['kid'] ?? null) === $header['kid'] && ($key['kty'] ?? null) === 'RSA');
        if (! is_array($jwk)) {
            Cache::forget('google_oidc_jwks_v1');
            $keys = Cache::remember('google_oidc_jwks_v1', 3600, fn (): array => $this->fetchKeys());
            $jwk = collect($keys)->first(fn ($key) => ($key['kid'] ?? null) === $header['kid'] && ($key['kty'] ?? null) === 'RSA');
        }
        if (! is_array($jwk) || ! isset($jwk['n'], $jwk['e'])
            || (isset($jwk['alg']) && $jwk['alg'] !== 'RS256')
            || (isset($jwk['use']) && $jwk['use'] !== 'sig')) throw new RuntimeException('Unknown signing key.');
        $pem = $this->rsaPublicKeyPem($jwk['n'], $jwk['e']);
        $signature = $this->base64UrlDecode($encodedSignature);
        if (! openssl_verify($encodedHeader.'.'.$encodedClaims, $signature, $pem, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Invalid token signature.');
        $now = time();
        $audience = $claims['aud'] ?? null;
        $audienceValid = is_string($audience)
            ? hash_equals((string) config('google_oidc.client_id'), $audience)
            : (is_array($audience)
                && in_array((string) config('google_oidc.client_id'), $audience, true)
                && (count($audience) === 1
                    ? (! isset($claims['azp']) || hash_equals((string) config('google_oidc.client_id'), (string) $claims['azp']))
                    : isset($claims['azp']) && hash_equals((string) config('google_oidc.client_id'), (string) $claims['azp'])));
        if (! in_array($claims['iss'] ?? null, config('google_oidc.allowed_issuers'), true)
            || ! $audienceValid
            || (isset($claims['azp']) && (! is_string($claims['azp']) || ! hash_equals((string) config('google_oidc.client_id'), $claims['azp'])))
            || ! is_int($claims['exp'] ?? null) || $claims['exp'] <= $now
            || ! is_int($claims['iat'] ?? null) || $claims['iat'] > $now + 30
            || $claims['exp'] <= $claims['iat'] || $claims['exp'] - $claims['iat'] > 3600
            || $now - $claims['iat'] > (int) config('google_oidc.max_token_age_seconds')
            || (isset($claims['nbf']) && (! is_int($claims['nbf']) || $claims['nbf'] > $now))
            || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255
            || ! is_string($claims['email'] ?? null) || ! filter_var($claims['email'], FILTER_VALIDATE_EMAIL)
            || ($claims['email_verified'] ?? false) !== true
            || ! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new RuntimeException('Identity token claims are invalid.');
        }
        return ['sub' => $claims['sub'], 'email' => mb_strtolower($claims['email']), 'email_verified' => true, 'name' => is_string($claims['name'] ?? null) ? $claims['name'] : null];
    }

    private function decodeJson(string $value): array
    {
        $decoded = json_decode($this->base64UrlDecode($value), true);
        if (! is_array($decoded)) throw new RuntimeException('Invalid identity token.');
        return $decoded;
    }

    private function fetchKeys(): array
    {
        try {
            $response = Http::timeout(5)->get((string) config('google_oidc.jwks_url'));
        } catch (\Throwable $error) {
            throw new RuntimeException('Google signing keys unavailable.', 0, $error);
        }
        if (! $response->successful() || ! is_array($response->json('keys'))) throw new RuntimeException('Google signing keys unavailable.');
        return $response->json('keys');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) throw new RuntimeException('Malformed identity token.');
        return $decoded;
    }

    /** Convert RSA JWK n/e to SubjectPublicKeyInfo PEM. */
    private function rsaPublicKeyPem(string $modulus, string $exponent): string
    {
        $modulusBytes = $this->base64UrlDecode($modulus);
        $exponentBytes = $this->base64UrlDecode($exponent);
        if (strlen($modulusBytes) < 256 || strlen($modulusBytes) > 1024
            || $exponentBytes === '' || strlen($exponentBytes) > 8) throw new RuntimeException('Malformed RSA signing key.');
        $integer = fn (string $bytes): string => "\x02".$this->derLength(strlen($bytes) + (ord($bytes[0]) > 0x7f ? 1 : 0)).(ord($bytes[0]) > 0x7f ? "\x00" : '').$bytes;
        $modulusInteger = $integer($modulusBytes);
        $exponentInteger = $integer($exponentBytes);
        $rsaContents = $modulusInteger.$exponentInteger;
        $rsa = "\x30".$this->derLength(strlen($rsaContents)).$rsaContents;
        $algorithm = hex2bin('300d06092a864886f70d0101010500');
        $bitString = "\x03".$this->derLength(strlen($rsa) + 1)."\x00".$rsa;
        $spki = "\x30".$this->derLength(strlen($algorithm.$bitString)).$algorithm.$bitString;
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private function derLength(int $length): string
    {
        if ($length < 128) return chr($length);
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)).$bytes;
    }
}
