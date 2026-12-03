<?php

namespace App\Http\Controllers\Organization;

use App\Commerce\Subscriptions;
use App\Http\Controllers\Controller;
use App\Http\Resources\SubscriptionResource;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An organization's subscriptions on the website: the list, cancelling at the end of the paid
 * period, undoing that, and Stripe's portal for the card and invoices. Owners, admins and billing
 * members.
 */
class SubscriptionController extends Controller
{
    use ActsForOrganization;

    /**
     * GET /v1/organizations/{slug}/billing/subscriptions — live ones first, then newest.
     */
    public function index(Request $request, string $slug): JsonResponse
    {
        $organization = $this->billingOrganization($request, $slug);

        return response()->json(SubscriptionResource::collection(Subscription::listFor($organization->uuid))->resolve($request));
    }

    /**
     * POST /v1/organizations/{slug}/billing/subscriptions/{subscription}/cancel — it runs to the
     * end of the paid period and does not renew.
     */
    public function cancel(Request $request, string $slug, string $subscription, Subscriptions $subscriptions): SubscriptionResource
    {
        $organization = $this->billingOrganization($request, $slug);
        $subscription = $subscriptions->cancelForBuyer($this->find($organization, $subscription));
        Event::record('subscription.cancel_requested', $subscription, $this->account($request), ['source' => 'website'], $request->ip());

        return new SubscriptionResource($subscription->load(Subscription::LISTED));
    }

    /**
     * POST /v1/organizations/{slug}/billing/subscriptions/{subscription}/resume — undo a pending
     * cancellation.
     */
    public function resume(Request $request, string $slug, string $subscription, Subscriptions $subscriptions): SubscriptionResource
    {
        $organization = $this->billingOrganization($request, $slug);
        $subscription = $subscriptions->resumeForBuyer($this->find($organization, $subscription));
        Event::record('subscription.resume_requested', $subscription, $this->account($request), ['source' => 'website'], $request->ip());

        return new SubscriptionResource($subscription->load(Subscription::LISTED));
    }

    /**
     * POST /v1/organizations/{slug}/billing/portal — a link to Stripe's customer portal, which
     * returns the buyer to the organization's billing page.
     */
    public function portal(Request $request, string $slug, Subscriptions $subscriptions): JsonResponse
    {
        $organization = $this->billingOrganization($request, $slug);
        $site = rtrim((string) (config('registry.public_url') ?: $request->getSchemeAndHttpHost()), '/');

        return response()->json(['url' => $subscriptions->portalUrl($organization, "{$site}/account/billing/{$organization->slug}")]);
    }

    protected function find(Organization $organization, string $id): Subscription
    {
        return Subscription::query()->where('organization_uuid', $organization->uuid)->where('public_id', $id)->first()
            ?? throw new NotFoundHttpException('Subscription not found.');
    }

    protected function billingOrganization(Request $request, string $slug): Organization
    {
        $organization = $this->findOrganization($request, $slug);
        $this->assertRole($organization, self::BILLING_ROLES, 'Only organization owners, admins and billing members can manage subscriptions.');

        return $organization;
    }
}
