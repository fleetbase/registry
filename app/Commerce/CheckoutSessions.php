<?php

namespace App\Commerce;

use App\Models\Account;
use App\Models\Checkout;
use App\Models\Extension;
use App\Models\FacilitatorFee;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\Organization;
use App\Models\Price;
use App\Models\Subscription;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Starts a hosted Stripe Checkout Session for a buyer organization, with Stripe Tax and the
 * publisher liable (the charge is made on its behalf). The checkout row's public id is the
 * hand-off id on the success URL.
 *
 * A one-time price is `payment` mode: a destination charge to the publisher's connected account
 * with Fleetbase's facilitator fee as `application_fee_amount`. A subscription price is
 * `subscription` mode for the organization's Stripe customer: every invoice is a destination
 * charge with the fee as `application_fee_percent`, at the rate in force when it starts.
 */
class CheckoutSessions
{
    /**
     * @param  array{account?: ?Account, instance?: ?Instance, email?: ?string}  $buyer
     * @param  array{interval?: ?string, subscriptions?: bool}  $options  the plan to subscribe to
     *                                                                    (the listing's first when left out), and whether the caller can show a subscription
     */
    public function start(Extension $extension, Organization $organization, string $source, string $successUrl, string $cancelUrl, array $buyer = [], array $options = []): Checkout
    {
        $extension->loadMissing(['price', 'organization']);
        $this->assertPurchasable($extension, $organization, $buyer['instance'] ?? null);

        $price = $extension->price;
        $publisher = $extension->organization;
        $subscription = $price->isSubscription();
        $plan = $subscription ? $this->plan($extension, $organization, $options) : null;
        $amount = $plan['amount'] ?? $price->effective_amount;
        $stripePrice = $plan['stripe_price_id'] ?? $price->checkoutStripePriceId();
        $rate = FacilitatorFee::rateAt(now());
        $fee = FacilitatorFee::feeFor($amount, $rate);
        $expiresAt = now()->addMinutes(max(30, min(1440, (int) config('registry.commerce.checkout_expires_minutes', 60))));

        $checkout = Checkout::create([
            'extension_uuid' => $extension->uuid,
            'organization_uuid' => $organization->uuid,
            'account_uuid' => ($buyer['account'] ?? null)?->uuid,
            'instance_uuid' => ($buyer['instance'] ?? null)?->uuid,
            'source' => $source,
            'mode' => $subscription ? Checkout::MODE_SUBSCRIPTION : Checkout::MODE_PAYMENT,
            'status' => Checkout::STATUS_OPEN,
            'amount' => $amount,
            'currency' => $price->currency,
            'fee_amount' => $fee,
            'fee_rate_bps' => $rate,
            'price_snapshot' => $subscription
                ? ['model' => $price->model, 'amount' => $amount, 'interval' => $plan['interval'], 'trial_days' => $plan['trial_days'], 'currency' => $price->currency, 'stripe_price_id' => $stripePrice]
                : [
                    'model' => $price->model,
                    'amount' => (int) $price->amount,
                    'sale_amount' => $price->hasSaleAmount() ? (int) $price->sale_amount : null,
                    'on_sale' => $price->isOnSale(),
                    'currency' => $price->currency,
                    'stripe_price_id' => $stripePrice,
                ],
            'expires_at' => $expiresAt,
        ]);

        $metadata = array_filter([
            'handoff' => $checkout->public_id,
            'source' => $source,
            'extension' => $extension->public_id,
            'extension_uuid' => $extension->uuid,
            'organization' => $organization->public_id,
            'organization_uuid' => $organization->uuid,
            'account' => ($buyer['account'] ?? null)?->public_id,
            'instance' => ($buyer['instance'] ?? null)?->public_id,
            'fee_rate_bps' => (string) $rate,
        ]);

        $tax = (bool) config('registry.commerce.tax.enabled', true);
        $params = [
            'mode' => $checkout->mode,
            'line_items' => [['price' => $stripePrice, 'quantity' => 1]],
            'success_url' => static::withQuery($successUrl, ['handoff' => $checkout->public_id]),
            'cancel_url' => static::withQuery($cancelUrl, ['handoff' => $checkout->public_id, 'cancelled' => 1]),
            'client_reference_id' => $checkout->public_id,
            'expires_at' => $expiresAt->getTimestamp(),
            'metadata' => $metadata,
        ];

        // The publisher is the settlement merchant, so each charge settles in its country: a
        // platform in one region can then pay publishers in any country Stripe supports.
        if ($subscription) {
            $params['subscription_data'] = array_filter([
                'application_fee_percent' => $rate / 100,
                'transfer_data' => ['destination' => $publisher->stripe_connect_id],
                'on_behalf_of' => $publisher->stripe_connect_id,
                'trial_period_days' => $plan['trial_days'] ?: null,
                'description' => "{$extension->name} subscription",
                'metadata' => $metadata,
            ], fn ($value) => $value !== null);
        } else {
            $params['payment_intent_data'] = array_filter([
                'application_fee_amount' => $fee,
                'transfer_data' => ['destination' => $publisher->stripe_connect_id],
                'on_behalf_of' => $publisher->stripe_connect_id,
                'description' => "{$extension->name} licence",
                'metadata' => $metadata,
            ]);

            if (filled($buyer['email'] ?? null)) {
                $params['customer_email'] = $buyer['email'];
            }
        }

        if ($tax) {
            $params['automatic_tax'] = ['enabled' => true, 'liability' => ['type' => 'account', 'account' => $publisher->stripe_connect_id]];
            $params['tax_id_collection'] = ['enabled' => true];
        }

        try {
            if ($subscription) {
                // Stripe bills the organization's customer at each renewal. With Stripe Tax the
                // customer keeps the address and name entered at checkout, and the publisher
                // issues the invoices, as it is liable for their tax.
                $params['customer'] = app(Customers::class)->for($organization, $buyer['email'] ?? null);
                if ($tax) {
                    $params['customer_update'] = ['address' => 'auto', 'name' => 'auto'];
                    $params['subscription_data']['invoice_settings'] = ['issuer' => ['type' => 'account', 'account' => $publisher->stripe_connect_id]];
                }
            }

            $session = Stripe::client()->checkout->sessions->create($params, ['idempotency_key' => 'checkout:'.$checkout->uuid]);
        } catch (\Throwable $e) {
            $checkout->delete();

            throw $e;
        }

        $checkout->forceFill([
            'stripe_checkout_session_id' => $session->id,
            'checkout_url' => $session->url,
        ])->save();

        return $checkout;
    }

    /**
     * The plan a subscription checkout is for, with the trial this organization gets: the
     * listing's trial the first time it subscribes to the extension, none after that.
     *
     * @return array{interval: string, amount: int, stripe_price_id: string, trial_days: int}
     */
    protected function plan(Extension $extension, Organization $organization, array $options): array
    {
        $price = $extension->price;

        if (! Price::subscriptionsEnabled()) {
            throw new UnprocessableEntityHttpException("{$extension->name} is sold as a subscription, which this registry cannot sell yet.");
        }

        // An older console shows every paid extension behind a Buy button: it must not start a
        // subscription its operator was not told about.
        if (! ($options['subscriptions'] ?? false)) {
            throw new UnprocessableEntityHttpException("{$extension->name} is sold as a subscription. Update the Extensions module in your console to subscribe to it.");
        }

        $interval = $options['interval'] ?? $price->plans()[0]['interval'];
        $amount = $price->amountFor($interval);
        if ($amount === null) {
            throw new UnprocessableEntityHttpException("{$extension->name} has no ".($interval === Price::INTERVAL_YEAR ? 'yearly' : 'monthly').' plan.');
        }

        $held = Subscription::query()->where('extension_uuid', $extension->uuid)->where('organization_uuid', $organization->uuid);
        if ((clone $held)->live()->exists()) {
            throw new ConflictHttpException("{$organization->name} already subscribes to {$extension->name}.");
        }

        $licensed = Licence::query()->active()
            ->where('extension_uuid', $extension->uuid)
            ->where('organization_uuid', $organization->uuid)
            ->where('kind', Licence::KIND_PAID)
            ->whereNull('instance_uuids')
            ->exists();
        if ($licensed) {
            throw new ConflictHttpException("{$organization->name} already holds a licence for {$extension->name}.");
        }

        if (! $price->stripePriceIdFor($interval)) {
            app(PriceCatalog::class)->sync($price, $extension)->save();
        }

        return [
            'interval' => $interval,
            'amount' => $amount,
            'stripe_price_id' => (string) $price->stripePriceIdFor($interval),
            'trial_days' => $held->exists() ? 0 : $price->trialDays(),
        ];
    }

    /**
     * Refuse a checkout that cannot or need not happen, with the reason the buyer sees.
     */
    protected function assertPurchasable(Extension $extension, Organization $organization, ?Instance $instance): void
    {
        if ($extension->status !== Extension::STATUS_PUBLISHED) {
            throw new UnprocessableEntityHttpException('This extension is not published.');
        }

        if (! $extension->isPaid()) {
            throw new UnprocessableEntityHttpException("{$extension->name} is free: install it without buying.");
        }

        if ($instance && $extension->hosting !== Extension::HOSTING_BOTH && $extension->hosting !== $instance->hostingKind()) {
            throw new UnprocessableEntityHttpException('This extension is only available for '.(Extension::HOSTING_INSTANCE_LABELS[$extension->hosting] ?? $extension->hosting).' instances.');
        }

        if ($extension->organization_uuid === $organization->uuid) {
            throw new ConflictHttpException("{$organization->name} publishes {$extension->name} and already has access to it.");
        }

        // Listings are sold in USD; a price kept from before (an import) is repriced by its publisher first.
        if (strtoupper((string) $extension->price->currency) !== Price::CURRENCY) {
            throw new UnprocessableEntityHttpException("{$extension->name} cannot be bought right now: its publisher has to set a price in USD.");
        }

        // Imported listings and accounts (registry:import) have no Stripe state yet: read it now.
        $publisher = $extension->organization;
        if ($publisher?->hasStripeAccount() && $publisher->stripeState() === []) {
            app(ConnectAccounts::class)->refresh($publisher);
        }
        if ($publisher?->canReceivePayments() && ! $extension->price->checkoutStripePriceId()) {
            app(PriceCatalog::class)->sync($extension->price, $extension)->save();
        }

        if (! $publisher?->canReceivePayments() || ! $extension->price->checkoutStripePriceId()) {
            throw new UnprocessableEntityHttpException("{$extension->name} cannot be bought right now: its publisher has not finished setting up payouts.");
        }
    }

    /**
     * Add query parameters to a URL, keeping its own.
     */
    public static function withQuery(string $url, array $query): string
    {
        $fragment = '';
        if (($hash = strpos($url, '#')) !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }

        return $url.(str_contains($url, '?') ? '&' : '?').Arr::query($query).$fragment;
    }
}
