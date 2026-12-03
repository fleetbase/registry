<?php

namespace App\Models;

use App\Casts\Money;
use App\Traits\HasPublicId;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * The registry's copy of a Stripe subscription: a buyer organization paying every month or year
 * for one extension. Written only by `App\Commerce\Subscriptions::sync`, from what Stripe says.
 * `status` is Stripe's own. Each paid invoice is a purchase, and the licence's expiry follows the
 * paid period.
 */
class Subscription extends Model
{
    use HasPublicId;
    use HasUuid;

    public const STATUS_TRIALING = 'trialing';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAST_DUE = 'past_due';

    public const STATUS_CANCELED = 'canceled';

    /** The buyer has access: paying, on trial, or while Stripe retries a failed renewal. */
    public const LIVE = [self::STATUS_TRIALING, self::STATUS_ACTIVE, self::STATUS_PAST_DUE];

    /** Stripe will not bill these again. */
    public const ENDED = [self::STATUS_CANCELED, 'unpaid', 'incomplete_expired'];

    /** What a listed subscription carries: its extension, licence and latest receipt. */
    public const LISTED = ['extension', 'organization', 'licence', 'latestPurchase'];

    protected $table = 'subscriptions';

    protected string $publicIdType = 'sub';

    protected $fillable = [
        'extension_uuid', 'organization_uuid', 'account_uuid', 'instance_uuid', 'licence_uuid', 'stripe_subscription_id',
        'stripe_customer_id', 'status', 'interval', 'amount', 'currency', 'cancel_at_period_end', 'current_period_start',
        'current_period_end', 'trial_ends_at', 'canceled_at', 'ended_at', 'price_snapshot', 'fee_rate_bps', 'meta',
    ];

    protected $hidden = ['id', 'stripe_subscription_id', 'stripe_customer_id'];

    protected $casts = [
        'amount' => Money::class,
        'cancel_at_period_end' => 'boolean',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'trial_ends_at' => 'datetime',
        'canceled_at' => 'datetime',
        'ended_at' => 'datetime',
        'price_snapshot' => 'array',
        'fee_rate_bps' => 'integer',
        'meta' => 'array',
    ];

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class, 'extension_uuid', 'uuid');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_uuid', 'uuid');
    }

    public function licence(): BelongsTo
    {
        return $this->belongsTo(Licence::class, 'licence_uuid', 'uuid');
    }

    /** One purchase per paid invoice, the first payment and renewals alike. */
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class, 'subscription_uuid', 'uuid');
    }

    /** The most recent paid invoice. */
    public function latestPurchase(): HasOne
    {
        return $this->hasOne(Purchase::class, 'subscription_uuid', 'uuid')->latestOfMany('id');
    }

    /**
     * An organization's subscriptions as its buyers see them: live ones first, then newest.
     *
     * @return Collection<int, static>
     */
    public static function listFor(string $organizationUuid): Collection
    {
        return static::query()
            ->where('organization_uuid', $organizationUuid)
            ->with(self::LISTED)
            ->orderByRaw('case when status in (?, ?, ?) then 0 else 1 end', self::LIVE)
            ->orderByDesc('id')
            ->limit(500)
            ->get();
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->whereIn('status', self::LIVE);
    }

    public function isLive(): bool
    {
        return in_array($this->status, self::LIVE, true);
    }

    public function hasEnded(): bool
    {
        return in_array($this->status, self::ENDED, true);
    }
}
