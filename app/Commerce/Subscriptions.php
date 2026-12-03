<?php

namespace App\Commerce;

use App\Mail\SubscriptionMail;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Extension;
use App\Models\FacilitatorFee;
use App\Models\Licence;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Charge;
use Stripe\Exception\InvalidRequestException;
use Stripe\Invoice;
use Stripe\Subscription as StripeSubscription;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Keeps the registry's subscriptions in line with Stripe. `sync` is the only writer of a
 * subscription row and of its licence's expiry: webhooks and the hourly reconcile hand it the
 * subscription as Stripe has it now, so late, repeated or out-of-order events cannot leave a wrong
 * state. Each paid invoice becomes a purchase row.
 *
 * Only subscriptions this registry started are touched: their Stripe metadata names the
 * extension and the buyer organization. The Stripe account may carry other subscriptions.
 */
class Subscriptions
{
    /** Why a subscription is set to end, or ended, kept in its Stripe metadata as `cancel_reason`. */
    public const REASON_BUYER = 'buyer';

    public const REASON_PAYOUTS = 'publisher_payouts';

    public const REASON_LISTING = 'listing';

    public const REASON_STAFF = 'staff';

    /**
     * Days a licence outlives the period Stripe says is paid. If webhooks stop arriving, access
     * then ends on its own shortly after the paid period.
     */
    public static function graceDays(): int
    {
        return max(0, (int) config('registry.commerce.subscriptions.grace_days', 3));
    }

    /**
     * Write the subscription as Stripe has it, and set its licence to match. Returns null for a
     * Stripe subscription that is not the registry's.
     */
    public function sync(string|StripeSubscription $stripe): ?Subscription
    {
        if (is_string($stripe)) {
            $stripe = Stripe::client()->subscriptions->retrieve($stripe);
        }

        return DB::transaction(function () use ($stripe) {
            $subscription = Subscription::query()->where('stripe_subscription_id', $stripe->id)->lockForUpdate()->first();
            $created = $subscription === null;

            if ($created) {
                $subscription = $this->start($stripe);
                if (! $subscription) {
                    return null;
                }
            }

            $was = ['status' => $subscription->status, 'cancelling' => (bool) $subscription->cancel_at_period_end];
            $item = $stripe->items->data[0] ?? null;
            $price = $item['price'] ?? null;
            $cancelAt = $stripe['cancel_at'] ?? null;

            $subscription->forceFill([
                'stripe_customer_id' => static::id($stripe['customer'] ?? null),
                'status' => (string) $stripe->status,
                'interval' => $price['recurring']['interval'] ?? $subscription->interval,
                'amount' => (int) ($price['unit_amount'] ?? $subscription->amount),
                'currency' => strtoupper((string) ($stripe['currency'] ?? $price['currency'] ?? $subscription->currency ?? 'USD')),
                'cancel_at_period_end' => (bool) ($stripe['cancel_at_period_end'] ?? false) || $cancelAt !== null,
                // Since API version 2025-03-31 the period is on the item, not the subscription.
                'current_period_start' => static::time($item['current_period_start'] ?? $stripe['current_period_start'] ?? null),
                'current_period_end' => static::time($item['current_period_end'] ?? $stripe['current_period_end'] ?? null),
                'trial_ends_at' => static::time($stripe['trial_end'] ?? null),
                'canceled_at' => static::time($stripe['canceled_at'] ?? null),
                'ended_at' => static::time($stripe['ended_at'] ?? null),
            ]);

            // Why the registry cancelled it (set by cancelAtPeriodEnd and end), kept in Stripe so a
            // sync from any process sees it.
            $reason = $stripe->metadata['cancel_reason'] ?? null;
            $subscription->meta = array_filter(array_merge((array) $subscription->meta, ['cancel_reason' => $reason]), fn ($value) => $value !== null);
            $subscription->save();

            $this->applyToLicence($subscription);

            if ($created) {
                Event::record('subscription.started', $subscription, $subscription->account, [
                    'extension' => $subscription->extension?->public_id,
                    'organization' => $subscription->organization?->public_id,
                    'status' => $subscription->status,
                    'interval' => $subscription->interval,
                    'amount' => (int) $subscription->amount,
                ]);
            } elseif ($was['status'] !== $subscription->status) {
                Event::record($subscription->hasEnded() ? 'subscription.ended' : 'subscription.status_changed', $subscription, null, array_filter([
                    'from' => $was['status'],
                    'to' => $subscription->status,
                    'reason' => $subscription->meta['cancel_reason'] ?? null,
                ]));
                if ($subscription->hasEnded()) {
                    $this->notify($subscription, SubscriptionMail::ENDED);
                }
            } elseif ($was['cancelling'] !== (bool) $subscription->cancel_at_period_end) {
                Event::record($subscription->cancel_at_period_end ? 'subscription.cancel_scheduled' : 'subscription.resumed', $subscription, null, array_filter([
                    'ends_at' => $subscription->current_period_end?->toIso8601String(),
                    'reason' => $subscription->meta['cancel_reason'] ?? null,
                ]));
                if ($subscription->cancel_at_period_end && $subscription->isLive()) {
                    $this->notify($subscription, SubscriptionMail::CANCEL_SCHEDULED);
                }
            }

            return $subscription;
        });
    }

    /**
     * Record a paid invoice as a purchase: the first payment and every renewal. Corrects the
     * facilitator fee, which Stripe takes as a percentage of the invoice total including tax, to
     * the registry's rate on the amount before tax. A zero invoice (the start of a trial) only
     * syncs the subscription. Returns null when the invoice is not a registry subscription's.
     */
    public function recordInvoice(string|Invoice $invoice): ?Purchase
    {
        $invoice = Stripe::client()->invoices->retrieve(is_string($invoice) ? $invoice : $invoice->id, ['expand' => ['payments']]);
        $subscription = ($id = static::subscriptionOf($invoice)) ? $this->sync($id) : null;

        if (! $subscription) {
            return null;
        }

        $total = (int) ($invoice['amount_paid'] ?? 0);
        if ($invoice->status !== 'paid' || $total <= 0) {
            return null;
        }

        return DB::transaction(function () use ($invoice, $subscription, $total) {
            if ($existing = Purchase::query()->where('stripe_invoice_id', $invoice->id)->lockForUpdate()->first()) {
                return $existing;
            }

            $intentId = null;
            foreach ($invoice['payments']['data'] ?? [] as $payment) {
                $intentId ??= static::id($payment['payment']['payment_intent'] ?? null);
            }
            $intent = $intentId ? Stripe::client()->paymentIntents->retrieve($intentId, ['expand' => ['latest_charge']]) : null;
            $charge = ($intent['latest_charge'] ?? null) instanceof Charge ? $intent->latest_charge : null;

            $beforeTax = (int) ($invoice['total_excluding_tax'] ?? $invoice['subtotal'] ?? $total);
            $charged = (int) ($charge['application_fee_amount'] ?? $intent['application_fee_amount'] ?? 0);
            $fee = FacilitatorFee::feeFor($beforeTax, (int) $subscription->fee_rate_bps);
            $refunded = $charged > $fee ? $this->refundFee($invoice, $charge, $charged - $fee) : 0;
            $kept = $charged > 0 ? $charged - $refunded : $fee;

            $line = $invoice['lines']['data'][0] ?? null;
            $first = ($invoice['billing_reason'] ?? null) === 'subscription_create';
            $checkout = Checkout::findById($subscription->meta['handoff'] ?? null);

            $purchase = Purchase::create([
                'extension_uuid' => $subscription->extension_uuid,
                'buyer_organization_uuid' => $subscription->organization_uuid,
                'buyer_account_uuid' => $subscription->account_uuid,
                'subscription_uuid' => $subscription->uuid,
                'price_snapshot' => $subscription->price_snapshot,
                'amount_total' => $total,
                'fee_amount' => $kept,
                'net_amount' => $total - $kept,
                'currency' => strtoupper((string) $invoice->currency),
                'stripe_invoice_id' => $invoice->id,
                'stripe_payment_intent_id' => $intent?->id,
                'status' => Purchase::STATUS_PAID,
                'receipt_url' => $charge['receipt_url'] ?? $invoice['hosted_invoice_url'] ?? null,
                'meta' => array_filter([
                    'handoff' => $first ? $checkout?->public_id : null,
                    'source' => $checkout?->source,
                    'instance_uuid' => $subscription->instance_uuid,
                    'billing_reason' => $invoice['billing_reason'] ?? null,
                    'period_start' => static::time($line['period']['start'] ?? null)?->toIso8601String(),
                    'period_end' => static::time($line['period']['end'] ?? null)?->toIso8601String(),
                    'amount_subtotal' => $beforeTax,
                    'amount_tax' => max(0, $total - $beforeTax),
                    'fee_rate_bps' => (int) $subscription->fee_rate_bps,
                    'fee_charged' => $charged ?: null,
                    'fee_refunded' => $refunded ?: null,
                    'fee_excess' => $charged > $fee && $refunded === 0 ? $charged - $fee : null,
                    'customer_email' => $invoice['customer_email'] ?? null,
                    'stripe_charge_id' => $charge?->id,
                    'stripe_account' => $intent['transfer_data']['destination'] ?? null,
                ], fn ($value) => $value !== null),
            ]);

            // The licence points at the latest paid invoice, so a hand-off and a full refund of
            // that invoice both find it.
            $subscription->licence?->forceFill(['purchase_uuid' => $purchase->uuid])->save();

            if ($first && $checkout && $checkout->purchase_uuid === null) {
                $checkout->forceFill(['purchase_uuid' => $purchase->uuid])->save();
            }

            $this->rememberEmail($subscription, $invoice['customer_email'] ?? null);
            $this->notify($subscription, SubscriptionMail::RECEIPT, $purchase);

            Event::record($first ? 'subscription.paid' : 'subscription.renewed', $purchase, $subscription->account, [
                'subscription' => $subscription->public_id,
                'extension' => $subscription->extension?->public_id,
                'organization' => $subscription->organization?->public_id,
                'amount_total' => $total,
                'fee_amount' => $kept,
            ]);

            return $purchase;
        });
    }

    /**
     * The buyer cancels: the subscription runs to the end of the paid period, then ends. Asking
     * again changes nothing. A subscription that has ended cannot be cancelled.
     */
    public function cancelForBuyer(Subscription $subscription): Subscription
    {
        if (! $subscription->isLive()) {
            throw new ConflictHttpException('This subscription has already ended.');
        }

        return $subscription->cancel_at_period_end ? $subscription : $this->cancelAtPeriodEnd($subscription, self::REASON_BUYER);
    }

    /**
     * The buyer undoes a pending cancellation. Refused once the subscription has ended, and when
     * the buyer did not choose the cancellation: its publisher cannot be paid, the listing is no
     * longer sold, or staff set it to end.
     */
    public function resumeForBuyer(Subscription $subscription): Subscription
    {
        if (! $subscription->isLive()) {
            throw new ConflictHttpException('This subscription has ended. Subscribe again from the extension\'s page.');
        }

        if (! $subscription->cancel_at_period_end) {
            return $subscription;
        }

        $refusal = match ($subscription->meta['cancel_reason'] ?? null) {
            null, self::REASON_BUYER => null,
            self::REASON_PAYOUTS => 'its publisher cannot take payments right now.',
            self::REASON_LISTING => 'the extension is no longer sold.',
            default => 'Fleetbase set it to end.',
        };
        if ($refusal) {
            throw new ConflictHttpException("This subscription cannot be resumed: {$refusal}");
        }

        return $this->resume($subscription);
    }

    /**
     * A link to Stripe's customer portal for the organization: its card and its invoices. Uses
     * the registry's portal configuration when one is set (`STRIPE_PORTAL_CONFIGURATION`), else
     * the Stripe account's default.
     */
    public function portalUrl(Organization $organization, string $returnUrl): string
    {
        if (blank($organization->stripe_customer_id)) {
            throw new ConflictHttpException("{$organization->name} has no subscriptions to manage yet.");
        }

        return Stripe::client()->billingPortal->sessions->create(array_filter([
            'customer' => $organization->stripe_customer_id,
            'return_url' => $returnUrl,
            'configuration' => config('services.stripe.portal_configuration'),
        ]))->url;
    }

    /**
     * Keep the email the buyer gave Stripe, so notices reach whoever pays.
     */
    public function rememberEmail(Subscription $subscription, ?string $email): void
    {
        if (filled($email) && ($subscription->meta['email'] ?? null) !== $email) {
            $subscription->forceFill(['meta' => array_merge((array) $subscription->meta, ['email' => $email])])->save();
        }
    }

    /**
     * Email the buyer about the subscription once the surrounding transaction commits. Never
     * throws: a mail failure must not undo what Stripe reported.
     */
    public function notify(Subscription $subscription, string $kind, ?Purchase $purchase = null): void
    {
        $to = $subscription->meta['email'] ?? $subscription->account?->email;
        if (blank($to)) {
            return;
        }

        DB::afterCommit(fn () => rescue(fn () => Mail::to($to)->send(new SubscriptionMail($subscription, $kind, $purchase))));
    }

    /**
     * Stop the subscription renewing: it runs to the end of the paid period, then ends. The
     * buyer keeps access until then, and `resume` undoes it.
     */
    public function cancelAtPeriodEnd(Subscription $subscription, string $reason): Subscription
    {
        $stripe = Stripe::client()->subscriptions->update($subscription->stripe_subscription_id, [
            'cancel_at_period_end' => true,
            'metadata' => ['cancel_reason' => $reason],
        ]);

        return $this->sync($stripe) ?? $subscription;
    }

    /**
     * Undo a pending cancellation, before the period ends.
     */
    public function resume(Subscription $subscription): Subscription
    {
        $stripe = Stripe::client()->subscriptions->update($subscription->stripe_subscription_id, [
            'cancel_at_period_end' => false,
            'metadata' => ['cancel_reason' => ''],
        ]);

        return $this->sync($stripe) ?? $subscription;
    }

    /**
     * End the subscription now, with no final invoice and no partial refund: after a dispute, a
     * full refund of its latest invoice, or a renewal Stripe could not bill.
     */
    public function end(Subscription $subscription, string $reason): Subscription
    {
        if ($subscription->hasEnded()) {
            return $subscription;
        }

        $client = Stripe::client();

        try {
            $client->subscriptions->update($subscription->stripe_subscription_id, ['metadata' => ['cancel_reason' => $reason]]);
            $stripe = $client->subscriptions->cancel($subscription->stripe_subscription_id, ['invoice_now' => false, 'prorate' => false]);
        } catch (InvalidRequestException $e) {
            // Already cancelled on Stripe's side: read what it says now.
            $stripe = $client->subscriptions->retrieve($subscription->stripe_subscription_id);
            if (! in_array($stripe->status, Subscription::ENDED, true)) {
                throw $e;
            }
        }

        return $this->sync($stripe) ?? $subscription;
    }

    /**
     * A publisher that can no longer receive transfers cannot be paid for renewals: Stripe
     * leaves each renewal invoice unbilled and keeps the subscription active. Set its extensions'
     * subscriptions to cancel at period end, and undo that if payouts come back in time.
     *
     * @return int how many subscriptions changed
     */
    public function followPayouts(Organization $publisher): int
    {
        return $this->follow(
            Subscription::query()->whereIn('extension_uuid', $publisher->extensions()->pluck('uuid')),
            $publisher->canReceivePayments(),
            self::REASON_PAYOUTS,
        );
    }

    /**
     * A listing that is suspended, or that its publisher made free, should not go on charging:
     * its subscriptions are set to cancel at period end, and resumed if the listing is sold
     * again before then. A change of price or a switch to a one-time price leaves them running
     * on the price they started with.
     *
     * @return int how many subscriptions changed
     */
    public function followListing(Extension $extension): int
    {
        return $this->follow(Subscription::query()->where('extension_uuid', $extension->uuid), static::sold($extension), self::REASON_LISTING);
    }

    /**
     * Whether a listing is still sold: paid, and not suspended or removed.
     */
    public static function sold(Extension $extension): bool
    {
        $extension->loadMissing('price');

        return ! $extension->trashed() && $extension->status !== Extension::STATUS_SUSPENDED && $extension->isPaid();
    }

    /**
     * Staff cancel a subscription: at the end of the paid period, or at once (no refund; refund
     * the invoice separately when one is due). The buyer cannot resume it.
     */
    public function cancelForStaff(Subscription $subscription, bool $now = false): Subscription
    {
        if (! $subscription->isLive()) {
            throw new ConflictHttpException('This subscription has already ended.');
        }

        return $now ? $this->end($subscription, self::REASON_STAFF) : $this->cancelAtPeriodEnd($subscription, self::REASON_STAFF);
    }

    /**
     * Set the live subscriptions in `$query` to cancel at period end for `$reason` when they can
     * no longer renew, or resume the ones cancelled for that reason when they can again. One is
     * resumed only if nothing else stands in the way: its publisher can be paid and its listing
     * is sold.
     */
    protected function follow(Builder $query, bool $able, string $reason): int
    {
        // Without Stripe there is nothing to change, and no subscription could have started.
        if (! Stripe::configured()) {
            return 0;
        }

        $changed = 0;

        $query
            ->live()
            // Not able: those still set to renew. Able again: those set to cancel.
            ->where('cancel_at_period_end', $able)
            ->with(['extension' => fn ($q) => $q->withTrashed()->with(['price', 'organization'])])
            ->get()
            ->each(function (Subscription $subscription) use ($able, $reason, &$changed) {
                if ($able && (($subscription->meta['cancel_reason'] ?? null) !== $reason || ! static::renewable($subscription))) {
                    return;
                }

                // One subscription Stripe refuses must not undo the change for the rest.
                try {
                    $able ? $this->resume($subscription) : $this->cancelAtPeriodEnd($subscription, $reason);
                    $changed++;
                } catch (\Throwable $e) {
                    Log::warning('Could not change a subscription that can no longer renew, or can again', ['subscription' => $subscription->public_id, 'reason' => $reason, 'error' => $e->getMessage()]);
                }
            });

        return $changed;
    }

    /**
     * Whether Stripe could bill the next renewal and the buyer would get what they pay for.
     */
    protected static function renewable(Subscription $subscription): bool
    {
        $extension = $subscription->extension;

        return $extension !== null && static::sold($extension) && (bool) $extension->organization?->canReceivePayments();
    }

    /**
     * The Stripe subscription an invoice bills, or null for a one-off invoice.
     */
    public static function subscriptionOf(Invoice $invoice): ?string
    {
        return static::id($invoice['parent']['subscription_details']['subscription'] ?? $invoice['subscription'] ?? null);
    }

    /**
     * The row for a Stripe subscription seen for the first time: the registry's when its
     * metadata names an extension and an organization that exist.
     */
    protected function start(StripeSubscription $stripe): ?Subscription
    {
        $metadata = $stripe->metadata?->toArray() ?? [];
        $extension = filled($metadata['extension_uuid'] ?? null) ? Extension::query()->where('uuid', $metadata['extension_uuid'])->first() : null;
        $organization = filled($metadata['organization_uuid'] ?? null) ? Organization::query()->where('uuid', $metadata['organization_uuid'])->first() : null;

        if (! $extension || ! $organization) {
            return null;
        }

        $checkout = Checkout::findById($metadata['handoff'] ?? null);

        return new Subscription([
            'extension_uuid' => $extension->uuid,
            'organization_uuid' => $organization->uuid,
            'account_uuid' => $checkout?->account_uuid,
            'instance_uuid' => $checkout?->instance_uuid,
            'licence_uuid' => null,
            'stripe_subscription_id' => $stripe->id,
            'price_snapshot' => $checkout?->price_snapshot,
            // A subscription keeps the fee rate it started with.
            'fee_rate_bps' => (int) ($checkout?->fee_rate_bps ?? $metadata['fee_rate_bps'] ?? round((float) ($stripe['application_fee_percent'] ?? 0) * 100)),
            'meta' => array_filter(['handoff' => $checkout?->public_id, 'source' => $checkout?->source ?? ($metadata['source'] ?? null)]),
        ]);
    }

    /**
     * The licence follows the subscription: active until the paid period ends (plus the grace
     * days) while it is live, expired now once it has ended. A revoked licence stays revoked.
     */
    protected function applyToLicence(Subscription $subscription): void
    {
        $licence = $subscription->licence_uuid
            ? Licence::query()->where('uuid', $subscription->licence_uuid)->lockForUpdate()->first()
            : null;

        if ($subscription->isLive()) {
            // Subscribing again takes up the licence of the earlier subscription, so instances
            // that have the extension installed keep their seats.
            $licence ??= Licence::query()
                ->where('extension_uuid', $subscription->extension_uuid)
                ->where('organization_uuid', $subscription->organization_uuid)
                ->where('kind', Licence::KIND_PAID)
                ->whereNotNull('subscription_uuid')
                ->where('status', Licence::STATUS_ACTIVE)
                ->latest('id')
                ->lockForUpdate()
                ->first()
                ?? Licence::create([
                    'extension_uuid' => $subscription->extension_uuid,
                    'organization_uuid' => $subscription->organization_uuid,
                    'kind' => Licence::KIND_PAID,
                    'max_activations' => (int) config('registry.commerce.max_activations', 5),
                    'status' => Licence::STATUS_ACTIVE,
                ]);

            $licence->forceFill([
                'subscription_uuid' => $subscription->uuid,
                'expires_at' => ($subscription->current_period_end?->copy() ?? now())->addDays(static::graceDays()),
            ])->save();

            if ($subscription->licence_uuid !== $licence->uuid) {
                $subscription->forceFill(['licence_uuid' => $licence->uuid])->save();
            }

            return;
        }

        // Ended, or never started paying. Leave a licence a newer subscription has taken up.
        if ($licence && $licence->subscription_uuid === $subscription->uuid && ($licence->expires_at === null || $licence->expires_at->isFuture())) {
            $licence->forceFill([
                'expires_at' => now(),
                'meta' => array_merge((array) $licence->meta, ['ended_reason' => $subscription->meta['cancel_reason'] ?? $subscription->status]),
            ])->save();
        }
    }

    /**
     * Give back the part of Stripe's application fee above the registry's fee. Stripe refuses a
     * fee refund it cannot make (the fee was already refunded): the purchase then records the fee
     * as charged, with the excess in `meta.fee_excess`.
     */
    protected function refundFee(Invoice $invoice, ?Charge $charge, int $excess): int
    {
        $fee = static::id($charge['application_fee'] ?? null);
        if (! $fee) {
            return 0;
        }

        try {
            Stripe::client()->applicationFees->createRefund($fee, [
                'amount' => $excess,
                'metadata' => ['reason' => 'fee_on_tax', 'invoice' => $invoice->id],
            ], ['idempotency_key' => 'fee-correction:'.$invoice->id]);

            return $excess;
        } catch (InvalidRequestException $e) {
            Log::warning('Stripe refused a subscription fee correction', ['invoice' => $invoice->id, 'message' => $e->getMessage()]);

            return 0;
        }
    }

    protected static function id(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : (is_object($value) && isset($value->id) ? (string) $value->id : null);
    }

    protected static function time(mixed $timestamp): ?Carbon
    {
        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : null;
    }
}
