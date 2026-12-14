<?php

namespace App\Http\Resources;

use App\Support\Http;

/**
 * A subscription as Fleetbase staff see it: the publisher and customer, the plan, the fee rate it
 * keeps, where it stands, and the Stripe ids to find it in the Dashboard.
 */
class AdminSubscriptionResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        $publisher = $this->extension?->organization;

        return [
            'id' => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'extension' => $this->extension ? (new ExtensionReferenceResource($this->extension))->resolve($request) : null,
            'publisher' => $publisher ? ['id' => $publisher->public_id, 'slug' => $publisher->slug, 'name' => $publisher->name] : null,
            'customer' => $this->organization ? ['id' => $this->organization->public_id, 'slug' => $this->organization->slug, 'name' => $this->organization->name] : null,
            'status' => $this->status,
            'interval' => $this->interval,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'fee_rate_bps' => (int) $this->fee_rate_bps,
            'cancel_at_period_end' => (bool) $this->cancel_at_period_end,
            'cancel_reason' => $this->meta['cancel_reason'] ?? null,
            'current_period_end' => $this->current_period_end,
            'trial_ends_at' => $this->trial_ends_at,
            'canceled_at' => $this->canceled_at,
            'ended_at' => $this->ended_at,
            'stripe' => [
                'subscription' => $this->stripe_subscription_id,
                'customer' => $this->stripe_customer_id,
            ],
            'created_at' => $this->created_at,
        ];
    }
}
