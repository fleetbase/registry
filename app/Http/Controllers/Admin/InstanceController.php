<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminInstanceResource;
use App\Models\Event;
use App\Models\Install;
use App\Models\Instance;
use App\Models\LicenceActivation;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Fleetbase staff's view of the instances registered with the registry: every one with its
 * organization, host, versions and when it last called, and one instance with what is installed
 * on it and the licence seats it holds. Read-only. Needs a token (or website session) with the
 * `admin` scope and a membership in an `is_staff` organization.
 */
class InstanceController extends Controller
{
    public const PER_PAGE = 25;

    /** An instance that has not called for this many days (or never has) is stale. */
    public const STALE_AFTER_DAYS = 30;

    /** The most installs, seats and events one instance's page lists. */
    public const DETAIL_LIMIT = 100;

    public const EVENT_LIMIT = 20;

    /**
     * GET /v1/admin/instances[?q=&kind=&status=&organization=&stale=&page=&per_page=] — most
     * recently seen first, never-seen last. `q` matches the name, the host or an `inst_` id;
     * `organization` is a slug or `org_` id; `stale=1` keeps instances not seen for
     * STALE_AFTER_DAYS days.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:191'],
            'kind' => ['nullable', 'string', Rule::in(Instance::KINDS)],
            'status' => ['nullable', 'string', Rule::in([Instance::STATUS_ACTIVE, Instance::STATUS_REVOKED])],
            'organization' => ['nullable', 'string', 'max:191'],
            'stale' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Instance::withTrashed()
            ->with(['organization' => fn ($q) => $q->withTrashed()])
            ->withCount([
                'installs' => fn (Builder $q) => $q->where('status', Install::STATUS_INSTALLED),
                'activations' => fn (Builder $q) => $q->whereNull('deactivated_at'),
            ])
            ->when($request->filled('q'), function (Builder $q) use ($request) {
                $term = trim((string) $request->input('q'));
                // `!` escapes the wildcards, so `my_host` and `50%` match as typed.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
                $q->where(fn (Builder $w) => $w->whereRaw("name like ? escape '!'", [$like])->orWhereRaw("host like ? escape '!'", [$like])->orWhere('public_id', $term));
            })
            ->when($request->input('kind'), fn (Builder $q, $kind) => $q->where('kind', $kind))
            ->when($request->input('status') === Instance::STATUS_ACTIVE, fn (Builder $q) => $q->where('status', Instance::STATUS_ACTIVE)->whereNull('deleted_at'))
            ->when($request->input('status') === Instance::STATUS_REVOKED, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('status', Instance::STATUS_REVOKED)->orWhereNotNull('deleted_at')))
            ->when($request->input('organization'), fn (Builder $q, $id) => $q->whereIn('organization_uuid', Organization::withTrashed()->where(fn (Builder $w) => $w->where('slug', $id)->orWhere('public_id', $id))->select('uuid')))
            ->when($request->boolean('stale'), fn (Builder $q) => $q->where(fn (Builder $w) => $w->whereNull('last_seen_at')->orWhere('last_seen_at', '<', now()->subDays(self::STALE_AFTER_DAYS))))
            ->orderByRaw('last_seen_at is null')
            ->orderByDesc('last_seen_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate((int) $request->input('per_page', self::PER_PAGE));

        return response()->json([
            'data' => AdminInstanceResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'stale_after_days' => self::STALE_AFTER_DAYS,
            ],
        ]);
    }

    /**
     * GET /v1/admin/instances/{id} — the instance with who registered it, its last address, the
     * extensions on it (the latest attempt for each: installing, installed or failed; newest
     * first), the licence seats it holds
     * and its latest events (kind, actor and time only).
     */
    public function show(Request $request, string $instance): JsonResponse
    {
        $found = Instance::withTrashed()
            ->where('public_id', $instance)
            ->with(['organization' => fn ($q) => $q->withTrashed(), 'registeredBy' => fn ($q) => $q->withTrashed()])
            ->withCount([
                'installs' => fn (Builder $q) => $q->where('status', Install::STATUS_INSTALLED),
                'activations' => fn (Builder $q) => $q->whereNull('deactivated_at'),
            ])
            ->first();

        if ($found === null) {
            return response()->error('Instance not found.', 404);
        }

        $installs = Install::query()
            ->where('instance_uuid', $found->uuid)
            ->whereIn('status', [Install::STATUS_INSTALLING, Install::STATUS_INSTALLED, Install::STATUS_FAILED])
            ->with(['extension' => fn ($q) => $q->withTrashed(), 'release', 'organization' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get()
            // The latest attempt per extension and organization: an install that worked after
            // a failed one is shown once, as installed.
            ->unique(fn (Install $install) => $install->extension_uuid.'|'.$install->organization_uuid)
            ->values();

        $activations = LicenceActivation::query()
            ->where('instance_uuid', $found->uuid)
            ->whereNull('deactivated_at')
            ->with(['licence' => fn ($q) => $q->withTrashed()->with(['extension' => fn ($e) => $e->withTrashed(), 'organization' => fn ($o) => $o->withTrashed()]), 'release'])
            ->orderByDesc('activated_at')
            ->orderByDesc('id')
            ->limit(self::DETAIL_LIMIT)
            ->get();

        $events = Event::query()
            ->where('subject_type', $found->getMorphClass())
            ->where('subject_uuid', $found->uuid)
            ->with('actor')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::EVENT_LIMIT)
            ->get();

        return response()->json(AdminInstanceResource::detailed($found, $installs, $activations, $events)->resolve($request));
    }
}
