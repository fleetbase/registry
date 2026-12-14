<?php

namespace App\Http\Resources;

use App\Models\Checkout;

/**
 * A hand-off: `open` while the buyer is on Stripe's page (with its `url`), `complete` with the
 * purchase and licence once the webhook landed, or `expired`. A `subscription` checkout completes
 * with its `subscription` (and licence); its `purchase` is the first paid invoice, which a trial
 * does not have yet.
 */
class CheckoutResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        $status = $this->resource->hasLapsed() ? Checkout::STATUS_EXPIRED : $this->status;

        return [
            'handoff' => $this->public_id,
            'status' => $status,
            'source' => $this->source,
            'mode' => $this->mode ?? Checkout::MODE_PAYMENT,
            'extension' => $this->whenLoaded('extension', fn () => $this->extension ? (new ExtensionReferenceResource($this->extension))->resolve($request) : null),
            'organization' => $this->whenLoaded('organization', fn () => $this->organization ? ['id' => $this->organization->public_id, 'slug' => $this->organization->slug, 'name' => $this->organization->name] : null),
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'url' => $status === Checkout::STATUS_OPEN ? $this->checkout_url : null,
            'expires_at' => $this->expires_at,
            'completed_at' => $this->completed_at,
            'purchase' => $this->whenLoaded('purchase', fn () => $this->purchase ? (new PurchaseResource($this->purchase))->resolve($request) : null),
            'subscription' => $this->whenLoaded('subscription', fn () => $this->subscription ? (new SubscriptionResource($this->subscription))->resolve($request) : null),
            'created_at' => $this->created_at,
        ];
    }
}
