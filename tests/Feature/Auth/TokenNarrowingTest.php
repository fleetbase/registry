<?php

use App\Models\Account;
use App\Models\Organization;
use App\Models\Token;

/*
 * A personal token is never worth more than its scopes: it cannot create a wider token, and the
 * account and organization routes check scopes too.
 */

it('refuses to create a token with scopes the calling token does not hold', function () {
    $account = Account::factory()->create();
    actingAsAccount($account, ['publish']);

    $this->postJson('/v1/account/tokens', ['name' => 'x', 'scopes' => ['*']])
        ->assertStatus(403)
        ->assertJsonPath('errors.0', "This token cannot create a token with '*': a token can only pass on scopes it holds. Create it on the website instead.");

    $this->postJson('/v1/account/tokens', ['name' => 'x', 'scopes' => ['publish', 'review', 'admin']])
        ->assertStatus(403);

    expect(Token::query()->where('name', 'x')->exists())->toBeFalse();
});

it('creates a token with a subset of the calling token, pinned, capped and linked to it', function () {
    $account = Account::factory()->create();
    $organization = Organization::factory()->create();
    $account->organizations()->attach($organization->uuid, ['role' => 'publisher']);

    $parent = Token::issue($account, 'ci', ['publish', 'read'], now()->addDays(10), $organization->uuid);
    $this->withHeader('Authorization', 'Bearer '.$parent->plainTextToken);

    $response = $this->postJson('/v1/account/tokens', ['name' => 'child', 'scopes' => ['publish'], 'expires_in_days' => 300])
        ->assertCreated()
        ->assertJsonPath('token_details.scopes', ['publish'])
        ->assertJsonPath('token_details.organization', $organization->public_id);

    $child = Token::findActive($response->json('token'));
    expect($child->parent_uuid)->toBe($parent->uuid);
    expect($child->organization_uuid)->toBe($organization->uuid);
    expect($child->expires_at->lessThanOrEqualTo($parent->expires_at))->toBeTrue();

    $other = Organization::factory()->create();
    $account->organizations()->attach($other->uuid, ['role' => 'owner']);
    $this->postJson('/v1/account/tokens', ['name' => 'elsewhere', 'scopes' => ['publish'], 'organization' => $other->slug])
        ->assertStatus(403);
});

it('lets a token with every scope create any token, and the website session too', function () {
    $account = Account::factory()->create();
    actingAsAccount($account, ['*']);
    $this->postJson('/v1/account/tokens', ['name' => 'staff', 'scopes' => ['review', 'publish']])->assertCreated();

    $this->withHeaders(['Authorization' => '']);
    $cookies = websiteSignIn($account);
    $created = websiteRequest('POST', '/v1/account/tokens', $cookies, ['name' => 'from the website', 'scopes' => ['*']])->assertCreated();
    expect(Token::findActive($created->json('token'))->parent_uuid)->toBeNull();

    websiteRequest('PATCH', '/v1/account', $cookies, ['name' => 'Changed on the website'])->assertOk();
});

it('revokes the tokens a token created when it is revoked', function () {
    $account = Account::factory()->create();
    $parent = Token::issue($account, 'parent', ['publish']);
    $child = Token::issue($account, 'child', ['publish'], null, null, Token::PREFIX_PERSONAL, ['parent_uuid' => $parent->uuid]);
    $grandchild = Token::issue($account, 'grandchild', ['publish'], null, null, Token::PREFIX_PERSONAL, ['parent_uuid' => $child->uuid]);
    $sibling = Token::issue($account, 'sibling', ['publish']);

    $parent->revoke();

    expect($child->fresh()->isRevoked())->toBeTrue();
    expect($grandchild->fresh()->isRevoked())->toBeTrue();
    expect($sibling->fresh()->isRevoked())->toBeFalse();
});

it('lets a narrow token revoke only itself and the tokens it created', function () {
    $account = Account::factory()->create();
    $caller = Token::issue($account, 'ci', ['publish']);
    $child = Token::issue($account, 'child', ['publish'], null, null, Token::PREFIX_PERSONAL, ['parent_uuid' => $caller->uuid]);
    $other = Token::issue($account, 'laptop', ['*']);

    $this->withHeader('Authorization', 'Bearer '.$caller->plainTextToken);

    $this->deleteJson('/v1/account/tokens/'.$other->public_id)->assertStatus(403);
    expect($other->fresh()->isRevoked())->toBeFalse();

    $this->deleteJson('/v1/account/tokens/'.$child->public_id)->assertOk();
    expect($child->fresh()->isRevoked())->toBeTrue();

    $this->deleteJson('/v1/account/tokens/'.$caller->public_id)->assertOk();
    expect($caller->fresh()->isRevoked())->toBeTrue();
});

it('keeps the account and organization routes to the scopes they need', function () {
    $account = Account::factory()->create();
    $organization = Organization::factory()->create();
    $account->organizations()->attach($organization->uuid, ['role' => 'owner']);
    $slug = $organization->slug;

    actingAsAccount($account, ['publish']);

    // Who am I and which tokens do I have: any token (flb login and flb whoami).
    $this->getJson('/v1/account')->assertOk();
    $this->getJson('/v1/account/tokens')->assertOk();

    $this->patchJson('/v1/account', ['name' => 'Changed'])->assertStatus(403)
        ->assertJsonPath('errors.0', "This needs a token with every scope ('*'), or the website.");
    $this->postJson('/v1/account/password', [])->assertStatus(403);
    $this->deleteJson('/v1/account/github')->assertStatus(403);
    $this->deleteJson('/v1/account/fleetbase')->assertStatus(403);
    $this->postJson('/v1/organizations', ['name' => 'New org'])->assertStatus(403);
    $this->patchJson("/v1/organizations/{$slug}", ['name' => 'Renamed'])->assertStatus(403);
    $this->postJson("/v1/organizations/{$slug}/members", ['email' => 'someone@example.test', 'role' => 'admin'])->assertStatus(403);
    $this->getJson("/v1/organizations/{$slug}/stripe")->assertStatus(403);
    $this->postJson("/v1/organizations/{$slug}/stripe/account")->assertStatus(403);
    $this->getJson("/v1/organizations/{$slug}/payouts")->assertStatus(403);
    $this->getJson("/v1/organizations/{$slug}/billing/purchases")->assertStatus(403);
    $this->getJson('/v1/organizations')->assertStatus(403);
    $this->getJson("/v1/organizations/{$slug}/stats")->assertStatus(403);
    $this->postJson('/v1/purchases/checkout', [])->assertStatus(403);

    actingAsAccount($account, ['read']);
    $this->getJson('/v1/organizations')->assertOk();
    $this->getJson("/v1/organizations/{$slug}")->assertOk();
    $this->patchJson("/v1/organizations/{$slug}", ['name' => 'Renamed'])->assertStatus(403);

    actingAsAccount($account, ['*']);
    $this->patchJson("/v1/organizations/{$slug}", ['name' => 'Renamed'])->assertOk();
});
