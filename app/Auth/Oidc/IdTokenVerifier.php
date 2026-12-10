<?php

namespace App\Auth\Oidc;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Verifies an OpenID Connect ID token from the token endpoint (OIDC Core §3.1.3.7): RS256
 * signature against the provider's JWKS, issuer, audience (and `azp` when there are several),
 * expiry and issue time (60 s leeway), a subject, and the nonce this browser session sent.
 * Returns the claims.
 *
 * The JWKS is cached for an hour and fetched again once when a token names a key id the cached
 * set does not have (the provider rotated its key).
 */
class IdTokenVerifier
{
    public const LEEWAY_SECONDS = 60;

    /**
     * @return array<string, mixed> the verified claims
     *
     * @throws IdTokenInvalid
     * @throws RuntimeException when the provider's keys cannot be fetched
     */
    public function verify(string $jwt, string $issuer, string $clientId, string $jwksUri, string $nonce): array
    {
        $kid = $this->keyId($jwt);

        $jwks = $this->jwks($jwksUri);
        if ($kid !== null && ! $this->hasKey($jwks, $kid)) {
            $jwks = $this->jwks($jwksUri, refresh: true);
        }

        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY_SECONDS;
        try {
            $claims = json_decode(json_encode(JWT::decode($jwt, JWK::parseKeySet($jwks, 'RS256'))), true);
        } catch (\Throwable $e) {
            throw new IdTokenInvalid('The ID token is invalid: '.$e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        if (! is_array($claims) || ($claims['iss'] ?? null) !== $issuer) {
            throw new IdTokenInvalid("The ID token was not issued by {$issuer}.");
        }

        $audience = (array) ($claims['aud'] ?? []);
        if (! in_array($clientId, $audience, true)) {
            throw new IdTokenInvalid('The ID token was issued to a different app.');
        }

        if (count($audience) > 1 && ($claims['azp'] ?? null) !== $clientId) {
            throw new IdTokenInvalid('The ID token names several apps and this one is not the authorized party.');
        }

        if (! isset($claims['exp'], $claims['iat'])) {
            throw new IdTokenInvalid('The ID token has no expiry or issue time.');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 255) {
            throw new IdTokenInvalid('The ID token has no subject.');
        }

        if ($nonce === '' || ! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new IdTokenInvalid('The ID token does not belong to this sign-in.');
        }

        return $claims;
    }

    protected function keyId(string $jwt): ?string
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new IdTokenInvalid('The ID token is not a JWT.');
        }

        try {
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 16, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new IdTokenInvalid('The ID token is not a JWT.');
        }

        return is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : null;
    }

    protected function jwks(string $jwksUri, bool $refresh = false): array
    {
        $key = 'oidc:jwks:'.sha1($jwksUri);

        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 3600, function () use ($jwksUri) {
            $response = Http::acceptJson()->timeout(10)->get($jwksUri);
            $keys = $response->successful() ? $response->json() : null;

            if (! is_array($keys) || ! is_array($keys['keys'] ?? null)) {
                throw new RuntimeException('Could not fetch the keys ID tokens are signed with.');
            }

            return $keys;
        });
    }

    protected function hasKey(array $jwks, string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }
}
