<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Extension;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Release;
use App\Models\Token;
use App\Support\CloudPlatform;

/*
 * Private extensions in the catalog API, the website and the instance API: never in lists,
 * search, publisher pages or counts (not for discovery, whoever asks), 404 to callers without
 * access, reached by slug or with `private=1` by the owner and granted organizations, never
 * cached publicly.
 */

function catalogSlugs($response): array
{
    return collect($response->json('data'))->pluck('slug')->sort()->values()->all();
}

beforeEach(function () {
    $this->category = Category::factory()->create(['slug' => 'ops']);
    $this->private = privateExtension(attributes: ['category_uuid' => $this->category->uuid]);
    $this->public = makePackage('npm', '@acme/open-engine', extension: ['slug' => 'open-ext', 'name' => 'Open Workflows', 'category_uuid' => $this->category->uuid])->extension;
    Release::factory()->published()->create(['extension_uuid' => $this->public->uuid, 'version' => '1.0.0']);
});

it('leaves private extensions out of the anonymous catalog, search, detail, releases, publisher page and counts', function () {
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions')))->toBe(['open-ext']);
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?q=Workflows')))->toBe(['open-ext']);
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?q=client-secret')))->toBe([]);
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?category=ops')))->toBe(['open-ext']);

    $this->getJson('/v1/catalog/extensions/client-secret')->assertNotFound();
    $this->getJson('/v1/catalog/extensions/'.$this->private->public_id)->assertNotFound();
    $this->getJson('/v1/catalog/extensions/client-secret/releases')->assertNotFound();

    $publisher = $this->getJson('/v1/catalog/publishers/'.$this->private->organization->slug)->assertOk();
    expect($publisher->json('extensions'))->toBe([]);
    expect(json_encode($publisher->json()))->not->toContain('client-secret');

    $categories = collect($this->getJson('/v1/catalog/categories')->json());
    expect($categories->firstWhere('slug', 'ops')['extensions_count'])->toBe(1);
});

it('leaves private extensions out for instances and tokens without access', function () {
    [, $stranger, $account] = clientOrganization('Stranger');

    expect(catalogSlugs($this->getJson('/v1/catalog/extensions', instanceHeaders($stranger))))->toBe(['open-ext']);
    $this->getJson('/v1/catalog/extensions/client-secret', instanceHeaders($stranger))->assertNotFound();
    $this->getJson('/v1/catalog/extensions/client-secret', personalHeaders($account, [Token::SCOPE_READ]))->assertNotFound();
});

it('keeps a private extension out of discovery for a granted organization, and opens it by slug', function () {
    [$client, $instance] = clientOrganization();
    accessGrant($this->private, $client);
    $headers = instanceHeaders($instance);

    // Not in the list, search, the publisher page or the counts: the same answer anyone gets.
    $list = $this->getJson('/v1/catalog/extensions', $headers)->assertOk();
    expect(catalogSlugs($list))->toBe(['open-ext']);
    expect($list->headers->get('Cache-Control'))->toContain('public');
    expect($list->headers->get('Vary'))->toContain('Authorization');
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?q=Secret', $headers)))->toBe([]);
    expect($this->getJson('/v1/catalog/publishers/'.$this->private->organization->slug, $headers)->assertOk()->json('extensions'))->toBe([]);
    expect(collect($this->getJson('/v1/catalog/categories', $headers)->json())->firstWhere('slug', 'ops')['extensions_count'])->toBe(1);

    // By slug, and in a list that asks for it (how an instance resolves what it has installed).
    $this->getJson('/v1/catalog/extensions/client-secret', $headers)->assertOk()->assertJsonPath('slug', 'client-secret')
        ->assertHeader('Cache-Control', 'no-cache, private');
    $this->getJson('/v1/catalog/extensions/client-secret/releases', $headers)->assertOk()->assertJsonPath('latest', '1.0.0');

    $all = $this->getJson('/v1/catalog/extensions?private=1', $headers)->assertOk();
    expect(catalogSlugs($all))->toBe(['client-secret', 'open-ext']);
    expect(collect($all->json('data'))->firstWhere('slug', 'client-secret')['visibility'])->toBe('private');
    $all->assertHeader('Cache-Control', 'no-cache, private');
});

it('keeps a private extension out of discovery for its owner too', function () {
    $instance = Instance::factory()->create(['organization_uuid' => $this->private->organization_uuid]);
    $headers = instanceHeaders($instance);

    expect(catalogSlugs($this->getJson('/v1/catalog/extensions', $headers)))->toBe(['open-ext']);
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', $headers)))->toBe(['client-secret', 'open-ext']);
    $this->getJson('/v1/catalog/extensions/client-secret', $headers)->assertOk();

    // asking for private listings shows a caller without access nothing more
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1')))->toBe(['open-ext']);
});

it('shows a private extension to its owner through a read token', function () {
    $owner = Account::factory()->create();
    $owner->organizations()->attach($this->private->organization_uuid, ['role' => Membership::ROLE_MEMBER]);

    $this->getJson('/v1/catalog/extensions/client-secret', personalHeaders($owner, [Token::SCOPE_READ]))->assertOk();
    // a publish-only token is no catalog credential
    $this->getJson('/v1/catalog/extensions/client-secret', personalHeaders($owner, [Token::SCOPE_PUBLISH]))->assertNotFound();
});

it('limits catalog visibility of an instance-limited grant to its instances', function () {
    [$client, $allowed] = clientOrganization();
    $other = Instance::factory()->for($client)->create();
    accessGrant($this->private, $client, ['instance_uuids' => [$allowed->uuid]]);

    $this->getJson('/v1/catalog/extensions/client-secret', instanceHeaders($allowed))->assertOk();
    $this->getJson('/v1/catalog/extensions/client-secret', instanceHeaders($other))->assertNotFound();
});

it('keeps the anonymous public cache free of private data, and keys private entries by access', function () {
    [$client, $instance] = clientOrganization();
    $grant = accessGrant($this->private, $client);

    // warm the cache as the granted instance first, then as anonymous
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', instanceHeaders($instance))))->toBe(['client-secret', 'open-ext']);
    $anonymous = $this->getJson('/v1/catalog/extensions?private=1');
    expect(catalogSlugs($anonymous))->toBe(['open-ext']);
    expect($anonymous->headers->get('Cache-Control'))->toContain('public');
    expect($anonymous->headers->get('Vary'))->toContain('Authorization');

    // revoking changes the access set, and so the cache key: no flush needed
    $grant->forceFill(['status' => Licence::STATUS_REVOKED])->save();
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', instanceHeaders($instance))))->toBe(['open-ext']);
    $this->getJson('/v1/catalog/extensions/client-secret', instanceHeaders($instance))->assertNotFound();
});

it('renders the website extension page only for members who may see it', function () {
    $this->get('/extensions/client-secret')->assertNotFound();
    $this->get('/extensions/open-ext')->assertOk();

    [$client, , $clientAccount] = clientOrganization();
    actingOnWebsite($clientAccount);
    $this->get('/extensions/client-secret')->assertNotFound();

    accessGrant($this->private, $client);
    $page = $this->get('/extensions/client-secret')->assertOk();
    expect($page->headers->get('Cache-Control'))->toContain('private')->not->toContain('public');
});

it('leaves private extensions off the website discover page, for its owner too', function () {
    $page = $this->get('/')->assertOk();

    expect($page->getContent())->not->toContain('client-secret')->toContain('open-ext');

    $owner = Account::factory()->create();
    $owner->organizations()->attach($this->private->organization_uuid, ['role' => Membership::ROLE_OWNER]);
    actingOnWebsite($owner);

    expect($this->get('/')->assertOk()->getContent())->not->toContain('client-secret')->toContain('open-ext');
    $this->get('/extensions/client-secret')->assertOk();
});

it('refuses install reports, checkout and updates for private extensions without access', function () {
    [$client, $instance] = clientOrganization();
    $release = Release::query()->where('extension_uuid', $this->private->uuid)->firstOrFail();
    $report = ['extension' => 'client-secret', 'version' => '1.0.0', 'status' => Install::STATUS_INSTALLING];

    $this->postJson('/v1/instances/me/installs', $report, instanceHeaders($instance))->assertNotFound();
    $this->postJson('/v1/instances/me/installs', ['extension' => '@client/secret-engine'] + $report, instanceHeaders($instance))->assertNotFound();
    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => 'client-secret', 'return_url' => 'https://'.$instance->host.'/x'], instanceHeaders($instance))->assertNotFound();

    // with a grant the install claims a seat on the grant
    $grant = accessGrant($this->private, $client);
    $this->postJson('/v1/instances/me/installs', $report, instanceHeaders($instance))->assertCreated()
        ->assertJsonPath('activation.licence.id', $grant->public_id);
    $this->postJson('/v1/instances/me/installs', ['status' => Install::STATUS_INSTALLED] + $report, instanceHeaders($instance))->assertOk();
    expect(Licence::query()->where('organization_uuid', $client->uuid)->pluck('kind')->all())->toBe([Licence::KIND_GRANT]);

    $updates = $this->getJson('/v1/instances/me/updates', instanceHeaders($instance))->assertOk();
    expect($updates->json('data.0.access'))->toBeTrue();
    expect($updates->json('data.0.latest.version'))->toBe($release->version);

    // after revocation updates stop and a new install is refused
    $grant->forceFill(['status' => Licence::STATUS_REVOKED])->save();
    $updates = $this->getJson('/v1/instances/me/updates', instanceHeaders($instance))->assertOk();
    expect($updates->json('data.0.access'))->toBeFalse();
    expect($updates->json('data.0.latest'))->toBeNull();
    $this->postJson('/v1/instances/me/installs', $report, instanceHeaders($instance))->assertNotFound();
});

it('refuses seats on an instance-limited grant to other instances', function () {
    [$client, $allowed] = clientOrganization();
    $other = Instance::factory()->for($client)->create();
    accessGrant($this->private, $client, ['instance_uuids' => [$allowed->uuid]]);
    $report = ['extension' => 'client-secret', 'version' => '1.0.0', 'status' => Install::STATUS_INSTALLING];

    $this->postJson('/v1/instances/me/installs', $report, instanceHeaders($allowed))->assertCreated();
    $this->postJson('/v1/instances/me/installs', $report, instanceHeaders($other))->assertNotFound();
});

it('lets the owner install its own private extension with the automatic licence', function () {
    $instance = Instance::factory()->create(['organization_uuid' => $this->private->organization_uuid]);

    $this->postJson('/v1/instances/me/installs', ['extension' => 'client-secret', 'version' => '1.0.0', 'status' => Install::STATUS_INSTALLING], instanceHeaders($instance))
        ->assertCreated();
    expect(Extension::find($this->private->uuid)->licences()->value('kind'))->toBe(Licence::KIND_FREE);
});

it('shows the cloud instance the private listings of the company it acts for, not its own', function () {
    // The platform's own organization owns the private listing, as Fleetbase's does on the cloud.
    $platform = cloudPlatformInstance();
    $this->private->forceFill(['organization_uuid' => $platform->organization_uuid])->save();
    $headers = instanceHeaders($platform);
    [$subscriber, $granted] = [cloudCompany('Subscriber'), cloudCompany('Granted')];
    accessGrant($this->private, $granted);
    $tenant = fn (string $company) => $headers + [CloudPlatform::TENANT_HEADER => $company];
    $report = ['extension' => 'client-secret', 'version' => '1.0.0', 'status' => Install::STATUS_INSTALLING];

    // For itself (an image build, with no company): the owner.
    $this->getJson('/v1/catalog/extensions/client-secret', $headers)->assertOk();
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', $headers)))->toBe(['client-secret', 'open-ext']);

    // For a subscriber: as anyone without access, by slug, in a list that asks, and on install.
    $this->getJson('/v1/catalog/extensions/client-secret', $tenant($subscriber->source_uuid))->assertNotFound();
    $this->getJson('/v1/catalog/extensions/client-secret/releases', $tenant($subscriber->source_uuid))->assertNotFound();
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', $tenant($subscriber->source_uuid))))->toBe(['open-ext']);
    $this->postJson('/v1/instances/me/installs', $report, $tenant($subscriber->source_uuid))->assertNotFound();

    // A company the registry has not seen, or a header that names none: nobody, and nothing is created.
    $organizations = Organization::count();
    $this->getJson('/v1/catalog/extensions/client-secret', $tenant('7f0c2c3e-0d1b-4f43-9a7e-3b1f9d0c1a22'))->assertNotFound();
    $this->getJson('/v1/catalog/extensions/client-secret', $tenant('not-a-uuid'))->assertNotFound();
    expect(Organization::count())->toBe($organizations);

    // For a company holding a grant: by slug, and it can install.
    $this->getJson('/v1/catalog/extensions/client-secret', $tenant($granted->source_uuid))->assertOk();
    expect(catalogSlugs($this->getJson('/v1/catalog/extensions?private=1', $tenant($granted->source_uuid))))->toBe(['client-secret', 'open-ext']);
    $this->postJson('/v1/instances/me/installs', $report, $tenant($granted->source_uuid))->assertCreated();

    // Any other instance names no company: the header changes nothing for it.
    [$client, $instance] = clientOrganization();
    accessGrant($this->private, $client);
    $this->getJson('/v1/catalog/extensions/client-secret', instanceHeaders($instance) + [CloudPlatform::TENANT_HEADER => $subscriber->source_uuid])->assertOk();
});
