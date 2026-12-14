<?php

namespace App\Models;

use App\Traits\HasPublicId;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Personal access token. The plaintext is `flbp_` + 40 random characters; only its
 * SHA-256 hash is stored and the plaintext is returned once at creation.
 */
class Token extends Model
{
    use HasPublicId;
    use HasUuid;

    public const PREFIX_PERSONAL = 'flbp_';

    public const PREFIX_INSTANCE = 'flbi_';

    public const PREFIX_SESSION = 'flbs_';

    /** Short-lived publish token from a trusted publisher's OIDC exchange, limited to one extension. */
    public const PREFIX_TRUSTED = 'flbt_';

    public const SCOPE_ALL = '*';

    public const SCOPE_READ = 'read';

    public const SCOPE_PUBLISH = 'publish';

    public const SCOPE_INSTALL = 'install';

    public const SCOPE_INSTANCE_REGISTER = 'instance:register';

    /** Staff review and moderation (`/v1/admin/*`); also needs a staff organization membership. */
    public const SCOPE_REVIEW = 'review';

    /**
     * Staff admin console (`/v1/admin/instances` and the registry-wide lists after it): reads data
     * across every organization. Also needs a staff organization membership. Separate from
     * `review` so a token that reviews releases cannot read it.
     */
    public const SCOPE_ADMIN = 'admin';

    public const SCOPES = [self::SCOPE_ALL, self::SCOPE_READ, self::SCOPE_PUBLISH, self::SCOPE_INSTALL, self::SCOPE_INSTANCE_REGISTER, self::SCOPE_REVIEW, self::SCOPE_ADMIN];

    public const MAX_LIFETIME_DAYS = 365;

    protected $table = 'tokens';

    protected string $publicIdType = 'tok';

    protected $fillable = [
        'account_uuid', 'organization_uuid', 'parent_uuid', 'extension_uuid', 'trusted_publisher_uuid', 'name', 'token_hash', 'prefix', 'last_four', 'scopes',
        'expires_at', 'last_used_at', 'last_used_ip', 'revoked_at',
    ];

    protected $hidden = ['id', 'token_hash'];

    protected $casts = [
        'scopes' => 'array',
        'expires_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    /** Plaintext, only populated on the instance returned by `issue()`. */
    public ?string $plainTextToken = null;

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_uuid', 'uuid');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    /** The personal token that created this one, when a token (not the website) did. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_uuid', 'uuid');
    }

    /** The tokens this token created. */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_uuid', 'uuid');
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class, 'extension_uuid', 'uuid');
    }

    public function trustedPublisher(): BelongsTo
    {
        return $this->belongsTo(TrustedPublisher::class, 'trusted_publisher_uuid', 'uuid');
    }

    /**
     * Whether the token only reaches one extension's publisher routes (trusted publishing).
     */
    public function isExtensionLimited(): bool
    {
        return $this->extension_uuid !== null;
    }

    /**
     * Create a token for an account and return it with `plainTextToken` set.
     */
    public static function issue(Account $account, string $name, array $scopes = [self::SCOPE_ALL], ?\DateTimeInterface $expiresAt = null, ?string $organizationUuid = null, string $prefix = self::PREFIX_PERSONAL, array $attributes = []): static
    {
        $plain = $prefix.Str::random(40);

        $token = static::create($attributes + [
            'account_uuid' => $account->uuid,
            'organization_uuid' => $organizationUuid,
            'name' => $name,
            'token_hash' => static::hash($plain),
            'prefix' => $prefix,
            'last_four' => substr($plain, -4),
            'scopes' => array_values(array_unique($scopes)),
            'expires_at' => $expiresAt ?? now()->addDays(static::MAX_LIFETIME_DAYS),
        ]);

        $token->plainTextToken = $plain;

        return $token;
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Resolve a plaintext token to its active row, or null.
     */
    public static function findActive(string $plain): ?static
    {
        if ($plain === '') {
            return null;
        }

        return static::query()->active()->where('token_hash', static::hash($plain))->first();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function can(string $scope): bool
    {
        $scopes = $this->scopes ?? [];

        return in_array(self::SCOPE_ALL, $scopes, true) || in_array($scope, $scopes, true);
    }

    /**
     * The scopes of `$requested` this token cannot pass on: a token only grants scopes it holds,
     * and `*` only from `*`.
     *
     * @param  array<int, string>  $requested
     * @return array<int, string>
     */
    public function scopesItCannotGrant(array $requested): array
    {
        $held = $this->scopes ?? [];
        if (in_array(self::SCOPE_ALL, $held, true)) {
            return [];
        }

        return array_values(array_unique(array_filter($requested, fn ($scope) => ! in_array($scope, $held, true))));
    }

    /**
     * Whether this token was created, directly or through other tokens, by `$ancestor`.
     */
    public function descendsFrom(Token $ancestor): bool
    {
        $parentUuid = $this->parent_uuid;
        $seen = [];

        while ($parentUuid !== null && ! isset($seen[$parentUuid])) {
            if ($parentUuid === $ancestor->uuid) {
                return true;
            }
            $seen[$parentUuid] = true;
            $parentUuid = static::query()->where('uuid', $parentUuid)->value('parent_uuid');
        }

        return false;
    }

    /**
     * Revoke the token and every token it created, however far down.
     */
    public function revoke(): static
    {
        if (! $this->isRevoked()) {
            $this->forceFill(['revoked_at' => now()])->save();
        }

        $parents = [$this->uuid];
        $seen = [$this->uuid => true];
        while ($parents !== []) {
            $children = static::query()->whereIn('parent_uuid', $parents)->get(['id', 'uuid', 'revoked_at']);
            $parents = [];
            foreach ($children as $child) {
                if (isset($seen[$child->uuid])) {
                    continue;
                }
                $seen[$child->uuid] = true;
                $parents[] = $child->uuid;
            }
            static::query()->whereIn('uuid', $parents)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }

        return $this;
    }

    public function touchUsage(?string $ip): void
    {
        $this->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->saveQuietly();
    }

    /**
     * Masked display form, e.g. `flbp_…a1b2`.
     */
    public function getMaskedAttribute(): string
    {
        return $this->prefix.'…'.$this->last_four;
    }
}
