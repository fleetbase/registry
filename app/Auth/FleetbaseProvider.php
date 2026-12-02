<?php

namespace App\Auth;

use App\Auth\Oidc\Discovery;
use App\Auth\Oidc\IdTokenInvalid;
use App\Auth\Oidc\IdTokenVerifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;
use RuntimeException;

/**
 * Socialite's `fleetbase` driver: Sign in with Fleetbase over OpenID Connect.
 *
 * The Fleetbase API at `services.fleetbase.issuer` is the provider; its endpoints come from its
 * discovery document. The authorization-code flow runs with PKCE (S256), `state` and a `nonce`,
 * asks for the identity scopes only, checks the `iss` Fleetbase returns with the code (RFC 9207)
 * and takes the user from the verified ID token. No Fleetbase token is kept.
 */
class FleetbaseProvider extends AbstractProvider implements ProviderInterface
{
    public const SCOPES = ['openid', 'profile', 'email'];

    /** Session key of the nonce sent with the authorization request. */
    public const NONCE_KEY = 'fleetbase_oidc_nonce';

    protected $scopes = self::SCOPES;

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    /**
     * The Fleetbase API's base URL, which is also the `iss` of its ID tokens.
     */
    public static function issuer(): string
    {
        return rtrim((string) config('services.fleetbase.issuer'), '/');
    }

    public function redirect()
    {
        $this->request->session()->put(self::NONCE_KEY, Str::random(40));

        return parent::redirect();
    }

    /**
     * The Fleetbase user from the verified ID token. Unlike Socialite's own providers it never
     * answers from a user it resolved earlier, so an instance that outlives a request (a
     * long-running worker) cannot hand one visitor's identity to the next.
     *
     * @throws InvalidStateException when the round trip did not start in this browser session
     * @throws IdTokenInvalid when Fleetbase's answer cannot be verified
     * @throws RuntimeException when Fleetbase cannot be reached or refuses the code
     */
    public function user()
    {
        $nonce = $this->request->session()->pull(self::NONCE_KEY);

        if ($this->hasInvalidState() || ! is_string($nonce) || $nonce === '') {
            throw new InvalidStateException;
        }

        $endpoints = $this->endpoints();
        $issuer = $this->request->input('iss');

        if ($issuer === null ? $endpoints['iss_parameter'] : $issuer !== static::issuer()) {
            throw new IdTokenInvalid('The sign-in response did not come from '.static::issuer().'.');
        }

        $response = $this->getAccessTokenResponse($this->getCode());
        $idToken = Arr::get($response, 'id_token');

        if (! is_string($idToken) || $idToken === '') {
            throw new IdTokenInvalid('Fleetbase returned no ID token.');
        }

        $claims = app(IdTokenVerifier::class)->verify($idToken, static::issuer(), (string) $this->clientId, $endpoints['jwks_uri'], $nonce);

        return $this->mapUserToObject($claims);
    }

    /**
     * Exchange the code at the token endpoint (client id and secret in the body, with the PKCE
     * verifier). Laravel's HTTP client, like the discovery and key fetches.
     */
    public function getAccessTokenResponse($code)
    {
        $response = Http::asForm()->acceptJson()->timeout(10)->post($this->getTokenUrl(), $this->getTokenFields($code));
        $body = $response->json();

        if (! $response->successful() || ! is_array($body)) {
            $error = is_array($body) && is_string($body['error'] ?? null) ? $body['error'] : 'no error code';

            throw new RuntimeException("Fleetbase refused the authorization code ({$response->status()}, {$error}).");
        }

        return $body;
    }

    protected function getCodeFields($state = null)
    {
        return parent::getCodeFields($state) + ['nonce' => $this->request->session()->get(self::NONCE_KEY)];
    }

    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase($this->endpoints()['authorization_endpoint'], $state);
    }

    protected function getTokenUrl()
    {
        return $this->endpoints()['token_endpoint'];
    }

    protected function getUserByToken($token)
    {
        $userinfo = $this->endpoints()['userinfo_endpoint'];
        $response = $userinfo ? Http::withToken($token)->acceptJson()->timeout(10)->get($userinfo) : null;

        if (! $response?->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Fleetbase did not return the user.');
        }

        return $response->json();
    }

    /**
     * `getEmail()` is the Fleetbase email only when Fleetbase has verified it, else null; the
     * claims as sent are in `user`. The avatar is not taken: Fleetbase sends a placeholder
     * image for users without one, and file URLs that may be signed and expire.
     */
    protected function mapUserToObject(array $user)
    {
        $verified = ($user['email_verified'] ?? false) === true && is_string($user['email'] ?? null);

        return (new User)->setRaw($user)->map([
            'id' => $user['sub'] ?? null,
            'nickname' => null,
            'name' => is_string($user['name'] ?? null) ? $user['name'] : null,
            'email' => $verified ? $user['email'] : null,
            'avatar' => null,
        ]);
    }

    /**
     * @return array{authorization_endpoint: string, token_endpoint: string, jwks_uri: string, userinfo_endpoint: ?string, iss_parameter: bool}
     */
    protected function endpoints(): array
    {
        return app(Discovery::class)->for(static::issuer());
    }
}
