<?php

use App\Access\Grants;
use App\Actions\ActivateLicence;
use App\Actions\TransferExtension;
use App\Mail\ExtensionTransferMail;
use App\Models\Account;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Extension;
use App\Models\ExtensionPackage;
use App\Models\ExtensionTransfer;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\LicenceActivation;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Release;
use App\Models\Subscription;
use App\Models\Token;
use App\Models\TrustedPublisher;
use App\Releases\PackageNamespaces;
use App\Releases\ReleasePipeline;
use App\Releases\ReviewPolicy;
use App\TrustedPublishing\TokenExchange;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
 * Transferring a listing to another organization: the two-step offer and accept, who may do
 * each step, what cannot be transferred, and what follows the change of owner (namespaces,
 * licences, trusted publishers, review).
 */

function transferMember(Organization $organization, string $role = Membership::ROLE_OWNER): Account
{
    $account = Account::factory()->create();
    $account->organizations()->attach($organization->uuid, ['role' => $role]);

    return $account;
}

function offerTransfer(Account $account, Extension $extension, Organization $to, array $body = []): TestResponse
{
    actingAsAccount($account, [Token::SCOPE_PUBLISH]);

    return test()->postJson("/v1/publisher/extensions/{$extension->slug}/transfer", ['organization' => $to->slug] + $body);
}

function acceptTransfer(Account $account, string $id, array $body = []): TestResponse
{
    actingAsAccount($account, [Token::SCOPE_PUBLISH]);

    return test()->postJson("/v1/publisher/transfers/{$id}/accept", $body);
}

/** Offer and accept in one go, through the action. */
function completeTransfer(Extension $extension, Organization $to, Account $offerer, Account $accepter, array $options = [], bool $keepPublishers = false): ExtensionTransfer
{
    $action = app(TransferExtension::class);

    return $action->accept($action->offer($extension->fresh(), $to, $offerer, $options), $accepter, $keepPublishers);
}

beforeEach(function () {
    Mail::fake();
    $this->extension = privateExtension();
    $this->publisher = $this->extension->organization;
    $this->owner = transferMember($this->publisher);
    [$this->client, $this->instance, $this->clientOwner] = clientOrganization();
});

// ---------------------------------------------------------------------------
// Offer and accept
// ---------------------------------------------------------------------------

it('moves a listing once its owner offers it and the receiving organization accepts', function () {
    $identity = [$this->extension->public_id, $this->extension->slug];
    $releases = $this->extension->releases()->pluck('uuid')->all();

    $offer = offerTransfer($this->owner, $this->extension, $this->client, ['note' => 'Yours now'])->assertCreated()
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('direction', 'outgoing')
        ->assertJsonPath('can_cancel', true)
        ->assertJsonPath('can_accept', false)
        ->assertJsonPath('from.slug', $this->publisher->slug)
        ->assertJsonPath('to.slug', $this->client->slug)
        ->assertJsonPath('note', 'Yours now')
        ->json();

    // An offer moves nothing.
    expect($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid);
    Mail::assertQueued(ExtensionTransferMail::class, fn ($mail) => $mail->event === ExtensionTransferMail::OFFERED && $mail->hasTo($this->clientOwner->email));
    Mail::assertNotQueued(ExtensionTransferMail::class, fn ($mail) => $mail->hasTo($this->owner->email));

    actingAsAccount($this->clientOwner, [Token::SCOPE_PUBLISH]);
    $this->getJson('/v1/publisher/transfers')->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.id', $offer['id'])
        ->assertJsonPath('0.direction', 'incoming')
        ->assertJsonPath('0.can_accept', true)
        ->assertJsonPath('0.extension.slug', 'client-secret');

    acceptTransfer($this->clientOwner, $offer['id'])->assertOk()
        ->assertJsonPath('status', 'accepted')
        ->assertJsonPath('can_accept', false);

    $moved = $this->extension->fresh();
    expect($moved->organization_uuid)->toBe($this->client->uuid)
        ->and([$moved->public_id, $moved->slug])->toBe($identity)
        ->and($moved->releases()->pluck('uuid')->all())->toBe($releases);

    $this->getJson('/v1/publisher/extensions/client-secret')->assertOk()->assertJsonPath('organization.slug', $this->client->slug);
    $this->getJson('/v1/publisher/transfers')->assertOk()->assertJsonCount(0);

    actingAsAccount($this->owner, [Token::SCOPE_PUBLISH]);
    $this->getJson('/v1/publisher/extensions/client-secret')->assertNotFound();

    $events = Event::query()->where('subject_uuid', $moved->uuid)->pluck('payload', 'kind');
    expect($events->keys()->all())->toContain('extension.transfer_offered', 'extension.transferred')
        ->and($events['extension.transferred'])->toMatchArray(['transfer' => $offer['id'], 'from' => $this->publisher->public_id, 'to' => $this->client->public_id, 'immediate' => false]);

    foreach ([$this->owner, $this->clientOwner] as $account) {
        Mail::assertQueued(ExtensionTransferMail::class, fn ($mail) => $mail->event === ExtensionTransferMail::COMPLETED && $mail->hasTo($account->email));
    }
});

it('keeps packages installable for the new owner and for organizations that already had access', function () {
    [$third, $thirdInstance] = clientOrganization('Third Party');
    accessGrant($this->extension, $third);

    completeTransfer($this->extension, $this->client, $this->owner, $this->clientOwner);

    foreach (PRIVATE_ROUTES as $route) {
        $this->get($route, instanceHeaders($this->instance))->assertOk();
        $this->get($route, instanceHeaders($thirdInstance))->assertOk();
    }
    expect(ExtensionPackage::resolve(ExtensionPackage::KIND_NPM, '@client/secret-engine')?->extension_uuid)->toBe($this->extension->uuid);
});

it('shows the open offer and past changes of owner on the listing', function () {
    $offer = offerTransfer($this->owner, $this->extension, $this->client)->assertCreated()->json();

    $this->getJson('/v1/publisher/extensions/client-secret/transfers')->assertOk()
        ->assertJsonPath('pending.id', $offer['id'])
        ->assertJsonPath('can_manage', true)
        ->assertJsonPath('blockers', [])
        ->assertJsonPath('history', []);

    // A publisher sees the history, not the offer.
    actingAsAccount(transferMember($this->publisher, Membership::ROLE_PUBLISHER), [Token::SCOPE_PUBLISH]);
    $this->getJson('/v1/publisher/extensions/client-secret/transfers')->assertOk()->assertJsonPath('pending', null)->assertJsonPath('can_manage', false);

    acceptTransfer($this->clientOwner, $offer['id'])->assertOk();
    $this->getJson('/v1/publisher/extensions/client-secret/transfers')->assertOk()
        ->assertJsonPath('pending', null)
        ->assertJsonPath('history.0.id', $offer['id'])
        ->assertJsonPath('history.0.from.slug', $this->publisher->slug)
        ->assertJsonPath('history.0.to.slug', $this->client->slug);
});

// ---------------------------------------------------------------------------
// Who may do what
// ---------------------------------------------------------------------------

it('lets only owners and admins of the owning organization offer and cancel', function () {
    offerTransfer(transferMember($this->publisher, Membership::ROLE_PUBLISHER), $this->extension, $this->client)->assertForbidden();
    offerTransfer($this->clientOwner, $this->extension, $this->client)->assertNotFound();
    expect(ExtensionTransfer::count())->toBe(0);

    offerTransfer(transferMember($this->publisher, Membership::ROLE_ADMIN), $this->extension, $this->client)->assertCreated();

    actingAsAccount(transferMember($this->publisher, Membership::ROLE_PUBLISHER), [Token::SCOPE_PUBLISH]);
    $this->deleteJson('/v1/publisher/extensions/client-secret/transfer')->assertForbidden();

    actingAsAccount($this->owner, [Token::SCOPE_PUBLISH]);
    $this->deleteJson('/v1/publisher/extensions/client-secret/transfer')->assertOk()->assertJsonPath('status', 'cancelled');
    $this->deleteJson('/v1/publisher/extensions/client-secret/transfer')->assertNotFound();
    expect(Event::query()->where('kind', 'extension.transfer_cancelled')->count())->toBe(1);
});

it('lets only owners and admins of the receiving organization accept or decline', function () {
    $id = offerTransfer($this->owner, $this->extension, $this->client)->assertCreated()->json('id');

    // The offering side cannot answer its own offer; other accounts do not see it.
    acceptTransfer($this->owner, $id)->assertForbidden();
    acceptTransfer(transferMember($this->client, Membership::ROLE_PUBLISHER), $id)->assertNotFound();
    acceptTransfer(Account::factory()->create(), $id)->assertNotFound();
    expect($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid);

    actingAsAccount(transferMember($this->client, Membership::ROLE_ADMIN), [Token::SCOPE_PUBLISH]);
    $this->postJson("/v1/publisher/transfers/{$id}/decline", ['reason' => 'Not ours'])->assertOk()->assertJsonPath('status', 'declined');

    acceptTransfer($this->clientOwner, $id)->assertConflict();
    expect($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid)
        ->and(Event::query()->where('kind', 'extension.transfer_declined')->value('payload'))->toMatchArray(['reason' => 'Not ours']);
});

it('refuses a trusted publishing token and a token without the publish scope', function () {
    $trusted = Token::issue($this->owner, 'ci', [Token::SCOPE_PUBLISH], now()->addMinutes(15), $this->publisher->uuid, Token::PREFIX_TRUSTED, ['extension_uuid' => $this->extension->uuid]);

    $this->withHeader('Authorization', 'Bearer '.$trusted->plainTextToken)
        ->postJson('/v1/publisher/extensions/client-secret/transfer', ['organization' => $this->client->slug])->assertUnauthorized();

    actingAsAccount($this->owner, [Token::SCOPE_READ]);
    $this->postJson('/v1/publisher/extensions/client-secret/transfer', ['organization' => $this->client->slug])->assertForbidden();
    expect(ExtensionTransfer::count())->toBe(0);
});

it('allows one open offer per listing and expires it after the offer period', function () {
    [$other] = clientOrganization('Other Co');
    $id = offerTransfer($this->owner, $this->extension, $this->client)->assertCreated()->json('id');
    offerTransfer($this->owner, $this->extension, $other)->assertConflict();

    expect(ExtensionTransfer::query()->first()->expires_at->diffInDays(now()->addDays(14), true))->toBeLessThan(1);

    $this->travel(15)->days();
    acceptTransfer($this->clientOwner, $id)->assertConflict();
    expect(ExtensionTransfer::query()->first()->status)->toBe(ExtensionTransfer::STATUS_EXPIRED)
        ->and($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid)
        ->and(Event::query()->where('kind', 'extension.transfer_expired')->count())->toBe(1);

    // The expired offer no longer blocks a new one.
    offerTransfer($this->owner, $this->extension, $other)->assertCreated();
});

it('refuses an offer to the owning organization or to one that does not exist', function () {
    offerTransfer($this->owner, $this->extension, $this->publisher)->assertUnprocessable()->assertJsonValidationErrors('organization', 'fields');

    actingAsAccount($this->owner, [Token::SCOPE_PUBLISH]);
    $this->postJson('/v1/publisher/extensions/client-secret/transfer', ['organization' => 'nobody-here'])->assertUnprocessable()->assertJsonValidationErrors('organization', 'fields');
});

// ---------------------------------------------------------------------------
// What cannot be transferred
// ---------------------------------------------------------------------------

it('refuses a listing with reserved package names unless the receiver is a staff organization', function () {
    $fleetbase = Organization::factory()->staff()->create();
    $owner = transferMember($fleetbase);
    $listing = Extension::factory()->free()->for($fleetbase)->create();
    $listing->packages()->create(['kind' => ExtensionPackage::KIND_NPM, 'name' => '@fleetbase/pallet-engine']);

    offerTransfer($owner, $listing, $this->client)->assertUnprocessable()->assertJsonValidationErrors('organization', 'fields');

    // The rule is checked again on accept: an organization that lost its staff flag cannot take it.
    $second = Organization::factory()->staff()->create();
    $id = offerTransfer($owner, $listing, $second)->assertCreated()->json('id');
    $second->forceFill(['is_staff' => false])->save();
    acceptTransfer(transferMember($second), $id)->assertUnprocessable()->assertJsonValidationErrors('organization', 'fields');
    expect($listing->fresh()->organization_uuid)->toBe($fleetbase->uuid);

    $second->forceFill(['is_staff' => true])->save();
    acceptTransfer(transferMember($second), $id)->assertOk();
    expect($listing->fresh()->organization_uuid)->toBe($second->uuid);
});

it('refuses paid listings, listings with sales or subscriptions and listings with a checkout in progress', function () {
    $paid = Extension::factory()->paid()->for($this->publisher)->create();
    offerTransfer($this->owner, $paid, $this->client)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');

    $sold = Extension::factory()->free()->for($this->publisher)->create();
    recordedSale($sold, Organization::factory()->create());
    offerTransfer($this->owner, $sold, $this->client)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');

    // A listing that was sold by subscription and is free now: its subscription history stays with the owner.
    $subscribed = Extension::factory()->free()->for($this->publisher)->create();
    Subscription::create([
        'extension_uuid' => $subscribed->uuid, 'organization_uuid' => Organization::factory()->create()->uuid,
        'stripe_subscription_id' => 'sub_transfer_test', 'status' => 'canceled', 'interval' => 'month', 'amount' => 900,
    ]);
    offerTransfer($this->owner, $subscribed, $this->client)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');

    $checkingOut = Extension::factory()->free()->for($this->publisher)->create();
    $checkout = Checkout::create([
        'extension_uuid' => $checkingOut->uuid, 'organization_uuid' => $this->client->uuid, 'source' => Checkout::SOURCE_WEBSITE,
        'status' => Checkout::STATUS_OPEN, 'amount' => 4900, 'currency' => 'USD', 'fee_amount' => 490, 'fee_rate_bps' => 1000, 'expires_at' => now()->addHour(),
    ]);
    offerTransfer($this->owner, $checkingOut, $this->client)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');

    actingAsAccount($this->owner, [Token::SCOPE_PUBLISH]);
    $this->getJson("/v1/publisher/extensions/{$paid->slug}/transfers")->assertOk()->assertJsonCount(1, 'blockers');

    // Once the checkout is over, the free listing can go.
    $checkout->forceFill(['status' => Checkout::STATUS_EXPIRED])->save();
    offerTransfer($this->owner, $checkingOut, $this->client)->assertCreated();
    expect(ExtensionTransfer::count())->toBe(1);
});

it('refuses a listing that became paid between the offer and the acceptance', function () {
    $listing = Extension::factory()->free()->for($this->publisher)->create();
    $id = offerTransfer($this->owner, $listing, $this->client)->assertCreated()->json('id');

    $listing->price->forceFill(['model' => 'one_time', 'amount' => 4900])->save();

    acceptTransfer($this->clientOwner, $id)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');
    expect($listing->fresh()->organization_uuid)->toBe($this->publisher->uuid);
});

it('lets only staff transfer a suspended listing', function () {
    $this->extension->forceFill(['status' => Extension::STATUS_SUSPENDED])->save();

    offerTransfer($this->owner, $this->extension, $this->client)->assertUnprocessable()->assertJsonValidationErrors('extension', 'fields');

    actingAsAccount(staffAccount(), [Token::SCOPE_REVIEW]);
    $id = $this->postJson('/v1/admin/extensions/client-secret/transfer', ['organization' => $this->client->slug])->assertCreated()
        ->assertJsonPath('by_staff', true)->json('id');

    acceptTransfer($this->clientOwner, $id)->assertOk();
    expect($this->extension->fresh()->organization_uuid)->toBe($this->client->uuid);
});

// ---------------------------------------------------------------------------
// Staff
// ---------------------------------------------------------------------------

it('lets staff offer, cancel and directly transfer any listing, with a reason', function () {
    $this->extension->trustedPublishers()->create(['created_by_account_uuid' => $this->owner->uuid, 'repository' => 'acme/secret-ext', 'workflow' => 'release.yml', 'refs' => ['refs/tags/v*']]);
    $staff = staffAccount();
    actingAsAccount($staff, [Token::SCOPE_REVIEW]);

    $this->postJson('/v1/admin/extensions/client-secret/transfer', ['organization' => $this->client->slug])->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('can_cancel', true);
    $this->getJson('/v1/admin/extensions/client-secret/transfers')->assertOk()->assertJsonPath('pending.to.slug', $this->client->slug);
    $this->deleteJson('/v1/admin/extensions/client-secret/transfer')->assertOk()->assertJsonPath('status', 'cancelled');

    $this->postJson('/v1/admin/extensions/client-secret/transfer', ['organization' => $this->client->slug, 'immediate' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('reason', 'fields');
    expect($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid);

    $this->postJson('/v1/admin/extensions/client-secret/transfer', ['organization' => $this->client->slug, 'immediate' => true, 'reason' => 'Publisher account closed'])
        ->assertCreated()
        ->assertJsonPath('status', 'accepted')
        ->assertJsonPath('immediate', true)
        ->assertJsonPath('by_staff', true)
        ->assertJsonPath('outcome.trusted_publishers', 'removed');

    expect($this->extension->fresh()->organization_uuid)->toBe($this->client->uuid)
        ->and(TrustedPublisher::count())->toBe(0)
        ->and(Event::query()->where('kind', 'extension.transferred')->value('payload'))->toMatchArray(['immediate' => true, 'by_staff' => true, 'reason' => 'Publisher account closed']);
});

it('keeps direct transfers and the staff routes to staff', function () {
    offerTransfer($this->owner, $this->extension, $this->client, ['immediate' => true, 'reason' => 'Skip the wait'])->assertForbidden();

    actingAsAccount($this->owner, [Token::SCOPE_ALL]);
    $this->postJson('/v1/admin/extensions/client-secret/transfer', ['organization' => $this->client->slug, 'immediate' => true, 'reason' => 'x'])->assertForbidden();

    expect(ExtensionTransfer::count())->toBe(0)->and($this->extension->fresh()->organization_uuid)->toBe($this->publisher->uuid);
});

// ---------------------------------------------------------------------------
// Package namespaces
// ---------------------------------------------------------------------------

it('moves the namespace with the listing when the new owner could claim it itself', function () {
    $client = Organization::factory()->create(['slug' => 'client']);
    $names = app(PackageNamespaces::class);

    $offer = offerTransfer($this->owner, $this->extension, $client)->assertCreated()->json();
    expect(collect($offer['packages'])->pluck('namespace_moves', 'name')->all())->toBe(['client/secret-api' => true, '@client/secret-engine' => true]);

    acceptTransfer(transferMember($client), $offer['id'])->assertOk()->assertJsonPath('outcome.guest_packages', []);

    expect($this->extension->fresh()->guestPackageKinds())->toBe([])
        ->and($names->errors($client, ExtensionPackage::KIND_NPM, '@client/more-engine'))->toBe([])
        ->and($names->errors($this->publisher->fresh(), ExtensionPackage::KIND_NPM, '@client/more-engine'))->not->toBe([])
        ->and(data_get($this->publisher->fresh()->meta, 'namespaces'))->toBeNull();
});

it('leaves the namespace with the previous owner when it still publishes under it', function () {
    [$owner, $agency, $listing] = publisher();
    $kept = Extension::factory()->for($agency)->create();
    $kept->packages()->create(['kind' => ExtensionPackage::KIND_NPM, 'name' => "@{$agency->slug}/kept-engine"]);
    $names = app(PackageNamespaces::class);

    $offer = offerTransfer($owner, $listing, $this->client)->assertCreated()->json();
    expect(collect($offer['packages'])->pluck('namespace_moves')->all())->toBe([false, false]);

    acceptTransfer($this->clientOwner, $offer['id'])->assertOk()->assertJsonPath('outcome.guest_packages', ['npm', 'composer']);

    expect($listing->fresh()->guestPackageKinds())->toBe(['npm', 'composer'])
        // The previous owner is not locked out of its own namespace, and the new owner gets no right to it.
        ->and($names->errors($agency->fresh(), ExtensionPackage::KIND_NPM, "@{$agency->slug}/new-engine"))->toBe([])
        ->and($names->errors($agency->fresh(), ExtensionPackage::KIND_COMPOSER, "{$agency->slug}/new-api"))->toBe([])
        ->and($names->errors($this->client->fresh(), ExtensionPackage::KIND_NPM, "@{$agency->slug}/new-engine"))->not->toBe([])
        // The listing keeps its names.
        ->and(ExtensionPackage::resolve(ExtensionPackage::KIND_NPM, packageName($listing, ExtensionPackage::KIND_NPM))?->extension_uuid)->toBe($listing->uuid);
});

it('keeps a namespace the previous owner held only through the listing, and returns it with the listing', function () {
    $names = app(PackageNamespaces::class);

    // `@client/*` is neither organization's slug: the publisher held it through this listing alone.
    completeTransfer($this->extension, $this->client, $this->owner, $this->clientOwner);

    expect($this->extension->fresh()->guestPackageKinds())->toBe(['npm', 'composer'])
        ->and(data_get($this->publisher->fresh()->meta, 'namespaces'))->toBe(['client'])
        ->and($names->errors($this->publisher->fresh(), ExtensionPackage::KIND_NPM, '@client/more-engine'))->toBe([])
        ->and($names->errors($this->client->fresh(), ExtensionPackage::KIND_NPM, '@client/more-engine'))->not->toBe([]);

    // Back with an organization that holds the namespace, the listing is no guest.
    completeTransfer($this->extension, $this->publisher, $this->clientOwner, $this->owner);
    expect($this->extension->fresh()->guestPackageKinds())->toBe([]);
});

// ---------------------------------------------------------------------------
// Licences and access
// ---------------------------------------------------------------------------

it('turns the new owner\'s grant into its own licence and keeps its seats', function () {
    $grant = accessGrant($this->extension, $this->client, ['max_activations' => 1, 'instance_uuids' => [$this->instance->uuid], 'expires_at' => now()->addMonth()]);
    $activation = app(ActivateLicence::class)($this->instance, $this->extension);
    [$third] = clientOrganization('Third Party');
    $other = accessGrant($this->extension, $third, ['max_activations' => 2]);

    completeTransfer($this->extension, $this->client, $this->owner, $this->clientOwner);

    expect($grant->fresh())->kind->toBe(Licence::KIND_FREE)->max_activations->toBeNull()->instance_uuids->toBeNull()->expires_at->toBeNull()->status->toBe(Licence::STATUS_ACTIVE)
        ->and($activation->fresh()->deactivated_at)->toBeNull()
        // Other organizations' grants are untouched; the owner has none.
        ->and($this->extension->fresh()->grants()->pluck('uuid')->all())->toBe([$other->uuid])
        ->and($other->fresh()->max_activations)->toBe(2);

    // Another instance of the new owner installs on the same licence, past the old seat limit.
    $second = Instance::factory()->for($this->client)->create();
    expect(app(ActivateLicence::class)($second, $this->extension->fresh())->licence_uuid)->toBe($grant->uuid);
});

it('lets the new owner install even when its earlier grant was revoked', function () {
    app(Grants::class)->revoke(accessGrant($this->extension, $this->client), null);

    completeTransfer($this->extension, $this->client, $this->owner, $this->clientOwner);

    expect(app(ActivateLicence::class)($this->instance, $this->extension->fresh()))->toBeInstanceOf(LicenceActivation::class);
    $this->get(PRIVATE_ROUTES['npm packument'], instanceHeaders($this->instance))->assertOk();
});

it('leaves the previous owner without access unless the offer keeps it', function (bool $keep) {
    $instance = Instance::factory()->for($this->publisher)->create();
    $this->get(PRIVATE_ROUTES['npm packument'], instanceHeaders($instance))->assertOk();

    $offer = offerTransfer($this->owner, $this->extension, $this->client, ['keep_access' => $keep])->assertCreated()->assertJsonPath('keep_access', $keep)->json();
    acceptTransfer($this->clientOwner, $offer['id'])->assertOk()->assertJsonPath('outcome.previous_owner_access', $keep);

    $this->get(PRIVATE_ROUTES['npm packument'], instanceHeaders($instance))->assertStatus($keep ? 200 : 404);
    expect($this->extension->fresh()->grants()->where('organization_uuid', $this->publisher->uuid)->count())->toBe($keep ? 1 : 0);
})->with(['by default' => false, 'keep_access' => true]);

// ---------------------------------------------------------------------------
// Trusted publishers
// ---------------------------------------------------------------------------

it('removes trusted publishers unless the accepter keeps them, and revokes their tokens', function (bool $keep) {
    $publisher = $this->extension->trustedPublishers()->create(['created_by_account_uuid' => $this->owner->uuid, 'repository' => 'acme/secret-ext', 'workflow' => 'release.yml', 'refs' => ['refs/tags/v*']]);
    $token = Token::issue($this->owner, 'ci', [Token::SCOPE_PUBLISH], now()->addMinutes(15), $this->publisher->uuid, Token::PREFIX_TRUSTED, ['extension_uuid' => $this->extension->uuid, 'trusted_publisher_uuid' => $publisher->uuid]);

    $offer = offerTransfer($this->owner, $this->extension, $this->client)->assertCreated()
        ->assertJsonPath('trusted_publishers', [['repository' => 'acme/secret-ext', 'workflow' => 'release.yml']])->json();

    acceptTransfer($this->clientOwner, $offer['id'], $keep ? ['keep_trusted_publishers' => true] : [])->assertOk()
        ->assertJsonPath('outcome.trusted_publishers', $keep ? 'kept' : 'removed');

    expect($token->fresh()->revoked_at)->not->toBeNull();

    if (! $keep) {
        expect(TrustedPublisher::count())->toBe(0);

        return;
    }

    // Kept publishers publish as the accepting account, in the new organization.
    expect($publisher->fresh()->created_by_account_uuid)->toBe($this->clientOwner->uuid);
    $issued = app(TokenExchange::class)->exchange(githubClaims(), 'client-secret')['token'];
    expect($issued->account_uuid)->toBe($this->clientOwner->uuid)->and($issued->organization_uuid)->toBe($this->client->uuid);
})->with(['by default' => false, 'keep_trusted_publishers' => true]);

// ---------------------------------------------------------------------------
// Review
// ---------------------------------------------------------------------------

it('sends the first public release after a transfer to review, once', function () {
    [$owner, , $listing] = publisher();
    publishedRelease($owner, $listing, '1.0.0');

    completeTransfer($listing, $this->client, $owner, $this->clientOwner);
    expect($listing->fresh()->awaitsReviewAfterTransfer())->toBeTrue();

    $release = Release::findById(uploadRelease($this->clientOwner, $listing, '1.0.1', [], ['submit' => '1'])->assertCreated()->json('id'));
    expect($release->status)->toBe(Release::STATUS_SUBMITTED)
        ->and(array_keys($release->metaValue('review_policy.reasons')))->toBe([ReviewPolicy::OWNERSHIP]);

    app(ReleasePipeline::class)->approve($release, staffAccount());
    expect($release->fresh()->status)->toBe(Release::STATUS_PUBLISHED)
        ->and($listing->fresh()->awaitsReviewAfterTransfer())->toBeFalse();

    $next = Release::findById(uploadRelease($this->clientOwner, $listing, '1.0.2', [], ['submit' => '1'])->assertCreated()->json('id'));
    expect($next->status)->toBe(Release::STATUS_PUBLISHED);
});

it('leaves releases of a private listing unreviewed after a transfer', function () {
    completeTransfer($this->extension, $this->client, $this->owner, $this->clientOwner);

    $release = $this->extension->releases()->first();
    expect(app(ReviewPolicy::class)->evaluate($release)['required'])->toBeFalse();
});
