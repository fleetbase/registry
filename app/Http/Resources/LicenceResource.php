<?php

namespace App\Http\Resources;

use App\Support\Http;

/**
 * A licence with its seat usage. `max_activations` null means unlimited.
 * `activated_here` is included when the query selected it (instance routes).
 */
class LicenceResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        return [
            'id' => $this->when(Http::isInternalRequest(), $this->id, $this->public_id),
            'uuid' => $this->when(Http::isInternalRequest(), $this->uuid),
            'extension' => $this->whenLoaded('extension', fn () => $this->extension ? (new ExtensionReferenceResource($this->extension))->resolve($request) : null),
            'organization' => $this->whenLoaded('organization', fn () => $this->organization ? ['id' => $this->organization->public_id, 'slug' => $this->organization->slug, 'name' => $this->organization->name] : null),
            'purchase' => $this->whenLoaded('purchase', fn () => $this->purchase?->public_id),
            'receipt_url' => $this->whenLoaded('purchase', fn () => $this->purchase?->receipt_url),
            'kind' => $this->kind,
            'status' => $this->status,
            'max_activations' => $this->max_activations,
            'seats_used' => $this->whenCounted('activeActivations', fn () => (int) $this->active_activations_count),
            'activated_here' => $this->when(array_key_exists('activated_here', $this->resource->getAttributes()), fn () => (bool) $this->resource->getAttribute('activated_here')),
            'activations' => $this->whenLoaded('activeActivations', fn () => $this->activeActivations->map(fn ($activation) => [
                'id' => $activation->uuid,
                'instance' => $activation->relationLoaded('instance') && $activation->instance ? [
                    'id' => $activation->instance->public_id,
                    'name' => $activation->instance->name,
                    'host' => $activation->instance->host,
                    'kind' => $activation->instance->kind,
                ] : null,
                'release' => $activation->relationLoaded('release') ? $activation->release?->version : null,
                'activated_at' => $activation->activated_at,
            ])->values()->all()),
            'revoked_reason' => $this->when($this->status === 'revoked', fn () => $this->meta['revoked_reason'] ?? null),
            'expires_at' => $this->expires_at,
            // The subscription that keeps the licence alive, for a subscribed extension.
            'subscription' => $this->whenLoaded('subscription', fn () => $this->subscription ? [
                'id' => $this->subscription->public_id,
                'status' => $this->subscription->status,
                'interval' => $this->subscription->interval,
                'amount' => (int) $this->subscription->amount,
                'currency' => $this->subscription->currency,
                'cancel_at_period_end' => (bool) $this->subscription->cancel_at_period_end,
                'current_period_end' => $this->subscription->current_period_end,
                'trial_ends_at' => $this->subscription->trial_ends_at,
                'ended_at' => $this->subscription->ended_at,
            ] : null),
            'created_at' => $this->created_at,
        ];
    }
}
