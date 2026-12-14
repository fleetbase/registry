<?php

namespace App\Http\Resources;

class PriceResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        if ($this->resource === null) {
            return ['model' => 'free', 'amount' => 0, 'currency' => 'USD', 'on_sale' => false, 'sale_amount' => null, 'effective_amount' => 0];
        }

        $price = [
            'model' => $this->model,
            'amount' => (int) $this->amount,
            'currency' => $this->currency,
            'on_sale' => $this->resource->isOnSale(),
            'sale_amount' => $this->resource->hasSaleAmount() ? (int) $this->sale_amount : null,
            'effective_amount' => $this->effective_amount,
        ];

        // A subscription: `amount` and `interval` are its first plan, `plans` lists each one
        // (monthly first), and `trial_days` is the free trial before the first charge.
        if ($this->resource->isSubscription()) {
            $plans = $this->resource->plans();
            $price += ['interval' => $plans[0]['interval'], 'plans' => $plans, 'trial_days' => $this->resource->trialDays()];
        }

        return $price;
    }
}
