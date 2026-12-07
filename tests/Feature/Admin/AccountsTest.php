<?php

use App\Http\Controllers\Admin\AccountController;
use App\Models\Account;
use App\Models\Event;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Token;

it('lists accounts newest first with the email address masked', function () {
    $staff = actingAsAdmin();
    $dana = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana', 'email' => 'dana.owner@acme.test', 'created_at' => now()->addMinute(), 'last_login_at' => now()->subHour()]);
    $dana->organizations()->attach(Organization::factory()->create()->uuid, ['role' => Membership::ROLE_OWNER]);
    $dana->organizations()->attach(Organization::factory()->personal()->create()->uuid, ['role' => Membership::ROLE_OWNER]);

    $response = $this->getJson('/v1/admin/accounts')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $dana->public_id);
    $rows = collect($response->json('data'))->keyBy('id');

    expect($rows[$dana->public_id])->toMatchArray([
        'name' => 'Dana Owner', 'username' => 'dana', 'email' => 'd•••@a•••.test', 'email_verified' => true,
        'status' => Account::STATUS_ACTIVE, 'is_staff' => false, 'organizations_count' => 2,
    ])
        ->and($rows[$staff->public_id]['is_staff'])->toBeTrue()
        ->and(array_keys($rows[$dana->public_id]))->toBe(['id', 'name', 'username', 'email', 'email_verified', 'status', 'is_staff', 'organizations_count', 'last_login_at', 'created_at'])
        ->and($response->getContent())->not->toContain('dana.owner@acme.test')->not->toContain($staff->email);
});

it('filters accounts by search, status and staff, and never matches on the email address', function () {
    $staff = actingAsAdmin();
    $dana = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana', 'email' => 'dana@acme.test', 'github_login' => 'dana-gh']);
    $pending = Account::factory()->create(['name' => 'Sam New', 'username' => 'sam_new', 'status' => Account::STATUS_PENDING_VERIFICATION, 'email_verified_at' => null]);
    $suspended = Account::factory()->create(['name' => 'Rae Blocked', 'status' => Account::STATUS_SUSPENDED]);
    $removed = Account::factory()->create(['name' => 'Gone Person']);
    $removed->delete();

    $ids = fn (string $query) => collect($this->getJson('/v1/admin/accounts?'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    $sorted = fn (Account ...$accounts) => collect($accounts)->pluck('public_id')->sort()->values()->all();

    expect($ids('q=dana'))->toBe($sorted($dana))
        ->and($ids('q=dana-gh'))->toBe($sorted($dana))
        ->and($ids('q='.$dana->public_id))->toBe($sorted($dana))
        ->and($ids('q=sam_new'))->toBe($sorted($pending))
        ->and($ids('q=sam.new'))->toBe([])
        // The email address is not searched: not the whole of it, not a part of it.
        ->and($ids('q=dana@acme.test'))->toBe([])
        ->and($ids('q=acme.test'))->toBe([])
        ->and($ids('status=pending_verification'))->toBe($sorted($pending))
        ->and($ids('status=suspended'))->toBe($sorted($suspended))
        ->and($ids('status=removed'))->toBe($sorted($removed))
        ->and($ids('status=active'))->toBe($sorted($dana, $staff))
        ->and($ids('staff=1'))->toBe($sorted($staff));

    expect($this->getJson('/v1/admin/accounts?status=removed')->json('data.0.status'))->toBe('removed');

    $this->getJson('/v1/admin/accounts?status=asleep')->assertStatus(422);
    $this->getJson('/v1/admin/accounts?per_page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 3);
});

it('finds the account behind an exact email address', function () {
    actingAsAdmin();
    $dana = Account::factory()->create(['email' => 'dana@acme.test']);
    $events = Event::count();

    $this->postJson('/v1/admin/accounts/lookup', ['email' => ' Dana@Acme.test '])->assertOk()->assertExactJson(['id' => $dana->public_id]);
    $this->postJson('/v1/admin/accounts/lookup', ['email' => 'dana@acme'])->assertStatus(404)->assertExactJson(['errors' => ['No account has this email address.']]);
    $this->postJson('/v1/admin/accounts/lookup', ['email' => 'dana'])->assertStatus(422);
    $this->postJson('/v1/admin/accounts/lookup', [])->assertStatus(422);
    // The address is not accepted in the URL.
    $this->getJson('/v1/admin/accounts/lookup?email=dana@acme.test')->assertStatus(404);

    expect(Event::count())->toBe($events);
});

it('shows one account with its email address, organizations, masked tokens and history', function () {
    $acme = Organization::factory()->create(['name' => 'Acme Logistics', 'slug' => 'acme']);
    $dana = Account::factory()->create(['name' => 'Dana Owner', 'username' => 'dana', 'email' => 'dana@acme.test', 'github_login' => 'dana-gh', 'last_login_ip' => '203.0.113.9', 'last_login_at' => now()->subHour()]);
    $dana->organizations()->attach($acme->uuid, ['role' => Membership::ROLE_OWNER]);
    $token = Token::issue($dana, 'CI', [Token::SCOPE_PUBLISH], now()->addDays(30), $acme->uuid);
    $revoked = Token::issue($dana, 'Old laptop', [Token::SCOPE_READ])->revoke();
    $session = Token::issue($dana, 'Website', [Token::SCOPE_ALL], null, null, Token::PREFIX_SESSION);
    Event::record('account.login_failed', $dana, null, ['email' => 'dana@acme.test'], '198.51.100.7');
    Event::record('token.created', $token, $dana, ['scopes' => $token->scopes]);

    $staff = actingAsAdmin();

    $response = $this->getJson('/v1/admin/accounts/'.$dana->public_id)
        ->assertOk()
        ->assertJsonPath('id', $dana->public_id)
        ->assertJsonPath('email', 'dana@acme.test')
        ->assertJsonPath('status', Account::STATUS_ACTIVE)
        ->assertJsonPath('is_staff', false)
        ->assertJsonPath('github_login', 'dana-gh')
        ->assertJsonPath('last_login_ip', '203.0.113.9')
        ->assertJsonPath('suspension', null)
        ->assertJsonPath('organizations', [['id' => $acme->public_id, 'slug' => 'acme', 'name' => 'Acme Logistics', 'is_personal' => false, 'is_staff' => false, 'role' => Membership::ROLE_OWNER, 'joined_at' => $dana->memberships()->first()->created_at->toJSON()]])
        ->assertJsonCount(3, 'tokens')
        ->assertJsonPath('tokens.0.id', $session->public_id)
        ->assertJsonPath('tokens.0.kind', 'session')
        ->assertJsonPath('tokens.1.id', $token->public_id)
        ->assertJsonPath('tokens.1.name', 'CI')
        ->assertJsonPath('tokens.1.masked', $token->masked)
        ->assertJsonPath('tokens.1.kind', 'personal')
        ->assertJsonPath('tokens.1.scopes', [Token::SCOPE_PUBLISH])
        ->assertJsonPath('tokens.1.organization.slug', 'acme')
        ->assertJsonPath('tokens.1.status', 'active')
        // Revoked tokens come last.
        ->assertJsonPath('tokens.2.id', $revoked->public_id)
        ->assertJsonPath('tokens.2.status', 'revoked');

    // What happened to the account and what it did, newest first; this view is among them.
    expect(collect($response->json('events'))->pluck('kind')->all())->toEqualCanonicalizing(['admin.account_viewed', 'token.created', 'account.login_failed'])
        ->and(collect($response->json('events'))->firstWhere('kind', 'admin.account_viewed')['actor']['id'])->toBe($staff->public_id)
        ->and(array_keys($response->json('events.0')))->toBe(['id', 'kind', 'actor', 'created_at'])
        // Never a token, a hash, the password or an address from an event.
        ->and($response->getContent())
        ->not->toContain($token->plainTextToken)
        ->not->toContain($token->token_hash)
        ->not->toContain($dana->password)
        ->not->toContain('198.51.100.7');

    $this->getJson('/v1/admin/accounts/acct_missing')->assertStatus(404)->assertExactJson(['errors' => ['Account not found.']]);
});

it('records who opened an account, once in a while', function () {
    $dana = Account::factory()->create();
    $staff = actingAsAdmin();
    $views = fn () => Event::where('kind', 'admin.account_viewed')->get();

    $this->getJson('/v1/admin/accounts/'.$dana->public_id)->assertOk();
    $this->getJson('/v1/admin/accounts/'.$dana->public_id)->assertOk();

    expect($views())->toHaveCount(1)
        ->and($views()->first()->subject_uuid)->toBe($dana->uuid)
        ->and($views()->first()->actor_uuid)->toBe($staff->uuid)
        ->and($views()->first()->payload)->toBe([]);

    // Another account, and the same one after the window, are recorded again.
    $this->getJson('/v1/admin/accounts/'.$staff->public_id)->assertOk();
    $this->travel(AccountController::VIEW_WINDOW_MINUTES + 1)->minutes();
    $this->getJson('/v1/admin/accounts/'.$dana->public_id)->assertOk();
    expect($views())->toHaveCount(3);

    // The list and a miss record nothing.
    $this->getJson('/v1/admin/accounts')->assertOk();
    $this->getJson('/v1/admin/accounts/acct_missing')->assertStatus(404);
    expect($views())->toHaveCount(3);
});

it('shows a removed account as removed', function () {
    $gone = Account::factory()->create();
    $gone->delete();
    actingAsAdmin();

    $this->getJson('/v1/admin/accounts/'.$gone->public_id)->assertOk()->assertJsonPath('status', 'removed')->assertJsonPath('removed_at', fn ($at) => $at !== null);
});

it('keeps accounts from everyone but staff with the admin scope', function () {
    $account = Account::factory()->create();

    assertAdminOnly(['/v1/admin/accounts', '/v1/admin/accounts/'.$account->public_id]);

    // The lookup too.
    $this->postJson('/v1/admin/accounts/lookup', ['email' => $account->email])->assertStatus(401);
    [$publisher] = publisher();
    actingAsAccount($publisher, [Token::SCOPE_ALL]);
    $this->postJson('/v1/admin/accounts/lookup', ['email' => $account->email])->assertStatus(403);

    expect(Event::where('kind', 'admin.account_viewed')->count())->toBe(0);
});
