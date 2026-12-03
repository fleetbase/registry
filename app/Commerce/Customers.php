<?php

namespace App\Commerce;

use App\Models\Organization;

/**
 * One Stripe customer per buyer organization, on the platform account. Subscriptions need one:
 * it holds the card Stripe charges at each renewal, and the customer portal opens for it.
 * One-time purchases still check out without a customer.
 */
class Customers
{
    /**
     * The organization's Stripe customer id, creating the customer on first use.
     */
    public function for(Organization $organization, ?string $email = null): string
    {
        if (filled($organization->stripe_customer_id)) {
            return $organization->stripe_customer_id;
        }

        $customer = Stripe::client()->customers->create(array_filter([
            'name' => $organization->name,
            'email' => $email,
            'metadata' => ['organization' => $organization->public_id, 'organization_uuid' => $organization->uuid],
        ]), ['idempotency_key' => 'customer:'.$organization->uuid]);

        $organization->forceFill(['stripe_customer_id' => $customer->id])->save();

        return $customer->id;
    }
}
