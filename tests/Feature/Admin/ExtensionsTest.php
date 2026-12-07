<?php

use App\Models\Extension;
use App\Models\Install;
use App\Models\Licence;
use App\Models\Organization;

it('lists every listing whatever its status or visibility, newest first', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $package = makePackage('npm', '@acme/route-optimizer-engine', false, ['name' => 'Route Optimizer', 'slug' => 'route-optimizer', 'organization_uuid' => $acme->uuid, 'created_at' => now()->subDays(2)]);
    makeRelease($package, '1.2.0');
    $live = $package->extension;
    $live->forceFill(['featured_at' => now()])->save();
    Install::factory()->create(['extension_uuid' => $live->uuid]);
    Install::factory()->uninstalled()->create(['extension_uuid' => $live->uuid]);
    accessGrant($live, Organization::factory()->create());
    accessGrant($live, Organization::factory()->create(), ['status' => Licence::STATUS_REVOKED]);
    $draft = Extension::factory()->for($acme)->create(['name' => 'Label Printer', 'slug' => 'label-printer', 'status' => Extension::STATUS_DRAFT, 'visibility' => Extension::VISIBILITY_PRIVATE, 'created_at' => now()->subDay()]);
    $suspended = Extension::factory()->create(['name' => 'Bad Idea', 'slug' => 'bad-idea', 'status' => Extension::STATUS_SUSPENDED, 'meta' => ['suspension' => ['reason' => 'Ships a miner', 'by' => 'acct_x', 'previous_status' => 'published']], 'created_at' => now()]);

    actingAsAdmin();

    $response = $this->getJson('/v1/admin/extensions')->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 25);
    $rows = collect($response->json('data'))->keyBy('slug');

    expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['bad-idea', 'label-printer', 'route-optimizer'])
        ->and($rows['route-optimizer'])->toMatchArray([
            'id' => $live->public_id, 'name' => 'Route Optimizer', 'status' => Extension::STATUS_PUBLISHED, 'visibility' => Extension::VISIBILITY_PUBLIC,
            'is_featured' => true, 'organization' => ['id' => $acme->public_id, 'slug' => 'acme', 'name' => 'Acme Logistics'],
            'latest_version' => '1.2.0', 'installs_count' => 1, 'licences_count' => 1, 'suspension_reason' => null, 'removed_at' => null,
        ])
        ->and($rows['label-printer'])->toMatchArray(['id' => $draft->public_id, 'status' => Extension::STATUS_DRAFT, 'visibility' => Extension::VISIBILITY_PRIVATE, 'latest_version' => null, 'is_featured' => false])
        ->and($rows['bad-idea'])->toMatchArray(['id' => $suspended->public_id, 'status' => Extension::STATUS_SUSPENDED, 'suspension_reason' => 'Ships a miner'])
        ->and(array_keys($rows['bad-idea']))->toBe([
            'id', 'slug', 'name', 'status', 'visibility', 'is_featured', 'is_paid', 'organization', 'latest_version', 'installs_count', 'licences_count', 'suspension_reason', 'published_at', 'removed_at', 'created_at',
        ]);
});

it('filters listings by search, status, visibility, organization and featured', function () {
    $acme = Organization::factory()->create(['slug' => 'acme']);
    $live = Extension::factory()->published()->for($acme)->create(['name' => 'Route Optimizer', 'slug' => 'route-optimizer', 'featured_at' => now()]);
    $draft = Extension::factory()->for($acme)->create(['name' => 'Label_Printer', 'slug' => 'label-printer', 'status' => Extension::STATUS_DRAFT, 'visibility' => Extension::VISIBILITY_PRIVATE]);
    $other = Extension::factory()->published()->create(['name' => 'Fleet Insights', 'slug' => 'fleet-insights']);
    $removed = Extension::factory()->published()->create(['name' => 'Gone', 'slug' => 'gone']);
    $removed->delete();

    actingAsAdmin();
    $slugs = fn (string $query) => collect($this->getJson('/v1/admin/extensions?'.$query)->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();

    expect($slugs('q=route'))->toBe(['route-optimizer'])
        ->and($slugs('q='.$other->public_id))->toBe(['fleet-insights'])
        ->and($slugs('q=Label_Printer'))->toBe(['label-printer'])
        ->and($slugs('q=Label.Printer'))->toBe([])
        ->and($slugs('status=draft'))->toBe(['label-printer'])
        ->and($slugs('status=published'))->toBe(['fleet-insights', 'gone', 'route-optimizer'])
        ->and($slugs('visibility=private'))->toBe(['label-printer'])
        ->and($slugs('organization=acme'))->toBe(['label-printer', 'route-optimizer'])
        ->and($slugs('organization='.$acme->public_id.'&status=published'))->toBe(['route-optimizer'])
        ->and($slugs('featured=1'))->toBe(['route-optimizer'])
        ->and($slugs('organization=nobody'))->toBe([]);

    expect($this->getJson('/v1/admin/extensions?q=gone')->json('data.0.removed_at'))->not->toBeNull();

    $this->getJson('/v1/admin/extensions?status=asleep')->assertStatus(422);
    $this->getJson('/v1/admin/extensions?visibility=secret')->assertStatus(422);
    $this->getJson('/v1/admin/extensions?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 2);

    expect($draft->fresh()->status)->toBe(Extension::STATUS_DRAFT);
});

it('keeps the listings from everyone but staff with the admin scope', function () {
    assertAdminOnly(['/v1/admin/extensions']);
});
