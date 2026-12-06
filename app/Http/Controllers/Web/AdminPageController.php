<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Admin\InstanceController;
use App\Models\Account;
use App\Models\Instance;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fleetbase staff admin console: what is registered with the registry, across every organization.
 * Read-only so far: the instances and one instance. Props come from the /v1/admin controllers.
 */
class AdminPageController extends WebController
{
    /**
     * GET /admin/instances[?q=&kind=&status=&organization=&stale=&page=] — every instance, most
     * recently seen first. A filter the API would refuse is dropped rather than shown as an error.
     */
    public function instances(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->only($request, ['q', 'kind', 'status', 'organization', 'stale']);

        if (! in_array($filters['kind'] ?? null, Instance::KINDS, true)) {
            unset($filters['kind']);
        }
        if (! in_array($filters['status'] ?? null, [Instance::STATUS_ACTIVE, Instance::STATUS_REVOKED], true)) {
            unset($filters['status']);
        }
        foreach (['q', 'organization'] as $key) {
            if (isset($filters[$key]) && (! is_string($filters[$key]) || mb_strlen($filters[$key]) > 191)) {
                unset($filters[$key]);
            }
        }
        if (($filters['stale'] ?? null) === '1' || ($filters['stale'] ?? null) === 'true') {
            $filters['stale'] = '1';
        } else {
            unset($filters['stale']);
        }

        $page = max(1, (int) $request->query('page', 1));

        return Inertia::render('Admin/Instances', [
            'instances' => $this->api($request, '/v1/admin/instances', $filters + ['page' => $page], InstanceController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * GET /admin/instances/{instance} — one instance by its `inst_` id.
     */
    public function instance(Request $request, string $instance): Response
    {
        $this->authorizeStaff($request);
        $data = $this->api($request, "/v1/admin/instances/{$instance}", [], InstanceController::class, 'show', ['instance' => $instance]);

        abort_if(isset($data['errors']), 404);

        return Inertia::render('Admin/Instance', ['instance' => $data]);
    }

    protected function authorizeStaff(Request $request): void
    {
        $account = $request->user();

        abort_unless($account instanceof Account && $account->isStaff(), 403, 'The admin console is for Fleetbase staff.');
    }
}
