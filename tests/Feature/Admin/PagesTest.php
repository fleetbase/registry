<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Organization;
use Inertia\Testing\AssertableInertia as Assert;

it('shows staff every instance and passes the filters through', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $production = Instance::factory()->for($acme)->create(['name' => 'Acme production', 'last_seen_at' => now()]);
    Instance::factory()->for($acme)->create(['name' => 'Acme staging', 'last_seen_at' => now()->subDays(45)]);
    Instance::factory()->create(['name' => 'Globex console', 'last_seen_at' => now()->subHour()]);

    actingOnWebsite(staffAccount());

    $this->get('/admin/instances')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Instances')
            ->where('filters', [])
            ->has('instances.data', 3)
            ->where('instances.meta.total', 3)
            ->where('instances.meta.stale_after_days', 30)
            ->where('instances.data.0.id', $production->public_id)
            ->where('instances.data.0.organization.slug', 'acme')
            ->missing('instances.data.0.last_seen_ip'));

    $this->get('/admin/instances?organization=acme&stale=1&q=Acme')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters', ['q' => 'Acme', 'organization' => 'acme', 'stale' => '1'])
            ->has('instances.data', 1)
            ->where('instances.data.0.name', 'Acme staging'));

    // A filter the API would refuse is dropped, not shown as an error page.
    $this->get('/admin/instances?kind=mainframe&status=asleep&stale=maybe&page=abc')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters', [])->has('instances.data', 3));

    $this->get('/admin')->assertRedirect('/admin/instances');
});

it('shows staff one instance with its installs', function () {
    $owner = Account::factory()->create(['name' => 'Dana Owner']);
    $instance = Instance::factory()->create(['name' => 'Acme production', 'registered_by_account_uuid' => $owner->uuid, 'meta' => ['last_seen_ip' => '203.0.113.9']]);
    $extension = Extension::factory()->published()->create(['slug' => 'route-optimizer']);
    Install::factory()->create(['instance_uuid' => $instance->uuid, 'extension_uuid' => $extension->uuid]);

    actingOnWebsite(staffAccount());

    $this->get('/admin/instances/'.$instance->public_id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Instance')
            ->where('instance.id', $instance->public_id)
            ->where('instance.name', 'Acme production')
            ->where('instance.registered_by.name', 'Dana Owner')
            ->missing('instance.registered_by.email')
            ->where('instance.last_seen_ip', '203.0.113.9')
            ->where('instance.installs_count', 1)
            ->where('instance.installs.0.extension.slug', 'route-optimizer')
            ->has('instance.activations', 0)
            ->has('instance.events', 0)
            ->missing('instance.token_hash'));

    $this->get('/admin/instances/inst_missing')->assertNotFound();
});

it('shows staff the organizations and one organization', function () {
    $acme = Organization::factory()->verified()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $owner = Account::factory()->create(['name' => 'Dana Owner']);
    $owner->organizations()->attach($acme->uuid, ['role' => 'owner']);
    Instance::factory()->for($acme)->create(['name' => 'Acme production']);
    Organization::factory()->personal()->create(['slug' => 'dana']);

    actingOnWebsite(staffAccount());

    $this->get('/admin/organizations?type=team&verified=1&staff=yes&q=Acme')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Organizations')
            ->where('filters', ['q' => 'Acme', 'type' => 'team', 'verified' => '1'])
            ->has('organizations.data', 1)
            ->where('organizations.data.0.slug', 'acme')
            ->where('organizations.data.0.members_count', 1)
            ->missing('organizations.data.0.members'));

    $this->get('/admin/organizations?type=guild')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters', [])->where('organizations.meta.total', 3));

    $this->get('/admin/organizations/acme')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Organization')
            ->where('organization.id', $acme->public_id)
            ->where('organization.members.0.name', 'Dana Owner')
            ->where('organization.members.0.email', $owner->email)
            ->where('organization.instances.0.name', 'Acme production')
            ->has('organization.extensions', 0)
            ->has('organization.licences', 0)
            ->missing('organization.stripe_connect_id'));

    $this->get('/admin/organizations/nobody')->assertNotFound();
});

it('shows staff the accounts with masked addresses, and one account in full', function () {
    $dana = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana', 'email' => 'dana@acme.test', 'status' => Account::STATUS_SUSPENDED]);
    $staff = staffAccount();

    actingOnWebsite($staff);

    $this->get('/admin/accounts?status=suspended&staff=maybe')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Accounts')
            ->where('filters', ['status' => 'suspended'])
            ->has('accounts.data', 1)
            ->where('accounts.data.0.id', $dana->public_id)
            ->where('accounts.data.0.email', 'd•••@a•••.test'));

    expect(Event::where('kind', 'admin.account_viewed')->count())->toBe(0);

    $this->get('/admin/accounts/'.$dana->public_id)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Account')
            ->where('account.id', $dana->public_id)
            ->where('account.email', 'dana@acme.test')
            ->where('account.status', 'suspended')
            ->where('account.events.0.kind', 'admin.account_viewed')
            ->where('account.events.0.actor.id', $staff->public_id)
            ->missing('account.password'));

    // Opening the page is recorded, as the API call is.
    expect(Event::where('kind', 'admin.account_viewed')->where('actor_uuid', $staff->uuid)->where('subject_uuid', $dana->uuid)->count())->toBe(1);

    $this->get('/admin/accounts/acct_missing')->assertNotFound();
});

it('shows staff every listing and every licence', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $draft = Extension::factory()->for($acme)->create(['name' => 'Label Printer', 'slug' => 'label-printer', 'status' => Extension::STATUS_DRAFT, 'visibility' => Extension::VISIBILITY_PRIVATE]);
    $live = Extension::factory()->published()->create(['slug' => 'route-optimizer']);
    $licence = accessGrant($live, $acme);

    actingOnWebsite(staffAccount());

    $this->get('/admin/extensions?status=draft&visibility=secret&organization=acme')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Extensions')
            ->where('filters', ['status' => 'draft', 'organization' => 'acme'])
            ->has('extensions.data', 1)
            ->where('extensions.data.0.id', $draft->public_id)
            ->where('extensions.data.0.visibility', 'private'));

    $this->get('/admin/extensions')->assertOk()->assertInertia(fn (Assert $page) => $page->where('extensions.meta.total', 2));

    $this->get('/admin/licences?kind=grant&status=paused&organization=acme')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Licences')
            ->where('filters', ['organization' => 'acme', 'kind' => 'grant'])
            ->where('licences.meta.total', 1)
            ->where('licences.data.0.id', $licence->public_id)
            ->where('licences.data.0.extension.slug', 'route-optimizer')
            ->where('licences.data.0.organization.slug', 'acme')
            ->where('licences.data.0.seats_used', 0));

    $this->get('/admin/licences?kind=paid')->assertOk()->assertInertia(fn (Assert $page) => $page->has('licences.data', 0));
});

it('shows staff the activity and passes the filters through', function () {
    $dana = Account::factory()->create(['name' => 'Dana Owner']);
    Event::record('account.login', $dana, $dana, ['via' => 'password', 'token' => 'tok_secret'], '198.51.100.7');
    Event::record('account.logout', $dana, $dana);

    actingOnWebsite(staffAccount());

    $this->get('/admin/activity?kind=account.login&subject='.$dana->public_id.'&from=2020-01-01&to=soon')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Activity')
            ->where('filters', ['kind' => 'account.login', 'subject' => $dana->public_id, 'from' => '2020-01-01'])
            ->has('events.data', 1)
            ->where('events.data.0.kind', 'account.login')
            ->where('events.data.0.subject.label', 'Dana Owner')
            ->where('events.data.0.detail', ['via' => 'password'])
            ->missing('events.data.0.ip_address')
            ->missing('events.data.0.payload'));

    $this->get('/admin/activity?kind=Not+A+Kind')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters', [])->where('events.meta.total', 2));
});

it('keeps the admin console from publishers and signed-out visitors', function () {
    $instance = Instance::factory()->create();
    $urls = ['/admin/instances', '/admin/instances/'.$instance->public_id, '/admin/organizations', '/admin/organizations/'.$instance->organization->slug, '/admin/accounts', '/admin/accounts/'.Account::factory()->create()->public_id, '/admin/extensions', '/admin/licences', '/admin/activity'];

    foreach ([...$urls, '/admin'] as $url) {
        $this->get($url)->assertRedirect('/sign-in');
    }

    // An owner of the instance's organization is not staff.
    [$account] = publisher();
    $account->organizations()->attach($instance->organization_uuid, ['role' => 'owner']);
    actingOnWebsite($account);

    foreach ($urls as $url) {
        $this->get($url)
            ->assertForbidden()
            ->assertInertia(fn (Assert $page) => $page->component('Error')->where('status', 403)->where('message', 'The admin console is for Fleetbase staff.'));
    }

    expect(Event::where('kind', 'admin.account_viewed')->count())->toBe(0);
});
