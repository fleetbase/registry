<?php

namespace App\Http\Controllers\Instance;

use App\Commerce\Subscriptions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Instance\BillingPortalRequest;
use App\Http\Resources\SubscriptionResource;
use App\Models\Event;
use App\Models\Instance;
use App\Models\Subscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Subscriptions from a console: those of the instance's organization (the company's, when the
 * cloud instance acts for one), cancelling and resuming them, and Stripe's portal for the card
 * and invoices. The console decides which of its users may do this; the registry trusts the
 * instance token, as it does for purchases.
 */
class SubscriptionController extends Controller
{
    /**
     * GET /v1/instances/me/subscriptions — live ones first, then newest.
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json(SubscriptionResource::collection(Subscription::listFor($this->instance($request)->licensingOrganizationUuid()))->resolve($request));
    }

    /**
     * POST /v1/instances/me/subscriptions/{subscription}/cancel
     */
    public function cancel(Request $request, string $subscription, Subscriptions $subscriptions): SubscriptionResource
    {
        $subscription = $subscriptions->cancelForBuyer($this->find($request, $subscription));
        Event::record('subscription.cancel_requested', $subscription, $this->instance($request), ['source' => 'instance'], $request->ip());

        return new SubscriptionResource($subscription->load(Subscription::LISTED));
    }

    /**
     * POST /v1/instances/me/subscriptions/{subscription}/resume
     */
    public function resume(Request $request, string $subscription, Subscriptions $subscriptions): SubscriptionResource
    {
        $subscription = $subscriptions->resumeForBuyer($this->find($request, $subscription));
        Event::record('subscription.resume_requested', $subscription, $this->instance($request), ['source' => 'instance'], $request->ip());

        return new SubscriptionResource($subscription->load(Subscription::LISTED));
    }

    /**
     * POST /v1/instances/me/billing/portal — a link to Stripe's customer portal. `return_url`
     * must be on the instance's registered host or its domain, as checkout return URLs must.
     */
    public function portal(BillingPortalRequest $request, Subscriptions $subscriptions): JsonResponse
    {
        $instance = $this->instance($request);

        if (! $instance->ownsUrl($request->input('return_url'))) {
            return response()->error($instance->hostname()
                ? "Return URLs must be on this instance's host ({$instance->hostname()}) or its domain."
                : 'This instance has no registered host. Register it again with its URL to manage billing.', 422);
        }

        return response()->json(['url' => $subscriptions->portalUrl($instance->licensingOrganization(), $request->input('return_url'))]);
    }

    protected function find(Request $request, string $id): Subscription
    {
        return Subscription::query()->where('organization_uuid', $this->instance($request)->licensingOrganizationUuid())->where('public_id', $id)->first()
            ?? throw new NotFoundHttpException('Subscription not found.');
    }

    protected function instance(Request $request): Instance
    {
        return $request->user();
    }
}
