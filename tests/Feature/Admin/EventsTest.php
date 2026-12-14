<?php

use App\Http\Controllers\Admin\EventController;
use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Instance;
use App\Models\Organization;
use App\Models\Token;

function eventAt(string $kind, $subject, $actor, array $payload, string $at, ?string $ip = null): Event
{
    $event = Event::record($kind, $subject, $actor, $payload, $ip);
    $event->forceFill(['created_at' => $at])->save();

    return $event;
}

it('lists the audit log newest first, with the subject, the actor and only the shown details', function () {
    $dana = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana', 'email' => 'dana@acme.test']);
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $instance = Instance::factory()->for($acme)->create(['name' => 'Acme production']);
    $extension = Extension::factory()->published()->for($acme)->create(['name' => 'Route Optimizer', 'slug' => 'route-optimizer']);
    $staff = actingAsAdmin();

    eventAt('account.login_failed', $dana, null, ['email' => 'dana@acme.test'], '2026-12-01 09:00:00', '198.51.100.7');
    eventAt('organization.payout_status_changed', $acme, null, ['from' => 'pending', 'to' => 'enabled', 'account' => 'acct_1StripeSecret'], '2026-12-02 09:00:00');
    eventAt('instance.registered', $instance, $dana, [], '2026-12-03 09:00:00');
    eventAt('extension.suspended', $extension, $staff, ['reason' => str_repeat('x', 400)], '2026-12-04 09:00:00');
    eventAt('extension.updated', $extension, $dana, ['fields' => ['name', 'subtitle'], 'nested' => ['a' => 1]], '2026-12-05 09:00:00');
    eventAt('instance_code.created', $acme, $dana, ['code' => 'FLB-SECRET-CODE'], '2026-12-06 09:00:00');

    $response = $this->getJson('/v1/admin/events')->assertOk()->assertJsonPath('meta.total', 6)->assertJsonPath('meta.per_page', EventController::PER_PAGE);
    $rows = collect($response->json('data'))->keyBy('kind');

    expect(collect($response->json('data'))->pluck('kind')->all())->toBe(['instance_code.created', 'extension.updated', 'extension.suspended', 'instance.registered', 'organization.payout_status_changed', 'account.login_failed'])
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'kind', 'actor', 'created_at', 'subject', 'detail'])
        ->and($rows['account.login_failed']['subject'])->toBe(['type' => 'acct', 'id' => $dana->public_id, 'label' => 'Dana Owner', 'slug' => null])
        ->and($rows['account.login_failed']['actor'])->toBeNull()
        ->and($rows['account.login_failed']['detail'])->toBe([])
        ->and($rows['organization.payout_status_changed']['subject'])->toBe(['type' => 'org', 'id' => $acme->public_id, 'label' => 'Acme Logistics', 'slug' => 'acme'])
        ->and($rows['organization.payout_status_changed']['detail'])->toBe(['from' => 'pending', 'to' => 'enabled'])
        ->and($rows['instance.registered']['subject'])->toBe(['type' => 'inst', 'id' => $instance->public_id, 'label' => 'Acme production', 'slug' => null])
        ->and($rows['instance.registered']['actor'])->toBe(['id' => $dana->public_id, 'name' => 'Dana Owner', 'username' => 'dana'])
        ->and($rows['extension.suspended']['subject']['slug'])->toBe('route-optimizer')
        ->and($rows['extension.suspended']['actor']['id'])->toBe($staff->public_id)
        ->and(mb_strlen($rows['extension.suspended']['detail']['reason']))->toBeLessThanOrEqual(EventController::DETAIL_LENGTH + 3)
        ->and($rows['extension.updated']['detail'])->toBe(['fields' => ['name', 'subtitle']])
        ->and($rows['instance_code.created']['detail'])->toBe([])
        // Never an email address, an IP address, a code or a Stripe id.
        ->and($response->getContent())
        ->not->toContain('dana@acme.test')
        ->not->toContain('198.51.100.7')
        ->not->toContain('FLB-SECRET-CODE')
        ->not->toContain('acct_1StripeSecret');
});

it('filters the log by kind, subject, actor and dates', function () {
    $dana = Account::factory()->create();
    $sam = Account::factory()->create();
    $acme = Organization::factory()->create();
    $instance = Instance::factory()->for($acme)->create();
    $token = Token::issue($dana, 'CI', [Token::SCOPE_READ]);
    actingAsAdmin();

    eventAt('account.login', $dana, $dana, ['via' => 'password'], '2026-12-01 09:00:00');
    eventAt('account.logout', $dana, $dana, [], '2026-12-02 23:30:00');
    eventAt('account.login', $sam, $sam, [], '2026-12-03 09:00:00');
    eventAt('token.created', $token, $dana, ['scopes' => ['read']], '2026-12-04 09:00:00');
    eventAt('instance.registered', $instance, $sam, [], '2026-12-05 09:00:00');
    $removed = Account::factory()->create();
    eventAt('account.registered', $removed, $removed, [], '2026-12-06 09:00:00');
    $removed->delete();

    $kinds = fn (string $query) => collect($this->getJson('/v1/admin/events?'.$query)->assertOk()->json('data'))->pluck('kind')->all();

    expect($kinds('kind=account.login'))->toBe(['account.login', 'account.login'])
        ->and($kinds('kind=account'))->toBe(['account.registered', 'account.login', 'account.logout', 'account.login'])
        // A first part matches whole words only: `instance` is not `instance_code`.
        ->and($kinds('kind=inst'))->toBe([])
        ->and($kinds('subject='.$dana->public_id))->toBe(['account.logout', 'account.login'])
        ->and($kinds('subject='.$token->public_id))->toBe(['token.created'])
        ->and($kinds('subject='.$instance->public_id))->toBe(['instance.registered'])
        ->and($kinds('subject='.$removed->public_id))->toBe(['account.registered'])
        ->and($kinds('subject=acct_missing'))->toBe([])
        ->and($kinds('subject=whatever'))->toBe([])
        ->and($kinds('actor='.$dana->public_id))->toBe(['token.created', 'account.logout', 'account.login'])
        ->and($kinds('actor='.$sam->public_id.'&kind=instance'))->toBe(['instance.registered'])
        ->and($kinds('actor=acct_missing'))->toBe([])
        ->and($kinds('from=2026-12-04'))->toBe(['account.registered', 'instance.registered', 'token.created'])
        ->and($kinds('to=2026-12-02'))->toBe(['account.logout', 'account.login'])
        ->and($kinds('from=2026-12-02&to=2026-12-03'))->toBe(['account.login', 'account.logout']);

    // A removed subject is still named.
    expect($this->getJson('/v1/admin/events?subject='.$removed->public_id)->json('data.0.subject.id'))->toBe($removed->public_id);

    $this->getJson('/v1/admin/events?kind=Account%20Login')->assertStatus(422);
    $this->getJson('/v1/admin/events?from=yesterdayish')->assertStatus(422);
    $this->getJson('/v1/admin/events?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 3);
});

it('keeps the log from everyone but staff with the admin scope, and reading it records nothing', function () {
    assertAdminOnly(['/v1/admin/events']);

    actingAsAdmin();
    $events = Event::count();
    $this->getJson('/v1/admin/events')->assertOk();
    expect(Event::count())->toBe($events);
});
