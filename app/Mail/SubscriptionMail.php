<?php

namespace App\Mail;

use App\Models\Purchase;
use App\Models\Subscription;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * What a subscriber is told by email: a trial started, a payment was taken (the first one and
 * each renewal), a renewal failed, a trial is about to end, the subscription was set to cancel,
 * and it ended. The registry sends these, not Stripe, so the wording and the links match the
 * console and the website.
 */
class SubscriptionMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public const STARTED = 'started';

    public const RECEIPT = 'receipt';

    public const PAYMENT_FAILED = 'payment_failed';

    public const TRIAL_ENDING = 'trial_ending';

    public const CANCEL_SCHEDULED = 'cancel_scheduled';

    public const ENDED = 'ended';

    public function __construct(public Subscription $subscription, public string $kind, public ?Purchase $purchase = null) {}

    public function envelope(): Envelope
    {
        $name = $this->subscription->loadMissing('extension')->extension?->name ?? 'your extension';

        return new Envelope(subject: match ($this->kind) {
            self::STARTED => "Your free trial of {$name} has started",
            self::RECEIPT => "Your receipt for {$name}",
            self::PAYMENT_FAILED => "We could not renew your subscription to {$name}",
            self::TRIAL_ENDING => "Your free trial of {$name} ends soon",
            self::CANCEL_SCHEDULED => "Your subscription to {$name} will end",
            default => "Your subscription to {$name} has ended",
        });
    }

    public function content(): Content
    {
        $subscription = $this->subscription->loadMissing(['extension', 'organization']);
        $date = fn ($at) => $at?->format('j F Y');
        $money = fn ($amount) => number_format(((int) $amount) / 100, 2).' '.$subscription->currency;

        return new Content(
            markdown: 'mail.subscription',
            with: [
                'kind' => $this->kind,
                'extension' => $subscription->extension?->name ?? 'your extension',
                'organization' => $subscription->organization?->name ?? 'Your organization',
                'price' => $money($subscription->amount).' a '.($subscription->interval === 'year' ? 'year' : 'month'),
                'paid' => $this->purchase ? $money($this->purchase->amount_total) : null,
                'first' => ($this->purchase?->meta['billing_reason'] ?? null) === 'subscription_create',
                'periodEnd' => $date($subscription->current_period_end),
                'trialEnd' => $date($subscription->trial_ends_at),
                'reason' => $subscription->meta['cancel_reason'] ?? null,
                'receiptUrl' => $this->purchase?->receipt_url,
                'billingUrl' => rtrim((string) (config('registry.public_url') ?: config('app.url')), '/').'/account/billing/'.$subscription->organization?->slug,
                'subscriptionId' => $subscription->public_id,
            ],
        );
    }
}
