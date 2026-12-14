<?php

namespace App\Models;

use App\Http\Filter\ExtensionFilter;
use App\Support\RichText;
use App\Traits\HasPublicId;
use App\Traits\HasUuid;
use Database\Factories\ExtensionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A catalog listing. Listing fields are independent of releases; only releases go through review.
 */
class Extension extends Model
{
    use HasFactory;
    use HasPublicId;
    use HasUuid;
    use SoftDeletes;

    public const HOSTING_CLOUD = 'cloud';

    public const HOSTING_SELF_HOSTED = 'self_hosted';

    public const HOSTING_BOTH = 'both';

    public const HOSTINGS = [self::HOSTING_CLOUD, self::HOSTING_SELF_HOSTED, self::HOSTING_BOTH];

    /** The kind of instance a hosting value names, as messages say it. */
    public const HOSTING_INSTANCE_LABELS = [self::HOSTING_CLOUD => 'Fleetbase Cloud', self::HOSTING_SELF_HOSTED => 'self-hosted', self::HOSTING_BOTH => 'any'];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNPUBLISHED = 'unpublished';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUSES = [
        self::STATUS_DRAFT, self::STATUS_IN_REVIEW, self::STATUS_APPROVED, self::STATUS_REJECTED,
        self::STATUS_PUBLISHED, self::STATUS_UNPUBLISHED, self::STATUS_SUSPENDED,
    ];

    public const VISIBILITY_PUBLIC = 'public';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITIES = [self::VISIBILITY_PUBLIC, self::VISIBILITY_PRIVATE];

    protected $table = 'extensions';

    protected string $publicIdType = 'ext';

    protected string $filter = ExtensionFilter::class;

    protected $fillable = [
        'organization_uuid', 'category_uuid', 'icon_file_uuid', 'created_by_account_uuid', 'slug', 'name',
        'subtitle', 'description', 'promotional_text', 'tags', 'languages', 'highlights', 'setup_steps', 'hosting', 'status',
        'visibility', 'website_url', 'repo_url', 'support_url', 'privacy_url', 'tos_url', 'copyright', 'fa_icon',
        'published_at', 'meta',
    ];

    protected $hidden = ['id'];

    protected $attributes = ['visibility' => self::VISIBILITY_PUBLIC];

    protected $casts = [
        'tags' => 'array',
        'languages' => 'array',
        'highlights' => 'array',
        'setup_steps' => 'array',
        'published_at' => 'datetime',
        'featured_at' => 'datetime',
        'meta' => 'array',
    ];

    protected static function newFactory(): ExtensionFactory
    {
        return ExtensionFactory::new();
    }

    /**
     * The overview is publisher HTML that clients render as it is (the console's extension page
     * among them), so it is stored already reduced to the website's allow-list, whichever way it
     * arrives: Studio, the API, `extension.json` on publish or the import.
     */
    public function setPromotionalTextAttribute(?string $value): void
    {
        $this->attributes['promotional_text'] = RichText::sanitize($value);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_uuid', 'uuid');
    }

    public function publisher(): BelongsTo
    {
        return $this->organization();
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_uuid', 'uuid');
    }

    public function icon(): BelongsTo
    {
        return $this->belongsTo(File::class, 'icon_file_uuid', 'uuid');
    }

    public function screenshots(): MorphMany
    {
        return $this->morphMany(File::class, 'subject', 'subject_type', 'subject_uuid', 'uuid')
            ->where('type', File::TYPE_SCREENSHOT)
            ->orderBy('created_at');
    }

    /** Most screenshots a listing can have. */
    public const MAX_SCREENSHOTS = 8;

    /**
     * The loaded screenshots in display order: `meta.order` (set by the publisher's reorder),
     * then upload time. Imported screenshots have no order and keep their upload order.
     *
     * @return Collection<int, File>
     */
    public function orderedScreenshots(): Collection
    {
        return $this->screenshots->sortBy([
            fn (File $a, File $b) => ($a->meta['order'] ?? PHP_INT_MAX) <=> ($b->meta['order'] ?? PHP_INT_MAX),
            fn (File $a, File $b) => [$a->created_at, $a->id] <=> [$b->created_at, $b->id],
        ])->values();
    }

    public function packages(): HasMany
    {
        return $this->hasMany(ExtensionPackage::class, 'extension_uuid', 'uuid');
    }

    public function price(): HasOne
    {
        return $this->hasOne(Price::class, 'extension_uuid', 'uuid');
    }

    public function releases(): HasMany
    {
        return $this->hasMany(Release::class, 'extension_uuid', 'uuid');
    }

    public function publishedReleases(): HasMany
    {
        return $this->releases()->where('status', Release::STATUS_PUBLISHED)->orderByDesc('published_at');
    }

    /**
     * Newest published stable release (falls back to any channel).
     */
    public function latestRelease(): HasOne
    {
        return $this->hasOne(Release::class, 'extension_uuid', 'uuid')
            ->where('status', Release::STATUS_PUBLISHED)
            ->ofMany(['published_at' => 'max', 'id' => 'max'], fn (Builder $q) => $q->where('status', Release::STATUS_PUBLISHED));
    }

    public function installs(): HasMany
    {
        return $this->hasMany(Install::class, 'extension_uuid', 'uuid');
    }

    public function licences(): HasMany
    {
        return $this->hasMany(Licence::class, 'extension_uuid', 'uuid');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class, 'extension_uuid', 'uuid');
    }

    public function grants(): HasMany
    {
        return $this->licences()->where('kind', Licence::KIND_GRANT);
    }

    public function trustedPublishers(): HasMany
    {
        return $this->hasMany(TrustedPublisher::class, 'extension_uuid', 'uuid');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(ExtensionTransfer::class, 'extension_uuid', 'uuid');
    }

    /**
     * Package kinds (`npm`, `composer`) whose namespace did not come with the listing when it
     * changed owner (`meta.guest_packages`): the names keep working, but they give the owner no
     * right to new names under that namespace. See `App\Releases\PackageNamespaces`.
     *
     * @return list<string>
     */
    public function guestPackageKinds(): array
    {
        $kinds = $this->meta['guest_packages'] ?? [];

        return is_array($kinds) ? array_values(array_intersect(ExtensionPackage::KINDS, $kinds)) : [];
    }

    /**
     * Whether the listing changed owner and no human-reviewed release has been published since
     * (`meta.review_after_transfer`): the next public release goes to review.
     */
    public function awaitsReviewAfterTransfer(): bool
    {
        return (bool) ($this->meta['review_after_transfer'] ?? false);
    }

    /**
     * Listings for discovery: the catalog list, search, publisher pages, category counts.
     * A private listing is reached by slug, or in a list that asks for it, through
     * `App\Services\ExtensionAccess::visible()` for callers with access.
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('visibility'), self::VISIBILITY_PUBLIC);
    }

    /** Most lines in `highlights` and in `setup_steps`, and the longest line. */
    public const MAX_LIST_ITEMS = 5;

    public const MAX_LIST_ITEM_LENGTH = 120;

    /** Whether staff feature this listing in the catalog (`featured_at`). */
    public function isFeatured(): bool
    {
        return $this->featured_at !== null;
    }

    public function isPrivate(): bool
    {
        return $this->visibility === self::VISIBILITY_PRIVATE;
    }

    /** Listing fields extension.json may set (API names); price and visibility are never among them. */
    public const MANIFEST_LISTING_FIELDS = ['subtitle', 'description', 'promotional_text', 'category', 'tags', 'languages', 'highlights', 'setup_steps', 'hosting', 'website_url', 'repo_url', 'support_url', 'privacy_url', 'tos_url', 'copyright', 'fa_icon'];

    /**
     * The listing fields the extension's extension.json sets (`meta.manifest_fields`, written by the
     * last `flb publish`). Studio and `PATCH …/extensions/{slug}` leave them alone.
     *
     * @return array<int, string>
     */
    public function manifestFields(): array
    {
        $fields = $this->meta['manifest_fields'] ?? [];

        return is_array($fields) ? array_values(array_intersect(self::MANIFEST_LISTING_FIELDS, $fields)) : [];
    }

    /**
     * `public` while a private listing waits for a human-reviewed release to go public
     * (`meta.pending_visibility`); null otherwise.
     */
    public function pendingVisibility(): ?string
    {
        $pending = $this->meta['pending_visibility'] ?? null;

        return $this->isPrivate() && $pending === self::VISIBILITY_PUBLIC ? $pending : null;
    }

    /**
     * The visibility the next release is reviewed for: the pending one, else the current one.
     */
    public function targetVisibility(): string
    {
        return $this->pendingVisibility() ?? $this->visibility ?? self::VISIBILITY_PUBLIC;
    }

    /**
     * Whether package metadata and archives may sit in shared caches: free and public only.
     */
    public function isPubliclyCacheable(): bool
    {
        return ! $this->isPrivate() && ! $this->isPaid();
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED);
    }

    /**
     * An extension by slug, public id, uuid, or one of its npm or Composer package names (what
     * an instance knows from its installed packages).
     */
    public static function findByIdentifier(string $identifier): ?static
    {
        $identifier = urldecode($identifier);

        $extension = static::query()
            ->where(fn ($q) => $q->where('slug', $identifier)->orWhere('public_id', $identifier))
            ->when(Str::isUuid($identifier), fn ($q) => $q->orWhere('uuid', $identifier))
            ->first();

        if ($extension) {
            return $extension;
        }

        $package = ExtensionPackage::query()->where('name', $identifier)->first();

        return $package ? static::find($package->extension_uuid) : null;
    }

    public function isPaid(): bool
    {
        return $this->price !== null && $this->price->model !== Price::MODEL_FREE && (int) $this->price->amount > 0;
    }
}
