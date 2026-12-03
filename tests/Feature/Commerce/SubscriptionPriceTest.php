<?php

use App\Models\Checkout;
use App\Models\Price;
use App\Models\Release;
use App\Models\Token;
use App\Releases\ReviewPolicy;

beforeEach(function () {
    config(['registry.commerce.subscriptions.enabled' => true]);
});

/** The Stripe prices created so far, as `[kind, unit_amount, recurring interval or null]`. */
function createdStripePrices(): array
{
    return array_map(fn ($request) => [
        $request['params']['metadata']['kind'],
        (int) $request['params']['unit_amount'],
        $request['params']['recurring']['interval'] ?? null,
    ], stripe()->sent('post', '/v1/prices'));
}

/** The Stripe prices archived so far, by id. */
function archivedStripePrices(): array
{
    return array_map(fn ($request) => basename($request['path']), array_filter(
        stripe()->sent('post', '/v1/prices/price_\w+'),
        fn ($request) => ($request['params']['active'] ?? null) === 'false',
    ));
}

it('refuses subscription pricing while the registry does not sell subscriptions', function () {
    config(['registry.commerce.subscriptions.enabled' => false]);
    [, , $listing, $path] = connectedPublisher();

    $this->putJson($path, ['model' => 'subscription', 'plans' => [['interval' => 'month', 'amount' => 1900]]])
        ->assertStatus(422)
        ->assertJsonPath('fields.model.0', 'Subscriptions are not available on this registry yet.');

    expect(Price::where('extension_uuid', $listing->uuid)->value('model'))->toBe('free')
        ->and(stripe()->sent('post', '/v1/prices'))->toBe([]);

    $this->get('/')->assertInertia(fn ($page) => $page->where('commerce.subscriptions', false));
    config(['registry.commerce.subscriptions.enabled' => true]);
    $this->get('/')->assertInertia(fn ($page) => $page->where('commerce.subscriptions', true));
});

it('prices a listing as a subscription with a monthly and a yearly plan and a trial', function () {
    [, , $listing, $path] = connectedPublisher();

    $this->putJson($path, ['model' => 'subscription', 'plans' => [['interval' => 'year', 'amount' => 19000], ['interval' => 'month', 'amount' => 1900]], 'trial_days' => 14])
        ->assertOk()
        ->assertJsonPath('price', [
            'model' => 'subscription',
            'amount' => 1900,
            'currency' => 'USD',
            'on_sale' => false,
            'sale_amount' => null,
            'effective_amount' => 1900,
            'interval' => 'month',
            'plans' => [['interval' => 'month', 'amount' => 1900], ['interval' => 'year', 'amount' => 19000]],
            'trial_days' => 14,
        ]);

    $price = Price::where('extension_uuid', $listing->uuid)->sole();
    expect(createdStripePrices())->toBe([['regular', 1900, 'month'], ['yearly', 19000, 'year']])
        ->and(stripe()->sent('post', '/v1/prices')[0]['params']['recurring'])->toBe(['interval' => 'month', 'interval_count' => 1])
        ->and($price->interval)->toBe('month')
        ->and($price->yearly_amount)->toBe(19000)
        ->and($price->stripe_price_id)->toStartWith('price_')
        ->and($price->stripe_yearly_price_id)->toStartWith('price_')
        ->and($price->stripe_yearly_price_id)->not->toBe($price->stripe_price_id)
        ->and($price->stripePriceIdFor('month'))->toBe($price->stripe_price_id)
        ->and($price->stripePriceIdFor('year'))->toBe($price->stripe_yearly_price_id)
        ->and($price->amountFor('year'))->toBe(19000)
        ->and($price->trialDays())->toBe(14)
        ->and($listing->fresh()->isPaid())->toBeTrue();

    // The Stripe price ids never leave the service.
    expect(json_encode($this->getJson('/v1/publisher/extensions/'.$listing->slug)->json()))->not->toContain($price->stripe_yearly_price_id);
});

it('prices a yearly-only subscription with the yearly plan as its one price', function () {
    [, , $listing, $path] = connectedPublisher();

    $this->putJson($path, ['model' => 'subscription', 'plans' => [['interval' => 'year', 'amount' => 19000]]])
        ->assertOk()
        ->assertJsonPath('price.amount', 19000)
        ->assertJsonPath('price.interval', 'year')
        ->assertJsonPath('price.plans', [['interval' => 'year', 'amount' => 19000]])
        ->assertJsonPath('price.trial_days', 0);

    $price = Price::where('extension_uuid', $listing->uuid)->sole();
    expect(createdStripePrices())->toBe([['regular', 19000, 'year']])
        ->and($price->yearly_amount)->toBeNull()
        ->and($price->stripe_yearly_price_id)->toBeNull()
        ->and($price->stripePriceIdFor('year'))->toBe($price->stripe_price_id)
        ->and($price->stripePriceIdFor('month'))->toBeNull();
});

it('replaces only the plan whose amount changed, and archives a plan that is dropped', function () {
    [, , $listing, $path] = connectedPublisher();
    $plans = fn (int $monthly, ?int $yearly) => ['model' => 'subscription', 'plans' => array_values(array_filter([
        ['interval' => 'month', 'amount' => $monthly],
        $yearly ? ['interval' => 'year', 'amount' => $yearly] : null,
    ]))];

    $this->putJson($path, $plans(1900, 19000))->assertOk();
    $first = Price::where('extension_uuid', $listing->uuid)->sole();

    // Same again: nothing new in Stripe.
    $this->putJson($path, $plans(1900, 19000))->assertOk();
    expect(createdStripePrices())->toHaveCount(2);

    $this->putJson($path, $plans(2400, 19000))->assertOk();
    $second = $first->fresh();
    expect(createdStripePrices())->toBe([['regular', 1900, 'month'], ['yearly', 19000, 'year'], ['regular', 2400, 'month']])
        ->and($second->stripe_yearly_price_id)->toBe($first->stripe_yearly_price_id)
        ->and($second->stripe_price_id)->not->toBe($first->stripe_price_id)
        ->and(archivedStripePrices())->toBe([$first->stripe_price_id]);

    $this->putJson($path, $plans(2400, null))->assertOk()->assertJsonPath('price.plans', [['interval' => 'month', 'amount' => 2400]]);
    $third = $first->fresh();
    expect($third->yearly_amount)->toBeNull()
        ->and($third->stripe_yearly_price_id)->toBeNull()
        ->and($third->stripe_price_id)->toBe($second->stripe_price_id)
        ->and(archivedStripePrices())->toBe([$first->stripe_price_id, $first->stripe_yearly_price_id]);
});

it('swaps the Stripe prices when a listing moves between one-time and subscription', function () {
    [, , $listing, $path] = connectedPublisher();

    $this->putJson($path, ['model' => 'one_time', 'amount' => 4900, 'sale_amount' => 2900, 'on_sale' => true])->assertOk();
    $oneTime = Price::where('extension_uuid', $listing->uuid)->sole();

    // Same amount, now monthly: a recurring price replaces the one-time one, and the sale ends.
    $this->putJson($path, ['model' => 'subscription', 'plans' => [['interval' => 'month', 'amount' => 4900]], 'sale_amount' => 2900, 'on_sale' => true])
        ->assertOk()
        ->assertJsonPath('price.on_sale', false)
        ->assertJsonPath('price.sale_amount', null)
        ->assertJsonPath('price.effective_amount', 4900);
    $subscription = $oneTime->fresh();
    expect(createdStripePrices()[2])->toBe(['regular', 4900, 'month'])
        ->and($subscription->stripe_price_id)->not->toBe($oneTime->stripe_price_id)
        ->and($subscription->stripe_sale_price_id)->toBeNull()
        ->and(archivedStripePrices())->toEqualCanonicalizing([$oneTime->stripe_price_id, $oneTime->stripe_sale_price_id]);

    // Back to one-time: a one-time price again, and the plan columns are cleared.
    $this->putJson($path, ['model' => 'one_time', 'amount' => 4900])->assertOk()->assertJsonMissingPath('price.plans');
    $back = $oneTime->fresh();
    expect(createdStripePrices()[3])->toBe(['regular', 4900, null])
        ->and($back->interval)->toBeNull()
        ->and($back->trial_days)->toBeNull()
        ->and($back->plans())->toBe([]);

    // Free: every Stripe price is archived.
    $this->putJson($path, ['model' => 'subscription', 'plans' => [['interval' => 'month', 'amount' => 1900], ['interval' => 'year', 'amount' => 19000]]])->assertOk();
    $paid = $oneTime->fresh();
    $this->putJson($path, ['model' => 'free'])->assertOk();
    expect($oneTime->fresh()->only(['stripe_price_id', 'stripe_yearly_price_id', 'yearly_amount', 'interval']))->toBe(['stripe_price_id' => null, 'stripe_yearly_price_id' => null, 'yearly_amount' => null, 'interval' => null])
        ->and(archivedStripePrices())->toContain($paid->stripe_price_id, $paid->stripe_yearly_price_id);
});

it('validates subscription plans and the trial', function (array $body, string $field) {
    [, , $listing, $path] = connectedPublisher();

    $this->putJson($path, ['model' => 'subscription'] + $body)->assertStatus(422)->assertJsonStructure(['fields' => [$field]]);

    expect(Price::where('extension_uuid', $listing->uuid)->value('model'))->toBe('free')
        ->and(stripe()->sent('post', '/v1/prices'))->toBe([]);
})->with([
    'no plans' => [[], 'plans'],
    'empty plans' => [['plans' => []], 'plans'],
    'two monthly plans' => [['plans' => [['interval' => 'month', 'amount' => 1900], ['interval' => 'month', 'amount' => 2900]]], 'plans.0.interval'],
    'a weekly plan' => [['plans' => [['interval' => 'week', 'amount' => 500]]], 'plans.0.interval'],
    'a free plan' => [['plans' => [['interval' => 'month', 'amount' => 0]]], 'plans.0.amount'],
    'a trial over 30 days' => [['plans' => [['interval' => 'month', 'amount' => 1900]], 'trial_days' => 31], 'trial_days'],
]);

it('needs payouts set up before a subscription price', function () {
    [$account, , $listing] = publisher();
    actingAsAccount($account, [Token::SCOPE_PUBLISH]);

    $this->putJson('/v1/publisher/extensions/'.$listing->slug.'/price', ['model' => 'subscription', 'plans' => [['interval' => 'month', 'amount' => 1900]]])
        ->assertStatus(422);
});

it('does not sell a subscription listing through the one-time checkout', function () {
    [, , $listing] = sellableListing(1900, [], ['model' => 'subscription', 'interval' => 'month']);
    [, $organization] = buyerOrganization();
    actingAsInstance(buyerInstance($organization));

    $this->postJson('/v1/instances/me/purchases/checkout', ['extension' => $listing->slug, 'return_url' => 'https://console.example/x'])
        ->assertStatus(422)
        ->assertExactJson(['errors' => ["{$listing->name} is sold as a subscription, which this registry cannot sell yet."]]);

    expect(Checkout::count())->toBe(0)
        ->and(stripe()->sent('post', '/v1/checkout/sessions'))->toBe([]);
});

it('sends the next release to review when a plan changes, but not for a new trial length', function () {
    [$account, $organization, $listing] = publisher();
    $organization->forceFill(['stripe_connect_id' => 'acct_123'])->save();
    actingAsAccount($account, [Token::SCOPE_PUBLISH]);
    $path = '/v1/publisher/extensions/'.$listing->slug.'/price';
    $plans = [['interval' => 'month', 'amount' => 1900], ['interval' => 'year', 'amount' => 19000]];

    $this->putJson($path, ['model' => 'subscription', 'plans' => $plans])->assertOk();
    publishedRelease($account, $listing, '1.0.0');

    $this->putJson($path, ['model' => 'subscription', 'plans' => $plans, 'trial_days' => 7])->assertOk();
    uploadRelease($account, $listing, '1.1.0', [], ['submit' => '1'])->assertCreated()->assertJsonMissingPath('review.reasons.'.ReviewPolicy::PRICING);
    Release::where('version', '1.1.0')->sole()->forceFill(['status' => Release::STATUS_PUBLISHED, 'published_at' => now()])->save();

    $plans[1]['amount'] = 15000;
    $this->putJson($path, ['model' => 'subscription', 'plans' => $plans, 'trial_days' => 7])->assertOk();
    uploadRelease($account, $listing, '1.2.0', [], ['submit' => '1'])
        ->assertCreated()
        ->assertJsonPath('review.required', true)
        ->assertJsonPath('review.reasons.'.ReviewPolicy::PRICING, 'Pricing changed from 19.00 USD a month or 190.00 USD a year (subscription) to 19.00 USD a month or 150.00 USD a year (subscription).');
});
