<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\ExtensionController;
use App\Http\Controllers\Admin\InstanceController;
use App\Http\Controllers\Admin\LicenceController;
use App\Http\Controllers\Admin\OrganizationController;
use App\Models\Account;
use App\Models\Extension;
use App\Models\Instance;
use App\Models\Licence;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fleetbase staff admin console: what is registered with the registry, across every organization.
 * Props come from the /v1/admin controllers; writes go from the browser to /v1/admin.
 */
class AdminPageController extends WebController
{
    /**
     * GET /admin/instances[?q=&kind=&status=&organization=&stale=&unlinked=&page=] — every instance, most
     * recently seen first. A filter the API would refuse is dropped rather than shown as an error.
     */
    public function instances(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, [
            'q' => 'text',
            'kind' => Instance::KINDS,
            'status' => [Instance::STATUS_ACTIVE, Instance::STATUS_REVOKED],
            'organization' => 'text',
            'stale' => 'flag',
            'unlinked' => 'flag',
            'placeholder' => ['1', '0'],
        ]);

        return Inertia::render('Admin/Instances', [
            'instances' => $this->api($request, '/v1/admin/instances', $filters + ['page' => $this->page($request)], InstanceController::class, 'index'),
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

    /**
     * GET /admin/organizations[?q=&type=&staff=&verified=&publisher=&page=] — every organization,
     * newest first.
     */
    public function organizations(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, [
            'q' => 'text',
            'type' => ['personal', 'team'],
            'staff' => 'flag',
            'verified' => ['1', '0'],
            'publisher' => 'flag',
            'unclaimed' => 'flag',
        ]);

        return Inertia::render('Admin/Organizations', [
            'organizations' => $this->api($request, '/v1/admin/organizations', $filters + ['page' => $this->page($request)], OrganizationController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * GET /admin/organizations/{organization} — one organization by slug or `org_` id.
     */
    public function organization(Request $request, string $organization): Response
    {
        $this->authorizeStaff($request);
        $data = $this->api($request, "/v1/admin/organizations/{$organization}", [], OrganizationController::class, 'show', ['organization' => $organization]);

        abort_if(isset($data['errors']), 404);

        return Inertia::render('Admin/Organization', ['organization' => $data]);
    }

    /**
     * GET /admin/accounts[?q=&status=&staff=&page=] — every account, newest first. Email
     * addresses are masked here; the search box finds an account by its full address with a
     * POST to /v1/admin/accounts/lookup.
     */
    public function accounts(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, ['q' => 'text', 'status' => AccountController::STATUSES, 'staff' => 'flag']);

        return Inertia::render('Admin/Accounts', [
            'accounts' => $this->api($request, '/v1/admin/accounts', $filters + ['page' => $this->page($request)], AccountController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * GET /admin/accounts/{account} — one account by its `acct_` id. Opening it is recorded.
     */
    public function account(Request $request, string $account): Response
    {
        $this->authorizeStaff($request);
        $data = $this->api($request, "/v1/admin/accounts/{$account}", [], AccountController::class, 'show', ['account' => $account]);

        abort_if(isset($data['errors']), 404);

        return Inertia::render('Admin/Account', ['account' => $data]);
    }

    /**
     * GET /admin/extensions[?q=&status=&visibility=&organization=&featured=&page=] — every
     * listing, whatever its status or visibility, newest first.
     */
    public function extensions(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, [
            'q' => 'text',
            'status' => Extension::STATUSES,
            'visibility' => Extension::VISIBILITIES,
            'organization' => 'text',
            'featured' => 'flag',
        ]);

        return Inertia::render('Admin/Extensions', [
            'extensions' => $this->api($request, '/v1/admin/extensions', $filters + ['page' => $this->page($request)], ExtensionController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * GET /admin/licences[?organization=&extension=&status=&kind=&page=] — every licence, newest
     * first.
     */
    public function licences(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, [
            'organization' => 'text',
            'extension' => 'text',
            'status' => [Licence::STATUS_ACTIVE, Licence::STATUS_REVOKED],
            'kind' => Licence::KINDS,
        ]);

        return Inertia::render('Admin/Licences', [
            'licences' => $this->api($request, '/v1/admin/licences', $filters + ['page' => $this->page($request)], LicenceController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * GET /admin/activity[?kind=&subject=&actor=&from=&to=&page=] — the audit log, newest first.
     */
    public function activity(Request $request): Response
    {
        $this->authorizeStaff($request);
        $filters = $this->filters($request, ['kind' => 'text', 'subject' => 'text', 'actor' => 'text', 'from' => 'text', 'to' => 'text']);

        if (isset($filters['kind']) && ! preg_match('/^[a-z_]+(\.[a-z_]+)*$/', $filters['kind'])) {
            unset($filters['kind']);
        }
        foreach (['from', 'to'] as $key) {
            if (isset($filters[$key]) && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[$key])) {
                unset($filters[$key]);
            }
        }

        return Inertia::render('Admin/Activity', [
            'events' => $this->api($request, '/v1/admin/events', $filters + ['page' => $this->page($request)], EventController::class, 'index'),
            'filters' => $filters,
        ]);
    }

    /**
     * The filters a list page passes on, in the order of `$rules`. A rule is `text` (a string of
     * 191 characters at most), `flag` (`1` or `true`, kept as `1`) or the list of values allowed.
     * Anything else is dropped rather than shown as an error.
     *
     * @param  array<string, string|list<string>>  $rules
     * @return array<string, string>
     */
    protected function filters(Request $request, array $rules): array
    {
        $filters = [];

        foreach ($rules as $key => $rule) {
            $value = $request->query($key);

            if (! is_string($value) || $value === '') {
                continue;
            }

            if ($rule === 'text') {
                if (mb_strlen($value) <= 191) {
                    $filters[$key] = $value;
                }
            } elseif ($rule === 'flag') {
                if ($value === '1' || $value === 'true') {
                    $filters[$key] = '1';
                }
            } elseif (in_array($value, $rule, true)) {
                $filters[$key] = $value;
            }
        }

        return $filters;
    }

    protected function page(Request $request): int
    {
        return max(1, (int) $request->query('page', 1));
    }

    protected function authorizeStaff(Request $request): void
    {
        $account = $request->user();

        abort_unless($account instanceof Account && $account->isStaff(), 403, 'The admin console is for Fleetbase staff.');
    }
}
