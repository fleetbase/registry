<?php

namespace App\Http\Controllers\Web;

use App\Commerce\Stripe;
use App\Http\Controllers\Catalog\CatalogController;
use App\Http\Controllers\Organization\PayoutController;
use App\Http\Controllers\Organization\StatsController as OrganizationStatsController;
use App\Http\Controllers\Organization\StripeConnectController;
use App\Http\Controllers\Publisher\AccessController;
use App\Http\Controllers\Publisher\ExtensionController;
use App\Http\Controllers\Publisher\ReleaseController;
use App\Http\Controllers\Publisher\StatsController;
use App\Http\Controllers\Publisher\TransferController;
use App\Http\Controllers\Publisher\TrustedPublisherController;
use App\Models\Membership;
use App\Models\Release;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Publisher Studio: my extensions, create, the listing editor, releases with live checks,
 * review status, history, access (visibility, grants, trusted publishing), payouts and insights.
 */
class StudioPageController extends WebController
{
    /** Release statuses still moving through the pipeline (the editor's "candidate"). */
    public const OPEN = [
        Release::STATUS_UPLOADED, Release::STATUS_CHECKING, Release::STATUS_FAILED_CHECKS, Release::STATUS_SUBMITTED,
        Release::STATUS_IN_REVIEW, Release::STATUS_APPROVED, Release::STATUS_REJECTED,
    ];

    /**
     * GET /studio — every listing the account can publish, with its releases.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Studio/Index', [
            'extensions' => $this->api($request, '/v1/publisher/extensions', [], ExtensionController::class, 'index'),
            'organization' => $request->query('org'),
            // Listings offered to (and by) the organizations the account owns or administers.
            'transfers' => $this->api($request, '/v1/publisher/transfers', [], TransferController::class, 'index'),
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Studio/Create', [
            'categories' => $this->categories($request),
            // The organization Studio was showing, chosen first under "Publish as".
            'organization' => $request->query('org'),
        ]);
    }

    /**
     * GET /studio/{slug} — the listing editor.
     */
    public function editor(Request $request, string $slug): Response
    {
        return Inertia::render('Studio/Editor', $this->listing($request, $slug) + [
            'categories' => $this->categories($request),
        ]);
    }

    /**
     * GET /studio/{slug}/releases — upload and the release list.
     */
    public function releases(Request $request, string $slug): Response
    {
        return Inertia::render('Studio/Releases', $this->listing($request, $slug));
    }

    /**
     * GET /studio/{slug}/releases/{release} — one release with its checks; the page polls this
     * (a partial reload of `release`) while the checks run.
     */
    public function release(Request $request, string $slug, string $release): Response
    {
        $extension = $this->api($request, "/v1/publisher/extensions/{$slug}", [], ExtensionController::class, 'show', ['slug' => $slug]);

        return Inertia::render('Studio/Release', [
            'extension' => $extension,
            'release' => function () use ($request, $release, $extension) {
                $detail = $this->api($request, "/v1/publisher/releases/{$release}", [], ReleaseController::class, 'show', ['release' => $release]);
                // A release of another of the publisher's listings is not found under this one.
                abort_if(($detail['extension']['id'] ?? null) !== $extension['id'], 404);

                return $detail;
            },
        ]);
    }

    /**
     * GET /studio/{slug}/review — submit the open release, or follow its review.
     */
    public function review(Request $request, string $slug): Response
    {
        $listing = $this->listing($request, $slug);
        $open = collect($listing['releases'])->first(fn (array $release) => in_array($release['status'], self::OPEN, true));

        return Inertia::render('Studio/Review', $listing + [
            'candidate' => $open
                ? $this->api($request, "/v1/publisher/releases/{$open['id']}", [], ReleaseController::class, 'show', ['release' => $open['id']])
                : null,
        ]);
    }

    /**
     * GET /studio/{slug}/history — every release's review timeline, newest first.
     */
    public function history(Request $request, string $slug): Response
    {
        $listing = $this->listing($request, $slug);
        $details = collect($listing['releases'])->take(20)->map(
            fn (array $release) => $this->api($request, "/v1/publisher/releases/{$release['id']}", [], ReleaseController::class, 'show', ['release' => $release['id']])
        )->values()->all();

        return Inertia::render('Studio/History', [
            'extension' => $listing['extension'],
            'releases' => $details,
            'truncated' => count($listing['releases']) > 20,
            // Past changes of owner.
            'transfers' => $this->transfers($request, $slug)['history'] ?? [],
        ]);
    }

    /**
     * GET /studio/{slug}/access — visibility, the organizations granted access, trusted
     * publishers and the listing's transfer. Owners and admins only: other publishing roles see why instead of an error.
     */
    public function access(Request $request, string $slug): Response
    {
        $extension = $this->api($request, "/v1/publisher/extensions/{$slug}", [], ExtensionController::class, 'show', ['slug' => $slug]);

        try {
            $access = $this->api($request, "/v1/publisher/extensions/{$slug}/access", [], AccessController::class, 'show', ['slug' => $slug]);
        } catch (AccessDeniedHttpException $e) {
            return Inertia::render('Studio/Access', [
                'extension' => $extension,
                'access' => null,
                'trusted_publishers' => [],
                'transfer' => null,
                'forbidden' => $e->getMessage(),
            ]);
        }

        return Inertia::render('Studio/Access', [
            'extension' => $extension,
            'access' => $access,
            'trusted_publishers' => fn () => $this->api($request, "/v1/publisher/extensions/{$slug}/trusted-publishers", [], TrustedPublisherController::class, 'index', ['slug' => $slug]),
            'transfer' => fn () => $this->transfers($request, $slug),
            'forbidden' => null,
        ]);
    }

    /**
     * GET /studio/insights[/{organization}][?extension=&from=&to=&group=] — analytics for one of the
     * organization's listings, or all of them together, over a date range.
     */
    public function insights(Request $request, ?string $slug = null): Response
    {
        [$organizations, $organization] = $this->billingOrganizations($request, $slug, Membership::PUBLISHING_ROLES);
        $filters = $this->only($request, ['from', 'to', 'group']);
        $extensions = [];
        $selected = $request->query('extension');
        $stats = $error = null;

        if ($organization) {
            $extensions = collect($this->api($request, '/v1/publisher/extensions', [], ExtensionController::class, 'index'))
                ->filter(fn (array $extension) => ($extension['organization']['slug'] ?? null) === $organization['slug'])
                ->map(fn (array $extension) => array_intersect_key($extension, array_flip(['id', 'slug', 'name', 'status', 'icon_url', 'fa_icon'])))
                ->values()
                ->all();

            abort_if($selected !== null && ! collect($extensions)->contains('slug', $selected), 404);

            try {
                $stats = $selected !== null
                    ? $this->api($request, "/v1/publisher/extensions/{$selected}/stats", $filters, StatsController::class, 'show', ['slug' => $selected])
                    : $this->api($request, "/v1/organizations/{$organization['slug']}/stats", $filters, OrganizationStatsController::class, 'show', ['slug' => $organization['slug']]);
            } catch (ValidationException $e) {
                $error = collect($e->errors())->flatten()->first();
            }
        }

        return Inertia::render('Studio/Insights', [
            'organizations' => $organizations,
            'organization' => $organization,
            'extensions' => $extensions,
            'extension' => $selected,
            'stats' => $stats,
            'filters' => $filters,
            'error' => $error,
        ]);
    }

    /**
     * GET /studio/payouts[/{slug}] — an organization's Stripe Connect account (onboarding and
     * management through Connect.js), balance, payout schedule and sales.
     */
    public function payouts(Request $request, ?string $slug = null): Response
    {
        [$organizations, $organization] = $this->billingOrganizations($request, $slug);
        $payouts = $error = $transactions = null;

        if ($organization) {
            $slug = $organization['slug'];
            [$payouts, $error] = $this->tryApi($request, "/v1/organizations/{$slug}/payouts", [], PayoutController::class, 'summary', ['slug' => $slug]);
            $payouts ??= ['connect' => $this->api($request, "/v1/organizations/{$slug}/stripe", [], StripeConnectController::class, 'show', ['slug' => $slug])];
            $transactions = $this->api($request, "/v1/organizations/{$slug}/payouts/transactions", $this->only($request, ['page', 'from', 'to', 'status']), PayoutController::class, 'transactions', ['slug' => $slug]);
        }

        return Inertia::render('Studio/Payouts', [
            'organizations' => $organizations,
            'organization' => $organization,
            'payouts' => $payouts,
            'transactions' => $transactions,
            'filters' => $this->only($request, ['from', 'to', 'status']),
            'error' => $error,
            'stripe' => ['configured' => Stripe::configured(), 'publishable_key' => config('services.stripe.key'), 'connect_country' => config('registry.commerce.connect_country')],
        ]);
    }

    /**
     * The listing (as its publisher sees it) and every release with its checks, newest first.
     *
     * @return array{extension: array, releases: list<array>}
     */
    protected function listing(Request $request, string $slug): array
    {
        return [
            'extension' => $this->api($request, "/v1/publisher/extensions/{$slug}", [], ExtensionController::class, 'show', ['slug' => $slug]),
            'releases' => $this->api($request, "/v1/publisher/extensions/{$slug}/releases", [], ReleaseController::class, 'index', ['slug' => $slug]),
        ];
    }

    /**
     * The listing's open transfer offer, what blocks a transfer, and its past changes of owner.
     *
     * @return array{pending: ?array, blockers: list<string>, can_manage: bool, history: list<array>}
     */
    protected function transfers(Request $request, string $slug): array
    {
        return $this->api($request, "/v1/publisher/extensions/{$slug}/transfers", [], TransferController::class, 'forExtension', ['slug' => $slug]);
    }

    protected function categories(Request $request): array
    {
        return $this->api($request, '/v1/catalog/categories', [], CatalogController::class, 'categories');
    }
}
