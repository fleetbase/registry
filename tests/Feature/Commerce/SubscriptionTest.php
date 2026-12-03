<?php

use App\Commerce\Subscriptions;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\FacilitatorFee;
use App\Models\Licence;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\Subscription;
use App\Services\LicenceGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/**
 * A published listing sold as a subscription, $19 a month or $190 a year:
 * [owner, publisher organization, listing].
 */
function subscriptionListing(array $price = []): array
{
    return sellableListing(1900, [], array_merge([
        'model' => 'subscription',
        'interval' => 'month',
        'yearly_amount' => 19000,
        'stripe_yearly_price_id' => 'price_1QfLmTYearly00001',
    ], $price));
}

/**
 * A subscription checkout started from a console: [checkout, buyer organization, listing, instance].
 */
function subscriptionCheckout(array $price = [], array $body = []): array
{
    [, , $listing] = subscriptionListing($price);
    [, $organization] = buyerOrganization();
    $instance = buyerInstance($organization);
    actingAsInstance($instance);
    test()->postJson('/v1/instances/me/purchases/checkout', $body + ['extension' => $listing->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']])->assertCreated();

    return [Checkout::query()->latest('id')->first(), $organization, $listing, $instance];
}

/**
 * Stripe's subscription for a checkout, with the metadata the checkout sent. The fake answers
 * reads of it from now on. The period starts now and runs a month.
 */
function stripeSubscription(Checkout $checkout, array $overrides = []): array
{
    $session = collect(stripe()->sent('post', '/v1/checkout/sessions'))->first(fn ($request) => $request['params']['metadata']['handoff'] === $checkout->public_id);
    $subscription = stripeFixture('subscription', array_replace_recursive([
        'metadata' => $session['params']['subscription_data']['metadata'],
        'items' => ['data' => [['current_period_start' => now()->getTimestamp(), 'current_period_end' => now()->addMonth()->getTimestamp()]]],
    ], $overrides));

    return FakeStripeState::$subscriptions[$subscription['id']] = $subscription;
}

/**
 * The completed Checkout Session of a subscription checkout.
 */
function subscriptionSession(Checkout $checkout, array $subscription, array $overrides = []): array
{
    return stripeFixture('checkout_session', array_replace_recursive([
        'id' => $checkout->stripe_checkout_session_id,
        'mode' => 'subscription',
        'payment_intent' => null,
        'subscription' => $subscription['id'],
        'customer' => $subscription['customer'],
        'client_reference_id' => $checkout->public_id,
        'metadata' => ['handoff' => $checkout->public_id],
        'amount_subtotal' => 1900,
        'amount_total' => 2052,
        'total_details' => ['amount_tax' => 152],
    ], $overrides));
}

/**
 * A paid invoice of the subscription and its payment, as the fake now answers them. Stripe took
 * its 10% on the total including tax, as it does.
 */
function stripeInvoice(array $subscription, array $overrides = []): array
{
    $invoice = stripeFixture('invoice', array_replace_recursive(['parent' => ['subscription_details' => ['subscription' => $subscription['id']]]], $overrides));
    FakeStripeState::$invoices[$invoice['id']] = $invoice;

    $intent = $invoice['payments']['data'][0]['payment']['payment_intent'];
    $fee = (int) floor($invoice['total'] / 10);
    stripe()->on('get', '/v1/payment_intents/'.$intent, stripeFixture('payment_intent', [
        'id' => $intent,
        'amount' => $invoice['total'],
        'amount_received' => $invoice['total'],
        'application_fee_amount' => $fee,
        'latest_charge' => [
            'id' => 'ch_'.substr($intent, 3),
            'amount' => $invoice['total'],
            'amount_captured' => $invoice['total'],
            'application_fee' => 'fee_'.substr($intent, 3),
            'application_fee_amount' => $fee,
            'payment_intent' => $intent,
        ],
    ]));

    return $invoice;
}

/**
 * A subscription that has started and paid its first invoice:
 * [subscription, Stripe's subscription, buyer organization, listing, checkout].
 */
function runningSubscription(array $price = []): array
{
    [$checkout, $organization, $listing] = subscriptionCheckout($price);
    $stripe = stripeSubscription($checkout);
    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe))->assertOk();
    stripeWebhook('invoice.paid', stripeInvoice($stripe))->assertOk();

    return [Subscription::sole(), $stripe, $organization, $listing, $checkout->refresh()];
}

function holdsLicence($listing, Organization $organization): bool
{
    return app(LicenceGate::class)->hasActiveLicence($listing, [$organization->uuid]);
}

beforeEach(function () {
    Mail::fake();
    config(['registry.commerce.subscriptions.enabled' => true, 'registry.commerce.tax.enabled' => true]);
});

it('starts a subscription checkout for the organization\'s Stripe customer, with the fee as a percentage', function () {
    [$checkout, $organization, $listing, $instance] = subscriptionCheckout(['trial_days' => 14], ['email' => 'ops@globex.example']);

    $customer = stripe()->sent('post', '/v1/customers')[0];
    expect($customer['params'])->toMatchArray(['name' => $organization->name, 'email' => 'ops@globex.example'])
        ->and($customer['params']['metadata'])->toBe(['organization' => $organization->public_id, 'organization_uuid' => $organization->uuid])
        ->and(FakeStripeHttpClient::header($customer, 'Idempotency-Key'))->toBe('customer:'.$organization->uuid)
        ->and($organization->refresh()->stripe_customer_id)->toStartWith('cus_test');

    $params = stripe()->sent('post', '/v1/checkout/sessions')[0]['params'];
    $metadata = [
        'handoff' => $checkout->public_id,
        'source' => 'instance',
        'extension' => $listing->public_id,
        'extension_uuid' => $listing->uuid,
        'organization' => $organization->public_id,
        'organization_uuid' => $organization->uuid,
        'instance' => $instance->public_id,
        'fee_rate_bps' => '1000',
    ];
    expect($params['mode'])->toBe('subscription')
        ->and($params['customer'])->toBe($organization->stripe_customer_id)
        ->and($params['line_items'])->toBe([['price' => 'price_1QfLmTRegular0001', 'quantity' => 1]])
        ->and($params['metadata'])->toBe($metadata)
        ->and($params['subscription_data'])->toBe([
            'application_fee_percent' => 10,
            'transfer_data' => ['destination' => 'acct_1QfLmTPublisher01'],
            'on_behalf_of' => 'acct_1QfLmTPublisher01',
            'trial_period_days' => 14,
            'description' => "{$listing->name} subscription",
            'metadata' => $metadata,
            'invoice_settings' => ['issuer' => ['type' => 'account', 'account' => 'acct_1QfLmTPublisher01']],
        ])
        ->and($params['automatic_tax'])->toBe(['enabled' => 'true', 'liability' => ['type' => 'account', 'account' => 'acct_1QfLmTPublisher01']])
        ->and($params['tax_id_collection'])->toBe(['enabled' => 'true'])
        ->and($params['customer_update'])->toBe(['address' => 'auto', 'name' => 'auto'])
        ->and($params)->not->toHaveKeys(['payment_intent_data', 'customer_email']);

    expect($checkout->mode)->toBe(Checkout::MODE_SUBSCRIPTION)
        ->and($checkout->amount)->toBe(1900)
        ->and($checkout->fee_amount)->toBe(190)
        ->and($checkout->fee_rate_bps)->toBe(1000)
        ->and($checkout->price_snapshot)->toBe(['model' => 'subscription', 'amount' => 1900, 'interval' => 'month', 'trial_days' => 14, 'currency' => 'USD', 'stripe_price_id' => 'price_1QfLmTRegular0001']);

    $this->getJson("/v1/instances/me/purchases/{$checkout->public_id}")
        ->assertOk()
        ->assertJsonPath('mode', 'subscription')
        ->assertJsonPath('status', 'open')
        ->assertJsonPath('subscription', null);
});

it('subscribes to the yearly plan when asked, and refuses a plan the listing does not offer', function () {
    [$checkout] = subscriptionCheckout([], ['interval' => 'year']);

    $params = stripe()->sent('post', '/v1/checkout/sessions')[0]['params'];
    expect($params['line_items'][0]['price'])->toBe('price_1QfLmTYearly00001')
        ->and($params['subscription_data'])->not->toHaveKey('trial_period_days')
        ->and($checkout->amount)->toBe(19000)
        ->and($checkout->fee_amount)->toBe(1900)
        ->and($checkout->price_snapshot['interval'])->toBe('year');

    [, , $monthly] = subscriptionListing(['yearly_amount' => null, 'stripe_yearly_price_id' => null]);
    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $monthly->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions'], 'interval' => 'year'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ["{$monthly->name} has no yearly plan."]]);
    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $monthly->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions'], 'interval' => 'week'])
        ->assertStatus(422);
});

it('keeps one Stripe customer per organization', function () {
    [, $organization, , $instance] = subscriptionCheckout();
    [, , $other] = subscriptionListing();
    actingAsInstance($instance);

    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $other->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']])->assertCreated();

    $sessions = stripe()->sent('post', '/v1/checkout/sessions');
    expect(stripe()->sent('post', '/v1/customers'))->toHaveCount(1)
        ->and($sessions[1]['params']['customer'])->toBe($sessions[0]['params']['customer'])
        ->and($sessions[1]['params']['customer'])->toBe($organization->refresh()->stripe_customer_id);
});

it('refuses a console that cannot show a subscription, and a registry that does not sell them', function () {
    [, , $listing] = subscriptionListing();
    [, $organization] = buyerOrganization();
    actingAsInstance(buyerInstance($organization));
    $body = ['extension' => $listing->slug, 'return_url' => 'https://console.example/x'];

    $this->postJson('/v1/instances/me/purchases/checkout', $body)
        ->assertStatus(422)
        ->assertExactJson(['errors' => ["{$listing->name} is sold as a subscription. Update the Extensions module in your console to subscribe to it."]]);

    config(['registry.commerce.subscriptions.enabled' => false]);
    $this->postJson('/v1/instances/me/purchases/checkout', $body + ['supports' => ['subscriptions']])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ["{$listing->name} is sold as a subscription, which this registry cannot sell yet."]]);

    expect(Checkout::count())->toBe(0)
        ->and(stripe()->sent('post', '/v1/checkout/sessions'))->toBe([])
        ->and(stripe()->sent('post', '/v1/customers'))->toBe([]);
});

it('subscribes from the website for a billing member', function () {
    config(['registry.public_url' => 'https://registry.example']);
    [, , $listing] = subscriptionListing();
    [$account, $organization] = buyerOrganization(Membership::ROLE_BILLING);
    actingAsAccount($account);

    $handoff = $this->postJson('/v1/purchases/checkout', ['extension' => $listing->slug, 'organization' => $organization->slug, 'interval' => 'year'])
        ->assertCreated()
        ->assertJsonPath('mode', 'subscription')
        ->assertJsonPath('amount', 19000)
        ->json('handoff');

    $params = stripe()->sent('post', '/v1/checkout/sessions')[0]['params'];
    expect($params['mode'])->toBe('subscription')
        ->and($params['success_url'])->toBe("https://registry.example/account/billing/{$organization->slug}?handoff={$handoff}")
        ->and($params['subscription_data']['metadata']['account'])->toBe($account->public_id)
        ->and(stripe()->sent('post', '/v1/customers')[0]['params']['email'])->toBe($account->email);
});

it('creates the subscription and its licence when the checkout completes', function () {
    [$checkout, $organization, $listing, $instance] = subscriptionCheckout(['trial_days' => 14]);
    $trialEnd = now()->addDays(14)->getTimestamp();
    $stripe = stripeSubscription($checkout, ['status' => 'trialing', 'trial_end' => $trialEnd, 'items' => ['data' => [['current_period_end' => $trialEnd]]]]);

    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe, ['payment_status' => 'no_payment_required', 'amount_total' => 0]))
        ->assertOk()
        ->assertJsonPath('status', 'processed');

    $subscription = Subscription::sole();
    expect($subscription->extension_uuid)->toBe($listing->uuid)
        ->and($subscription->organization_uuid)->toBe($organization->uuid)
        ->and($subscription->instance_uuid)->toBe($instance->uuid)
        ->and($subscription->stripe_subscription_id)->toBe('sub_1QfLmTSubscription01')
        ->and($subscription->stripe_customer_id)->toBe('cus_QfLmTGlobex0001')
        ->and($subscription->status)->toBe('trialing')
        ->and($subscription->interval)->toBe('month')
        ->and($subscription->amount)->toBe(1900)
        ->and($subscription->currency)->toBe('USD')
        ->and($subscription->fee_rate_bps)->toBe(1000)
        ->and($subscription->cancel_at_period_end)->toBeFalse()
        ->and($subscription->trial_ends_at->getTimestamp())->toBe($trialEnd)
        ->and($subscription->current_period_end->getTimestamp())->toBe($trialEnd)
        ->and($subscription->price_snapshot['trial_days'])->toBe(14)
        ->and($subscription->meta)->toBe(['handoff' => $checkout->public_id, 'source' => 'instance']);

    $licence = Licence::sole();
    expect($licence->uuid)->toBe($subscription->licence_uuid)
        ->and($licence->subscription_uuid)->toBe($subscription->uuid)
        ->and($licence->organization_uuid)->toBe($organization->uuid)
        ->and($licence->kind)->toBe(Licence::KIND_PAID)
        ->and($licence->max_activations)->toBe(5)
        ->and($licence->purchase_uuid)->toBeNull()
        ->and($licence->expires_at->getTimestamp())->toBe(Carbon::createFromTimestamp($trialEnd)->addDays(3)->getTimestamp())
        ->and(holdsLicence($listing, $organization))->toBeTrue();

    // A trial has paid nothing yet: the hand-off completes with the subscription and no purchase.
    expect(Purchase::count())->toBe(0);
    $this->getJson("/v1/instances/me/purchases/{$checkout->public_id}")
        ->assertOk()
        ->assertJsonPath('status', 'complete')
        ->assertJsonPath('mode', 'subscription')
        ->assertJsonPath('purchase', null)
        ->assertJsonPath('subscription.id', $subscription->public_id)
        ->assertJsonPath('subscription.status', 'trialing')
        ->assertJsonPath('subscription.interval', 'month')
        ->assertJsonPath('subscription.amount', 1900)
        ->assertJsonPath('subscription.cancel_at_period_end', false)
        ->assertJsonPath('subscription.licence.id', $licence->public_id)
        ->assertJsonMissingPath('subscription.stripe_subscription_id');

    expect(Event::where('kind', 'subscription.started')->count())->toBe(1);

    // Delivered again, nothing doubles.
    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe))->assertOk();
    expect(Subscription::count())->toBe(1)->and(Licence::count())->toBe(1);
});

it('records a paid invoice as a purchase and takes the fee on the amount before tax', function () {
    [$checkout, $organization, $listing, $instance] = subscriptionCheckout();
    $stripe = stripeSubscription($checkout);
    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe))->assertOk();
    $invoice = stripeInvoice($stripe);

    stripeWebhook('invoice.paid', $invoice, ['id' => 'evt_invoice_paid_1'])->assertOk()->assertJsonPath('status', 'processed');

    // $19.00 + $1.52 tax. Stripe took 10% of $20.52 ($2.05); the registry's fee is 10% of $19.00.
    $refund = stripe()->sent('post', '/v1/application_fees/fee_3QfLmTSubPayment01/refunds')[0];
    expect($refund['params'])->toBe(['amount' => 15, 'metadata' => ['reason' => 'fee_on_tax', 'invoice' => 'in_1QfLmTInvoice0001']])
        ->and(FakeStripeHttpClient::header($refund, 'Idempotency-Key'))->toBe('fee-correction:in_1QfLmTInvoice0001');

    $subscription = Subscription::sole();
    $purchase = Purchase::sole();
    expect($purchase->subscription_uuid)->toBe($subscription->uuid)
        ->and($purchase->extension_uuid)->toBe($listing->uuid)
        ->and($purchase->buyer_organization_uuid)->toBe($organization->uuid)
        ->and($purchase->amount_total)->toBe(2052)
        ->and($purchase->fee_amount)->toBe(190)
        ->and($purchase->net_amount)->toBe(1862)
        ->and($purchase->currency)->toBe('USD')
        ->and($purchase->status)->toBe(Purchase::STATUS_PAID)
        ->and($purchase->stripe_invoice_id)->toBe('in_1QfLmTInvoice0001')
        ->and($purchase->stripe_payment_intent_id)->toBe('pi_3QfLmTSubPayment01')
        ->and($purchase->stripe_checkout_session_id)->toBeNull()
        ->and($purchase->receipt_url)->toBe('https://pay.stripe.com/receipts/payment/CAcaFwoVYWNjdF8xUWZMbVQ')
        ->and($purchase->price_snapshot['interval'])->toBe('month')
        ->and($purchase->meta)->toMatchArray([
            'handoff' => $checkout->public_id,
            'source' => 'instance',
            'instance_uuid' => $instance->uuid,
            'billing_reason' => 'subscription_create',
            'amount_subtotal' => 1900,
            'amount_tax' => 152,
            'fee_rate_bps' => 1000,
            'fee_charged' => 205,
            'fee_refunded' => 15,
            'customer_email' => 'buyer@globex.example',
            'stripe_charge_id' => 'ch_3QfLmTSubPayment01',
            'stripe_account' => 'acct_1QfLmTPublisher01',
        ])
        ->and($purchase->meta)->not->toHaveKey('fee_excess');

    expect(Licence::sole()->purchase_uuid)->toBe($purchase->uuid)
        ->and($checkout->refresh()->purchase_uuid)->toBe($purchase->uuid);

    $this->getJson("/v1/instances/me/purchases/{$checkout->public_id}")
        ->assertOk()
        ->assertJsonPath('purchase.id', $purchase->public_id)
        ->assertJsonPath('purchase.amount_total', 2052)
        ->assertJsonPath('purchase.amount_tax', 152)
        ->assertJsonPath('subscription.status', 'active');

    // The same invoice again, as a new event: one purchase, one fee refund.
    stripeWebhook('invoice.paid', $invoice, ['id' => 'evt_invoice_paid_2'])->assertOk();
    stripeWebhook('invoice.paid', $invoice, ['id' => 'evt_invoice_paid_1'])->assertOk()->assertJsonPath('status', 'duplicate');
    expect(Purchase::count())->toBe(1)
        ->and(stripe()->sent('post', '/v1/application_fees/fee_3QfLmTSubPayment01/refunds'))->toHaveCount(1);
});

it('handles the first invoice arriving before the checkout completes', function () {
    [$checkout, $organization, $listing] = subscriptionCheckout();
    $stripe = stripeSubscription($checkout);

    stripeWebhook('invoice.paid', stripeInvoice($stripe))->assertOk();

    expect(Subscription::sole()->status)->toBe('active')
        ->and(Purchase::sole()->meta['handoff'])->toBe($checkout->public_id)
        ->and(holdsLicence($listing, $organization))->toBeTrue()
        ->and($checkout->refresh()->status)->toBe(Checkout::STATUS_OPEN)
        ->and($checkout->purchase_uuid)->toBe(Purchase::sole()->uuid);

    stripeWebhook('checkout.session.completed', subscriptionSession($checkout, $stripe))->assertOk();

    expect($checkout->refresh()->status)->toBe(Checkout::STATUS_COMPLETE)
        ->and($checkout->subscription_uuid)->toBe(Subscription::sole()->uuid)
        ->and($checkout->purchase_uuid)->toBe(Purchase::sole()->uuid)
        ->and(Subscription::count())->toBe(1)
        ->and(Licence::count())->toBe(1);
});

it('records no purchase for the zero invoice that starts a trial', function () {
    [$checkout] = subscriptionCheckout(['trial_days' => 14]);
    $stripe = stripeSubscription($checkout, ['status' => 'trialing', 'trial_end' => now()->addDays(14)->getTimestamp()]);

    stripeWebhook('invoice.paid', stripeInvoice($stripe, ['amount_due' => 0, 'amount_paid' => 0, 'subtotal' => 0, 'total' => 0, 'total_excluding_tax' => 0]))->assertOk();

    expect(Subscription::sole()->status)->toBe('trialing')
        ->and(Purchase::count())->toBe(0)
        ->and(stripe()->sent('post', '/v1/application_fees/.*'))->toBe([]);
});

it('moves the licence forward at each renewal and records each one', function () {
    [$subscription, $stripe, $organization, $listing] = runningSubscription();
    $first = Licence::sole()->expires_at;
    $nextEnd = now()->addMonths(2)->getTimestamp();

    $stripe = stripeSubscription(Checkout::sole(), ['items' => ['data' => [['current_period_start' => now()->addMonth()->getTimestamp(), 'current_period_end' => $nextEnd]]]]);
    stripeWebhook('customer.subscription.updated', $stripe)->assertOk();
    stripeWebhook('invoice.paid', stripeInvoice($stripe, [
        'id' => 'in_1QfLmTInvoice0002',
        'billing_reason' => 'subscription_cycle',
        'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_3QfLmTSubPayment02']]]],
    ]))->assertOk();

    $licence = Licence::sole();
    $renewal = Purchase::query()->where('stripe_invoice_id', 'in_1QfLmTInvoice0002')->sole();
    expect(Purchase::count())->toBe(2)
        ->and($renewal->subscription_uuid)->toBe($subscription->uuid)
        ->and($renewal->fee_amount)->toBe(190)
        ->and($renewal->meta['billing_reason'])->toBe('subscription_cycle')
        ->and($renewal->meta)->not->toHaveKey('handoff')
        ->and($licence->expires_at->getTimestamp())->toBe(Carbon::createFromTimestamp($nextEnd)->addDays(3)->getTimestamp())
        ->and($licence->expires_at->gt($first))->toBeTrue()
        ->and($licence->purchase_uuid)->toBe($renewal->uuid)
        ->and(Checkout::sole()->purchase_uuid)->not->toBe($renewal->uuid)
        ->and(Event::where('kind', 'subscription.renewed')->count())->toBe(1);
});

it('keeps the fee rate the subscription started with', function () {
    [$subscription, $stripe] = runningSubscription();
    FacilitatorFee::create(['rate_bps' => 2000, 'effective_from' => now()->subMinute()]);

    stripeWebhook('invoice.paid', stripeInvoice($stripe, [
        'id' => 'in_1QfLmTInvoice0002',
        'billing_reason' => 'subscription_cycle',
        'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_3QfLmTSubPayment02']]]],
    ]))->assertOk();

    expect(Purchase::query()->where('stripe_invoice_id', 'in_1QfLmTInvoice0002')->sole()->fee_amount)->toBe(190)
        ->and($subscription->refresh()->fee_rate_bps)->toBe(1000);
});

it('ignores subscriptions and invoices the registry did not start', function () {
    // The same Stripe account bills other products: their objects carry no registry metadata.
    stripeWebhook('customer.subscription.updated', stripeFixture('subscription', ['id' => 'sub_other']))->assertOk()->assertJsonPath('status', 'processed');
    stripeWebhook('invoice.paid', stripeFixture('invoice', ['id' => 'in_other', 'parent' => ['subscription_details' => ['subscription' => 'sub_other']]]))->assertOk();
    stripeWebhook('invoice.payment_failed', stripeFixture('invoice', ['id' => 'in_other', 'parent' => ['subscription_details' => ['subscription' => 'sub_other']]]))->assertOk();
    stripeWebhook('invoice.finalization_failed', stripeFixture('invoice', ['id' => 'in_other', 'parent' => ['subscription_details' => ['subscription' => 'sub_other']]]))->assertOk();
    stripeWebhook('invoice.paid', stripeFixture('invoice', ['id' => 'in_oneoff', 'parent' => null]))->assertOk();

    expect(Subscription::count())->toBe(0)
        ->and(Purchase::count())->toBe(0)
        ->and(Licence::count())->toBe(0)
        ->and(stripe()->sent('delete'))->toBe([]);
});

it('keeps access while Stripe retries a failed renewal, and ends it when Stripe gives up', function () {
    [$subscription, $stripe, $organization, $listing] = runningSubscription();

    $stripe = stripeSubscription(Checkout::sole(), ['status' => 'past_due']);
    stripeWebhook('invoice.payment_failed', stripeFixture('invoice', ['id' => 'in_1QfLmTInvoice0002', 'status' => 'open', 'amount_paid' => 0, 'attempt_count' => 2]))->assertOk();

    expect($subscription->refresh()->status)->toBe('past_due')
        ->and(holdsLicence($listing, $organization))->toBeTrue()
        ->and(Event::where('kind', 'subscription.payment_failed')->sole()->payload)->toBe(['invoice' => 'in_1QfLmTInvoice0002', 'attempts' => 2]);

    $ended = now()->getTimestamp();
    $stripe = stripeSubscription(Checkout::sole(), ['status' => 'canceled', 'canceled_at' => $ended, 'ended_at' => $ended]);
    stripeWebhook('customer.subscription.deleted', $stripe)->assertOk();

    $licence = Licence::sole();
    expect($subscription->refresh()->status)->toBe('canceled')
        ->and($subscription->ended_at->getTimestamp())->toBe($ended)
        ->and($licence->status)->toBe(Licence::STATUS_ACTIVE)
        ->and($licence->isActive())->toBeFalse()
        ->and($licence->meta['ended_reason'])->toBe('canceled')
        ->and(holdsLicence($listing, $organization))->toBeFalse()
        ->and(Event::where('kind', 'subscription.ended')->sole()->payload)->toBe(['from' => 'past_due', 'to' => 'canceled']);
});

it('follows a cancellation at period end and its undoing', function () {
    [$subscription, , $organization, $listing] = runningSubscription();

    stripeWebhook('customer.subscription.updated', stripeSubscription(Checkout::sole(), ['cancel_at_period_end' => true]))->assertOk();
    expect($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->status)->toBe('active')
        ->and(holdsLicence($listing, $organization))->toBeTrue()
        ->and(Event::where('kind', 'subscription.cancel_scheduled')->count())->toBe(1);

    stripeWebhook('customer.subscription.updated', stripeSubscription(Checkout::sole()))->assertOk();
    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse()
        ->and(Event::where('kind', 'subscription.resumed')->count())->toBe(1);
});

it('ends a subscription whose renewal Stripe could not bill', function () {
    [$subscription, , $organization, $listing] = runningSubscription();

    // The publisher can no longer receive transfers: Stripe leaves the invoice a draft, charges
    // nobody, and keeps the subscription active into the next period.
    stripeSubscription(Checkout::sole(), ['items' => ['data' => [['current_period_end' => now()->addMonths(2)->getTimestamp()]]]]);
    stripeWebhook('invoice.finalization_failed', stripeFixture('invoice', [
        'id' => 'in_1QfLmTInvoice0002',
        'status' => 'draft',
        'amount_paid' => 0,
        'last_finalization_error' => ['message' => 'The destination account is missing the required capabilities.'],
    ]))->assertOk();

    expect(stripe()->sent('delete', '/v1/subscriptions/sub_1QfLmTSubscription01')[0]['params'])->toBe(['invoice_now' => 'false', 'prorate' => 'false'])
        ->and($subscription->refresh()->status)->toBe('canceled')
        ->and($subscription->meta['cancel_reason'])->toBe('unbillable')
        ->and(Licence::sole()->meta['ended_reason'])->toBe('unbillable')
        ->and(holdsLicence($listing, $organization))->toBeFalse()
        ->and(Event::where('kind', 'subscription.unbillable')->sole()->payload)->toBe(['invoice' => 'in_1QfLmTInvoice0002', 'error' => 'The destination account is missing the required capabilities.'])
        ->and(Purchase::count())->toBe(1);
});

it('stops renewals when the publisher can no longer be paid, and resumes them when it can', function () {
    [$subscription, , $organization, $listing] = runningSubscription();
    // A second subscriber to the same listing, who cancelled on their own.
    [, $second] = buyerOrganization();
    actingAsInstance(buyerInstance($second));
    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $listing->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']])->assertCreated();
    $other = Checkout::query()->latest('id')->first();
    $own = stripeSubscription($other, ['id' => 'sub_1QfLmTSubscription02', 'cancel_at_period_end' => true]);
    stripeWebhook('checkout.session.completed', subscriptionSession($other, $own))->assertOk();

    stripeWebhook('account.updated', stripeFixture('account_pending', ['details_submitted' => true]), ['account' => 'acct_1QfLmTPublisher01'], 'whsec_test_connect')->assertOk();

    $update = stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription01');
    expect($update)->toHaveCount(1)
        ->and($update[0]['params'])->toBe(['cancel_at_period_end' => 'true', 'metadata' => ['cancel_reason' => 'publisher_payouts']])
        ->and(stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription02'))->toBe([])
        ->and($subscription->refresh()->cancel_at_period_end)->toBeTrue()
        ->and($subscription->meta['cancel_reason'])->toBe('publisher_payouts')
        ->and(holdsLicence($listing, $organization))->toBeTrue();

    stripeWebhook('account.updated', stripeFixture('account'))->assertOk();

    // Only the subscription the registry set to cancel is resumed.
    expect($subscription->refresh()->cancel_at_period_end)->toBeFalse()
        ->and($subscription->meta)->not->toHaveKey('cancel_reason')
        ->and(Subscription::query()->where('stripe_subscription_id', 'sub_1QfLmTSubscription02')->sole()->cancel_at_period_end)->toBeTrue()
        ->and(stripe()->sent('post', '/v1/subscriptions/sub_1QfLmTSubscription02'))->toBe([]);
});

it('ends the subscription and revokes the licence on a dispute', function () {
    config(['registry.commerce.notify' => ['finance@fleetbase.example']]);
    [$subscription, , $organization, $listing] = runningSubscription();

    stripeWebhook('charge.dispute.created', stripeFixture('dispute', ['payment_intent' => 'pi_3QfLmTSubPayment01']))->assertOk();

    expect(Purchase::sole()->status)->toBe(Purchase::STATUS_DISPUTED)
        ->and(stripe()->sent('delete', '/v1/subscriptions/sub_1QfLmTSubscription01'))->toHaveCount(1)
        ->and($subscription->refresh()->status)->toBe('canceled')
        ->and($subscription->meta['cancel_reason'])->toBe('disputed')
        ->and(Licence::sole()->status)->toBe(Licence::STATUS_REVOKED)
        ->and(Licence::sole()->meta['revoked_reason'])->toBe('disputed')
        ->and(holdsLicence($listing, $organization))->toBeFalse();
});

it('ends the subscription on a full refund of its latest invoice only', function () {
    [$subscription, $stripe, $organization, $listing] = runningSubscription();
    stripeWebhook('invoice.paid', stripeInvoice($stripe, [
        'id' => 'in_1QfLmTInvoice0002',
        'billing_reason' => 'subscription_cycle',
        'payments' => ['data' => [['payment' => ['payment_intent' => 'pi_3QfLmTSubPayment02']]]],
    ]))->assertOk();

    // The first month refunded in full: the money goes back, the subscription carries on.
    stripeWebhook('charge.refunded', stripeFixture('charge', ['payment_intent' => 'pi_3QfLmTSubPayment01', 'amount' => 2052, 'amount_refunded' => 2052]))->assertOk();
    expect(Purchase::query()->where('stripe_invoice_id', 'in_1QfLmTInvoice0001')->sole()->status)->toBe(Purchase::STATUS_REFUNDED)
        ->and($subscription->refresh()->status)->toBe('active')
        ->and(holdsLicence($listing, $organization))->toBeTrue()
        ->and(stripe()->sent('delete'))->toBe([]);

    // A partial refund of the latest invoice changes nothing either.
    stripeWebhook('charge.refunded', stripeFixture('charge', ['payment_intent' => 'pi_3QfLmTSubPayment02', 'amount' => 2052, 'amount_refunded' => 500, 'refunded' => false]))->assertOk();
    expect($subscription->refresh()->status)->toBe('active');

    stripeWebhook('charge.refunded', stripeFixture('charge', ['payment_intent' => 'pi_3QfLmTSubPayment02', 'amount' => 2052, 'amount_refunded' => 2052]))->assertOk();
    expect($subscription->refresh()->status)->toBe('canceled')
        ->and($subscription->meta['cancel_reason'])->toBe('refunded')
        ->and(Licence::sole()->status)->toBe(Licence::STATUS_REVOKED)
        ->and(holdsLicence($listing, $organization))->toBeFalse();
});

it('refuses a second subscription, and gives no second trial after one has ended', function () {
    [$subscription, , $organization, $listing, $checkout] = runningSubscription(['trial_days' => 14]);
    $instance = $checkout->instance;
    actingAsInstance($instance);
    $body = ['extension' => $listing->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']];

    $this->postJson('/v1/instances/me/purchases/checkout', $body)
        ->assertStatus(409)
        ->assertExactJson(['errors' => ["{$organization->name} already subscribes to {$listing->name}."]]);

    $activation = Licence::sole()->activations()->create(['instance_uuid' => $instance->uuid, 'activated_at' => now()]);
    stripeWebhook('customer.subscription.deleted', stripeSubscription($checkout, ['status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    expect(holdsLicence($listing, $organization))->toBeFalse();

    actingAsInstance($instance);
    $this->postJson('/v1/instances/me/purchases/checkout', $body)->assertCreated();
    $again = Checkout::query()->latest('id')->first();
    expect($again->price_snapshot['trial_days'])->toBe(0)
        ->and(collect(stripe()->sent('post', '/v1/checkout/sessions'))->last()['params']['subscription_data'])->not->toHaveKey('trial_period_days');

    // Subscribing again takes up the same licence, so the instance keeps its seat.
    $stripe = stripeSubscription($again, ['id' => 'sub_1QfLmTSubscription02']);
    stripeWebhook('checkout.session.completed', subscriptionSession($again, $stripe))->assertOk();

    $licence = Licence::sole();
    expect(Subscription::count())->toBe(2)
        ->and($licence->subscription_uuid)->toBe(Subscription::query()->where('stripe_subscription_id', 'sub_1QfLmTSubscription02')->sole()->uuid)
        ->and($licence->isActive())->toBeTrue()
        ->and($licence->activeActivations()->sole()->uuid)->toBe($activation->uuid)
        ->and(holdsLicence($listing, $organization))->toBeTrue();

    // A late event about the ended subscription does not expire the licence the new one holds.
    stripeWebhook('customer.subscription.deleted', stripeSubscription($checkout, ['status' => 'canceled', 'ended_at' => now()->getTimestamp()]))->assertOk();
    expect(Licence::sole()->isActive())->toBeTrue();
});

it('refuses to subscribe an organization that already holds a paid licence', function () {
    [, , $listing] = subscriptionListing();
    [, $organization] = buyerOrganization();
    Licence::create(['extension_uuid' => $listing->uuid, 'organization_uuid' => $organization->uuid, 'kind' => Licence::KIND_PAID, 'max_activations' => 5, 'status' => Licence::STATUS_ACTIVE]);
    actingAsInstance(buyerInstance($organization));

    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $listing->slug, 'return_url' => 'https://console.example/x', 'supports' => ['subscriptions']])
        ->assertStatus(409)
        ->assertExactJson(['errors' => ["{$organization->name} already holds a licence for {$listing->name}."]]);
});

it('corrects a subscription the webhooks missed with registry:subscriptions-sync', function () {
    [$subscription, , $organization, $listing, $checkout] = runningSubscription();

    $this->artisan('registry:subscriptions-sync', ['--dry-run' => true])
        ->expectsOutputToContain("subscription  {$subscription->public_id}  active")
        ->assertSuccessful();

    // Stripe cancelled it and the event never arrived.
    stripeSubscription($checkout, ['status' => 'canceled', 'ended_at' => now()->getTimestamp()]);
    expect(holdsLicence($listing, $organization))->toBeTrue();

    $this->artisan('registry:subscriptions-sync')
        ->expectsOutputToContain("subscription  {$subscription->public_id}  active -> canceled")
        ->expectsOutputToContain('Subscriptions corrected: 1.')
        ->assertSuccessful();

    expect($subscription->refresh()->status)->toBe('canceled')
        ->and(holdsLicence($listing, $organization))->toBeFalse();

    // Ended subscriptions are not read again.
    $reads = count(stripe()->sent('get', '/v1/subscriptions/.*'));
    $this->artisan('registry:subscriptions-sync')->expectsOutputToContain('Subscriptions corrected: 0.')->assertSuccessful();
    expect(stripe()->sent('get', '/v1/subscriptions/.*'))->toHaveCount($reads);
});

it('lets a licence lapse on its own a few days after the paid period', function () {
    [, , $organization, $listing] = runningSubscription();
    $end = Subscription::sole()->current_period_end;

    $this->travelTo($end->copy()->addDays(2));
    expect(holdsLicence($listing, $organization))->toBeTrue();

    $this->travelTo($end->copy()->addDays(Subscriptions::graceDays())->addMinute());
    expect(holdsLicence($listing, $organization))->toBeFalse();
});
