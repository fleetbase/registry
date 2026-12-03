<?php

namespace App\Http\Controllers\Publisher;

use App\Actions\ChangeExtensionVisibility;
use App\Commerce\PriceCatalog;
use App\Commerce\Subscriptions;
use App\Http\Requests\Publisher\ApplyManifestListingRequest;
use App\Http\Requests\Publisher\CreateExtensionRequest;
use App\Http\Requests\Publisher\UpdateExtensionRequest;
use App\Http\Requests\Publisher\UpdatePriceRequest;
use App\Http\Resources\PriceResource;
use App\Http\Resources\PublisherExtensionResource;
use App\Models\Category;
use App\Models\Event;
use App\Models\Extension;
use App\Models\ExtensionPackage;
use App\Models\Organization;
use App\Models\Price;
use App\Models\Review;
use App\Releases\PackageNames;
use App\Support\CatalogCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class ExtensionController extends PublisherController
{
    public const DETAIL = ['organization', 'category', 'packages', 'price', 'icon', 'screenshots'];

    public function __construct(protected PackageNames $names) {}

    /**
     * GET /v1/publisher/extensions — listings of every organization the caller publishes for.
     */
    public function index(Request $request): JsonResponse
    {
        // Releases give My extensions its live version and the latest release's status.
        $extensions = Extension::query()
            ->with([...self::DETAIL, 'releases' => fn ($q) => self::withDecidedAt($q)])
            ->whereIn('organization_uuid', $this->publishableOrganizations($request))
            ->when($this->account($request)->currentToken()?->extension_uuid, fn (Builder $q, string $uuid) => $q->where('uuid', $uuid))
            ->orderBy('name')
            ->get();

        return response()->json(PublisherExtensionResource::collection($extensions)->resolve($request));
    }

    /**
     * GET /v1/publisher/extensions/{slug}
     */
    public function show(Request $request, string $slug): PublisherExtensionResource
    {
        $extension = $this->findExtension($request, $slug, self::DETAIL);
        $extension->load(['releases' => fn ($q) => self::withDecidedAt($q)->orderByDesc('created_at')->orderByDesc('id')]);

        return new PublisherExtensionResource($extension);
    }

    /**
     * POST /v1/publisher/extensions — create a listing, idempotent on package names: when the
     * names already belong to one of the caller's listings, that listing is returned (200)
     * and any package kind it lacks is added. Names owned by another publisher answer 409.
     */
    public function store(CreateExtensionRequest $request): JsonResponse
    {
        $account = $this->account($request);
        $packages = $request->packages();

        $existing = $this->listingOwning($packages);
        if ($existing !== null) {
            if (! $this->canPublishFor($request, $existing->organization_uuid)) {
                throw new ConflictHttpException('These package names are registered to another publisher\'s extension.');
            }

            if ($request->filled('organization')) {
                $organization = $this->targetOrganization($request, $request->input('organization'));
                if ($organization->uuid !== $existing->organization_uuid) {
                    throw new ConflictHttpException("These package names belong to {$existing->slug}, which another of your organizations owns.");
                }
            }

            $this->attachPackages($request, $existing, $existing->organization()->firstOrFail(), $packages);

            return (new PublisherExtensionResource($existing->load(self::DETAIL)))->response()->setStatusCode(200);
        }

        $organization = $this->targetOrganization($request, $request->input('organization'));
        $slug = $request->input('slug') ?? Str::slug($request->input('name'));

        $bySlug = Extension::withTrashed()->where('slug', $slug)->first();
        if ($bySlug !== null) {
            if ($bySlug->trashed() || $bySlug->organization_uuid !== $organization->uuid) {
                throw ValidationException::withMessages(['slug' => "The slug {$slug} is taken."]);
            }

            // A listing of this organization with the slug and none of these names: claim them.
            $this->attachPackages($request, $bySlug, $organization, $packages);

            return (new PublisherExtensionResource($bySlug->load(self::DETAIL)))->response()->setStatusCode(200);
        }

        $this->assertClaimable($request, $organization, $packages);

        $extension = DB::transaction(function () use ($request, $account, $organization, $slug, $packages) {
            $extension = Extension::create(array_merge($request->listingAttributes(), [
                'organization_uuid' => $organization->uuid,
                'created_by_account_uuid' => $account->uuid,
                'category_uuid' => $this->categoryUuid($request->input('category')),
                'slug' => $slug,
                'status' => Extension::STATUS_DRAFT,
                'visibility' => $request->input('visibility') ?? Extension::VISIBILITY_PUBLIC,
                'hosting' => $request->input('hosting', Extension::HOSTING_BOTH),
            ]));
            $extension->price()->create(['model' => Price::MODEL_FREE, 'amount' => 0, 'currency' => Price::CURRENCY]);
            foreach ($packages as $kind => $name) {
                $extension->packages()->create(['kind' => $kind, 'name' => $name]);
            }

            return $extension;
        });

        Event::record('extension.created', $extension, $account, ['packages' => $packages]);

        return (new PublisherExtensionResource($extension->load(self::DETAIL)))->response()->setStatusCode(201);
    }

    /**
     * GET /v1/publisher/packages/availability?organization=&npm=&composer= — whether the
     * organization can claim each name for a new listing, by the rules `store` applies:
     * `{npm: {name, available, reason}, composer: {…}}` for the names given.
     */
    public function availability(Request $request): JsonResponse
    {
        $request->merge(array_map(PackageNames::normalize(...), $request->only(ExtensionPackage::KINDS)));
        $request->validate([
            'organization' => ['nullable', 'string', 'max:191'],
            'npm' => ['nullable', 'required_without:composer', 'string', 'max:1000'],
            'composer' => ['nullable', 'required_without:npm', 'string', 'max:1000'],
        ]);

        $organization = $this->targetOrganization($request, $request->query('organization'));
        $publishable = $this->publishableOrganizations($request);
        $result = [];

        foreach (ExtensionPackage::KINDS as $kind) {
            $name = $request->input($kind);
            if (! is_string($name) || $name === '') {
                continue;
            }

            $reason = $this->names->problem($organization, $kind, $name, $publishable);
            $result[$kind] = ['name' => $name, 'available' => $reason === null, 'reason' => $reason];
        }

        return response()->json($result);
    }

    /**
     * PATCH /v1/publisher/extensions/{slug} — listing copy, links, category, tags, hosting, and
     * `visibility` (owners and admins; see ChangeExtensionVisibility: going public after a
     * private release waits for a reviewed release, `pending_visibility`). Listing edits never
     * need review.
     */
    public function update(UpdateExtensionRequest $request, ChangeExtensionVisibility $visibility, string $slug): PublisherExtensionResource
    {
        $extension = $this->findExtension($request, $slug, ['category']);
        $this->assertNotManifestManaged($request, $extension);
        if ($request->has('visibility')) {
            $this->assertManages($request, $extension);
            $visibility($extension, $request->input('visibility'), $this->account($request));
        }

        $attributes = $request->listingAttributes();
        if ($request->has('category')) {
            $attributes['category_uuid'] = $this->categoryUuid($request->input('category'));
        }

        $extension->fill($attributes)->save();
        Event::record('extension.updated', $extension, $this->account($request), ['fields' => array_keys($attributes)]);

        if ($extension->status === Extension::STATUS_PUBLISHED) {
            CatalogCache::flush();
        }

        return new PublisherExtensionResource($extension->load(self::DETAIL));
    }

    /**
     * PUT /v1/publisher/extensions/{slug}/listing-manifest — the `listing` block of extension.json, applied by
     * `flb publish` (also with a trusted publishing token). The fields it sets win over Studio: they are saved
     * and recorded in `meta.manifest_fields`, so Studio shows them read-only and `PATCH` refuses to change
     * them. Fields the body leaves out are handed back to Studio. Listing edits never need review.
     */
    public function manifestListing(ApplyManifestListingRequest $request, string $slug): PublisherExtensionResource
    {
        $extension = $this->findExtension($request, $slug);
        $fields = $request->declaredFields();

        $attributes = $request->listingAttributes();
        if (in_array('category', $fields, true)) {
            $attributes['category_uuid'] = $this->categoryUuid($request->input('category'));
        }

        $meta = $extension->meta ?? [];
        $before = $extension->manifestFields();
        if ($fields === []) {
            unset($meta['manifest_fields']);
        } else {
            $meta['manifest_fields'] = $fields;
        }

        $extension->fill($attributes);
        $extension->meta = $meta === [] ? null : $meta;
        $extension->save();
        Event::record('extension.manifest_listing_applied', $extension, $this->account($request), [
            'fields' => $fields,
            'released' => array_values(array_diff($before, $fields)),
        ]);

        if ($extension->status === Extension::STATUS_PUBLISHED) {
            CatalogCache::flush();
        }

        return new PublisherExtensionResource($extension->load(self::DETAIL));
    }

    /**
     * A listing edit may not change a field extension.json sets: it would be overwritten by the next publish.
     * Sending the current value is fine (a form that posts everything).
     */
    protected function assertNotManifestManaged(Request $request, Extension $extension): void
    {
        $errors = [];
        foreach ($extension->manifestFields() as $field) {
            if ($request->has($field) && ! $this->sameListingValue($extension, $field, $request->input($field))) {
                $errors[$field] = 'Set in extension.json; change it there and publish.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    protected function sameListingValue(Extension $extension, string $field, mixed $value): bool
    {
        if ($field === 'category') {
            $current = $extension->category;

            return ($value === null || $value === '') ? $current === null : $current !== null && in_array($value, [$current->slug, $current->public_id], true);
        }
        if (in_array($field, ['tags', 'languages', 'highlights', 'setup_steps'], true)) {
            return array_values((array) ($value ?? [])) === array_values((array) ($extension->{$field} ?? []));
        }

        $normalize = fn ($v) => $v === '' ? null : $v;

        return $normalize($value) === $normalize($extension->{$field});
    }

    /**
     * PUT /v1/publisher/extensions/{slug}/price — `{model, amount, currency}`, or for a
     * subscription `{model, plans, trial_days}`. Paid pricing needs the organization's Stripe
     * Connect account. The price takes effect at once for new buyers (running subscriptions keep
     * the price they started on, and a listing made free stops renewing them); under D6 a price that differs from the last release's snapshot
     * sends the next release to human review.
     */
    public function price(UpdatePriceRequest $request, PriceCatalog $catalog, Subscriptions $subscriptions, string $slug): PublisherExtensionResource
    {
        $extension = $this->findExtension($request, $slug, ['organization', 'price']);
        $model = $request->input('model');

        if ($model !== Price::MODEL_FREE && ! $extension->organization?->hasStripeAccount()) {
            throw new UnprocessableEntityHttpException("Set up payouts for {$extension->organization?->name} before charging for an extension.");
        }

        // Plan columns are cleared unless the price is a subscription.
        $noPlans = ['interval' => null, 'interval_count' => null, 'yearly_amount' => null, 'trial_days' => null];
        $attributes = match ($model) {
            Price::MODEL_FREE => ['model' => Price::MODEL_FREE, 'amount' => 0, 'currency' => Price::CURRENCY, 'on_sale' => false, 'sale_amount' => null] + $noPlans,
            Price::MODEL_SUBSCRIPTION => $this->subscriptionAttributes($request),
            default => [
                'model' => $model,
                'amount' => (int) $request->input('amount'),
                'currency' => Price::CURRENCY,
                'sale_amount' => $request->filled('sale_amount') ? (int) $request->input('sale_amount') : null,
                'on_sale' => $request->filled('sale_amount') && $request->boolean('on_sale'),
            ] + $noPlans,
        };

        $before = $extension->price ? (new PriceResource($extension->price))->resolve($request) : null;
        $price = $extension->price ?? $extension->price()->make();
        $price->fill($attributes);

        // Mirror to Stripe first: a price Stripe refused is not saved.
        $sync = $model === Price::MODEL_FREE
            ? $price->stripe_price_id || $price->stripe_sale_price_id
            : $price->isDirty() || ! $price->stripe_price_id;
        if ($sync) {
            $catalog->sync($price, $extension);
        }
        $price->save();

        Event::record('extension.price_changed', $extension, $this->account($request), ['from' => $before, 'to' => $attributes]);

        // A listing made free stops renewing its subscriptions; one sold again resumes them.
        $subscriptions->followListing($extension->setRelation('price', $price));

        if ($extension->status === Extension::STATUS_PUBLISHED) {
            CatalogCache::flush();
        }

        return new PublisherExtensionResource($extension->fresh(self::DETAIL));
    }

    /**
     * A subscription's columns: the first plan (monthly when there are two) in `amount` and
     * `interval`, a yearly plan beside a monthly one in `yearly_amount`. No sale price.
     */
    protected function subscriptionAttributes(UpdatePriceRequest $request): array
    {
        $amounts = $request->planAmounts();
        $monthly = $amounts[Price::INTERVAL_MONTH] ?? null;
        $yearly = $amounts[Price::INTERVAL_YEAR] ?? null;

        return [
            'model' => Price::MODEL_SUBSCRIPTION,
            'amount' => $monthly ?? $yearly,
            'currency' => Price::CURRENCY,
            'sale_amount' => null,
            'on_sale' => false,
            'interval' => $monthly !== null ? Price::INTERVAL_MONTH : Price::INTERVAL_YEAR,
            'interval_count' => 1,
            'yearly_amount' => $monthly !== null ? $yearly : null,
            'trial_days' => (int) $request->input('trial_days') ?: null,
        ];
    }

    /**
     * Each release's `decided_at`: when it was last approved or rejected (one subquery, so
     * the release summaries need not load every review row).
     */
    public static function withDecidedAt($query)
    {
        return $query->withMax(['reviews as decided_at' => fn ($q) => $q->whereIn('action', [Review::ACTION_APPROVE, Review::ACTION_REJECT])], 'created_at');
    }

    /**
     * The one listing that owns any of the names, or null. Names spread over two listings
     * answer 409.
     */
    protected function listingOwning(array $packages): ?Extension
    {
        $owners = ExtensionPackage::query()
            ->where(function (Builder $q) use ($packages) {
                foreach ($packages as $kind => $name) {
                    $q->orWhere(fn (Builder $q) => $q->where('kind', $kind)->where('name', $name));
                }
            })
            ->pluck('extension_uuid')
            ->unique();

        if ($owners->count() > 1) {
            throw new ConflictHttpException('These package names belong to different extensions.');
        }

        if ($owners->isEmpty()) {
            return null;
        }

        $extension = Extension::withTrashed()->find($owners->first());
        if ($extension === null || $extension->trashed()) {
            throw new ConflictHttpException('These package names belong to a deleted extension; contact Fleetbase staff.');
        }

        return $extension;
    }

    /**
     * Add package kinds the listing does not have yet. A different name for a kind the
     * listing already has is a rename, which this endpoint does not do.
     */
    protected function attachPackages(Request $request, Extension $extension, Organization $organization, array $packages): void
    {
        $current = $extension->packages()->pluck('name', 'kind');
        $new = [];

        foreach ($packages as $kind => $name) {
            if (! $current->has($kind)) {
                $new[$kind] = $name;
            } elseif ($current->get($kind) !== $name) {
                throw new ConflictHttpException("{$extension->slug} already has the {$kind} package {$current->get($kind)}; package names cannot be changed here.");
            }
        }

        $this->assertClaimable($request, $organization, $new);
        foreach ($new as $kind => $name) {
            $extension->packages()->create(['kind' => $kind, 'name' => $name]);
        }
    }

    /**
     * Refuse names the organization may not claim, with the reasons the availability check
     * gives (`PackageNames::problem`).
     */
    protected function assertClaimable(Request $request, Organization $organization, array $packages): void
    {
        $publishable = $this->publishableOrganizations($request);
        $errors = [];
        foreach ($packages as $kind => $name) {
            if ($problem = $this->names->problem($organization, $kind, $name, $publishable)) {
                $errors['packages.'.$kind] = [$problem];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    protected function categoryUuid(?string $identifier): ?string
    {
        if ($identifier === null || $identifier === '') {
            return null;
        }

        $category = Category::query()
            ->where(fn (Builder $q) => $q->where('slug', $identifier)->orWhere('public_id', $identifier)->orWhere('uuid', $identifier))
            ->first();

        if ($category === null) {
            throw ValidationException::withMessages(['category' => "Unknown category {$identifier}."]);
        }

        return $category->uuid;
    }
}
