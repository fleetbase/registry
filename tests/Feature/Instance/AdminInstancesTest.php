<?php

use App\Http\Controllers\Admin\InstanceController;
use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\LicenceActivation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Token;

function actingAsAdmin(): Account
{
    $staff = staffAccount();
    actingAsAccount($staff, [Token::SCOPE_ADMIN]);

    return $staff;
}

it('lists every instance, most recently seen first and never-seen last', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $globex = Organization::factory()->create(['name' => 'Globex', 'slug' => 'globex']);
    $recent = Instance::factory()->for($acme)->create(['name' => 'Acme production', 'host' => 'https://fleet.acme.test', 'console_version' => '0.7.2', 'api_version' => '1.6.0', 'last_seen_at' => now()->subHour()]);
    $older = Instance::factory()->for($globex)->create(['name' => 'Globex console', 'last_seen_at' => now()->subDays(3)]);
    $never = Instance::factory()->for($acme)->create(['name' => 'Acme staging', 'last_seen_at' => null]);

    $extension = Extension::factory()->published()->create();
    Install::factory()->create(['instance_uuid' => $recent->uuid, 'extension_uuid' => $extension->uuid]);
    Install::factory()->uninstalled()->create(['instance_uuid' => $recent->uuid, 'extension_uuid' => Extension::factory()->published()->create()->uuid]);

    actingAsAdmin();

    $this->getJson('/v1/admin/instances')
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.per_page', InstanceController::PER_PAGE)
        ->assertJsonPath('meta.stale_after_days', 30)
        ->assertJsonPath('data.0.id', $recent->public_id)
        ->assertJsonPath('data.1.id', $older->public_id)
        ->assertJsonPath('data.2.id', $never->public_id)
        ->assertJsonPath('data.0.name', 'Acme production')
        ->assertJsonPath('data.0.host', 'https://fleet.acme.test')
        ->assertJsonPath('data.0.kind', Instance::KIND_SELF_HOSTED)
        ->assertJsonPath('data.0.is_platform', false)
        ->assertJsonPath('data.0.console_version', '0.7.2')
        ->assertJsonPath('data.0.api_version', '1.6.0')
        ->assertJsonPath('data.0.status', Instance::STATUS_ACTIVE)
        ->assertJsonPath('data.0.organization', ['id' => $acme->public_id, 'slug' => 'acme', 'name' => 'Acme Logistics'])
        ->assertJsonPath('data.0.installs_count', 1)
        ->assertJsonPath('data.0.seats_count', 0)
        ->assertJsonPath('data.2.last_seen_at', null);
});

it('never returns a token, its hash, an address or the people behind an instance in the list', function () {
    $account = Account::factory()->create();
    $instance = Instance::factory()->create(['registered_by_account_uuid' => $account->uuid, 'meta' => ['last_seen_ip' => '203.0.113.9']]);
    $plain = $instance->issueToken();

    actingAsAdmin();

    $body = $this->getJson('/v1/admin/instances')->assertOk()->getContent();

    expect($body)->not->toContain($plain)
        ->not->toContain($instance->fresh()->token_hash)
        ->not->toContain('203.0.113.9')
        ->not->toContain($account->email)
        ->and(array_keys($this->getJson('/v1/admin/instances')->json('data.0')))->toBe([
            'id', 'name', 'host', 'kind', 'is_platform', 'console_version', 'api_version', 'status', 'organization', 'installs_count', 'seats_count', 'last_seen_at', 'created_at',
        ]);
});

it('filters instances by search, kind, status, organization and staleness', function () {
    $acme = Organization::factory()->create(['slug' => 'acme']);
    $production = Instance::factory()->for($acme)->create(['name' => 'Acme production', 'host' => 'fleet.acme.test', 'last_seen_at' => now()]);
    $revoked = Instance::factory()->for($acme)->create(['name' => 'Old box', 'host' => 'old.acme.test', 'status' => Instance::STATUS_REVOKED, 'last_seen_at' => now()->subDays(90)]);
    $removed = Instance::factory()->create(['name' => 'Removed box', 'last_seen_at' => now()]);
    $removed->delete();
    $stale = Instance::factory()->create(['name' => 'Quiet_one', 'host' => 'quiet.example', 'last_seen_at' => now()->subDays(31)]);
    $cloud = cloudPlatformInstance(['last_seen_at' => now()]);

    actingAsAdmin();
    $ids = fn (string $query) => collect($this->getJson('/v1/admin/instances?'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    $sorted = fn (Instance ...$instances) => collect($instances)->pluck('public_id')->sort()->values()->all();

    expect($ids('q=acme'))->toBe($sorted($production, $revoked))
        ->and($ids('q=Old+box'))->toBe($sorted($revoked))
        ->and($ids('q='.$stale->public_id))->toBe($sorted($stale))
        // Wildcards match as typed: `_` is not "any character" and `%` is not "anything".
        ->and($ids('q=Quiet_one'))->toBe($sorted($stale))
        ->and($ids('q=Quiet.one'))->toBe([])
        ->and($ids('q=%25'))->toBe([])
        ->and($ids('kind=cloud'))->toBe($sorted($cloud))
        ->and($ids('status=revoked'))->toBe($sorted($revoked, $removed))
        ->and($ids('status=active'))->toBe($sorted($production, $stale, $cloud))
        ->and($ids('organization=acme'))->toBe($sorted($production, $revoked))
        ->and($ids('organization='.$acme->public_id.'&status=active'))->toBe($sorted($production))
        ->and($ids('stale=1'))->toBe($sorted($revoked, $stale))
        ->and($ids('organization=nobody'))->toBe([]);

    // A removed instance reads as revoked; the platform instance is marked.
    $rows = collect($this->getJson('/v1/admin/instances')->json('data'))->keyBy('id');
    expect($rows[$removed->public_id]['status'])->toBe(Instance::STATUS_REVOKED)
        ->and($rows[$cloud->public_id]['is_platform'])->toBeTrue();

    $this->getJson('/v1/admin/instances?kind=mainframe')->assertStatus(422);
    $this->getJson('/v1/admin/instances?status=asleep')->assertStatus(422);
    $this->getJson('/v1/admin/instances?per_page=500')->assertStatus(422);
});

it('pages the list', function () {
    Instance::factory()->count(3)->create(['last_seen_at' => now()]);
    actingAsAdmin();

    $this->getJson('/v1/admin/instances?per_page=2')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.current_page', 1)
        ->assertJsonPath('meta.last_page', 2)
        ->assertJsonPath('meta.total', 3);
    $this->getJson('/v1/admin/instances?per_page=2&page=2')->assertOk()->assertJsonCount(1, 'data');
});

it('shows one instance with who registered it, its installs, the seats it holds and its history', function () {
    $organization = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $owner = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana']);
    $instance = Instance::factory()->for($organization)->create([
        'name' => 'Acme production',
        'registered_by_account_uuid' => $owner->uuid,
        'last_seen_at' => now()->subMinutes(5),
        'meta' => ['last_seen_ip' => '203.0.113.9'],
    ]);
    $plain = $instance->issueToken();

    $package = makePackage('npm', '@acme/route-optimizer-engine', false, ['name' => 'Route Optimizer', 'slug' => 'route-optimizer']);
    $release = makeRelease($package, '1.2.0');
    $extension = $package->extension;
    Install::factory()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => $extension->uuid, 'release_uuid' => $release->uuid, 'installed_at' => now()->subDay()]);
    $broken = Extension::factory()->published()->create(['name' => 'Label Printer', 'slug' => 'label-printer']);
    Install::factory()->failed()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => $broken->uuid, 'created_at' => now()->subDays(2)]);
    // An earlier failed attempt of an extension that is installed now is not listed again.
    Install::factory()->failed()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => $extension->uuid, 'created_at' => now()->subDays(5)]);
    // Gone or superseded installs are not on the page.
    Install::factory()->uninstalled()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => Extension::factory()->published()->create()->uuid]);
    Install::factory()->uninstalled()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => $extension->uuid, 'replaced_at' => now()->subDays(3), 'created_at' => now()->subDays(9)]);

    $licence = accessGrant($extension, $organization);
    LicenceActivation::create(['licence_uuid' => $licence->uuid, 'instance_uuid' => $instance->uuid, 'release_uuid' => $release->uuid, 'activated_at' => now()->subDay()]);
    LicenceActivation::create(['licence_uuid' => $licence->uuid, 'instance_uuid' => $instance->uuid, 'activated_at' => now()->subDays(9), 'deactivated_at' => now()->subDays(8)]);

    Event::record('instance.registered', $instance, $owner, ['code' => 'ABCD-EFGH-JKLM-NPQR', 'host' => 'fleet.acme.test'], '198.51.100.7');

    actingAsAdmin();

    $response = $this->getJson('/v1/admin/instances/'.$instance->public_id)
        ->assertOk()
        ->assertJsonPath('id', $instance->public_id)
        ->assertJsonPath('name', 'Acme production')
        ->assertJsonPath('organization.slug', 'acme')
        ->assertJsonPath('registered_by', ['id' => $owner->public_id, 'name' => 'Dana Owner', 'username' => 'dana'])
        ->assertJsonPath('last_seen_ip', '203.0.113.9')
        ->assertJsonPath('installs_count', 1)
        ->assertJsonPath('seats_count', 1)
        ->assertJsonCount(2, 'installs')
        ->assertJsonPath('installs.0.extension.slug', 'route-optimizer')
        ->assertJsonPath('installs.0.release', '1.2.0')
        ->assertJsonPath('installs.0.status', Install::STATUS_INSTALLED)
        ->assertJsonPath('installs.0.organization.slug', 'acme')
        ->assertJsonPath('installs.1.extension.slug', 'label-printer')
        ->assertJsonPath('installs.1.status', Install::STATUS_FAILED)
        ->assertJsonPath('installs.1.error', 'composer require failed')
        ->assertJsonCount(1, 'activations')
        ->assertJsonPath('activations.0.licence.id', $licence->public_id)
        ->assertJsonPath('activations.0.licence.kind', Licence::KIND_GRANT)
        ->assertJsonPath('activations.0.licence.organization.slug', 'acme')
        ->assertJsonPath('activations.0.extension.slug', 'route-optimizer')
        ->assertJsonPath('activations.0.release', '1.2.0')
        ->assertJsonCount(1, 'events')
        ->assertJsonPath('events.0.kind', 'instance.registered')
        ->assertJsonPath('events.0.actor', ['id' => $owner->public_id, 'name' => 'Dana Owner', 'username' => 'dana']);

    // Events carry what happened, who and when; never the payload or the caller's address.
    expect(array_keys($response->json('events.0')))->toBe(['id', 'kind', 'actor', 'created_at'])
        ->and($response->getContent())
        ->not->toContain($plain)
        ->not->toContain($instance->fresh()->token_hash)
        ->not->toContain($owner->email)
        ->not->toContain('ABCD-EFGH-JKLM-NPQR')
        ->not->toContain('198.51.100.7')
        ->not->toContain('installed_by');

    $this->getJson('/v1/admin/instances/inst_missing')->assertNotFound()->assertExactJson(['errors' => ['Instance not found.']]);
});

it('names the company each install on the cloud instance is for', function () {
    $cloud = cloudPlatformInstance();
    $company = cloudCompany('Globex Freight');
    $extension = Extension::factory()->published()->create(['slug' => 'fleet-insights']);
    Install::factory()->create(['instance_uuid' => $cloud->uuid, 'organization_uuid' => $company->uuid, 'extension_uuid' => $extension->uuid]);

    actingAsAdmin();

    $this->getJson('/v1/admin/instances/'.$cloud->public_id)
        ->assertOk()
        ->assertJsonPath('is_platform', true)
        ->assertJsonPath('kind', Instance::KIND_CLOUD)
        ->assertJsonPath('installs.0.organization.name', 'Globex Freight');
});

it('needs the admin scope and a staff organization, and does not record or change anything', function () {
    $instance = Instance::factory()->create(['last_seen_at' => now()->subDay()]);
    $urls = ['/v1/admin/instances', '/v1/admin/instances/'.$instance->public_id];

    foreach ($urls as $url) {
        $this->getJson($url)->assertStatus(401);
    }

    // Staff, but a token that only reviews releases.
    $staff = staffAccount();
    actingAsAccount($staff, [Token::SCOPE_REVIEW]);
    foreach ($urls as $url) {
        $this->getJson($url)->assertStatus(403)->assertExactJson(['errors' => ["This token does not have the 'admin' scope."]]);
    }

    // Every scope, but not staff: an owner of the instance's own organization included.
    $this->flushHeaders();
    $owner = Account::factory()->create();
    $owner->organizations()->attach($instance->organization_uuid, ['role' => Membership::ROLE_OWNER]);
    actingAsAccount($owner, [Token::SCOPE_ALL]);
    foreach ($urls as $url) {
        $this->getJson($url)->assertStatus(403)->assertExactJson(['errors' => ['Only Fleetbase staff can do this.']]);
    }

    // An instance token is not an account.
    $this->flushHeaders();
    actingAsInstance($instance);
    foreach ($urls as $url) {
        $this->getJson($url)->assertStatus(401);
    }

    // The admin scope does not open the review routes, and review still reaches compatibility.
    $this->flushHeaders();
    actingAsAccount($staff, [Token::SCOPE_ADMIN]);
    $this->getJson('/v1/admin/releases')->assertStatus(403);
    $events = Event::count();
    $seen = $instance->fresh()->last_seen_at;
    foreach ($urls as $url) {
        $this->getJson($url)->assertOk();
    }
    expect(Event::count())->toBe($events)
        ->and($instance->fresh()->last_seen_at->equalTo($seen))->toBeTrue();

    $this->flushHeaders();
    actingAsAccount($staff, [Token::SCOPE_REVIEW]);
    $this->getJson("/v1/admin/instances/{$instance->public_id}/compatibility?console=0.8.0")->assertOk();
});

it('lets staff create a token with the admin scope', function () {
    actingAsAccount(staffAccount(), [Token::SCOPE_ALL]);

    $this->postJson('/v1/account/tokens', ['name' => 'admin reads', 'scopes' => [Token::SCOPE_ADMIN]])
        ->assertCreated()
        ->assertJsonPath('token_details.scopes', [Token::SCOPE_ADMIN]);
});
