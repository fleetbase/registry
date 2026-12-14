<?php

namespace App\Models;

use App\Traits\HasPublicId;
use App\Traits\HasUuid;
use Database\Factories\InstanceFactory;
use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A registered Fleetbase instance (cloud tenant or self-hosted install).
 *
 * Authenticates with an instance token (`flbi_` + 40 random characters) whose SHA-256
 * hash lives in `token_hash`; the plaintext is returned once at registration.
 */
class Instance extends Model implements AuthenticatableContract
{
    use Authenticatable;
    use HasFactory;
    use HasPublicId;
    use HasUuid;
    use SoftDeletes;

    public const KIND_CLOUD = 'cloud';

    public const KIND_SELF_HOSTED = 'self_hosted';

    public const KINDS = [self::KIND_CLOUD, self::KIND_SELF_HOSTED];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVOKED = 'revoked';

    protected $table = 'instances';

    protected string $publicIdType = 'inst';

    protected $fillable = [
        'organization_uuid', 'registered_by_account_uuid', 'name', 'host', 'kind', 'console_version',
        'api_version', 'token_hash', 'instance_key_hash', 'status', 'linked_at', 'last_seen_at', 'meta',
    ];

    protected $hidden = ['id', 'token_hash', 'instance_key_hash'];

    protected $casts = ['last_seen_at' => 'datetime', 'linked_at' => 'datetime', 'meta' => 'array'];

    /** App names every install starts with (`APP_NAME`): an instance or organization named so is named after its host instead. */
    public const GENERIC_NAMES = ['fleetbase', 'laravel'];

    /** Host names that are nobody's address (see `placeholderHost()`); their subdomains too. */
    public const PLACEHOLDER_DOMAINS = ['localhost', 'example.com', 'example.org', 'example.net'];

    public const PLACEHOLDER_SUFFIXES = ['.local', '.localhost', '.test', '.example', '.invalid', '.internal', '.lan'];

    /** `ownerStatus()`: someone confirmed they own the instance (or it registered with a code). */
    public const OWNER_CONFIRMED = 'confirmed';

    /** `ownerStatus()`: a confirmation link is out and can still be used. */
    public const OWNER_PENDING = 'pending';

    /** `ownerStatus()`: unlinked, and nobody has been asked. */
    public const OWNER_NONE = 'none';

    /**
     * The cloud company's organization this request acts for (cloud platform instances only; see
     * `CloudPlatform`). Never persisted.
     */
    protected ?Organization $tenant = null;

    protected static function newFactory(): InstanceFactory
    {
        return InstanceFactory::new();
    }

    /**
     * An instance is linked from the start unless it is created with `linked_at` null, which only
     * the self-registration does: a code, the cloud platform and the importer all make linked ones.
     */
    protected static function booted(): void
    {
        static::creating(function (Instance $instance) {
            if (! array_key_exists('linked_at', $instance->getAttributes())) {
                $instance->linked_at = now();
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'registered_by_account_uuid', 'uuid');
    }

    public function installs(): HasMany
    {
        return $this->hasMany(Install::class, 'instance_uuid', 'uuid');
    }

    public function activations(): HasMany
    {
        return $this->hasMany(LicenceActivation::class, 'instance_uuid', 'uuid');
    }

    public function claims(): HasMany
    {
        return $this->hasMany(InstanceClaim::class, 'instance_uuid', 'uuid');
    }

    /**
     * Whether someone has shown they own the instance: it registered with a code from an
     * organization, as the cloud platform, or its owner confirmed from the emailed link. An
     * instance that registered itself (`register/auto`) is unlinked until then: it has a token
     * and an organization of its own with no members, and reaches free public extensions only.
     */
    public function isLinked(): bool
    {
        return $this->linked_at !== null;
    }

    /**
     * `confirmed`, `pending` (a confirmation link is out) or `none`. Says nothing about whether
     * the address it named has an account.
     */
    public function ownerStatus(): string
    {
        return match (true) {
            $this->isLinked() => self::OWNER_CONFIRMED,
            $this->claims()->live()->exists() => self::OWNER_PENDING,
            default => self::OWNER_NONE,
        };
    }

    /**
     * The id an instance generates for itself and sends when it registers without a code, hashed.
     */
    public static function hashKey(string $key): string
    {
        return hash('sha256', trim($key));
    }

    /**
     * The instance that registered itself with this key from this host: active or revoked, never
     * a removed one or the cloud platform's. The key alone is not enough, so a copy of an
     * install's database on another host is a new instance.
     */
    public static function findByKey(string $key, ?string $host): ?static
    {
        $host = static::normalizeHost($host);
        if (trim($key) === '' || $host === null) {
            return null;
        }

        return static::query()
            ->where('instance_key_hash', static::hashKey($key))
            ->orderByRaw('case when status = ? then 0 else 1 end', [self::STATUS_ACTIVE])
            ->orderByDesc('last_seen_at')
            ->orderByDesc('created_at')
            ->get()
            ->first(fn (Instance $instance) => ! $instance->isPlatform() && static::normalizeHost($instance->host) === $host);
    }

    /**
     * Replace the instance token and return the new plaintext (shown once).
     */
    public function issueToken(): string
    {
        $plain = Token::PREFIX_INSTANCE.Str::random(40);

        $this->forceFill(['token_hash' => Token::hash($plain)])->save();

        return $plain;
    }

    /**
     * Resolve a plaintext instance token to its active instance, or null.
     */
    public static function findByToken(string $plain): ?static
    {
        if (! str_starts_with($plain, Token::PREFIX_INSTANCE)) {
            return null;
        }

        return static::query()
            ->where('token_hash', Token::hash($plain))
            ->where('status', self::STATUS_ACTIVE)
            ->first();
    }

    /**
     * The instance's registered host name, lowercased, whether `host` was stored as a URL or a
     * bare host (with or without a port).
     */
    public function hostname(): ?string
    {
        $host = trim((string) $this->host);
        if ($host === '') {
            return null;
        }

        $name = parse_url(str_contains($host, '://') ? $host : 'http://'.$host, PHP_URL_HOST);

        return is_string($name) && $name !== '' ? strtolower($name) : null;
    }

    /**
     * Whether the instance's host is a developer's machine or a CI runner rather than an address
     * anyone reaches: see `placeholderHost()`.
     */
    public function hasPlaceholderHost(): bool
    {
        return static::placeholderHost($this->hostname());
    }

    /**
     * A host name that is nobody's public address: none, `localhost`, a loopback or other
     * reserved IP address, a name without a dot (a container name), or a name under a placeholder
     * domain or suffix (`.test`, `.local`, `.localhost`, `example.com`, …). A private network
     * address (10.x, 192.168.x) is someone's install and is not a placeholder. The same rules as
     * the registry bridge, which registers such an instance only on demand.
     */
    public static function placeholderHost(?string $hostname): bool
    {
        $host = strtolower(rtrim(trim((string) $hostname, " \t\n\r\0\x0B[]"), '.'));
        if ($host === '') {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) === false;
        }

        if (! str_contains($host, '.') || in_array($host, self::PLACEHOLDER_DOMAINS, true)) {
            return true;
        }

        foreach ([...self::PLACEHOLDER_SUFFIXES, ...array_map(fn (string $domain) => '.'.$domain, self::PLACEHOLDER_DOMAINS)] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name to show for a self-registered instance: the app name it sent, unless that is the
     * name every install starts with (`Fleetbase`), which says nothing; then its host name.
     */
    public static function nameFor(?string $name, ?string $hostname): string
    {
        $name = trim((string) $name);

        return $name === '' || static::isGenericName($name) ? ($hostname ?: 'Unnamed instance') : $name;
    }

    /**
     * An instance that registered itself and has no owner yet, still called by the default app
     * name: name it, and its organization while nobody has claimed it, after its host. Saves
     * nothing; the caller saves the instance. Returns the organization's old name when it changed.
     */
    public function adoptHostName(?string $organizationName = null): ?string
    {
        $hostname = $this->hostname();
        if ($hostname === null || $this->isPlatform() || $this->isLinked()) {
            return null;
        }

        if (static::isGenericName($this->name)) {
            $this->name = $hostname;
        }

        $organization = $this->organization;
        $organizationName = trim((string) $organizationName);
        $name = $organizationName !== '' ? $organizationName : (static::isGenericName($organization?->name) ? $this->name : null);
        if ($organization === null || $name === null || $name === $organization->name || ! $organization->isUnclaimed()) {
            return null;
        }

        $old = $organization->name;
        $organization->update(['name' => $name]);

        return $old;
    }

    /**
     * Whether a name is the default app name of a Fleetbase install, which thousands share.
     */
    public static function isGenericName(?string $name): bool
    {
        return in_array(strtolower(trim((string) $name)), self::GENERIC_NAMES, true);
    }

    /**
     * A URL on this instance's registered host or its parent domain: an instance registered as
     * `api.acme.com` may send buyers back to `acme.com` or `console.acme.com`. IP addresses and
     * single-label hosts (`localhost`) only match themselves.
     */
    public function ownsUrl(string $url): bool
    {
        $registered = $this->hostname();
        $host = parse_url($url, PHP_URL_HOST);
        if ($registered === null || ! is_string($host) || $host === '') {
            return false;
        }

        $host = strtolower($host);
        if ($host === $registered) {
            return true;
        }

        $labels = explode('.', $registered);
        if (filter_var($registered, FILTER_VALIDATE_IP) || count($labels) < 2) {
            return false;
        }

        $base = count($labels) > 2 ? implode('.', array_slice($labels, 1)) : $registered;

        return $host === $base || str_ends_with($host, '.'.$base);
    }

    /**
     * The active instance of an organization registered from the same host (scheme, case and a
     * trailing slash ignored), most recently seen first. Null when the host is empty.
     */
    public static function findByHost(string $organizationUuid, ?string $host): ?static
    {
        $host = static::normalizeHost($host);
        if ($host === null) {
            return null;
        }

        return static::query()
            ->where('organization_uuid', $organizationUuid)
            ->where('status', self::STATUS_ACTIVE)
            ->whereNotNull('host')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('created_at')
            ->get()
            ->first(fn (Instance $instance) => static::normalizeHost($instance->host) === $host);
    }

    /**
     * `HTTPS://Fleet.Acme.test/` and `fleet.acme.test` are the same host.
     */
    public static function normalizeHost(?string $host): ?string
    {
        $host = strtolower(trim((string) $host));
        $host = rtrim((string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $host), '/');

        return $host !== '' ? $host : null;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /**
     * The Fleetbase Cloud instance: registered with the platform secret (or created for it by the
     * importer). It serves every cloud company, so it may act for their organizations.
     */
    public function isPlatform(): bool
    {
        return $this->kind === self::KIND_CLOUD && ($this->meta['platform'] ?? false) === true;
    }

    /**
     * The hosting kind an extension's `hosting` is matched against: cloud only for the platform
     * instance, whatever kind another instance was stored with, so registering (or having been
     * imported) as `cloud` never opens cloud-only listings to a self-hosted install.
     */
    public function hostingKind(): string
    {
        return $this->isPlatform() ? self::KIND_CLOUD : self::KIND_SELF_HOSTED;
    }

    /**
     * Act for a cloud company's organization for the rest of this request: its licences, installs
     * and checkouts. Only the platform instance can; null goes back to its own organization.
     */
    public function actAs(?Organization $organization): static
    {
        $this->tenant = $organization !== null && $this->isPlatform() ? $organization : null;

        return $this;
    }

    public function tenant(): ?Organization
    {
        return $this->tenant;
    }

    /**
     * The organization whose licences and installs this request uses: the tenant when the platform
     * instance acts for one, else the instance's own.
     */
    public function licensingOrganizationUuid(): string
    {
        return $this->tenant?->uuid ?? $this->organization_uuid;
    }

    public function licensingOrganization(): ?Organization
    {
        return $this->tenant ?? $this->organization;
    }

    public function touchLastSeen(?string $ip = null): void
    {
        $meta = $this->meta ?? [];
        if ($ip !== null) {
            $meta['last_seen_ip'] = $ip;
        }

        $this->forceFill(['last_seen_at' => now(), 'meta' => $meta])->saveQuietly();
    }
}
