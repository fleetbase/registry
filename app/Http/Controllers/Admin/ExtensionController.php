<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ListsForStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminExtensionResource;
use App\Models\Extension;
use App\Models\Install;
use App\Models\Licence;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Fleetbase staff's list of every listing in the registry, whatever its status or visibility:
 * drafts, private listings and suspended ones included. Read-only: suspending, lifting and
 * featuring stay with the review routes. Needs the `admin` scope and a staff organization.
 */
class ExtensionController extends Controller
{
    use ListsForStaff;

    /**
     * GET /v1/admin/extensions[?q=&status=&visibility=&organization=&featured=&page=&per_page=]
     * — newest first. `q` matches the name, the slug or an `ext_` id; `organization` is a slug
     * or `org_` id; `featured=1` keeps featured listings.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:191'],
            'status' => ['nullable', 'string', Rule::in(Extension::STATUSES)],
            'visibility' => ['nullable', 'string', Rule::in(Extension::VISIBILITIES)],
            'organization' => ['nullable', 'string', 'max:191'],
            'featured' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Extension::withTrashed()
            ->with(['organization' => fn ($q) => $q->withTrashed(), 'latestRelease', 'price'])
            ->withCount([
                'installs' => fn (Builder $q) => $q->where('status', Install::STATUS_INSTALLED),
                'licences' => fn (Builder $q) => $q->where('status', Licence::STATUS_ACTIVE),
            ])
            ->when($request->filled('q'), fn (Builder $q) => $this->search($q, (string) $request->input('q'), ['name', 'slug']))
            ->when($request->input('status'), fn (Builder $q, $status) => $q->where('status', $status))
            ->when($request->input('visibility'), fn (Builder $q, $visibility) => $q->where('visibility', $visibility))
            ->when($request->input('organization'), fn (Builder $q, $id) => $q->whereIn('organization_uuid', Organization::withTrashed()->where(fn (Builder $w) => $w->where('slug', $id)->orWhere('public_id', $id))->select('uuid')))
            ->when($request->boolean('featured'), fn (Builder $q) => $q->whereNotNull('featured_at'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->paged($page, AdminExtensionResource::collection($page->getCollection())->resolve($request));
    }
}
