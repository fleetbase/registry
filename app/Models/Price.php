<?php

namespace App\Models;

use App\Casts\Money;
use App\Traits\HasUuid;
use Database\Factories\PriceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Pricing for an extension. Amounts are minor units (cents) with a currency column.
 *
 * A subscription has one or two plans. `amount`, `interval` and `stripe_price_id` are its first
 * plan: the monthly one, or the yearly one when that is the only plan. A yearly plan offered
 * beside a monthly one is `yearly_amount` and `stripe_yearly_price_id`. Subscriptions have no
 * sale price.
 */
class Price extends Model
{
    /** Every listing is priced, sold and paid out in US dollars. */
    public const CURRENCY = 'USD';

    use HasFactory;
    use HasUuid;

    public const MODEL_FREE = 'free';

    public const MODEL_ONE_TIME = 'one_time';

    public const MODEL_SUBSCRIPTION = 'subscription';

    public const MODELS = [self::MODEL_FREE, self::MODEL_ONE_TIME, self::MODEL_SUBSCRIPTION];

    public const INTERVAL_MONTH = 'month';

    public const INTERVAL_YEAR = 'year';

    public const INTERVALS = [self::INTERVAL_MONTH, self::INTERVAL_YEAR];

    /** Longest free trial a publisher can offer, in days. */
    public const MAX_TRIAL_DAYS = 30;

    protected $table = 'prices';

    protected $fillable = [
        'extension_uuid', 'model', 'amount', 'currency', 'sale_amount', 'on_sale', 'yearly_amount',
        'stripe_product_id', 'stripe_price_id', 'stripe_sale_price_id', 'stripe_yearly_price_id', 'interval', 'interval_count', 'trial_days',
    ];

    protected $hidden = ['id', 'stripe_product_id', 'stripe_price_id', 'stripe_sale_price_id', 'stripe_yearly_price_id'];

    protected $casts = [
        'amount' => Money::class,
        'sale_amount' => Money::class,
        'on_sale' => 'boolean',
        'yearly_amount' => 'integer',
        'interval_count' => 'integer',
        'trial_days' => 'integer',
    ];

    protected static function newFactory(): PriceFactory
    {
        return PriceFactory::new();
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class, 'extension_uuid', 'uuid');
    }

    /**
     * Whether this registry sells subscriptions (`REGISTRY_SUBSCRIPTIONS`). Off, a publisher
     * cannot choose the subscription model.
     */
    public static function subscriptionsEnabled(): bool
    {
        return (bool) config('registry.commerce.subscriptions.enabled', false);
    }

    public function isFree(): bool
    {
        return $this->model === self::MODEL_FREE || (int) $this->amount === 0;
    }

    public function isSubscription(): bool
    {
        return $this->model === self::MODEL_SUBSCRIPTION && ! $this->isFree();
    }

    /**
     * A subscription's plans, monthly first: `[['interval' => 'month', 'amount' => 1900], …]`.
     * Empty for free and one-time prices.
     *
     * @return list<array{interval: string, amount: int}>
     */
    public function plans(): array
    {
        if (! $this->isSubscription()) {
            return [];
        }

        $first = in_array($this->interval, self::INTERVALS, true) ? $this->interval : self::INTERVAL_MONTH;
        $plans = [['interval' => $first, 'amount' => (int) $this->amount]];

        if ($first === self::INTERVAL_MONTH && (int) $this->yearly_amount > 0) {
            $plans[] = ['interval' => self::INTERVAL_YEAR, 'amount' => (int) $this->yearly_amount];
        }

        return $plans;
    }

    /**
     * What the plan billed every `$interval` costs, or null when the price has no such plan.
     */
    public function amountFor(string $interval): ?int
    {
        foreach ($this->plans() as $plan) {
            if ($plan['interval'] === $interval) {
                return $plan['amount'];
            }
        }

        return null;
    }

    /**
     * The recurring Stripe price of the plan billed every `$interval`, or null.
     */
    public function stripePriceIdFor(string $interval): ?string
    {
        if ($this->amountFor($interval) === null) {
            return null;
        }

        return $interval === ($this->plans()[0]['interval'] ?? null) ? $this->stripe_price_id : $this->stripe_yearly_price_id;
    }

    /**
     * Days of free trial before a subscription's first charge; 0 for none.
     */
    public function trialDays(): int
    {
        return $this->isSubscription() ? max(0, min(self::MAX_TRIAL_DAYS, (int) $this->trial_days)) : 0;
    }

    /**
     * A sale amount is set: positive and below the regular amount. (Money stores a cleared
     * sale amount as 0.)
     */
    public function hasSaleAmount(): bool
    {
        return $this->model !== self::MODEL_SUBSCRIPTION && (int) $this->sale_amount > 0 && (int) $this->sale_amount < (int) $this->amount;
    }

    /**
     * The sale is on: `on_sale` with a sale amount.
     */
    public function isOnSale(): bool
    {
        return (bool) $this->on_sale && $this->hasSaleAmount();
    }

    /**
     * The amount a buyer pays right now, honouring an active sale.
     */
    public function getEffectiveAmountAttribute(): int
    {
        return $this->isOnSale() ? (int) $this->sale_amount : (int) $this->amount;
    }

    /**
     * The Stripe price Checkout charges: the sale price while the sale is on.
     */
    public function checkoutStripePriceId(): ?string
    {
        return $this->isOnSale() ? $this->stripe_sale_price_id : $this->stripe_price_id;
    }
}
