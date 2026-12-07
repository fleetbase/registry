<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Instance;
use App\Models\LicenceActivation;
use App\Models\Organization;
use App\Models\Token;
use Illuminate\Support\Facades\DB;

it('verifies an organization and takes the mark away, recording both', function () {
    $acme = Organization::factory()->create(['slug' => 'acme']);
    $staff = actingInAdminConsole();

    $this->postJson('/v1/admin/organizations/acme/verify', ['reason' => 'Checked the company registration'])
        ->assertOk()
        ->assertJsonPath('id', $acme->public_id)
        ->assertJsonPath('is_verified', true);
    expect($acme->fresh()->isVerified())->toBeTrue();
    $this->postJson('/v1/admin/organizations/acme/verify')->assertStatus(409)->assertExactJson(['errors' => ['This organization is already verified.']]);

    $event = Event::where('kind', 'organization.verified')->sole();
    expect($event->subject_uuid)->toBe($acme->uuid)
        ->and($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['reason' => 'Checked the company registration']);

    // Taking it away needs a reason.
    $this->postJson('/v1/admin/organizations/'.$acme->public_id.'/unverify')->assertStatus(422);
    $this->postJson('/v1/admin/organizations/'.$acme->public_id.'/unverify', ['reason' => 'No'])->assertStatus(422);
    expect($acme->fresh()->isVerified())->toBeTrue();
    $this->postJson('/v1/admin/organizations/'.$acme->public_id.'/unverify', ['reason' => 'Sold to another company'])->assertOk()->assertJsonPath('is_verified', false)->assertJsonPath('verified_at', null);
    $this->postJson('/v1/admin/organizations/acme/unverify', ['reason' => 'Sold to another company'])->assertStatus(409);
    expect($acme->fresh()->isVerified())->toBeFalse()
        ->and(Event::where('kind', 'organization.unverified')->sole()->payload)->toBe(['reason' => 'Sold to another company']);

    // A reason is optional when verifying; a removed or unknown organization is refused.
    $this->postJson('/v1/admin/organizations/acme/verify')->assertOk();
    expect(Event::where('kind', 'organization.verified')->latest('id')->first()->payload)->toBe([]);
    $acme->delete();
    $this->postJson('/v1/admin/organizations/acme/unverify', ['reason' => 'Removed anyway'])->assertStatus(409);
    $this->postJson('/v1/admin/organizations/nobody/verify')->assertStatus(404);
});

it('shows the verified mark in the catalog as soon as staff verify the publisher', function () {
    $acme = Organization::factory()->create(['slug' => 'acme']);
    $package = makePackage('npm', '@acme/route-optimizer-engine', false, ['slug' => 'route-optimizer', 'organization_uuid' => $acme->uuid]);
    makeRelease($package, '1.0.0');

    $this->getJson('/v1/catalog/extensions/route-optimizer')->assertOk()->assertJsonPath('publisher.is_verified', false);

    actingInAdminConsole();
    $this->postJson('/v1/admin/organizations/acme/verify')->assertOk();
    $this->flushHeaders();

    $this->getJson('/v1/catalog/extensions/route-optimizer')->assertOk()->assertJsonPath('publisher.is_verified', true);
});

it('revokes an account’s token with a reason and records it about the account', function () {
    $dana = Account::factory()->create();
    $token = Token::issue($dana, 'CI', [Token::SCOPE_READ]);
    $staff = actingInAdminConsole();

    $this->postJson("/v1/admin/tokens/{$token->public_id}/revoke")->assertStatus(422);
    expect($token->fresh()->isRevoked())->toBeFalse();

    $this->postJson("/v1/admin/tokens/{$token->public_id}/revoke", ['reason' => 'Posted in a public issue'])
        ->assertOk()
        ->assertJsonPath('id', $token->public_id)
        ->assertJsonPath('status', 'revoked');
    $this->postJson("/v1/admin/tokens/{$token->public_id}/revoke", ['reason' => 'Posted in a public issue'])->assertStatus(409)->assertExactJson(['errors' => ['This token is already revoked.']]);
    $this->postJson('/v1/admin/tokens/tok_missing/revoke', ['reason' => 'Posted in a public issue'])->assertStatus(404);

    $event = Event::where('kind', 'token.revoked_by_staff')->sole();
    expect($token->fresh()->isRevoked())->toBeTrue()
        ->and(Token::findActive($token->plainTextToken))->toBeNull()
        ->and($event->subject_uuid)->toBe($dana->uuid)
        ->and($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['token' => $token->public_id, 'reason' => 'Posted in a public issue']);

    // The account's page shows it in its history, and the token as revoked.
    $this->getJson('/v1/admin/accounts/'.$dana->public_id)
        ->assertOk()
        ->assertJsonPath('tokens.0.status', 'revoked')
        ->assertJsonPath('events.0.kind', 'admin.account_viewed')
        ->assertJsonPath('events.1.kind', 'token.revoked_by_staff');

    // The revoked token no longer signs in.
    $this->flushHeaders();
    $this->withToken($token->plainTextToken)->getJson('/v1/account')->assertStatus(401);
});

it('revokes an instance: its token stops working and its seats are released', function () {
    [$organization, $instance] = clientOrganization('Acme Logistics');
    $plain = $instance->issueToken();
    $extension = Extension::factory()->published()->create();
    $licence = accessGrant($extension, $organization);
    LicenceActivation::create(['licence_uuid' => $licence->uuid, 'instance_uuid' => $instance->uuid, 'activated_at' => now()]);
    $other = Instance::factory()->for($organization)->create();
    LicenceActivation::create(['licence_uuid' => $licence->uuid, 'instance_uuid' => $other->uuid, 'activated_at' => now()]);
    $staff = actingInAdminConsole();
    $url = "/v1/admin/instances/{$instance->public_id}/revoke";

    // A reason and the instance's id, typed.
    $this->postJson($url)->assertStatus(422)->assertJsonValidationErrors(['reason', 'confirm'], 'fields');
    $this->postJson($url, ['reason' => 'Token leaked', 'confirm' => $other->public_id])->assertStatus(422)->assertJsonPath('fields.confirm.0', 'Type the instance id to confirm.');
    expect($instance->fresh()->status)->toBe(Instance::STATUS_ACTIVE)->and(Event::where('kind', 'instance.revoked')->count())->toBe(0);

    $this->postJson($url, ['reason' => 'Token leaked', 'confirm' => $instance->public_id])
        ->assertOk()
        ->assertExactJson(['id' => $instance->public_id, 'status' => Instance::STATUS_REVOKED, 'seats_released' => 1]);
    $this->postJson($url, ['reason' => 'Token leaked', 'confirm' => $instance->public_id])->assertStatus(409)->assertExactJson(['errors' => ['This instance is already revoked.']]);

    $event = Event::where('kind', 'instance.revoked')->sole();
    expect($instance->fresh()->status)->toBe(Instance::STATUS_REVOKED)
        ->and(Instance::findByToken($plain))->toBeNull()
        ->and(LicenceActivation::where('instance_uuid', $instance->uuid)->whereNull('deactivated_at')->count())->toBe(0)
        // Another instance's seat is untouched.
        ->and(LicenceActivation::where('instance_uuid', $other->uuid)->whereNull('deactivated_at')->count())->toBe(1)
        ->and($event->subject_uuid)->toBe($instance->uuid)
        ->and($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['reason' => 'Token leaked', 'seats_released' => 1]);

    $this->flushHeaders();
    $this->withToken($plain)->getJson('/v1/instances/me')->assertStatus(401);
});

it('reinstates a revoked instance with the token it had', function () {
    [, $instance] = clientOrganization();
    $plain = $instance->issueToken();
    $instance->forceFill(['status' => Instance::STATUS_REVOKED])->save();
    actingInAdminConsole();
    $url = "/v1/admin/instances/{$instance->public_id}/reinstate";

    $this->postJson($url)->assertStatus(422);
    $this->postJson($url, ['reason' => 'Revoked the wrong one'])->assertOk()->assertJsonPath('status', Instance::STATUS_ACTIVE);
    $this->postJson($url, ['reason' => 'Revoked the wrong one'])->assertStatus(409)->assertExactJson(['errors' => ['This instance is not revoked.']]);

    expect(Instance::findByToken($plain)?->uuid)->toBe($instance->uuid)
        ->and(Event::where('kind', 'instance.reinstated')->sole()->payload)->toBe(['reason' => 'Revoked the wrong one']);
});

it('refuses to revoke the Fleetbase Cloud instance, a removed instance and an unknown one', function () {
    $cloud = cloudPlatformInstance();
    $removed = Instance::factory()->create();
    $removed->delete();
    actingInAdminConsole();

    $this->postJson("/v1/admin/instances/{$cloud->public_id}/revoke", ['reason' => 'Token leaked', 'confirm' => $cloud->public_id])
        ->assertStatus(409)
        ->assertExactJson(['errors' => ['The Fleetbase Cloud instance serves every cloud company and cannot be revoked here.']]);
    $this->postJson("/v1/admin/instances/{$removed->public_id}/revoke", ['reason' => 'Token leaked', 'confirm' => $removed->public_id])->assertStatus(409);
    $this->postJson("/v1/admin/instances/{$removed->public_id}/reinstate", ['reason' => 'Bring it back'])->assertStatus(409);
    $this->postJson('/v1/admin/instances/inst_missing/revoke', ['reason' => 'Token leaked', 'confirm' => 'inst_missing'])->assertStatus(404);

    expect($cloud->fresh()->status)->toBe(Instance::STATUS_ACTIVE)
        ->and(Event::whereIn('kind', ['instance.revoked', 'instance.reinstated'])->count())->toBe(0);
});

it('does not act when the audit event cannot be recorded', function () {
    [, $instance] = clientOrganization();
    $acme = Organization::factory()->create(['slug' => 'acme']);
    $token = Token::issue(Account::factory()->create(), 'CI', [Token::SCOPE_READ]);
    actingInAdminConsole();

    // The log refuses every new event.
    Event::creating(fn () => throw new RuntimeException('The audit log is down.'));

    $this->postJson("/v1/admin/instances/{$instance->public_id}/revoke", ['reason' => 'Token leaked', 'confirm' => $instance->public_id])->assertStatus(500);
    $this->postJson('/v1/admin/organizations/acme/verify')->assertStatus(500);
    $this->postJson("/v1/admin/tokens/{$token->public_id}/revoke", ['reason' => 'Token leaked'])->assertStatus(500);

    expect($instance->fresh()->status)->toBe(Instance::STATUS_ACTIVE)
        ->and($acme->fresh()->isVerified())->toBeFalse()
        ->and($token->fresh()->isRevoked())->toBeFalse()
        ->and(DB::table('events')->whereIn('kind', ['instance.revoked', 'organization.verified', 'token.revoked_by_staff'])->count())->toBe(0);

    Event::flushEventListeners();
});

it('takes the admin console’s writes only from the website session of a staff member', function () {
    [, $instance] = clientOrganization();
    $acme = Organization::factory()->verified()->create(['slug' => 'acme']);
    $token = Token::issue(Account::factory()->create(), 'CI', [Token::SCOPE_READ]);

    assertAdminConsoleOnly([
        "/v1/admin/instances/{$instance->public_id}/revoke" => ['reason' => 'Token leaked', 'confirm' => $instance->public_id],
        "/v1/admin/instances/{$instance->public_id}/reinstate" => ['reason' => 'Bring it back'],
        '/v1/admin/organizations/acme/unverify' => ['reason' => 'Sold to another company'],
        '/v1/admin/organizations/acme/verify' => [],
        "/v1/admin/tokens/{$token->public_id}/revoke" => ['reason' => 'Token leaked'],
    ]);

    expect($instance->fresh()->status)->toBe(Instance::STATUS_ACTIVE)
        ->and($acme->fresh()->isVerified())->toBeTrue()
        ->and($token->fresh()->isRevoked())->toBeFalse();
});

it('refuses a website write without the CSRF token', function () {
    $acme = Organization::factory()->create(['slug' => 'acme']);
    actingInAdminConsole();

    $this->withHeader('X-CSRF-TOKEN', 'wrong')->postJson('/v1/admin/organizations/acme/verify')->assertStatus(419);
    expect($acme->fresh()->isVerified())->toBeFalse();
});

it('suspends an account: it is signed out, cannot sign in and its tokens stop working', function () {
    $dana = Account::factory()->create(['email' => 'dana@acme.test', 'password' => 'password']);
    $acme = Organization::factory()->create();
    $dana->organizations()->attach($acme->uuid, ['role' => 'owner']);
    $listing = Extension::factory()->published()->for($acme)->create();
    $personal = Token::issue($dana, 'CI', [Token::SCOPE_READ]);
    $session = Token::issue($dana, 'Website', [Token::SCOPE_ALL], null, null, Token::PREFIX_SESSION);
    $staff = actingInAdminConsole();
    $url = "/v1/admin/accounts/{$dana->public_id}/suspend";

    // A reason and the account's id, typed.
    $this->postJson($url)->assertStatus(422)->assertJsonValidationErrors(['reason', 'confirm'], 'fields');
    $this->postJson($url, ['reason' => 'Chargeback fraud', 'confirm' => $staff->public_id])->assertStatus(422)->assertJsonPath('fields.confirm.0', 'Type the account id to confirm.');
    expect($dana->fresh()->status)->toBe(Account::STATUS_ACTIVE);

    $this->postJson($url, ['reason' => 'Chargeback fraud', 'confirm' => $dana->public_id])
        ->assertOk()
        ->assertExactJson(['id' => $dana->public_id, 'status' => Account::STATUS_SUSPENDED, 'sessions_revoked' => 1]);
    $this->postJson($url, ['reason' => 'Chargeback fraud', 'confirm' => $dana->public_id])->assertStatus(409)->assertExactJson(['errors' => ['This account is already suspended.']]);

    $dana->refresh();
    $event = Event::where('kind', 'account.suspended')->sole();
    expect($dana->status)->toBe(Account::STATUS_SUSPENDED)
        ->and($dana->meta['suspension'])->toMatchArray(['reason' => 'Chargeback fraud', 'by' => $staff->public_id, 'previous_status' => Account::STATUS_ACTIVE])
        ->and($session->fresh()->isRevoked())->toBeTrue()
        // The personal token is kept: it is refused while the account is suspended.
        ->and($personal->fresh()->isRevoked())->toBeFalse()
        ->and($event->subject_uuid)->toBe($dana->uuid)
        ->and($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['reason' => 'Chargeback fraud', 'sessions_revoked' => 1])
        // Its organization and listing are untouched.
        ->and($listing->fresh()->status)->toBe(Extension::STATUS_PUBLISHED)
        ->and($acme->fresh()->trashed())->toBeFalse();

    // The account's page says why.
    $this->getJson('/v1/admin/accounts/'.$dana->public_id)
        ->assertOk()
        ->assertJsonPath('status', Account::STATUS_SUSPENDED)
        ->assertJsonPath('suspension.reason', 'Chargeback fraud')
        ->assertJsonPath('suspension.by', $staff->public_id);

    $this->flushHeaders();
    $this->withCredentials = false;
    $this->withToken($personal->plainTextToken)->getJson('/v1/account')->assertStatus(401);
    $this->flushHeaders();
    $this->postJson('/v1/auth/login', ['email' => 'dana@acme.test', 'password' => 'password'])->assertStatus(403);
});

it('lifts a suspension: the account gets its status back and its tokens work again', function () {
    $dana = Account::factory()->create();
    $pending = Account::factory()->create(['status' => Account::STATUS_PENDING_VERIFICATION, 'email_verified_at' => null]);
    $legacy = Account::factory()->create(['status' => Account::STATUS_SUSPENDED]);
    $personal = Token::issue($dana, 'CI', [Token::SCOPE_READ]);
    $staff = actingInAdminConsole();

    foreach ([$dana, $pending] as $account) {
        $this->postJson("/v1/admin/accounts/{$account->public_id}/suspend", ['reason' => 'Chargeback fraud', 'confirm' => $account->public_id])->assertOk();
    }

    $this->postJson("/v1/admin/accounts/{$dana->public_id}/unsuspend")->assertStatus(422);
    $this->postJson("/v1/admin/accounts/{$dana->public_id}/unsuspend", ['reason' => 'Bank confirmed the payment'])
        ->assertOk()
        ->assertExactJson(['id' => $dana->public_id, 'status' => Account::STATUS_ACTIVE, 'sessions_revoked' => 0]);
    $this->postJson("/v1/admin/accounts/{$dana->public_id}/unsuspend", ['reason' => 'Bank confirmed the payment'])->assertStatus(409)->assertExactJson(['errors' => ['This account is not suspended.']]);

    // An account that had not verified its email goes back to waiting for that; one suspended
    // before suspensions kept the earlier status goes by whether its email is verified.
    $this->postJson("/v1/admin/accounts/{$pending->public_id}/unsuspend", ['reason' => 'Mistaken identity'])->assertOk()->assertJsonPath('status', Account::STATUS_PENDING_VERIFICATION);
    $this->postJson("/v1/admin/accounts/{$legacy->public_id}/unsuspend", ['reason' => 'Old suspension'])->assertOk()->assertJsonPath('status', Account::STATUS_ACTIVE);

    $event = Event::where('kind', 'account.unsuspended')->orderBy('id')->first();
    expect($dana->fresh()->status)->toBe(Account::STATUS_ACTIVE)
        ->and($dana->fresh()->meta['suspension'] ?? null)->toBeNull()
        ->and($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['reason' => 'Bank confirmed the payment', 'status' => Account::STATUS_ACTIVE]);

    $this->getJson('/v1/admin/accounts/'.$dana->public_id)->assertOk()->assertJsonPath('suspension', null);

    $this->flushHeaders();
    $this->withCredentials = false;
    $this->withToken($personal->plainTextToken)->getJson('/v1/account')->assertOk();
});

it('refuses to suspend yourself, a staff account, a removed account and an unknown one', function () {
    $staff = actingInAdminConsole();
    $colleague = staffAccount();
    $removed = Account::factory()->create();
    $removed->delete();
    $body = fn (Account $account) => ['reason' => 'Chargeback fraud', 'confirm' => $account->public_id];

    $this->postJson("/v1/admin/accounts/{$staff->public_id}/suspend", $body($staff))->assertStatus(409)->assertExactJson(['errors' => ['You cannot suspend your own account.']]);
    $this->postJson("/v1/admin/accounts/{$colleague->public_id}/suspend", $body($colleague))->assertStatus(409)->assertExactJson(['errors' => ['A staff account cannot be suspended here: remove it from the staff organization first.']]);
    $this->postJson("/v1/admin/accounts/{$removed->public_id}/suspend", $body($removed))->assertStatus(409)->assertExactJson(['errors' => ['This account was removed.']]);
    $this->postJson('/v1/admin/accounts/acct_missing/suspend', ['reason' => 'Chargeback fraud', 'confirm' => 'acct_missing'])->assertStatus(404);

    expect($staff->fresh()->status)->toBe(Account::STATUS_ACTIVE)
        ->and($colleague->fresh()->status)->toBe(Account::STATUS_ACTIVE)
        ->and(Event::where('kind', 'account.suspended')->count())->toBe(0);
});

it('does not suspend when the audit event cannot be recorded, and only from the website session', function () {
    $dana = Account::factory()->create();
    $session = Token::issue($dana, 'Website', [Token::SCOPE_ALL], null, null, Token::PREFIX_SESSION);
    $suspended = Account::factory()->create(['status' => Account::STATUS_SUSPENDED]);

    assertAdminConsoleOnly([
        "/v1/admin/accounts/{$dana->public_id}/suspend" => ['reason' => 'Chargeback fraud', 'confirm' => $dana->public_id],
        "/v1/admin/accounts/{$suspended->public_id}/unsuspend" => ['reason' => 'Mistaken identity'],
    ]);

    actingInAdminConsole();
    Event::creating(fn () => throw new RuntimeException('The audit log is down.'));
    $this->postJson("/v1/admin/accounts/{$dana->public_id}/suspend", ['reason' => 'Chargeback fraud', 'confirm' => $dana->public_id])->assertStatus(500);
    $this->postJson("/v1/admin/accounts/{$suspended->public_id}/unsuspend", ['reason' => 'Mistaken identity'])->assertStatus(500);
    Event::flushEventListeners();

    expect($dana->fresh()->status)->toBe(Account::STATUS_ACTIVE)
        ->and($dana->fresh()->meta['suspension'] ?? null)->toBeNull()
        ->and($session->fresh()->isRevoked())->toBeFalse()
        ->and($suspended->fresh()->status)->toBe(Account::STATUS_SUSPENDED);
});
