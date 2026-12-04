<?php

namespace App\Auth\Oidc;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * An OpenID Connect provider's metadata, read from `{issuer}/.well-known/openid-configuration`
 * and cached for an hour.
 *
 * The document must name the issuer it was fetched from, and its endpoints must sit under that
 * issuer, so a registry configured for one Fleetbase never sends a code or reads keys elsewhere.
 */
class Discovery
{
    protected const ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'jwks_uri', 'userinfo_endpoint'];

    /**
     * @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string, userinfo_endpoint: ?string, iss_parameter: bool}
     *
     * @throws RuntimeException when the document cannot be fetched
     * @throws IdTokenInvalid when it does not match the issuer
     */
    public function for(string $issuer): array
    {
        $issuer = rtrim($issuer, '/');

        return Cache::remember('oidc:discovery:'.sha1($issuer), 3600, function () use ($issuer) {
            $response = Http::acceptJson()->timeout(10)->get($issuer.'/.well-known/openid-configuration');
            $document = $response->successful() ? $response->json() : null;

            if (! is_array($document)) {
                throw new RuntimeException("Could not read the OpenID configuration of {$issuer}.");
            }

            if (($document['issuer'] ?? null) !== $issuer) {
                throw new IdTokenInvalid("The OpenID configuration at {$issuer} names a different issuer.");
            }

            $metadata = ['iss_parameter' => ($document['authorization_response_iss_parameter_supported'] ?? false) === true];

            foreach (self::ENDPOINTS as $endpoint) {
                $url = $document[$endpoint] ?? null;

                if ($url === null && $endpoint === 'userinfo_endpoint') {
                    $metadata[$endpoint] = null;

                    continue;
                }

                if (! is_string($url) || ! str_starts_with($url, $issuer.'/')) {
                    throw new IdTokenInvalid("The OpenID configuration of {$issuer} has no {$endpoint} under the issuer.");
                }

                $metadata[$endpoint] = $url;
            }

            return $metadata;
        });
    }
}
