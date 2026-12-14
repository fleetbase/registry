<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\LicenceActivation;
use App\Models\Membership;
use App\Models\Organization;

it('lists every organization, newest first, with what hangs off each', function () {
    $staff = actingAsAdmin();
    $acme = Organization::factory()->verified()->create(['name' => 'Acme Logistics', 'slug' => 'acme', 'created_at' => now()->subDays(3), 'stripe_connect_id' => 'acct_1Secret', 'payout_status' => Organization::PAYOUT_ENABLED]);
    $personal = Organization::factory()->personal()->create(['name' => 'Dana', 'slug' => 'dana', 'created_at' => now()->subDay()]);
    Account::factory()->count(2)->create()->each(fn (Account $account) => $account->organizations()->attach($acme->uuid, ['role' => Membership::ROLE_MEMBER]));
    Instance::factory()->for($acme)->create();
    $extension = Extension::factory()->published()->for($acme)->create();
    accessGrant($extension, $personal);
    accessGrant(Extension::factory()->published()->create(), $personal, ['status' => Licence::STATUS_REVOKED]);

    $response = $this->getJson('/v1/admin/organizations')->assertOk();
    $rows = collect($response->json('data'))->keyBy('slug');

    $response->assertJsonPath('meta.per_page', 25);
    expect($rows->keys()->intersect(['acme', 'dana'])->values()->all())->toBe(['dana', 'acme']);
    expect($rows['acme'])->toMatchArray([
        'id' => $acme->public_id, 'name' => 'Acme Logistics', 'is_personal' => false, 'is_staff' => false, 'is_verified' => true,
        'payout_status' => Organization::PAYOUT_ENABLED, 'has_stripe_account' => true,
        'members_count' => 2, 'instances_count' => 1, 'extensions_count' => 1, 'licences_count' => 0, 'removed_at' => null,
    ])
        ->and($rows['dana'])->toMatchArray(['is_personal' => true, 'is_verified' => false, 'has_stripe_account' => false, 'licences_count' => 1])
        ->and(array_keys($rows['acme']))->toBe([
            'id', 'slug', 'name', 'is_personal', 'is_staff', 'is_verified', 'self_registered', 'unclaimed', 'verified_at', 'payout_status', 'has_stripe_account',
            'members_count', 'instances_count', 'extensions_count', 'licences_count', 'removed_at', 'created_at',
        ])
        // Never the Stripe account id, nor anyone's email address.
        ->and($response->getContent())->not->toContain('acct_1Secret')->not->toContain($staff->email);
});

it('filters organizations by search, type, staff, verified and publisher', function () {
    actingAsAdmin();
    $staffOrganization = Organization::where('is_staff', true)->sole();
    $acme = Organization::factory()->verified()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    Extension::factory()->published()->for($acme)->create();
    $personal = Organization::factory()->personal()->create(['name' => 'Dana_Owner', 'slug' => 'dana']);
    $removed = Organization::factory()->create(['name' => 'Gone Freight', 'slug' => 'gone']);
    $removed->delete();

    $slugs = fn (string $query) => collect($this->getJson('/v1/admin/organizations?'.$query)->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();
    $sorted = fn (Organization ...$organizations) => collect($organizations)->pluck('slug')->sort()->values()->all();

    expect($slugs('q=acme'))->toBe(['acme'])
        ->and($slugs('q='.$personal->public_id))->toBe(['dana'])
        ->and($slugs('q=Dana_Owner'))->toBe(['dana'])
        ->and($slugs('q=Dana.Owner'))->toBe([])
        ->and($slugs('type=personal'))->toBe(['dana'])
        ->and($slugs('type=team'))->toBe($sorted($acme, $removed, $staffOrganization))
        ->and($slugs('staff=1'))->toBe([$staffOrganization->slug])
        ->and($slugs('verified=1'))->toBe(['acme'])
        ->and($slugs('verified=0'))->toBe($sorted($personal, $removed, $staffOrganization))
        ->and($slugs('publisher=1'))->toBe(['acme']);

    // A removed organization is listed, and says so.
    expect($this->getJson('/v1/admin/organizations?q=gone')->json('data.0.removed_at'))->not->toBeNull();

    $this->getJson('/v1/admin/organizations?type=guild')->assertStatus(422);
    $this->getJson('/v1/admin/organizations?per_page=500')->assertStatus(422);
    $this->getJson('/v1/admin/organizations?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.total', 4);
});

it('shows one organization by slug or id, with its members, instances, extensions and licences', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme', 'website' => 'https://acme.test', 'stripe_connect_id' => 'acct_1Secret']);
    $owner = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana']);
    $owner->organizations()->attach($acme->uuid, ['role' => Membership::ROLE_OWNER]);
    $instance = Instance::factory()->for($acme)->create(['name' => 'Acme production', 'last_seen_at' => now(), 'meta' => ['last_seen_ip' => '203.0.113.9']]);
    $plain = $instance->issueToken();
    $listing = Extension::factory()->published()->for($acme)->create(['name' => 'Route Optimizer', 'slug' => 'route-optimizer']);
    Install::factory()->create(['extension_uuid' => $listing->uuid]);
    $bought = Extension::factory()->published()->create(['name' => 'Fleet Insights', 'slug' => 'fleet-insights']);
    $licence = accessGrant($bought, $acme, ['max_activations' => 3]);
    LicenceActivation::create(['licence_uuid' => $licence->uuid, 'instance_uuid' => $instance->uuid, 'activated_at' => now()]);

    actingAsAdmin();
    $events = Event::count();

    foreach (['acme', $acme->public_id] as $id) {
        $response = $this->getJson('/v1/admin/organizations/'.$id)
            ->assertOk()
            ->assertJsonPath('id', $acme->public_id)
            ->assertJsonPath('website', 'https://acme.test')
            ->assertJsonPath('has_stripe_account', true)
            ->assertJsonPath('members_count', 1)
            ->assertJsonCount(1, 'members')
            ->assertJsonPath('members.0.id', $owner->public_id)
            ->assertJsonPath('members.0.name', 'Dana Owner')
            ->assertJsonPath('members.0.email', $owner->email)
            ->assertJsonPath('members.0.role', Membership::ROLE_OWNER)
            ->assertJsonPath('members.0.status', Account::STATUS_ACTIVE)
            ->assertJsonCount(1, 'instances')
            ->assertJsonPath('instances.0.id', $instance->public_id)
            ->assertJsonPath('instances.0.seats_count', 1)
            ->assertJsonCount(1, 'extensions')
            ->assertJsonPath('extensions.0.slug', 'route-optimizer')
            ->assertJsonPath('extensions.0.status', Extension::STATUS_PUBLISHED)
            ->assertJsonPath('extensions.0.installs_count', 1)
            ->assertJsonCount(1, 'licences')
            ->assertJsonPath('licences.0.id', $licence->public_id)
            ->assertJsonPath('licences.0.extension.slug', 'fleet-insights')
            ->assertJsonPath('licences.0.kind', Licence::KIND_GRANT)
            ->assertJsonPath('licences.0.seats_used', 1)
            ->assertJsonPath('licences.0.max_activations', 3);

        expect($response->getContent())
            ->not->toContain('acct_1Secret')
            ->not->toContain($plain)
            ->not->toContain($instance->fresh()->token_hash)
            ->not->toContain('203.0.113.9');
    }

    // Reading records nothing.
    expect(Event::count())->toBe($events);

    $this->getJson('/v1/admin/organizations/nobody')->assertStatus(404)->assertExactJson(['errors' => ['Organization not found.']]);
});

it('keeps organizations from everyone but staff with the admin scope', function () {
    $organization = Organization::factory()->create();

    assertAdminOnly(['/v1/admin/organizations', '/v1/admin/organizations/'.$organization->slug]);
});
