<?php

use App\Models\Checkout;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\Subscription;
use App\Services\LicenceGate;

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

function holdsLicence(Extension $listing, Organization $organization): bool
{
    return app(LicenceGate::class)->hasActiveLicence($listing, [$organization->uuid]);
}
