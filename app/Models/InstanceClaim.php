<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * The owner an unlinked instance names for itself, and the single-use link emailed to that
 * address. An instance only says whose it is: nothing is given to the address (no account, no
 * membership) until someone opens the link, which is the proof that they read that mailbox.
 *
 * One live claim per instance: opening another cancels the one before. The link token is stored
 * as SHA-256 and the plaintext is only in the email. `email` and `name` are erased when the claim
 * stops being live (confirmed, declined, cancelled or expired); `email_hash` stays for the
 * sending limits and so an address that declined is not written to again by that instance.
 */
class InstanceClaim extends Model
{
    use HasUuid;

    protected $table = 'instance_claims';

    protected $fillable = [
        'instance_uuid', 'email', 'email_hash', 'name', 'token_hash', 'expires_at', 'sent_at',
        'confirmed_at', 'confirmed_by_account_uuid', 'declined_at', 'cancelled_at', 'created_ip',
    ];

    protected $hidden = ['id', 'token_hash', 'email_hash'];

    protected $casts = [
        'expires_at' => 'datetime',
        'sent_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'declined_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** Plaintext link token, only on the claim returned by `open()`. */
    public ?string $plainTextToken = null;

    public function instance(): BelongsTo
    {
        return $this->belongsTo(Instance::class, 'instance_uuid', 'uuid');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'confirmed_by_account_uuid', 'uuid');
    }

    /**
     * Open a claim for the instance, cancelling the live one it had.
     */
    public static function open(Instance $instance, string $email, ?string $name, ?string $ip = null): static
    {
        static::query()->live()->where('instance_uuid', $instance->uuid)->get()->each->close('cancelled_at');

        $plain = Str::random(48);
        $email = Str::lower(trim($email));

        $claim = static::create([
            'instance_uuid' => $instance->uuid,
            'email' => $email,
            'email_hash' => static::hashEmail($email),
            'name' => $name !== null && trim($name) !== '' ? Str::limit(trim($name), 120, '') : null,
            'token_hash' => static::hashToken($plain),
            'expires_at' => now()->addDays(max(1, (int) config('registry.instances.claim_days', 7))),
            'created_ip' => $ip,
        ]);

        $claim->plainTextToken = $plain;

        return $claim;
    }

    public static function findByToken(string $plain): ?static
    {
        $plain = trim($plain);
        if ($plain === '' || strlen($plain) > 128) {
            return null;
        }

        return static::query()->where('token_hash', static::hashToken($plain))->first();
    }

    public static function hashToken(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function hashEmail(string $email): string
    {
        return hash('sha256', Str::lower(trim($email)));
    }

    /**
     * Not confirmed, declined or cancelled, and the link has not expired.
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('confirmed_at')->whereNull('declined_at')->whereNull('cancelled_at')->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->confirmed_at === null && $this->declined_at === null && $this->cancelled_at === null
            && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * End the claim (`confirmed_at`, `declined_at` or `cancelled_at`) and erase the address and
     * name it carried.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function close(string $column, array $attributes = []): static
    {
        $this->forceFill([$column => now(), 'email' => null, 'name' => null] + $attributes)->save();

        return $this;
    }

    /**
     * Erase the address and name of every claim whose link has expired. Called whenever an
     * instance registers itself or names an owner, so no scheduler is needed.
     */
    public static function eraseExpired(): int
    {
        return static::query()
            ->whereNotNull('email')
            ->where('expires_at', '<=', now())
            ->update(['email' => null, 'name' => null, 'updated_at' => now()]);
    }
}
