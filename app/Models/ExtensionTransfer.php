<?php

namespace App\Models;

use App\Traits\HasPublicId;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An offer to move a listing to another organization, and, once accepted, the record of that
 * change of owner. See `App\Actions\TransferExtension` for the rules.
 */
class ExtensionTransfer extends Model
{
    use HasPublicId;
    use HasUuid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_DECLINED = 'declined';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_DECLINED, self::STATUS_CANCELLED, self::STATUS_EXPIRED];

    protected $table = 'extension_transfers';

    protected string $publicIdType = 'xfer';

    protected $fillable = [
        'extension_uuid', 'from_organization_uuid', 'to_organization_uuid', 'offered_by_account_uuid', 'decided_by_account_uuid',
        'status', 'by_staff', 'immediate', 'keep_access', 'note', 'expires_at', 'decided_at', 'meta',
    ];

    protected $hidden = ['id'];

    protected $attributes = ['status' => self::STATUS_PENDING];

    protected $casts = [
        'by_staff' => 'boolean',
        'immediate' => 'boolean',
        'keep_access' => 'boolean',
        'expires_at' => 'datetime',
        'decided_at' => 'datetime',
        'meta' => 'array',
    ];

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class, 'extension_uuid', 'uuid');
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'from_organization_uuid', 'uuid');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'to_organization_uuid', 'uuid');
    }

    public function offeredBy(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'offered_by_account_uuid', 'uuid');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'decided_by_account_uuid', 'uuid');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('status'), self::STATUS_PENDING);
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /** A pending offer whose time ran out; `TransferExtension::expireDue()` marks it `expired`. */
    public function isDue(): bool
    {
        return $this->isPending() && $this->expires_at !== null && $this->expires_at->isPast();
    }
}
