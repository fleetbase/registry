<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Membership;
use App\Models\Organization;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

/*
 * After self-registration shipped: placeholder hosts, the name every install starts with, and
 * versions reported after an upgrade.
 */

beforeEach(function () {
    Mail::fake();
});

/**
 * The body a bridge sends to register itself, with the app name every install starts with.
 */
function bareRegistration(array $overrides = []): array
{
    return array_merge([
        'name' => 'Fleetbase',
        'host' => 'https://fleet.acme.com',
        'console_version' => '0.9.4',
        'api_version' => '2.0.6',
        'instance_key' => str_repeat('h', 48),
    ], $overrides);
}

/**
 * Register through the API; returns [instance, token].
 *
 * @return array{0: Instance, 1: string}
 */
function registerBare(array $overrides = []): array
{
    $response = test()->postJson('/v1/instances/register/auto', bareRegistration($overrides))->assertSuccessful();

    return [Instance::where('public_id', $response->json('instance.id'))->sole(), (string) $response->json('token')];
}

it('tells a placeholder host from a public one', function (?string $host, bool $placeholder) {
    expect(Instance::placeholderHost($host))->toBe($placeholder)
        ->and((new Instance(['host' => $host === null ? null : 'http://'.$host.':8000']))->hasPlaceholderHost())->toBe($placeholder);
})->with([
    ['localhost', true],
    ['127.0.0.1', true],
    ['[::1]', true],
    ['0.0.0.0', true],
    ['fleet.localhost', true],
    ['fleetbase.test', true],
    ['fleetbase.local', true],
    ['host.docker.internal', true],
    ['application', true],
    ['fleet.example.com', true],
    [null, true],
    ['fleet.acme.com', false],
    ['192.168.1.20', false],
    ['10.0.4.7', false],
]);

it('names an instance called "Fleetbase", and its organization, after its host', function () {
    [$instance] = registerBare();

    expect($instance->name)->toBe('fleet.acme.com')
        ->and($instance->organization->name)->toBe('fleet.acme.com')
        ->and($instance->organization->slug)->toMatch('/^fleet-acme-com-[a-z0-9]{8}$/');

    // The owner's company still names the organization; a real app name still names the instance
    [$named] = registerBare(['name' => 'Acme Dispatch', 'host' => 'https://dispatch.acme.com', 'instance_key' => str_repeat('n', 48), 'organization_name' => 'Acme Logistics']);
    expect($named->name)->toBe('Acme Dispatch')->and($named->organization->name)->toBe('Acme Logistics');
});

it('renames an unclaimed organization called "Fleetbase" when the instance registers again, never a claimed one', function () {
    [$instance, $token] = registerBare();
    // As v2.2.x named them
    $instance->update(['name' => 'Fleetbase']);
    $instance->organization->update(['name' => 'Fleetbase']);

    $this->postJson('/v1/instances/register/auto', bareRegistration(['previous_token' => $token]))->assertOk();
    $instance->refresh();
    expect($instance->name)->toBe('fleet.acme.com')->and($instance->organization->name)->toBe('fleet.acme.com');

    // Someone joined the organization: its name is theirs
    $instance->organization->update(['name' => 'Fleetbase']);
    Membership::create(['organization_uuid' => $instance->organization_uuid, 'account_uuid' => Account::factory()->create()->uuid, 'role' => 'owner']);
    $this->postJson('/v1/instances/register/auto', bareRegistration(['instance_key' => str_repeat('h', 48)]))->assertOk();
    expect($instance->organization->refresh()->name)->toBe('Fleetbase');
});

it('takes the versions an instance reports after an upgrade, keeps its token, and answers updates from them', function () {
    [$instance, $token] = registerBare();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->patchJson('/v1/instances/me', ['console_version' => '0.9.5', 'api_version' => '2.0.7'])
        ->assertOk()
        ->assertJsonPath('instance.console_version', '0.9.5')
        ->assertJsonPath('instance.api_version', '2.0.7')
        ->assertJsonPath('instance.id', $instance->public_id);

    expect($instance->refresh()->only(['console_version', 'api_version']))->toBe(['console_version' => '0.9.5', 'api_version' => '2.0.7'])
        ->and(Event::where('kind', 'instance.versions_reported')->sole()->payload)->toBe([
            'from' => ['console_version' => '0.9.4', 'api_version' => '2.0.6'],
            'to' => ['console_version' => '0.9.5', 'api_version' => '2.0.7'],
        ]);

    // The same token still works, and the update answers use the new versions
    $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/v1/instances/me/updates')
        ->assertOk()
        ->assertJsonPath('meta.console_version', '0.9.5')
        ->assertJsonPath('meta.api_version', '2.0.7');

    // One version alone; the other is kept. Nothing changed: no event.
    $this->withHeader('Authorization', 'Bearer '.$token)->patchJson('/v1/instances/me', ['api_version' => '2.0.8'])->assertOk();
    $this->withHeader('Authorization', 'Bearer '.$token)->patchJson('/v1/instances/me', ['api_version' => '2.0.8'])->assertOk();
    expect($instance->refresh()->only(['console_version', 'api_version']))->toBe(['console_version' => '0.9.5', 'api_version' => '2.0.8'])
        ->and(Event::where('kind', 'instance.versions_reported')->count())->toBe(2);
});

it('validates a version report and needs the instance token', function () {
    [, $token] = registerBare();

    $this->patchJson('/v1/instances/me', ['api_version' => '2.0.7'])->assertUnauthorized();
    $this->withHeader('Authorization', 'Bearer '.$token)->patchJson('/v1/instances/me', [])->assertUnprocessable();
    $this->withHeader('Authorization', 'Bearer '.$token)->patchJson('/v1/instances/me', ['api_version' => str_repeat('9', 65)])->assertUnprocessable();
});

it('names an unowned instance still called "Fleetbase" after its host when it reports its versions', function () {
    [$instance, $token] = registerBare();
    $instance->update(['name' => 'Fleetbase']);
    $instance->organization->update(['name' => 'Fleetbase']);

    $this->withHeader('Authorization', 'Bearer '.$token)->patchJson('/v1/instances/me', ['api_version' => '2.0.7'])
        ->assertOk()
        ->assertJsonPath('instance.name', 'fleet.acme.com')
        ->assertJsonPath('instance.organization.name', 'fleet.acme.com');

    expect(Event::where('kind', 'organization.renamed')->sole()->payload)->toBe(['from' => 'Fleetbase', 'to' => 'fleet.acme.com', 'reason' => 'generic_name']);

    // A linked instance keeps its names
    $linked = Instance::factory()->create(['name' => 'Fleetbase', 'host' => 'https://ops.acme.com', 'linked_at' => now()]);
    $linked->organization->update(['name' => 'Fleetbase']);
    expect($linked->adoptHostName())->toBeNull()->and($linked->name)->toBe('Fleetbase');
});

it('shows staff the organization slug, whether an instance is on a placeholder host, and unclaimed organizations', function () {
    [$public] = registerBare();
    [$local] = registerBare(['host' => 'http://localhost:8000', 'instance_key' => str_repeat('l', 48)]);
    actingAsAdmin();

    $rows = collect($this->getJson('/v1/admin/instances')->assertOk()->json('data'))->keyBy('id');
    expect($rows[$local->public_id]['placeholder_host'])->toBeTrue()
        ->and($rows[$public->public_id]['placeholder_host'])->toBeFalse()
        ->and($rows[$public->public_id]['organization']['slug'])->toBe($public->organization->slug)
        ->and($rows[$local->public_id]['name'])->toBe('localhost');

    expect(collect($this->getJson('/v1/admin/instances?placeholder=1')->json('data'))->pluck('id')->all())->toBe([$local->public_id])
        ->and(collect($this->getJson('/v1/admin/instances?placeholder=0')->json('data'))->pluck('id')->all())->not->toContain($local->public_id);

    $organizations = collect($this->getJson('/v1/admin/organizations?unclaimed=1')->assertOk()->json('data'))->keyBy('slug');
    expect($organizations->keys()->sort()->values()->all())->toBe(collect([$public->organization->slug, $local->organization->slug])->sort()->values()->all())
        ->and($organizations[$public->organization->slug]['self_registered'])->toBeTrue()
        ->and($organizations[$public->organization->slug]['unclaimed'])->toBeTrue();
});

it('lists the placeholder instances CI and local installs registered, and removes them only when asked', function () {
    // CI runs: localhost, nothing installed, not seen for a week
    [$ci] = registerBare(['host' => 'http://localhost:8000', 'instance_key' => str_repeat('c', 48)]);
    [$stack] = registerBare(['host' => 'https://fleet.localhost', 'instance_key' => str_repeat('s', 48)]);
    // Kept: a public host, a recent local install, a local install with an extension, a linked local instance
    [$public] = registerBare();
    [$recent] = registerBare(['host' => 'http://127.0.0.1:8000', 'instance_key' => str_repeat('r', 48)]);
    [$used] = registerBare(['host' => 'https://fleetbase.test', 'instance_key' => str_repeat('u', 48)]);
    Install::factory()->create(['instance_uuid' => $used->uuid, 'organization_uuid' => $used->organization_uuid]);
    $linked = Instance::factory()->create(['host' => 'http://localhost:8000', 'linked_at' => now()]);
    Instance::query()->where('uuid', '!=', $recent->uuid)->update(['last_seen_at' => now()->subDays(10)]);

    expect(Artisan::call('registry:placeholder-instances', ['--json' => true]))->toBe(0);
    $listed = collect(json_decode(Artisan::output(), true))->pluck('id')->sort()->values()->all();
    expect($listed)->toBe(collect([$ci->public_id, $stack->public_id])->sort()->values()->all())
        // A dry run changes nothing
        ->and(Instance::count())->toBe(6);

    Artisan::call('registry:placeholder-instances', ['--remove' => true]);
    expect(Instance::pluck('public_id')->sort()->values()->all())->toBe(collect([$public, $recent, $used, $linked])->pluck('public_id')->sort()->values()->all())
        ->and(Instance::withTrashed()->count())->toBe(6)
        ->and(Organization::withTrashed()->where('uuid', $ci->organization_uuid)->sole()->trashed())->toBeTrue()
        ->and(Event::where('kind', 'instance.removed')->count())->toBe(2);

    // A developer's machine after all: it registers again as a new instance, not refused
    // (from another address: the per-address limit is not what this is about)
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->postJson('/v1/instances/register/auto', bareRegistration(['host' => 'http://localhost:8000', 'instance_key' => str_repeat('c', 48)]))
        ->assertCreated();
});
