<?php

use App\Mail\SubscriptionMail;
use App\Models\Account;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Subscription;
use App\Models\Token;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Another organization subscribing to the same listing: [subscription, buyer organization].
 */
function anotherSubscriber(Extension $listing, string $id, array $overrides = [], array $body = []): array
{
    [, $organization] = buyerOrganization();
    actingAsInstance(buyerInstance($organization));
    test()->postJson('/v1/instances/me/purchases/checkout', $body + ['extension' => $listing->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']])->assertCreated();
    $checkout = Checkout::query()->latest('id')->first();
    $stripe = stripeSubscription($checkout, $overrides + ['id' => $id, 'customer' => 'cus_'.$id]);
    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe))->assertOk();

    return [Subscription::query()->where('stripe_subscription_id', $id)->sole(), $organization];
}

function listingOwner(Extension $listing): Account
{
    return $listing->organization->accounts()->first();
}

beforeEach(function () {
    Mail::fake();
    config(['registry.commerce.subscriptions.enabled' => true, 'registry.commerce.tax.enabled' => true, 'registry.public_url' => 'https://registry.example']);
});

it('stops renewing subscriptions when the listing is made free, and resumes them if it is sold again', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    actingAsAccount(listingOwner($listing));
    $path = '/v1/publisher/extensions/'.$listing->slug.'/price';

    $this->putJson($path, ['model' => 'free'])->assertOk();

    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->meta['cancel_reason'])->toBe('listing')
        ->and($subscription->status)->toBe('active')
        ->and(collect(stripe()->sent('post', '/v1/subscriptions/'.$subscription->stripe_subscription_id))->last()['params'])->toBe(['cancel_at_period_end' => 'true', 'metadata' => ['cancel_reason' => 'listing']]);
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::CANCEL_SCHEDULED
        && str_contains($mail->render(), 'is no longer sold on the registry')
        && ! str_contains($mail->render(), 'You can resume'));

    // The buyer cannot undo it.
    actingAsAccount($organization->accounts()->first());
    $this->postJson("/v1/organizations/{$organization->slug}/billing/subscriptions/{$subscription->public_id}/resume")
        ->assertStatus(409)
        ->assertExactJson(['errors' => ['This subscription cannot be resumed: the extension is no longer sold.']]);

    // Sold again before the period ends, as a one-time licence: it goes on renewing on its own price.
    actingAsAccount(listingOwner($listing));
    $this->putJson($path, ['model' => 'one_time', 'amount' => 4900])->assertOk();
    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse()
        ->and($subscription->meta['cancel_reason'] ?? null)->toBeNull()
        ->and($subscription->amount)->toBe(1900);
});

it('leaves subscriptions running through a change of price or plan', function () {
    [$subscription, , , $listing] = runningSubscription();
    actingAsAccount(listingOwner($listing));
    $updates = count(stripe()->sent('post', '/v1/subscriptions/'.$subscription->stripe_subscription_id));

    $this->putJson('/v1/publisher/extensions/'.$listing->slug.'/price', ['model' => 'subscription', 'plans' => [['interval' => 'month', 'amount' => 2900]]])->assertOk();
    $this->putJson('/v1/publisher/extensions/'.$listing->slug.'/price', ['model' => 'one_time', 'amount' => 9900])->assertOk();

    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse()
        ->and($subscription->amount)->toBe(1900)
        ->and(stripe()->sent('post', '/v1/subscriptions/'.$subscription->stripe_subscription_id))->toHaveCount($updates);
});

it('stops renewing while a listing is suspended, and leaves the buyer\'s own cancellation alone', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    [$cancelled, $other] = anotherSubscriber($listing, 'sub_1QfLmTSubscription02');
    actingAsAccount($other->accounts()->first());
    $this->postJson("/v1/organizations/{$other->slug}/billing/subscriptions/{$cancelled->public_id}/cancel")->assertOk();

    actingAsAccount(staffAccount());
    $this->postJson('/v1/admin/extensions/'.$listing->slug.'/suspend', ['reason' => 'Malware report under investigation'])->assertOk();

    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->meta['cancel_reason'])->toBe('listing')
        ->and($cancelled->refresh()->meta['cancel_reason'])->toBe('buyer')
        ->and(holdsLicence($listing, $organization))->toBeTrue();

    $this->postJson('/v1/admin/extensions/'.$listing->slug.'/unsuspend')->assertOk();

    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse()
        ->and($cancelled->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($cancelled->meta['cancel_reason'])->toBe('buyer');
});

it('does not resume for one reason while another still stands', function () {
    [$subscription, , , $listing] = runningSubscription();
    actingAsAccount(staffAccount());
    $this->postJson('/v1/admin/extensions/'.$listing->slug.'/suspend', ['reason' => 'Under investigation'])->assertOk();
    expect($subscription->refresh()->meta['cancel_reason'])->toBe('listing');

    // The publisher loses transfers, then regains them, while the listing is still suspended.
    stripeWebhook('account.updated', stripeFixture('account_pending', ['details_submitted' => true]), ['account' => 'acct_1QfLmTPublisher01'], 'whsec_test_connect')->assertOk();
    stripeWebhook('account.updated', stripeFixture('account'), ['account' => 'acct_1QfLmTPublisher01'], 'whsec_test_connect')->assertOk();
    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue();

    // Unsuspended while the publisher cannot be paid: it stays set to end.
    stripeWebhook('account.updated', stripeFixture('account_pending', ['details_submitted' => true]), ['account' => 'acct_1QfLmTPublisher01'], 'whsec_test_connect')->assertOk();
    actingAsAccount(staffAccount());
    $this->postJson('/v1/admin/extensions/'.$listing->slug.'/unsuspend')->assertOk();
    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->meta['cancel_reason'])->toBe('listing');
});

it('lists subscriptions for staff, by state, publisher, extension and customer', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    [$trial, $other] = anotherSubscriber($listing, 'sub_1QfLmTSubscription02', ['status' => 'trialing', 'trial_end' => now()->addDays(14)->getTimestamp()], ['interval' => 'year']);
    stripeWebhook('customer.subscription.deleted', stripeSubscription(Checkout::query()->latest('id')->first(), ['id' => 'sub_1QfLmTSubscription02', 'status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    actingAsAccount(staffAccount());

    $this->getJson('/v1/admin/subscriptions')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.id', $subscription->public_id)
        ->assertJsonPath('data.0.extension.slug', $listing->slug)
        ->assertJsonPath('data.0.publisher.slug', $listing->organization->slug)
        ->assertJsonPath('data.0.customer.slug', $organization->slug)
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.0.interval', 'month')
        ->assertJsonPath('data.0.amount', 1900)
        ->assertJsonPath('data.0.fee_rate_bps', 1000)
        ->assertJsonPath('data.0.cancel_at_period_end', false)
        ->assertJsonPath('data.0.stripe.subscription', 'sub_1QfLmTSubscription01');

    $this->getJson('/v1/admin/subscriptions?status=ended')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trial->public_id)->assertJsonPath('data.0.status', 'canceled');
    $this->getJson('/v1/admin/subscriptions?status=all')->assertJsonCount(2, 'data');
    $this->getJson('/v1/admin/subscriptions?status=ending')->assertJsonCount(0, 'data');
    $this->getJson('/v1/admin/subscriptions?status=all&customer='.$other->slug)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $trial->public_id);
    $this->getJson('/v1/admin/subscriptions?status=all&publisher='.$listing->organization->slug.'&extension='.$listing->slug)->assertJsonCount(2, 'data');
    $this->getJson('/v1/admin/subscriptions?publisher=nobody')->assertJsonCount(0, 'data');
    $this->getJson('/v1/admin/subscriptions?status=paused')->assertStatus(422);
});

it('lets staff cancel a subscription at period end, which the buyer cannot resume', function () {
    [$subscription, , $organization] = runningSubscription();
    $staff = staffAccount();
    actingAsAccount($staff);

    $this->postJson("/v1/admin/subscriptions/{$subscription->public_id}/cancel", ['note' => 'Asked by the customer by email'])
        ->assertOk()
        ->assertJsonPath('id', $subscription->public_id)
        ->assertJsonPath('status', 'active')
        ->assertJsonPath('cancel_at_period_end', true)
        ->assertJsonPath('cancel_reason', 'staff');

    $event = Event::where('kind', 'subscription.cancelled_by_staff')->sole();
    expect($event->actor_uuid)->toBe($staff->uuid)
        ->and($event->payload)->toBe(['now' => false, 'note' => 'Asked by the customer by email'])
        ->and(holdsLicence($subscription->extension, $organization))->toBeTrue();
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::CANCEL_SCHEDULED && str_contains($mail->render(), 'Fleetbase cancelled the subscription'));

    actingAsAccount($organization->accounts()->first());
    $this->postJson("/v1/organizations/{$organization->slug}/billing/subscriptions/{$subscription->public_id}/resume")
        ->assertStatus(409)
        ->assertExactJson(['errors' => ['This subscription cannot be resumed: Fleetbase set it to end.']]);
});

it('lets staff end a subscription at once', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    actingAsAccount(staffAccount());

    $this->postJson("/v1/admin/subscriptions/{$subscription->public_id}/cancel", ['now' => true])
        ->assertOk()
        ->assertJsonPath('status', 'canceled')
        ->assertJsonPath('cancel_reason', 'staff');

    expect(stripe()->sent('delete', '/v1/subscriptions/'.$subscription->stripe_subscription_id))->toHaveCount(1)
        ->and(holdsLicence($listing, $organization))->toBeFalse();
    Mail::assertSent(SubscriptionMail::class, fn (SubscriptionMail $mail) => $mail->kind === SubscriptionMail::ENDED && str_contains($mail->render(), 'Fleetbase ended the subscription.'));

    $this->postJson("/v1/admin/subscriptions/{$subscription->public_id}/cancel")->assertStatus(409)->assertExactJson(['errors' => ['This subscription has already ended.']]);
    $this->postJson('/v1/admin/subscriptions/sub_unknown/cancel')->assertNotFound();
});

it('keeps the staff subscription routes to staff with the review scope', function () {
    [$subscription, , $organization] = runningSubscription();

    actingAsAccount($organization->accounts()->first());
    $this->getJson('/v1/admin/subscriptions')->assertForbidden();
    $this->postJson("/v1/admin/subscriptions/{$subscription->public_id}/cancel")->assertForbidden();

    actingAsAccount(staffAccount(), [Token::SCOPE_PUBLISH]);
    $this->getJson('/v1/admin/subscriptions')->assertForbidden();
    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse();
});

it('reports live subscriptions and monthly recurring revenue to finance and to the publisher', function () {
    [$subscription, , , $listing] = runningSubscription();
    // A yearly subscriber ($190 a year), one in a trial, and one that ended.
    anotherSubscriber($listing, 'sub_1QfLmTSubscription02', ['items' => ['data' => [['price' => ['unit_amount' => 19000, 'recurring' => ['interval' => 'year']]]]]], ['interval' => 'year']);
    anotherSubscriber($listing, 'sub_1QfLmTSubscription03', ['status' => 'trialing', 'trial_end' => now()->addDays(14)->getTimestamp()]);
    [$ended] = anotherSubscriber($listing, 'sub_1QfLmTSubscription04');
    stripeWebhook('customer.subscription.deleted', stripeSubscription(Checkout::query()->latest('id')->first(), ['id' => 'sub_1QfLmTSubscription04', 'status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    actingAsAccount(staffAccount());
    $this->postJson("/v1/admin/subscriptions/{$subscription->public_id}/cancel")->assertOk();

    expect(Subscription::query()->where('stripe_subscription_id', 'sub_1QfLmTSubscription02')->sole()->only(['interval', 'amount']))->toBe(['interval' => 'year', 'amount' => 19000]);

    // $19 a month and $190 a year (a twelfth, $15.83); the trial is not billed yet.
    $this->getJson('/v1/admin/finance')
        ->assertOk()
        ->assertJsonPath('subscriptions', [['currency' => 'USD', 'subscribers' => 3, 'trialing' => 1, 'past_due' => 0, 'ending' => 1, 'mrr' => 3483, 'fee_mrr' => 348]]);

    actingAsAccount(listingOwner($listing));
    $this->getJson("/v1/organizations/{$listing->organization->slug}/payouts")
        ->assertOk()
        ->assertJsonPath('subscribers', [[
            'extension' => ['id' => $listing->public_id, 'slug' => $listing->slug, 'name' => $listing->name],
            'currency' => 'USD',
            'subscribers' => 3,
            'trialing' => 1,
            'past_due' => 0,
            'ending' => 1,
            'mrr' => 3483,
        ]]);
});

it('tells the extension page which of the visitor\'s organizations subscribe, and the finance page the subscriptions', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    [$account] = buyerOrganization();
    $account->organizations()->attach($organization->uuid, ['role' => 'billing']);

    $this->get("/extensions/{$listing->slug}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('subscribed', []));

    actingOnWebsite($account);
    $this->get("/extensions/{$listing->slug}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('subscribed', [$organization->slug]));

    actingOnWebsite(staffAccount());
    $this->get('/review/finance')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('subscriptions.data.0.id', $subscription->public_id)
        ->where('subscriptions.meta.total', 1)
        ->where('summary.subscriptions.0.mrr', 1900)
        ->where('filters', []));
    $this->get('/review/finance?subscriptions=ended')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('subscriptions.data', [])
        ->where('filters', ['subscriptions' => 'ended']));
});
