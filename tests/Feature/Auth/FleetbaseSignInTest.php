<?php

use App\Auth\FleetbaseProvider;
use App\Auth\SessionGuard;
use App\Mail\VerificationCodeMail;
use App\Models\Account;
use App\Models\Event;
use App\Models\Membership;
use App\Models\Token;
use Firebase\JWT\JWT;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as FleetbaseUser;

const FLEETBASE_ISSUER = 'https://api.fleetbase.test';

beforeEach(function () {
    config([
        'services.fleetbase.issuer' => FLEETBASE_ISSUER,
        'services.fleetbase.client_id' => 'fleetbase-client',
        'services.fleetbase.client_secret' => 'fleetbase-secret',
        'services.fleetbase.redirect' => 'http://localhost/auth/fleetbase/callback',
        'services.fleetbase.link_by_email' => true,
    ]);
});

/**
 * Answer as the Fleetbase API: its discovery document (with overrides), its keys and its token
 * endpoint. Later calls change what the key and token endpoints serve.
 */
function fakeFleetbase(array $discovery = []): void
{
    $GLOBALS['fleetbase_kids'] = ['fleetbase-key'];
    $GLOBALS['fleetbase_token'] = fn () => Http::response(['error' => 'invalid_grant'], 400);

    Http::fake([
        FLEETBASE_ISSUER.'/.well-known/openid-configuration' => Http::response($discovery + [
            'issuer' => FLEETBASE_ISSUER,
            'authorization_endpoint' => FLEETBASE_ISSUER.'/oauth/authorize',
            'token_endpoint' => FLEETBASE_ISSUER.'/oauth/token',
            'userinfo_endpoint' => FLEETBASE_ISSUER.'/oauth/userinfo',
            'jwks_uri' => FLEETBASE_ISSUER.'/oauth/jwks',
            'authorization_response_iss_parameter_supported' => true,
        ]),
        FLEETBASE_ISSUER.'/oauth/jwks' => fn () => Http::response(['keys' => array_map(fn ($kid) => oidcKeyPair($kid)[1], $GLOBALS['fleetbase_kids'])]),
        FLEETBASE_ISSUER.'/oauth/token' => fn () => $GLOBALS['fleetbase_token'](),
    ]);
}

/** A Fleetbase ID token: the claims Fleetbase sends for `openid profile email`, with overrides. */
function fleetbaseIdToken(array $claims = [], string $kid = 'fleetbase-key'): string
{
    return JWT::encode($claims + [
        'iss' => FLEETBASE_ISSUER,
        'aud' => 'fleetbase-client',
        'sub' => 'user_pat1234',
        'name' => 'Pat Dev',
        'email' => 'pat@example.com',
        'email_verified' => true,
        'iat' => time() - 5,
        'exp' => time() + 300,
    ], oidcKeyPair($kid)[0], 'RS256', $kid);
}

/** GET /auth/fleetbase, keep the session, and return what was sent to Fleetbase. */
function startFleetbaseSignIn(string $path = '/auth/fleetbase'): array
{
    $response = test()->get($path)->assertRedirect();
    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    test()->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());

    return $query + ['location' => $location];
}

/** Fleetbase sends the browser back; the token endpoint answers with an ID token of the claims. */
function finishFleetbaseSignIn(array $sent, array $claims = [], array $callback = [], string $kid = 'fleetbase-key'): TestResponse
{
    $GLOBALS['fleetbase_token'] = fn () => Http::response([
        'token_type' => 'Bearer',
        'access_token' => 'fleetbase-access-token',
        'refresh_token' => 'fleetbase-refresh-token',
        'expires_in' => 3600,
        'scope' => 'openid profile email',
        'id_token' => fleetbaseIdToken($claims + ['nonce' => $sent['nonce']], $kid),
    ]);

    return test()->get('/auth/fleetbase/callback?'.http_build_query(array_filter($callback + ['code' => 'abc', 'state' => $sent['state'], 'iss' => FLEETBASE_ISSUER])));
}

/** A Fleetbase user as the provider returns it; `email` is kept only when Fleetbase verified it. */
function fakeFleetbaseUser(array $claims = []): FleetbaseUser
{
    $claims += ['sub' => 'user_pat1234', 'name' => 'Pat Dev', 'email' => 'pat@example.com', 'email_verified' => true];

    return (new FleetbaseUser)->setRaw($claims)->map([
        'id' => $claims['sub'],
        'nickname' => null,
        'name' => $claims['name'],
        'email' => $claims['email_verified'] ? $claims['email'] : null,
        'avatar' => null,
    ]);
}

/** Fleetbase sends the browser back; the provider returns the given user. */
function fleetbaseCallback(FleetbaseUser $user): TestResponse
{
    Socialite::shouldReceive('driver->setRequest->user')->andReturn($user);

    return test()->get('/auth/fleetbase/callback?code=abc&state=xyz');
}

/** The account the session is signed in as, or null. */
function fleetbaseSessionAccount(): ?Account
{
    $uuid = app('session.store')->get(SessionGuard::SESSION_KEY);

    return $uuid ? Token::query()->active()->where('uuid', $uuid)->where('prefix', Token::PREFIX_SESSION)->first()?->account : null;
}

// The round trip against a faked Fleetbase API: discovery, PKCE, state, nonce and the ID token.

it('sends the visitor to Fleetbase with the identity scopes, PKCE, state and a nonce', function () {
    fakeFleetbase();

    // Only paths on this site are remembered.
    $this->get('/auth/fleetbase?intended=//evil.example/x')->assertRedirect()->assertSessionMissing('url.intended');

    $sent = startFleetbaseSignIn('/auth/fleetbase?intended=/studio/new');
    expect(session('url.intended'))->toBe(url('/studio/new'));

    expect($sent['location'])->toStartWith(FLEETBASE_ISSUER.'/oauth/authorize?')
        ->and($sent['client_id'])->toBe('fleetbase-client')
        ->and($sent['redirect_uri'])->toBe('http://localhost/auth/fleetbase/callback')
        ->and($sent['response_type'])->toBe('code')
        ->and($sent['scope'])->toBe('openid profile email')
        ->and($sent['code_challenge_method'])->toBe('S256')
        ->and($sent['code_challenge'])->not->toBeEmpty()
        ->and($sent['state'])->not->toBeEmpty()
        ->and(strlen($sent['nonce']))->toBe(40);
});

it('says Fleetbase is not set up when the issuer, client id or secret is missing', function () {
    foreach (['issuer', 'client_id', 'client_secret'] as $key) {
        $value = config("services.fleetbase.{$key}");
        config(["services.fleetbase.{$key}" => null]);

        $this->get('/auth/fleetbase')->assertRedirect('/sign-in')->assertSessionHas('flash.type', 'error');
        $this->get('/auth/fleetbase/callback?code=abc&state=xyz')->assertRedirect('/sign-in');
        $this->get('/sign-in')->assertInertia(fn ($page) => $page->where('auth.providers.fleetbase', false));

        config(["services.fleetbase.{$key}" => $value]);
    }

    $this->get('/sign-in')->assertInertia(fn ($page) => $page->where('auth.providers.fleetbase', true));
});

it('goes back to sign in when Fleetbase cannot be reached', function () {
    Http::fake([FLEETBASE_ISSUER.'/*' => Http::response('down', 502)]);

    $this->get('/auth/fleetbase')
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash', ['type' => 'error', 'message' => 'Fleetbase couldn’t be reached. Try again.']);
});

it('does not use a discovery document that names another issuer or endpoints elsewhere', function (array $discovery) {
    fakeFleetbase($discovery);

    $this->get('/auth/fleetbase')->assertRedirect('/sign-in')->assertSessionHas('flash.type', 'error');
})->with([
    'another issuer' => [['issuer' => 'https://evil.example']],
    'token endpoint elsewhere' => [['token_endpoint' => 'https://evil.example/oauth/token']],
    'keys elsewhere' => [['jwks_uri' => 'https://evil.example/oauth/jwks']],
    'authorize elsewhere' => [['authorization_endpoint' => 'https://api.fleetbase.test.evil.example/oauth/authorize']],
]);

it('creates an account from a new Fleetbase user and signs it in', function () {
    Mail::fake();
    fakeFleetbase();

    $sent = startFleetbaseSignIn();
    finishFleetbaseSignIn($sent, ['email' => 'Pat@Example.com'])->assertRedirect('/studio');

    $account = Account::where('email', 'pat@example.com')->sole();
    expect($account->fleetbase_sub)->toBe('user_pat1234')
        ->and($account->name)->toBe('Pat Dev')
        ->and($account->username)->toBe('pat')
        ->and($account->password)->toBeNull()
        ->and($account->avatar_url)->toBeNull()
        ->and($account->hasVerifiedEmail())->toBeTrue()
        ->and($account->status)->toBe(Account::STATUS_ACTIVE)
        ->and($account->roleIn($account->personalOrganization()))->toBe(Membership::ROLE_OWNER)
        ->and(fleetbaseSessionAccount()?->is($account))->toBeTrue()
        ->and(Event::where('kind', 'account.login')->sole()->payload)->toMatchArray(['via' => 'fleetbase'])
        ->and(Event::where('kind', 'account.fleetbase_connected')->count())->toBe(1);

    Mail::assertNotSent(VerificationCodeMail::class);

    // The code is exchanged with the client secret and the PKCE verifier behind the challenge.
    Http::assertSent(function (HttpRequest $request) use ($sent) {
        if ($request->url() !== FLEETBASE_ISSUER.'/oauth/token') {
            return false;
        }

        $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) $request['code_verifier'], true)), '+/', '-_'), '=');

        return $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'abc'
            && $request['client_id'] === 'fleetbase-client'
            && $request['client_secret'] === 'fleetbase-secret'
            && $request['redirect_uri'] === 'http://localhost/auth/fleetbase/callback'
            && $challenge === $sent['code_challenge'];
    });

    // No Fleetbase token is kept.
    expect(json_encode($account->fresh()->getAttributes()))->not->toContain('fleetbase-access-token')->not->toContain('fleetbase-refresh-token');
});

it('lands on the page the visitor was going to', function () {
    fakeFleetbase();

    finishFleetbaseSignIn(startFleetbaseSignIn('/auth/fleetbase?intended=/studio/new'))->assertRedirect(url('/studio/new'));
});

it('accepts an ID token signed with a key Fleetbase rotated to', function () {
    fakeFleetbase();
    $sent = startFleetbaseSignIn();

    // Prime the cached key set, then rotate.
    finishFleetbaseSignIn($sent)->assertRedirect('/studio');
    $GLOBALS['fleetbase_kids'] = ['fleetbase-key-2'];

    $this->flushSession();
    $sent = startFleetbaseSignIn();
    finishFleetbaseSignIn($sent, kid: 'fleetbase-key-2')->assertRedirect('/studio');

    expect(Account::count())->toBe(1);
});

it('refuses a sign-in it cannot verify', function (array $claims, array $callback) {
    fakeFleetbase();

    finishFleetbaseSignIn(startFleetbaseSignIn(), $claims, $callback)
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash', ['type' => 'error', 'message' => 'The registry couldn’t verify that Fleetbase sign-in. Try again.']);

    expect(Account::count())->toBe(0)
        ->and(fleetbaseSessionAccount())->toBeNull();
})->with([
    'another nonce' => [['nonce' => 'someone-elses-nonce'], []],
    'another app' => [['aud' => 'another-client'], []],
    'several apps, not the authorized party' => [['aud' => ['fleetbase-client', 'another-client'], 'azp' => 'another-client'], []],
    'another issuer in the token' => [['iss' => 'https://evil.example'], []],
    'expired' => [['iat' => time() - 7200, 'exp' => time() - 3600], []],
    'no subject' => [['sub' => ''], []],
    'another issuer on the callback' => [[], ['iss' => 'https://evil.example']],
    'no issuer on the callback' => [[], ['iss' => null]],
]);

it('refuses an ID token signed with a key Fleetbase does not publish', function () {
    fakeFleetbase();
    $sent = startFleetbaseSignIn();
    oidcKeyPair('stranger-key');

    finishFleetbaseSignIn($sent, kid: 'stranger-key')
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.message', 'The registry couldn’t verify that Fleetbase sign-in. Try again.');

    expect(Account::count())->toBe(0);
});

it('refuses a callback with another state, and a code Fleetbase rejects', function () {
    fakeFleetbase();

    $sent = startFleetbaseSignIn();
    finishFleetbaseSignIn($sent, callback: ['state' => 'wrong'])
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.message', 'That Fleetbase sign-in expired or started in another tab. Try again.');

    // The nonce is used once: the same session cannot finish that sign-in afterwards.
    finishFleetbaseSignIn($sent)->assertRedirect('/sign-in');

    // Fleetbase answers the token request with invalid_grant.
    $GLOBALS['fleetbase_token'] = fn () => Http::response(['error' => 'invalid_grant'], 400);
    $sent = startFleetbaseSignIn();
    $this->get('/auth/fleetbase/callback?'.http_build_query(['code' => 'abc', 'state' => $sent['state'], 'iss' => FLEETBASE_ISSUER]))
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.message', 'Fleetbase couldn’t be reached. Try again.');

    expect(Account::count())->toBe(0);
});

it('accepts a callback without an issuer when Fleetbase does not say it sends one', function () {
    fakeFleetbase(['authorization_response_iss_parameter_supported' => false]);

    finishFleetbaseSignIn(startFleetbaseSignIn(), callback: ['iss' => null])->assertRedirect('/studio');
});

// Which account a verified Fleetbase user reaches (the provider is replaced).

it('signs in the account already linked to the Fleetbase user, whatever its email', function () {
    $account = Account::factory()->create(['email' => 'old@example.com', 'fleetbase_sub' => 'user_pat1234']);

    fleetbaseCallback(fakeFleetbaseUser(['email_verified' => false]))->assertRedirect('/studio');

    expect(Account::count())->toBe(1)
        ->and(fleetbaseSessionAccount()?->is($account))->toBeTrue()
        ->and(Event::where('kind', 'account.fleetbase_connected')->count())->toBe(0);
});

it('links Fleetbase to the account with the same verified email', function () {
    $account = Account::factory()->unverified()->create(['email' => 'pat@example.com']);

    fleetbaseCallback(fakeFleetbaseUser(['email' => 'Pat@Example.com']))->assertRedirect('/studio');

    $account->refresh();
    expect(Account::count())->toBe(1)
        ->and($account->fleetbase_sub)->toBe('user_pat1234')
        ->and($account->hasVerifiedEmail())->toBeTrue()
        ->and($account->status)->toBe(Account::STATUS_ACTIVE)
        ->and(fleetbaseSessionAccount()?->is($account))->toBeTrue()
        ->and(Event::where('kind', 'account.fleetbase_connected')->count())->toBe(1);
});

it('leaves an existing account alone when linking by email is turned off', function () {
    config(['services.fleetbase.link_by_email' => false]);
    $account = Account::factory()->create(['email' => 'pat@example.com']);

    fleetbaseCallback(fakeFleetbaseUser())->assertRedirect('/sign-in')->assertSessionHas('flash.type', 'error');

    expect($account->fresh()->fleetbase_sub)->toBeNull()
        ->and(Account::count())->toBe(1)
        ->and(fleetbaseSessionAccount())->toBeNull();
});

it('still creates an account for a new email when linking by email is turned off', function () {
    config(['services.fleetbase.link_by_email' => false]);

    fleetbaseCallback(fakeFleetbaseUser())->assertRedirect('/studio');

    expect(Account::where('email', 'pat@example.com')->value('fleetbase_sub'))->toBe('user_pat1234');
});

it('does not link or create an account from an unverified Fleetbase email', function () {
    $account = Account::factory()->create(['email' => 'pat@example.com']);

    fleetbaseCallback(fakeFleetbaseUser(['email_verified' => false]))
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.type', 'error');

    expect(Account::count())->toBe(1)
        ->and($account->fresh()->fleetbase_sub)->toBeNull()
        ->and(fleetbaseSessionAccount())->toBeNull();
});

it('does not link an email account that is connected to another Fleetbase user', function () {
    Account::factory()->create(['email' => 'pat@example.com', 'fleetbase_sub' => 'user_other999']);

    fleetbaseCallback(fakeFleetbaseUser())->assertRedirect('/sign-in')->assertSessionHas('flash.type', 'error');

    expect(Account::where('email', 'pat@example.com')->value('fleetbase_sub'))->toBe('user_other999');
});

it('refuses suspended and deleted accounts', function () {
    $account = Account::factory()->suspended()->create(['fleetbase_sub' => 'user_pat1234']);

    fleetbaseCallback(fakeFleetbaseUser())
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash', ['type' => 'error', 'message' => 'This account is suspended.']);
    expect(fleetbaseSessionAccount())->toBeNull();

    // Also when matched by email: nothing is linked.
    $account->forceFill(['fleetbase_sub' => null, 'email' => 'pat@example.com'])->save();
    fleetbaseCallback(fakeFleetbaseUser())->assertRedirect('/sign-in');
    expect($account->fresh()->fleetbase_sub)->toBeNull();

    $account->forceFill(['status' => Account::STATUS_ACTIVE])->save();
    $account->delete();
    fleetbaseCallback(fakeFleetbaseUser())
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.message', 'That registry account has been deleted.');
    expect(Account::count())->toBe(0);
});

it('does not verify a registry email Fleetbase has not verified', function () {
    $account = Account::factory()->unverified()->create(['email' => 'registry@example.com', 'fleetbase_sub' => 'user_pat1234']);

    fleetbaseCallback(fakeFleetbaseUser())
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.message', 'Verify your registry email before signing in.');

    expect($account->fresh()->hasVerifiedEmail())->toBeFalse()
        ->and(fleetbaseSessionAccount())->toBeNull();
});

it('sends cancelled and expired Fleetbase sign-ins back to sign in with a message', function () {
    $this->get('/auth/fleetbase/callback?error=access_denied&state=xyz&iss='.urlencode(FLEETBASE_ISSUER))
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash', ['type' => 'error', 'message' => 'Fleetbase sign-in was cancelled.']);

    Socialite::shouldReceive('driver->setRequest->user')->andThrow(new InvalidStateException);
    $this->get('/auth/fleetbase/callback?code=abc&state=wrong')
        ->assertRedirect('/sign-in')
        ->assertSessionHas('flash.type', 'error');

    expect(Account::count())->toBe(0);
});

it('connects Fleetbase to the signed-in account instead of signing in', function () {
    $account = Account::factory()->create(['email' => 'me@example.com']);
    $token = actingOnWebsite($account);

    fleetbaseCallback(fakeFleetbaseUser(['email' => 'someone-else@example.com']))
        ->assertRedirect('/account/profile')
        ->assertSessionHas('flash', ['type' => 'ok', 'message' => 'Fleetbase connected.']);

    expect($account->fresh()->fleetbase_sub)->toBe('user_pat1234')
        ->and(Account::count())->toBe(1)
        ->and($token->fresh()->revoked_at)->toBeNull()
        ->and(Event::where('kind', 'account.fleetbase_connected')->count())->toBe(1);
});

it('refuses to connect a Fleetbase user that belongs to another account', function () {
    Account::factory()->create(['fleetbase_sub' => 'user_pat1234']);
    $account = Account::factory()->create();
    actingOnWebsite($account);

    fleetbaseCallback(fakeFleetbaseUser())
        ->assertRedirect('/account/profile')
        ->assertSessionHas('flash.type', 'error');

    expect($account->fresh()->fleetbase_sub)->toBeNull()
        ->and(Event::where('kind', 'account.fleetbase_conflict')->count())->toBe(1);
});

it('disconnects Fleetbase only when the account has a password', function () {
    $account = Account::factory()->create(['fleetbase_sub' => 'user_pat1234']);
    actingAsAccount($account);

    $this->getJson('/v1/account')
        ->assertJsonPath('fleetbase_connected', true)
        ->assertJsonPath('has_password', true)
        ->assertJsonMissingPath('fleetbase_sub');

    $this->deleteJson('/v1/account/fleetbase')
        ->assertOk()
        ->assertJsonPath('fleetbase_connected', false);
    expect($account->fresh()->fleetbase_sub)->toBeNull()
        ->and(Event::where('kind', 'account.fleetbase_disconnected')->count())->toBe(1);

    $this->deleteJson('/v1/account/fleetbase')->assertStatus(422);

    $fleetbaseOnly = Account::factory()->create(['fleetbase_sub' => 'user_rin777', 'password' => null]);
    actingAsAccount($fleetbaseOnly);
    $this->deleteJson('/v1/account/fleetbase')
        ->assertStatus(422)
        ->assertJsonPath('code', 'password_required');
    expect($fleetbaseOnly->fresh()->fleetbase_sub)->toBe('user_rin777');
});

it('needs a signed-in account to disconnect', function () {
    $this->deleteJson('/v1/account/fleetbase')->assertStatus(401);
});

it('keeps one registry account per Fleetbase user', function () {
    Account::factory()->create(['fleetbase_sub' => 'user_pat1234']);

    expect(fn () => Account::factory()->create(['fleetbase_sub' => 'user_pat1234']))->toThrow(QueryException::class);
});

it('connects accounts imported from Fleetbase users to those users when it migrates', function () {
    $migration = require database_path('migrations/2026_12_02_000601_add_fleetbase_sign_in_to_accounts_table.php');
    $migration->down();

    $imported = Account::factory()->create(['meta' => ['source' => 'users', 'public_id' => 'user_carol']]);
    $twin = Account::factory()->create(['meta' => ['source' => 'users', 'public_id' => 'user_carol']]);
    $developer = Account::factory()->create(['meta' => ['source' => 'registry_developer_accounts', 'public_id' => 'user_devon']]);
    $plain = Account::factory()->create();
    $connected = Account::factory()->create(['fleetbase_sub' => 'user_kept', 'meta' => ['source' => 'users', 'public_id' => 'user_changed']]);

    $migration->up();

    expect($imported->fresh()->fleetbase_sub)->toBe('user_carol')
        ->and($twin->fresh()->fleetbase_sub)->toBeNull()
        ->and($developer->fresh()->fleetbase_sub)->toBeNull()
        ->and($plain->fresh()->fleetbase_sub)->toBeNull()
        ->and($connected->fresh()->fleetbase_sub)->toBe('user_kept');
});

it('asks for the identity scopes only', function () {
    expect(FleetbaseProvider::SCOPES)->toBe(['openid', 'profile', 'email']);
});
