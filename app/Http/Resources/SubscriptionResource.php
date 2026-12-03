<?php

namespace App\Http\Resources;

use App\Support\Http;

/**
 * A subscription as its buyer sees it. `status` is Stripe's: `trialing`, `active` and `past_due`
 * (Stripe is retrying the card) keep access; `canceled`, `unpaid` and `incomplete_expired` have
 * ended. With `cancel_at_period_end` it runs until `current_period_end` and then ends.
 */
class SubscriptionResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'extension' => $this->whenLoaded('extension', fn () => $this->extension ? (new ExtensionReferenceResource($this->extension))->resolve($request) : null),
            'organization' => $this->whenLoaded('organization', fn () => $this->organization ? ['id' => $this->organization->public_id, 'slug' => $this->organization->slug, 'name' => $this->organization->name] : null),
            'status' => $this->status,
            'interval' => $this->interval,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'cancel_at_period_end' => (bool) $this->cancel_at_period_end,
            'current_period_start' => $this->current_period_start,
            'current_period_end' => $this->current_period_end,
            'trial_ends_at' => $this->trial_ends_at,
            'canceled_at' => $this->canceled_at,
            'ended_at' => $this->ended_at,
            // Why it is ending or ended, when it was not the plain end of a cancelled period:
            // `buyer`, `publisher_payouts`, `unbillable`, `refunded`, `disputed`.
            'cancel_reason' => $this->meta['cancel_reason'] ?? null,
            'receipt_url' => $this->whenLoaded('latestPurchase', fn () => $this->latestPurchase?->receipt_url),
            'licence' => $this->whenLoaded('licence', fn () => $this->licence ? (new LicenceResource($this->licence))->resolve($request) : null),
            'created_at' => $this->created_at,
        ];
    }
}
