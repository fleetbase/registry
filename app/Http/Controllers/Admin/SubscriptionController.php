<?php

namespace App\Http\Controllers\Admin;

use App\Commerce\Subscriptions;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminSubscriptionResource;
use App\Models\Event;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Fleetbase staff's view of subscriptions: every one with its publisher, customer and state, and
 * cancelling one on a buyer's or publisher's behalf.
 */
class SubscriptionController extends Controller
{
    public const PER_PAGE = 25;

    /**
     * GET /v1/admin/subscriptions[?status=&publisher=&extension=&customer=&page=] — newest first.
     * `status` is `live` (the default: trialing, active, past due), `ending` (live and set to
     * cancel at period end), `ended`, `all`, or one of Stripe's statuses.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', 'string', Rule::in(['live', 'ending', 'ended', 'all', ...Subscription::LIVE, ...Subscription::ENDED])],
            'publisher' => ['nullable', 'string', 'max:191'],
            'extension' => ['nullable', 'string', 'max:191'],
            'customer' => ['nullable', 'string', 'max:191'],
        ]);
        $status = $request->input('status') ?: 'live';
        $named = fn (string $value) => fn (Builder $w) => $w->where('slug', $value)->orWhere('public_id', $value);

        $page = Subscription::query()
            ->when($status === 'live', fn (Builder $q) => $q->live())
            ->when($status === 'ending', fn (Builder $q) => $q->live()->where('cancel_at_period_end', true))
            ->when($status === 'ended', fn (Builder $q) => $q->whereIn('status', Subscription::ENDED))
            ->when(! in_array($status, ['live', 'ending', 'ended', 'all'], true), fn (Builder $q) => $q->where('status', $status))
            ->when($request->input('publisher'), fn (Builder $q, $publisher) => $q->whereHas('extension', fn (Builder $e) => $e->withTrashed()
                ->whereHas('organization', fn (Builder $o) => $o->withTrashed()->where($named($publisher)))))
            ->when($request->input('extension'), fn (Builder $q, $extension) => $q->whereHas('extension', fn (Builder $e) => $e->withTrashed()->where($named($extension))))
            ->when($request->input('customer'), fn (Builder $q, $customer) => $q->whereHas('organization', fn (Builder $o) => $o->withTrashed()->where($named($customer))))
            ->with($this->shown())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->input('per_page', self::PER_PAGE))));

        return response()->json([
            'data' => AdminSubscriptionResource::collection($page->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * POST /v1/admin/subscriptions/{id}/cancel — `{now?: bool, note?}`. Without `now` it stops
     * renewing and ends with the paid period; with it, it ends at once and its licence expires.
     * Nothing is refunded: refund the invoice from the purchases list when one is due. The buyer
     * cannot resume a subscription staff cancelled.
     */
    public function cancel(Request $request, Subscriptions $subscriptions, string $subscription): JsonResponse
    {
        $request->validate([
            'now' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $model = Subscription::query()->where('public_id', $subscription)->first() ?? throw new NotFoundHttpException('Subscription not found.');
        $model = $subscriptions->cancelForStaff($model, $request->boolean('now'));

        Event::record('subscription.cancelled_by_staff', $model, $request->user(), [
            'now' => $request->boolean('now'),
            'note' => $request->filled('note') ? trim((string) $request->input('note')) : null,
        ], $request->ip());

        return response()->json((new AdminSubscriptionResource($model->load($this->shown())))->resolve($request));
    }

    /**
     * The relations a subscription is shown with. Removed listings and organizations still show.
     *
     * @return array<string, \Closure>
     */
    protected function shown(): array
    {
        return [
            'organization' => fn ($q) => $q->withTrashed(),
            'extension' => fn ($q) => $q->withTrashed()->with(['organization' => fn ($o) => $o->withTrashed()]),
        ];
    }
}
