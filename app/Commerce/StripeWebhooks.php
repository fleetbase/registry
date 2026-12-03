<?php

namespace App\Commerce;

use App\Mail\DisputeOpenedMail;
use App\Mail\PurchaseReceiptMail;
use App\Mail\SubscriptionMail;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Licence;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\Subscription;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Account as StripeAccount;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Dispute;
use Stripe\Event as StripeEvent;
use Stripe\Invoice;
use Stripe\Subscription as StripeSubscription;

/**
 * Handles verified Stripe events. Each event id is stored once in `events.external_id`, in the
 * same transaction as its effects, so a redelivery is a no-op and a failure (answered 500) is
 * retried by Stripe with nothing half-written.
 */
class StripeWebhooks
{
    public const PROCESSED = 'processed';

    public const DUPLICATE = 'duplicate';

    public const IGNORED = 'ignored';

    public const HANDLED = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
        'checkout.session.expired',
        'charge.refunded',
        'charge.dispute.created',
        'account.updated',
        'invoice.paid',
        'invoice.payment_failed',
        'invoice.finalization_failed',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'customer.subscription.trial_will_end',
    ];

    /** Mail to send once the transaction commits. */
    protected array $mail = [];

    public function handle(StripeEvent $event): string
    {
        if (! in_array($event->type, self::HANDLED, true)) {
            return self::IGNORED;
        }

        if (Event::query()->where('external_id', $event->id)->exists()) {
            return self::DUPLICATE;
        }

        $this->mail = [];

        try {
            DB::transaction(function () use ($event) {
                Event::create([
                    'kind' => 'stripe.'.$event->type,
                    'external_id' => $event->id,
                    'payload' => array_filter([
                        'object' => $event->data->object->id ?? null,
                        'account' => $event->account ?? null,
                        'livemode' => (bool) $event->livemode,
                    ], fn ($value) => $value !== null),
                ]);

                $object = $event->data->object;
                match ($event->type) {
                    'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->completed($object),
                    'checkout.session.expired' => $this->expired($object),
                    'charge.refunded' => $this->refunded($object),
                    'charge.dispute.created' => $this->disputed($object),
                    'account.updated' => $this->accountUpdated($object),
                    'invoice.paid' => $this->subscriptions()->recordInvoice($object),
                    'invoice.payment_failed' => $this->invoiceFailed($object),
                    'invoice.finalization_failed' => $this->invoiceUnbillable($object),
                    'customer.subscription.updated', 'customer.subscription.deleted' => $this->subscriptionChanged($object),
                    'customer.subscription.trial_will_end' => $this->trialEnding($object),
                };
            });
        } catch (UniqueConstraintViolationException) {
            // Delivered twice at once: the other delivery stored the event.
            return self::DUPLICATE;
        }

        foreach ($this->mail as [$to, $mailable]) {
            rescue(fn () => Mail::to($to)->send($mailable));
        }

        return self::PROCESSED;
    }

    /**
     * A paid session creates the purchase and a paid licence, and completes the hand-off.
     * Sessions paid later (bank debits) wait for `async_payment_succeeded`.
     */
    protected function completed(Session $session): void
    {
        if (! in_array($session->payment_status, ['paid', 'no_payment_required'], true)) {
            return;
        }

        if ($session->mode === Checkout::MODE_SUBSCRIPTION) {
            $this->subscribed($session);

            return;
        }

        if (Purchase::query()->where('stripe_checkout_session_id', $session->id)->exists()) {
            return;
        }

        $checkout = Checkout::query()->where('stripe_checkout_session_id', $session->id)->lockForUpdate()->first()
            ?? Checkout::findById($session->metadata['handoff'] ?? null);
        $extension = Extension::find($checkout?->extension_uuid ?? ($session->metadata['extension_uuid'] ?? null));
        $organization = Organization::find($checkout?->organization_uuid ?? ($session->metadata['organization_uuid'] ?? null));

        if (! $extension || ! $organization) {
            Log::warning('Stripe checkout session without a registry checkout', ['session' => $session->id]);

            return;
        }

        $intent = $session->payment_intent
            ? Stripe::client()->paymentIntents->retrieve(is_string($session->payment_intent) ? $session->payment_intent : $session->payment_intent->id, ['expand' => ['latest_charge']])
            : null;
        $charge = $intent?->latest_charge instanceof Charge ? $intent->latest_charge : null;

        $total = (int) $session->amount_total;
        $fee = (int) ($intent?->application_fee_amount ?? $checkout?->fee_amount ?? 0);
        $email = $session->customer_details['email'] ?? $session->customer_email ?? null;

        $purchase = Purchase::create([
            'extension_uuid' => $extension->uuid,
            'buyer_organization_uuid' => $organization->uuid,
            'buyer_account_uuid' => $checkout?->account_uuid,
            'price_snapshot' => $checkout?->price_snapshot,
            'amount_total' => $total,
            'fee_amount' => $fee,
            'net_amount' => $total - $fee,
            'currency' => strtoupper((string) $session->currency),
            'stripe_checkout_session_id' => $session->id,
            'stripe_payment_intent_id' => $intent?->id,
            'status' => Purchase::STATUS_PAID,
            'receipt_url' => $charge?->receipt_url,
            'meta' => array_filter([
                'handoff' => $checkout?->public_id,
                'source' => $checkout?->source,
                'instance_uuid' => $checkout?->instance_uuid,
                'amount_subtotal' => (int) $session->amount_subtotal,
                'amount_tax' => (int) ($session->total_details['amount_tax'] ?? 0),
                'fee_rate_bps' => $checkout?->fee_rate_bps ?? (int) ($session->metadata['fee_rate_bps'] ?? 0),
                'customer_email' => $email,
                'stripe_charge_id' => $charge?->id,
                'stripe_account' => $intent?->transfer_data['destination'] ?? null,
            ], fn ($value) => $value !== null),
        ]);

        $licence = Licence::create([
            'extension_uuid' => $extension->uuid,
            'organization_uuid' => $organization->uuid,
            'purchase_uuid' => $purchase->uuid,
            'kind' => Licence::KIND_PAID,
            'max_activations' => (int) config('registry.commerce.max_activations', 5),
            'status' => Licence::STATUS_ACTIVE,
        ]);

        $checkout?->forceFill([
            'status' => Checkout::STATUS_COMPLETE,
            'purchase_uuid' => $purchase->uuid,
            'completed_at' => now(),
        ])->save();

        Event::record('purchase.completed', $purchase, $checkout?->account, [
            'extension' => $extension->public_id,
            'organization' => $organization->public_id,
            'licence' => $licence->public_id,
            'amount_total' => $total,
            'fee_amount' => $fee,
        ]);

        if ($email) {
            $this->mail[] = [$email, new PurchaseReceiptMail($purchase)];
        }
    }

    /**
     * A completed subscription checkout: the subscription and its licence come from Stripe's
     * subscription (`Subscriptions::sync`), and the hand-off completes. The first invoice's
     * purchase arrives with `invoice.paid`, before or after this event; a trial has none yet.
     */
    protected function subscribed(Session $session): void
    {
        $id = is_string($session->subscription) ? $session->subscription : ($session->subscription->id ?? null);
        $subscription = $id ? $this->subscriptions()->sync($id) : null;

        if (! $subscription) {
            Log::warning('Stripe subscription checkout without a registry subscription', ['session' => $session->id]);

            return;
        }

        $checkout = Checkout::query()->where('stripe_checkout_session_id', $session->id)->lockForUpdate()->first()
            ?? Checkout::findById($session->metadata['handoff'] ?? null);

        $this->subscriptions()->rememberEmail($subscription, $session->customer_details['email'] ?? $session->customer_email ?? null);

        if ($checkout && $checkout->status !== Checkout::STATUS_COMPLETE) {
            // A paid start is announced by its receipt (`invoice.paid`); a trial has none.
            if ($subscription->status === Subscription::STATUS_TRIALING) {
                $this->subscriptions()->notify($subscription, SubscriptionMail::STARTED);
            }

            $checkout->forceFill([
                'status' => Checkout::STATUS_COMPLETE,
                'subscription_uuid' => $subscription->uuid,
                'purchase_uuid' => $checkout->purchase_uuid ?? $subscription->purchases()->oldest('id')->value('uuid'),
                'completed_at' => now(),
            ])->save();
        }
    }

    /**
     * A renewal the card refused. Stripe marks the subscription past due and retries; the buyer
     * keeps access until Stripe gives up and cancels it.
     */
    protected function invoiceFailed(Invoice $invoice): void
    {
        $subscription = ($id = Subscriptions::subscriptionOf($invoice)) ? $this->subscriptions()->sync($id) : null;

        if ($subscription) {
            Event::record('subscription.payment_failed', $subscription, null, ['invoice' => $invoice->id, 'attempts' => (int) ($invoice['attempt_count'] ?? 0)]);
            // Once per invoice: Stripe retries several times.
            if ((int) ($invoice['attempt_count'] ?? 1) <= 1 && $subscription->isLive()) {
                $this->subscriptions()->notify($subscription, SubscriptionMail::PAYMENT_FAILED);
            }
        }
    }

    /**
     * A renewal Stripe could not bill at all, which is what happens when the publisher's account
     * can no longer receive transfers: the invoice stays a draft, nobody is charged, and Stripe
     * keeps the subscription active into the new period. End it, so the buyer does not keep the
     * extension without paying, and tell staff.
     */
    protected function invoiceUnbillable(Invoice $invoice): void
    {
        $subscription = ($id = Subscriptions::subscriptionOf($invoice)) ? $this->subscriptions()->sync($id) : null;

        if (! $subscription) {
            return;
        }

        $error = $invoice['last_finalization_error']['message'] ?? null;
        Log::warning('A subscription renewal could not be billed', ['subscription' => $subscription->public_id, 'invoice' => $invoice->id, 'error' => $error]);
        Event::record('subscription.unbillable', $subscription, null, array_filter(['invoice' => $invoice->id, 'error' => $error]));

        $this->subscriptions()->end($subscription, 'unbillable');
    }

    protected function subscriptionChanged(StripeSubscription $subscription): void
    {
        $this->subscriptions()->sync($subscription->id);
    }

    /**
     * Three days before a trial's first charge (the Stripe account's setting).
     */
    protected function trialEnding(StripeSubscription $stripe): void
    {
        $subscription = $this->subscriptions()->sync($stripe->id);

        if ($subscription && $subscription->status === Subscription::STATUS_TRIALING && ! $subscription->cancel_at_period_end) {
            $this->subscriptions()->notify($subscription, SubscriptionMail::TRIAL_ENDING);
        }
    }

    protected function subscriptions(): Subscriptions
    {
        return app(Subscriptions::class);
    }

    protected function expired(Session $session): void
    {
        Checkout::query()
            ->where('stripe_checkout_session_id', $session->id)
            ->where('status', Checkout::STATUS_OPEN)
            ->update(['status' => Checkout::STATUS_EXPIRED, 'updated_at' => now()]);
    }

    /**
     * A full refund marks the purchase refunded and revokes its licence (new installs and updates
     * stop; running instances keep working). A partial refund is recorded on the purchase only.
     */
    protected function refunded(Charge $charge): void
    {
        $purchase = $this->purchaseFor($charge->payment_intent);
        if (! $purchase) {
            return;
        }

        $meta = array_merge((array) $purchase->meta, ['amount_refunded' => (int) $charge->amount_refunded]);

        if (! $charge->refunded) {
            $purchase->forceFill(['meta' => $meta])->save();
            Event::record('purchase.partially_refunded', $purchase, null, ['amount_refunded' => (int) $charge->amount_refunded]);

            return;
        }

        $purchase->forceFill([
            'status' => Purchase::STATUS_REFUNDED,
            'meta' => $meta + ['refunded_at' => now()->toIso8601String()],
        ])->save();

        // A subscription ends with the full refund of its latest invoice; refunding an older one
        // gives the money back and changes nothing else.
        if ($this->isLatestOf($purchase)) {
            $this->revoke($purchase, 'refunded');
        }

        Event::record('purchase.refunded', $purchase, null, ['amount_refunded' => (int) $charge->amount_refunded]);
    }

    /**
     * A dispute flags the purchase and revokes its licence at once (disputes are a common way to
     * try to keep an extension for free), and tells staff. Staff reinstate the licence if the
     * dispute is won (POST /v1/admin/licences/{id}/reinstate).
     */
    protected function disputed(Dispute $dispute): void
    {
        $purchase = $this->purchaseFor($dispute->payment_intent);
        if (! $purchase) {
            return;
        }

        $purchase->forceFill([
            'status' => $purchase->status === Purchase::STATUS_REFUNDED ? $purchase->status : Purchase::STATUS_DISPUTED,
            'meta' => array_merge((array) $purchase->meta, [
                'dispute' => [
                    'id' => $dispute->id,
                    'reason' => $dispute->reason,
                    'status' => $dispute->status,
                    'amount' => (int) $dispute->amount,
                    'opened_at' => now()->toIso8601String(),
                ],
            ]),
        ])->save();

        $this->revoke($purchase, 'disputed');
        Event::record('purchase.disputed', $purchase, null, ['dispute' => $dispute->id, 'reason' => $dispute->reason]);

        foreach ((array) config('registry.commerce.notify', []) as $to) {
            $this->mail[] = [$to, new DisputeOpenedMail($purchase)];
        }
    }

    /**
     * Revoke the purchase's active licence: new installs and updates stop; running instances keep
     * their seat. A subscription's purchase also ends the subscription at once, and revokes the
     * subscription's licence whichever invoice the purchase is.
     */
    protected function revoke(Purchase $purchase, string $reason): void
    {
        $subscription = $purchase->subscription_uuid ? Subscription::query()->where('uuid', $purchase->subscription_uuid)->first() : null;
        $licences = $subscription
            ? Licence::query()->where('uuid', $subscription->licence_uuid)->where('subscription_uuid', $subscription->uuid)
            : $purchase->licence();

        if ($subscription) {
            $this->subscriptions()->end($subscription, $reason);
        }

        $licences->where('status', Licence::STATUS_ACTIVE)->get()->each(function (Licence $licence) use ($reason) {
            $licence->forceFill([
                'status' => Licence::STATUS_REVOKED,
                'meta' => array_merge((array) $licence->meta, ['revoked_reason' => $reason, 'revoked_at' => now()->toIso8601String()]),
            ])->save();
        });
    }

    protected function accountUpdated(StripeAccount $account): void
    {
        $organization = Organization::query()->where('stripe_connect_id', $account->id)->first();

        if ($organization) {
            app(ConnectAccounts::class)->sync($organization, $account);
            // Renewals cannot be billed for a publisher that cannot be paid.
            $this->subscriptions()->followPayouts($organization);
        }
    }

    /**
     * A one-time purchase, or the most recent paid invoice of its subscription.
     */
    protected function isLatestOf(Purchase $purchase): bool
    {
        return $purchase->subscription_uuid === null
            || ! Purchase::query()->where('subscription_uuid', $purchase->subscription_uuid)->where('id', '>', $purchase->id)->exists();
    }

    protected function purchaseFor(mixed $paymentIntent): ?Purchase
    {
        $id = is_string($paymentIntent) ? $paymentIntent : ($paymentIntent->id ?? null);

        return $id ? Purchase::query()->where('stripe_payment_intent_id', $id)->lockForUpdate()->first() : null;
    }
}
