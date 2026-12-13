<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ActsAsStaff;
use App\Http\Controllers\Admin\Concerns\ListsForStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrganizationResource;
use App\Models\Install;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\Organization;
use App\Support\CatalogCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Fleetbase staff's view of the organizations in the registry: every publisher and buyer, and
 * one organization with its members, instances, extensions and the licences it holds. Needs the
 * `admin` scope and a staff organization.
 */
class OrganizationController extends Controller
{
    use ActsAsStaff;
    use ListsForStaff;

    /** The most members, instances, extensions and licences one organization's page lists. */
    public const DETAIL_LIMIT = 100;

    public const COUNTS = ['memberships', 'instances', 'extensions'];

    /**
     * GET /v1/admin/organizations[?q=&type=&staff=&verified=&publisher=&page=&per_page=] — newest
     * first. `q` matches the name, the slug or an `org_` id; `type` is `personal` or `team`;
     * `staff=1` keeps staff organizations; `verified` is 1 or 0; `publisher=1` keeps
     * organizations with a listing; `unclaimed=1` keeps the organizations instances created when
     * they registered themselves and nobody has joined.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:191'],
            'type' => ['nullable', 'string', Rule::in(['personal', 'team'])],
            'staff' => ['nullable', 'boolean'],
            'verified' => ['nullable', 'boolean'],
            'publisher' => ['nullable', 'boolean'],
            'unclaimed' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Organization::withTrashed()
            ->withCount(self::COUNTS)
            ->withCount(['licences' => fn (Builder $q) => $q->where('status', Licence::STATUS_ACTIVE)])
            ->when($request->filled('q'), fn (Builder $q) => $this->search($q, (string) $request->input('q'), ['name', 'slug']))
            ->when($request->filled('type'), fn (Builder $q) => $q->where('is_personal', $request->input('type') === 'personal'))
            ->when($request->boolean('staff'), fn (Builder $q) => $q->where('is_staff', true))
            ->when($request->filled('verified'), fn (Builder $q) => $request->boolean('verified') ? $q->whereNotNull('verified_at') : $q->whereNull('verified_at'))
            ->when($request->boolean('publisher'), fn (Builder $q) => $q->whereHas('extensions'))
            ->when($request->boolean('unclaimed'), fn (Builder $q) => $q->where('meta->auto_registered', true)->whereDoesntHave('memberships'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->paged($page, AdminOrganizationResource::collection($page->getCollection())->resolve($request));
    }

    /**
     * GET /v1/admin/organizations/{slug or id} — the organization with its members (email
     * addresses included: staff contact them), its instances, its extensions and the licences it
     * holds, each list newest first and DETAIL_LIMIT at most.
     */
    public function show(Request $request, string $organization): JsonResponse
    {
        $found = static::find($organization, fn (Builder $q) => $q
            ->withCount(self::COUNTS)
            ->withCount(['licences' => fn (Builder $l) => $l->where('status', Licence::STATUS_ACTIVE)]));

        if ($found === null) {
            return response()->error('Organization not found.', 404);
        }

        $members = $found->memberships()
            ->with(['account' => fn ($q) => $q->withTrashed()])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        $instances = Instance::withTrashed()
            ->where('organization_uuid', $found->uuid)
            ->withCount([
                'installs' => fn (Builder $q) => $q->where('status', Install::STATUS_INSTALLED),
                'activations' => fn (Builder $q) => $q->whereNull('deactivated_at'),
            ])
            ->orderByRaw('last_seen_at is null')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        $extensions = $found->extensions()
            ->with('latestRelease')
            ->withCount(['installs' => fn (Builder $q) => $q->where('status', Install::STATUS_INSTALLED)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        $licences = $found->licences()
            ->with(['extension' => fn ($q) => $q->withTrashed()])
            ->withCount('activeActivations')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        return response()->json(AdminOrganizationResource::detailed($found, $members, $instances, $extensions, $licences)->resolve($request));
    }

    /**
     * POST /v1/admin/organizations/{slug or id}/verify [{reason}] — mark the organization as
     * verified: its listings carry the verified mark in the catalog. Recorded as
     * `organization.verified`.
     */
    public function verify(Request $request, string $organization): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $found = $this->active($organization);

        if ($found->isVerified()) {
            throw new ConflictHttpException('This organization is already verified.');
        }

        $this->act($request, 'organization.verified', $found, array_filter(['reason' => $data['reason'] ?? null]), fn () => $found->forceFill(['verified_at' => now()])->save());
        CatalogCache::flush();

        return $this->verification($found);
    }

    /**
     * POST /v1/admin/organizations/{slug or id}/unverify {reason} — take the verified mark away.
     * Recorded as `organization.unverified`.
     */
    public function unverify(Request $request, string $organization): JsonResponse
    {
        $data = $request->validate(['reason' => self::REASON]);
        $found = $this->active($organization);

        if (! $found->isVerified()) {
            throw new ConflictHttpException('This organization is not verified.');
        }

        $this->act($request, 'organization.unverified', $found, ['reason' => $data['reason']], fn () => $found->forceFill(['verified_at' => null])->save());
        CatalogCache::flush();

        return $this->verification($found);
    }

    /**
     * The organization an action changes: not a removed one.
     */
    protected function active(string $identifier): Organization
    {
        $found = static::find($identifier) ?? throw new NotFoundHttpException('Organization not found.');

        if ($found->trashed()) {
            throw new ConflictHttpException('This organization was removed.');
        }

        return $found;
    }

    protected function verification(Organization $organization): JsonResponse
    {
        return response()->json(['id' => $organization->public_id, 'is_verified' => $organization->isVerified(), 'verified_at' => $organization->verified_at]);
    }

    /**
     * An organization by slug or `org_` id, removed ones included.
     *
     * @param  (callable(Builder): mixed)|null  $with
     */
    public static function find(string $identifier, ?callable $with = null): ?Organization
    {
        return Organization::withTrashed()
            ->where(fn (Builder $q) => $q->where('slug', $identifier)->orWhere('public_id', $identifier))
            ->when($with !== null, $with)
            ->first();
    }
}
