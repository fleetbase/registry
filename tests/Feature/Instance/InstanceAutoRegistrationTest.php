<?php

use App\Access\Grants;
use App\Instances\OwnerClaims;
use App\Mail\InstanceClaimMail;
use App\Models\Account;
use App\Models\Event;
use App\Models\Instance;
use App\Models\InstanceClaim;
use App\Models\InstanceRegistrationCode;
use App\Models\Licence;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Token;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
});

/**
 * The body an instance sends to register itself.
 */
function selfRegistration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Acme production',
        'host' => 'https://fleet.acme.test',
        'console_version' => '0.9.2',
        'api_version' => '2.0.6',
        'instance_key' => str_repeat('k', 48),
        'organization_name' => 'Acme Logistics',
    ], $overrides);
}

/**
 * Register an instance that names `$email` as its owner; returns [instance, token, link token].
 *
 * @return array{0: Instance, 1: string, 2: string}
 */
function selfRegistered(string $email = 'admin@acme.test', array $overrides = []): array
{
    $response = test()->postJson('/v1/instances/register/auto', selfRegistration(array_merge(['owner' => ['email' => $email, 'name' => 'Pat Admin']], $overrides)))->assertCreated();
    $link = null;
    Mail::assertSent(InstanceClaimMail::class, function (InstanceClaimMail $mail) use (&$link, $email) {
        if ($mail->hasTo($email)) {
            $link = $mail->token;
        }

        return true;
    });

    return [Instance::where('public_id', $response->json('instance.id'))->sole(), $response->json('token'), (string) $link];
}

it('registers an instance with no code: a token at once, an organization of its own with no members, unlinked', function () {
    $response = $this->postJson('/v1/instances/register/auto', selfRegistration())
        ->assertCreated()
        ->assertJsonPath('rotated', false)
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('instance.kind', 'self_hosted')
        ->assertJsonPath('instance.linked', false)
        ->assertJsonPath('instance.owner_status', 'none')
        ->assertJsonPath('instance.organization.name', 'Acme Logistics');

    expect($response->json('token'))->toStartWith(Token::PREFIX_INSTANCE);

    $instance = Instance::sole();
    $organization = $instance->organization;
    expect($instance->isLinked())->toBeFalse()
        ->and($instance->registered_by_account_uuid)->toBeNull()
        ->and($instance->instance_key_hash)->toBe(hash('sha256', str_repeat('k', 48)))
        ->and($organization->memberships()->count())->toBe(0)
        ->and($organization->isUnclaimed())->toBeTrue()
        ->and($organization->is_personal)->toBeFalse()
        // Never the bare name: anyone can send any name.
        ->and($organization->slug)->toMatch('/^acme-logistics-[a-z0-9]{8}$/')
        ->and(Account::count())->toBe(0)
        ->and(Event::where('kind', 'instance.registered')->sole()->payload)->toBe(['auto' => true]);

    Mail::assertNothingSent();

    $this->withHeader('Authorization', 'Bearer '.$response->json('token'))
        ->getJson('/v1/instances/me')
        ->assertOk()
        ->assertJsonPath('instance.linked', false)
        ->assertJsonPath('licences', []);
});

it('names the organization after the instance when no organization name is sent', function () {
    $this->postJson('/v1/instances/register/auto', selfRegistration(['organization_name' => null]))
        ->assertCreated()
        ->assertJsonPath('instance.organization.name', 'Acme production');
});

it('emails the named owner a link and creates no account for the address', function () {
    [$instance] = selfRegistered('Admin@Acme.test');

    Mail::assertSent(InstanceClaimMail::class, 1);
    Mail::assertSent(InstanceClaimMail::class, fn (InstanceClaimMail $mail) => $mail->hasTo('admin@acme.test'));

    $claim = InstanceClaim::sole();
    expect($claim->email)->toBe('admin@acme.test')
        ->and($claim->isLive())->toBeTrue()
        ->and($claim->sent_at)->not->toBeNull()
        ->and($claim->expires_at->isSameDay(now()->addDays(7)))->toBeTrue()
        ->and(Account::count())->toBe(0)
        ->and($instance->ownerStatus())->toBe('pending')
        ->and($instance->isLinked())->toBeFalse();
});

it('answers the same whether or not the address has an account, and attaches nothing to that account', function () {
    $existing = Account::factory()->create(['email' => 'owner@acme.test']);
    $team = Organization::factory()->create();
    $existing->organizations()->attach($team->uuid, ['role' => Membership::ROLE_OWNER]);

    $known = $this->postJson('/v1/instances/register/auto', selfRegistration(['owner' => ['email' => 'owner@acme.test']]))->assertCreated();
    $unknown = $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat('z', 48), 'host' => 'other.acme.test', 'owner' => ['email' => 'nobody@acme.test']]))->assertCreated();

    $shape = fn ($response) => collect($response->json())->except('token')->map(fn ($value) => is_array($value) ? collect($value)->except(['id', 'host', 'organization', 'created_at', 'last_seen_at'])->all() : $value)->all();
    expect($shape($known))->toBe($shape($unknown))
        ->and($known->json('instance.owner_status'))->toBe('pending');

    // The same email to both; the page behind the link tells them apart, not the registry's answer.
    Mail::assertSent(InstanceClaimMail::class, 2);

    $instance = Instance::where('public_id', $known->json('instance.id'))->sole();
    expect($instance->organization_uuid)->not->toBe($team->uuid)
        ->and($instance->organization->memberships()->count())->toBe(0)
        ->and($existing->organizations()->pluck('organizations.uuid')->all())->toBe([$team->uuid])
        ->and($instance->isLinked())->toBeFalse();
});

it('writes the email without the names an instance sent, only its host', function () {
    [, , $link] = selfRegistered('admin@acme.test', ['name' => '[Click here](https://evil.test)']);

    Mail::assertSent(InstanceClaimMail::class, function (InstanceClaimMail $mail) use ($link) {
        $body = $mail->render();

        expect($mail->envelope()->subject)->toBe('Confirm your Fleetbase install at fleet.acme.test')
            ->and($body)->toContain('fleet.acme.test')
            ->toContain('/instances/link/'.$link)
            ->not->toContain('evil.test')
            ->not->toContain('Pat Admin');

        return true;
    });

    expect(InstanceClaimMail::displayHost('fleet.acme.test'))->toBe('fleet.acme.test')
        ->and(InstanceClaimMail::displayHost('evil.test/[x](y)'))->toBeNull()
        ->and(InstanceClaimMail::displayHost(null))->toBeNull();
});

it('rotates the same instance when it registers again with its token', function () {
    $first = $this->postJson('/v1/instances/register/auto', selfRegistration())->assertCreated();

    $second = $this->postJson('/v1/instances/register/auto', selfRegistration([
        'previous_token' => $first->json('token'),
        'instance_key' => str_repeat('n', 48),
        'host' => 'https://new.acme.test',
        'api_version' => '2.0.7',
    ]))->assertOk()->assertJsonPath('rotated', true)->assertJsonPath('instance.id', $first->json('instance.id'));

    expect(Instance::count())->toBe(1)
        ->and(Organization::count())->toBe(1)
        ->and(Instance::sole()->api_version)->toBe('2.0.7')
        ->and(Instance::sole()->host)->toBe('https://new.acme.test')
        ->and(Instance::findByToken($first->json('token')))->toBeNull()
        ->and(Instance::findByToken($second->json('token')))->not->toBeNull()
        ->and(Event::where('kind', 'instance.reregistered')->sole()->payload)->toBe(['auto' => true, 'matched_by' => 'token']);
});

it('finds the same instance by its key and host when the token is lost, and never by the host alone', function () {
    $first = $this->postJson('/v1/instances/register/auto', selfRegistration())->assertCreated();

    // Same key, same host (scheme and case ignored): rotated.
    $this->postJson('/v1/instances/register/auto', selfRegistration(['host' => 'FLEET.acme.test/']))
        ->assertOk()->assertJsonPath('rotated', true)->assertJsonPath('instance.id', $first->json('instance.id'));
    expect(Event::where('kind', 'instance.reregistered')->sole()->payload['matched_by'])->toBe('key');

    // The host alone is something anyone can claim: a new instance, the first one untouched.
    $stranger = $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat('x', 48)]))
        ->assertCreated()->assertJsonPath('rotated', false);
    expect($stranger->json('instance.id'))->not->toBe($first->json('instance.id'));

    // The key on another host (a copy of the database): a new instance too.
    $copy = $this->postJson('/v1/instances/register/auto', selfRegistration(['host' => 'staging.acme.test']))->assertCreated();
    expect($copy->json('instance.id'))->not->toBe($first->json('instance.id'))
        ->and(Instance::count())->toBe(3);
});

it('refuses a revoked instance that registers itself again', function () {
    $first = $this->postJson('/v1/instances/register/auto', selfRegistration())->assertCreated();
    Instance::sole()->forceFill(['status' => Instance::STATUS_REVOKED])->save();

    $this->postJson('/v1/instances/register/auto', selfRegistration(['previous_token' => $first->json('token')]))
        ->assertStatus(403)
        ->assertJsonPath('code', 'instance_revoked');

    expect(Instance::count())->toBe(1);
});

it('keeps a linked instance linked, in its organization, when it registers itself with its token', function () {
    [$account, $organization] = buyerOrganization();
    $instance = Instance::factory()->create(['organization_uuid' => $organization->uuid, 'registered_by_account_uuid' => $account->uuid]);
    $token = $instance->issueToken();

    $this->postJson('/v1/instances/register/auto', selfRegistration(['previous_token' => $token, 'owner' => ['email' => 'someone@else.test']]))
        ->assertOk()
        ->assertJsonPath('rotated', true)
        ->assertJsonPath('instance.id', $instance->public_id)
        ->assertJsonPath('instance.linked', true)
        ->assertJsonPath('instance.owner_status', 'confirmed')
        ->assertJsonPath('instance.organization.id', $organization->public_id);

    expect(Organization::count())->toBe(1)->and(InstanceClaim::count())->toBe(0);
    Mail::assertNothingSent();
});

it('never rotates the cloud instance from a self-registration', function () {
    $platform = Instance::factory()->create(['kind' => Instance::KIND_CLOUD, 'meta' => ['platform' => true]]);
    $token = $platform->issueToken();

    $this->postJson('/v1/instances/register/auto', selfRegistration(['previous_token' => $token]))
        ->assertCreated()->assertJsonPath('rotated', false);

    expect(Instance::findByToken($token)?->is($platform))->toBeTrue();
});

it('validates a self-registration', function (array $overrides, string $field) {
    $this->postJson('/v1/instances/register/auto', selfRegistration($overrides))->assertStatus(422)->assertJsonStructure(['fields' => [$field]]);
})->with([
    'no key' => [['instance_key' => null], 'instance_key'],
    'a short key' => [['instance_key' => 'short'], 'instance_key'],
    'no host' => [['host' => null], 'host'],
    'no name' => [['name' => ''], 'name'],
    'cloud' => [['kind' => 'cloud'], 'kind'],
    'an owner without an email' => [['owner' => ['name' => 'Pat']], 'owner.email'],
    'an owner email that is not one' => [['owner' => ['email' => 'not-an-email']], 'owner.email'],
]);

it('refuses a host that is not a host', function () {
    $this->postJson('/v1/instances/register/auto', selfRegistration(['host' => '://']))->assertStatus(422);

    expect(Instance::count())->toBe(0);
});

it('can be turned off, and the registration code keeps working', function () {
    config(['registry.instances.auto_register' => false]);

    $this->postJson('/v1/instances/register/auto', selfRegistration())
        ->assertStatus(403)
        ->assertJsonPath('code', 'auto_register_disabled');

    [$account, $organization] = buyerOrganization();
    $code = InstanceRegistrationCode::mint($organization, $account);
    $this->postJson('/v1/instances/register', ['code' => $code->plainTextCode, 'name' => 'Acme production', 'host' => 'fleet.acme.test', 'kind' => 'self_hosted'])
        ->assertCreated()
        ->assertJsonPath('instance.linked', true)
        ->assertJsonPath('instance.owner_status', 'confirmed');
});

it('limits self-registrations per address', function () {
    config(['registry.instances.auto_register_per_minute' => 2]);
    RateLimiter::clear('auto-register:127.0.0.1');

    foreach (['a', 'b'] as $key) {
        $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat($key, 48), 'host' => "{$key}.acme.test"]))->assertCreated();
    }

    $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat('c', 48), 'host' => 'c.acme.test']))->assertStatus(429);
});

it('lets an unlinked instance install a free public extension', function () {
    $extension = makePackage('npm', '@acme/free-engine')->extension;
    makeRelease($extension->packages()->first(), '1.0.0');

    $registration = $this->postJson('/v1/instances/register/auto', selfRegistration())->assertCreated();

    $this->withHeader('Authorization', 'Bearer '.$registration->json('token'))
        ->postJson('/v1/instances/me/installs', ['extension' => $extension->slug, 'version' => '1.0.0', 'status' => 'installed'])
        ->assertCreated()
        ->assertJsonPath('install.status', 'installed');

    $licence = Licence::sole();
    expect($licence->kind)->toBe(Licence::KIND_FREE)
        ->and($licence->organization_uuid)->toBe(Instance::sole()->organization_uuid);
})->group('unlinked');

it('refuses a checkout from an unlinked instance, and allows it once the owner has confirmed', function () {
    fakeStripe();
    [, , $listing] = sellableListing(4900);
    [$instance, $token, $link] = selfRegistered();

    $checkout = fn () => $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/v1/instances/me/purchases/checkout', [
        'extension' => $listing->slug,
        'return_url' => 'https://fleet.acme.test/extensions/purchased',
    ]);

    $checkout()->assertStatus(403)->assertJsonPath('code', 'instance_unlinked');

    $account = Account::factory()->create(['email' => 'admin@acme.test']);
    app(OwnerClaims::class)->confirm(InstanceClaim::findByToken($link), $account);

    $checkout()->assertCreated();
})->group('unlinked');

it('shows an unlinked instance public listings only, whatever its organization was given', function () {
    $extension = privateExtension();
    [$instance, $token] = selfRegistered();

    // A grant cannot be made for an organization nobody owns yet…
    expect(fn () => app(Grants::class)->grant($extension, $instance->organization, [], null))
        ->toThrow(ValidationException::class);

    // …and one that exists anyway opens nothing while the instance is unlinked.
    accessGrant($extension, $instance->organization);
    $install = fn () => $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1/instances/me/installs', ['extension' => $extension->slug, 'version' => '1.0.0', 'status' => 'installing']);

    $install()->assertStatus(404);
    $this->withHeader('Authorization', 'Bearer '.$token)->get('/npm/@client%2fsecret-engine')->assertStatus(404);

    $instance->forceFill(['linked_at' => now()])->save();
    $install()->assertCreated();
})->group('unlinked');

it('gives an organization nobody owns yet no public page', function () {
    [$instance] = selfRegistered();

    $this->getJson('/v1/catalog/publishers/'.$instance->organization->slug)->assertStatus(404);
})->group('unlinked');

it('takes the organization name with the owner while nobody owns the organization, and never after', function () {
    $registration = $this->postJson('/v1/instances/register/auto', selfRegistration(['name' => 'Fleetbase']))->assertCreated();
    $instance = Instance::sole();
    $slug = $instance->organization->slug;
    $this->withHeader('Authorization', 'Bearer '.$registration->json('token'));

    $this->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test', 'organization_name' => 'Acme Logistics'])->assertStatus(202);

    // The name changes; the slug, which nothing shows while the organization is unclaimed, stays.
    expect($instance->organization->refresh()->name)->toBe('Acme Logistics')
        ->and($instance->organization->slug)->toBe($slug);

    $this->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test', 'organization_name' => str_repeat('a', 121)])->assertStatus(422);

    $link = InstanceClaim::open($instance, 'admin@acme.test', null, null)->plainTextToken;
    $this->flushHeaders();
    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Pat', 'password' => 'correct-horse-9'])->assertCreated();

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$registration->json('token'))
        ->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test', 'organization_name' => 'Renamed'])
        ->assertStatus(409)->assertJsonPath('code', 'instance_linked');
    expect($instance->organization->refresh()->name)->toBe('Acme Logistics');
});

it('names an owner later, sends nothing twice in a row, and replaces the link when the address changes', function () {
    $registration = $this->postJson('/v1/instances/register/auto', selfRegistration())->assertCreated();
    $this->withHeader('Authorization', 'Bearer '.$registration->json('token'));

    $this->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test', 'name' => 'Pat'])
        ->assertStatus(202)->assertExactJson(['owner' => ['status' => 'pending']]);
    $this->putJson('/v1/instances/me/owner', ['email' => 'ADMIN@acme.test'])
        ->assertStatus(202)->assertExactJson(['owner' => ['status' => 'pending']]);

    Mail::assertSent(InstanceClaimMail::class, 1);
    $first = InstanceClaim::sole();

    $this->putJson('/v1/instances/me/owner', ['email' => 'other@acme.test'])->assertStatus(202);

    Mail::assertSent(InstanceClaimMail::class, 2);
    expect($first->fresh()->isLive())->toBeFalse()
        ->and($first->fresh()->cancelled_at)->not->toBeNull()
        // A link that stops being usable no longer carries the address.
        ->and($first->fresh()->email)->toBeNull()
        ->and(InstanceClaim::query()->live()->sole()->email)->toBe('other@acme.test');
});

it('limits the confirmation emails one instance may ask for and one address receives', function () {
    config(['registry.instances.claim_emails_per_instance' => 2, 'registry.instances.claim_emails_per_address' => 1]);

    $first = $this->postJson('/v1/instances/register/auto', selfRegistration(['owner' => ['email' => 'victim@example.test']]))->assertCreated();
    Mail::assertSent(InstanceClaimMail::class, 1);

    // Another instance naming the same address: accepted the same way, but no second email today.
    $second = $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat('b', 48), 'host' => 'b.acme.test', 'owner' => ['email' => 'victim@example.test']]))
        ->assertCreated()->assertJsonPath('instance.owner_status', 'pending');
    Mail::assertSent(InstanceClaimMail::class, 1);
    expect(InstanceClaim::query()->whereNull('sent_at')->count())->toBe(1);

    // The second instance has now asked twice in a day.
    $this->withHeader('Authorization', 'Bearer '.$second->json('token'));
    $this->putJson('/v1/instances/me/owner', ['email' => 'a@acme.test'])->assertStatus(202);
    $this->putJson('/v1/instances/me/owner', ['email' => 'b@acme.test'])->assertStatus(429)->assertJsonPath('code', 'too_many_owner_requests');
});

it('refuses to name an owner for an instance that has one', function () {
    [, $organization] = buyerOrganization();
    actingAsInstance(Instance::factory()->create(['organization_uuid' => $organization->uuid]));

    $this->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test'])
        ->assertStatus(409)->assertJsonPath('code', 'instance_linked');

    Mail::assertNothingSent();
});

it('erases the address of a link that expired', function () {
    [$instance] = selfRegistered();

    $this->travel(8)->days();
    expect($instance->ownerStatus())->toBe('none');

    // Any later self-registration or owner request clears what expired.
    $this->postJson('/v1/instances/register/auto', selfRegistration(['instance_key' => str_repeat('q', 48), 'host' => 'q.acme.test', 'owner' => ['email' => 'q@acme.test']]))->assertCreated();

    $expired = InstanceClaim::where('instance_uuid', $instance->uuid)->sole();
    expect($expired->email)->toBeNull()->and($expired->name)->toBeNull()->and($expired->email_hash)->toBe(hash('sha256', 'admin@acme.test'));
});

it('describes the link to whoever holds it', function () {
    [, , $link] = selfRegistered();

    $this->getJson('/v1/instance-claims/'.$link)
        ->assertOk()
        ->assertJsonPath('state', 'open')
        ->assertJsonPath('instance.name', 'Acme production')
        ->assertJsonPath('instance.host', 'fleet.acme.test')
        ->assertJsonPath('email', 'admin@acme.test')
        ->assertJsonPath('has_account', false)
        ->assertJsonPath('signed_in', false);

    $this->getJson('/v1/instance-claims/'.Str::random(48))->assertOk()->assertExactJson(['state' => 'unavailable']);
});

it('creates the account from the link: verified, owner of the organization, signed in, instance linked', function () {
    config(['session.driver' => 'database']);
    [$instance, $token, $link] = selfRegistered();

    $cookies = cookiesFrom(websiteRequest('GET', '/v1/auth/session', [])->assertOk());
    $response = websiteRequest('POST', "/v1/instance-claims/{$link}/account", $cookies, ['name' => 'Pat Admin', 'password' => 'correct-horse-9'])
        ->assertCreated()
        ->assertJsonPath('account.email', 'admin@acme.test')
        ->assertJsonPath('organization.slug', $instance->organization->slug)
        ->assertJsonPath('instance.id', $instance->public_id);

    $account = Account::sole();
    expect($account->isActive())->toBeTrue()
        ->and($account->hasVerifiedEmail())->toBeTrue()
        ->and($account->roleIn($instance->organization))->toBe(Membership::ROLE_OWNER)
        ->and($account->personalOrganization())->not->toBeNull()
        ->and($instance->fresh()->isLinked())->toBeTrue()
        ->and($instance->fresh()->registered_by_account_uuid)->toBe($account->uuid)
        ->and($instance->organization->fresh()->isUnclaimed())->toBeFalse();

    $claim = InstanceClaim::sole();
    expect($claim->confirmed_at)->not->toBeNull()
        ->and($claim->confirmed_by_account_uuid)->toBe($account->uuid)
        ->and($claim->email)->toBeNull();

    expect(Event::where('kind', 'instance.linked')->sole()->payload['organization'])->toBe($instance->organization->public_id);

    // Signed in on the website, and the password works.
    websiteRequest('GET', '/v1/auth/session', cookiesFrom($response, $cookies))->assertOk()->assertJsonPath('authenticated', true);
    $this->postJson('/v1/auth/login', ['email' => 'admin@acme.test', 'password' => 'correct-horse-9'])->assertOk();

    // The instance keeps its token and now reads as linked.
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/v1/instances/me')
        ->assertOk()->assertJsonPath('instance.linked', true)->assertJsonPath('instance.owner_status', 'confirmed');

    // Single use.
    $this->flushHeaders();
    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Again', 'password' => 'correct-horse-9'])->assertStatus(410)->assertJsonPath('code', 'link_unavailable');
});

it('applies the sign-up password rule when the link creates an account', function () {
    [, , $link] = selfRegistered();

    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Pat', 'password' => 'short'])->assertStatus(422)->assertJsonStructure(['fields' => ['password']]);
    $this->postJson("/v1/instance-claims/{$link}/account", ['password' => 'correct-horse-9'])->assertStatus(422)->assertJsonStructure(['fields' => ['name']]);

    expect(Account::count())->toBe(0);
});

it('never creates a second account for an address that has one', function () {
    Account::factory()->create(['email' => 'admin@acme.test']);
    [$instance, , $link] = selfRegistered();

    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Pat', 'password' => 'correct-horse-9'])
        ->assertStatus(409)->assertJsonPath('code', 'account_exists');

    expect(Account::count())->toBe(1)->and($instance->fresh()->isLinked())->toBeFalse();
});

it('attaches the instance to an existing account only when that account confirms, signed in', function () {
    $owner = Account::factory()->create(['email' => 'admin@acme.test']);
    $other = Account::factory()->create();
    [$instance, , $link] = selfRegistered();

    // Not signed in.
    $this->postJson("/v1/instance-claims/{$link}/confirm")->assertStatus(401);

    // Signed in as someone else: holding the link is not enough.
    actingOnWebsite($other);
    $this->withCredentials()->postJson("/v1/instance-claims/{$link}/confirm")->assertStatus(403)->assertJsonPath('code', 'wrong_account');
    expect($instance->fresh()->isLinked())->toBeFalse()->and($other->roleIn($instance->organization))->toBeNull();

    // A personal token is not the website session.
    $this->flushHeaders();
    actingAsAccount($owner);
    $this->postJson("/v1/instance-claims/{$link}/confirm")->assertStatus(401);
    $this->flushHeaders();

    actingOnWebsite($owner);
    $this->getJson('/v1/instance-claims/'.$link)->assertJsonPath('has_account', true)->assertJsonPath('signed_in_as_owner', true);
    $this->postJson("/v1/instance-claims/{$link}/confirm")
        ->assertOk()
        ->assertJsonPath('organization.slug', $instance->organization->slug);

    expect($instance->fresh()->isLinked())->toBeTrue()
        ->and($owner->roleIn($instance->organization))->toBe(Membership::ROLE_OWNER)
        ->and($instance->fresh()->registered_by_account_uuid)->toBe($owner->uuid);

    $this->postJson("/v1/instance-claims/{$link}/confirm")->assertStatus(410);
});

it('ends the link on "this wasn\'t me" and stops that instance writing to the address again', function () {
    [$instance, $token, $link] = selfRegistered();

    $this->postJson("/v1/instance-claims/{$link}/decline")->assertOk()->assertExactJson(['declined' => true]);

    $claim = InstanceClaim::sole();
    expect($claim->declined_at)->not->toBeNull()
        ->and($claim->email)->toBeNull()
        ->and($instance->fresh()->isLinked())->toBeFalse()
        ->and(Account::count())->toBe(0);

    $this->getJson('/v1/instance-claims/'.$link)->assertExactJson(['state' => 'unavailable']);
    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Pat', 'password' => 'correct-horse-9'])->assertStatus(410);

    $this->travel(1)->hours();
    $this->withHeader('Authorization', 'Bearer '.$token)->putJson('/v1/instances/me/owner', ['email' => 'admin@acme.test'])
        ->assertStatus(202)->assertExactJson(['owner' => ['status' => 'none']]);
    Mail::assertSent(InstanceClaimMail::class, 1);

    // Declining twice, or an unknown link, answers the same.
    $this->flushHeaders();
    $this->postJson("/v1/instance-claims/{$link}/decline")->assertOk();
    $this->postJson('/v1/instance-claims/'.Str::random(48).'/decline')->assertOk();
});

it('makes the link unusable once the instance is revoked', function () {
    [$instance, , $link] = selfRegistered();
    $instance->forceFill(['status' => Instance::STATUS_REVOKED])->save();

    $this->getJson('/v1/instance-claims/'.$link)->assertExactJson(['state' => 'unavailable']);
    $this->postJson("/v1/instance-claims/{$link}/account", ['name' => 'Pat', 'password' => 'correct-horse-9'])->assertStatus(410);
    expect(Account::count())->toBe(0);
});

it('renders the link page, keeps the link out of referrers, and sends an existing account to sign in first', function () {
    config(['session.driver' => 'database']);
    [, , $link] = selfRegistered();

    $this->get('/instances/link/'.$link)
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Instances/Link')
            ->where('token', $link)
            ->where('claim.state', 'open')
            ->where('claim.has_account', false)
            ->where('claim.instance.host', 'fleet.acme.test'));

    Account::factory()->create(['email' => 'admin@acme.test']);
    $this->get('/instances/link/'.$link)
        ->assertOk()
        ->assertSessionHas('url.intended', url('/instances/link/'.$link))
        ->assertInertia(fn (Assert $page) => $page->where('claim.has_account', true)->where('claim.signed_in', false));

    $this->get('/instances/link/'.Str::random(48))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Instances/Link')->where('claim.state', 'unavailable'));
});

it('shows staff which instances have no confirmed owner, without the address', function () {
    [$unlinked] = selfRegistered();
    $bare = Instance::factory()->unlinked()->create();
    $linked = Instance::factory()->create();
    actingAsAdmin();

    $rows = collect($this->getJson('/v1/admin/instances')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$unlinked->public_id]['linked'])->toBeFalse()
        ->and($rows[$unlinked->public_id]['owner_status'])->toBe('pending')
        ->and($rows[$bare->public_id]['owner_status'])->toBe('none')
        ->and($rows[$linked->public_id]['linked'])->toBeTrue()
        ->and($rows[$linked->public_id]['owner_status'])->toBe('confirmed');

    $ids = collect($this->getJson('/v1/admin/instances?unlinked=1')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$unlinked->public_id, $bare->public_id])->sort()->values()->all());

    $detail = $this->getJson('/v1/admin/instances/'.$unlinked->public_id)->assertOk();
    expect($detail->json('owner_status'))->toBe('pending')
        ->and($detail->getContent())->not->toContain('admin@acme.test');
});
