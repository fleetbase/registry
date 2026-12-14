<?php

namespace App\Http\Controllers\Publisher;

use App\Actions\TransferExtension;
use App\Http\Resources\ExtensionTransferResource;
use App\Models\Extension;
use App\Models\ExtensionTransfer;
use App\Models\Membership;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Transfers of a listing to another organization (see `App\Actions\TransferExtension`).
 *
 * Publisher routes: an owner or admin of the listing's organization offers it and cancels the
 * offer; an owner or admin of the receiving organization accepts or declines. The same offer
 * and cancel under `/v1/admin/extensions/{slug}/transfer` are for registry staff on any
 * listing, who can also transfer directly (`immediate`, with a `reason`).
 */
class TransferController extends PublisherController
{
    public const MANAGING_ROLES = [Membership::ROLE_OWNER, Membership::ROLE_ADMIN];

    public function __construct(protected TransferExtension $transfers) {}

    /**
     * GET /v1/publisher/transfers[?status=pending|all] — offers to and from the organizations
     * the caller owns or administers, newest first. Each has `direction` (`incoming` or
     * `outgoing`) and what the caller may do (`can_accept`, `can_cancel`).
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', 'string', 'in:pending,all']]);
        $this->transfers->expireDue();
        $managed = $this->managedOrganizations($request);

        $transfers = ExtensionTransfer::query()
            ->with(TransferExtension::RELATIONS)
            ->where(fn (Builder $q) => $q->whereIn('from_organization_uuid', $managed)->orWhereIn('to_organization_uuid', $managed))
            ->when($request->input('status', 'pending') === 'pending', fn (Builder $q) => $q->pending())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json($transfers->map(fn (ExtensionTransfer $transfer) => $this->present($request, $transfer, $managed))->values()->all());
    }

    /**
     * GET /v1/publisher/transfers/{transfer} — one offer, for either side's owners and admins.
     */
    public function show(Request $request, string $transfer): JsonResponse
    {
        $this->transfers->expireDue();
        $managed = $this->managedOrganizations($request);

        return response()->json($this->present($request, $this->transfer($transfer, $managed), $managed));
    }

    /**
     * GET …/extensions/{slug}/transfers — `{pending, blockers, can_manage, history}`: the open
     * offer, why the listing cannot be transferred right now, whether the caller may offer it,
     * and its past changes of owner (newest first). Any publishing role reads this; staff under
     * `/v1/admin`.
     */
    public function forExtension(Request $request, string $slug): JsonResponse
    {
        $this->transfers->expireDue();
        $staff = $request->routeIs('v1.admin.*');
        $extension = $staff ? $this->anyExtension($slug) : $this->findExtension($request, $slug);
        $managed = $staff ? [] : $this->managedOrganizations($request);
        $manages = $staff || in_array($extension->organization_uuid, $managed, true);

        $rows = $extension->transfers()->with(TransferExtension::RELATIONS)->orderByDesc('created_at')->orderByDesc('id')->get();
        $present = fn (ExtensionTransfer $transfer) => $this->present($request, $transfer, $managed, $staff);
        $pending = $rows->first(fn (ExtensionTransfer $transfer) => $transfer->isPending());

        return response()->json([
            'pending' => $pending && $manages ? $present($pending) : null,
            'blockers' => $this->transfers->blockers($extension, $staff),
            'can_manage' => $manages,
            'history' => $rows->where('status', ExtensionTransfer::STATUS_ACCEPTED)->map($present)->values()->all(),
        ]);
    }

    /**
     * POST …/extensions/{slug}/transfer — `{organization, keep_access?, note?}`: offer the
     * listing to an organization (201). Staff may add `immediate: true` with a `reason` to
     * transfer without acceptance. 422 with the reasons when the listing or the organization
     * does not qualify; 409 while another offer is open.
     */
    public function store(Request $request, string $slug): JsonResponse
    {
        $staff = $request->routeIs('v1.admin.*');
        $extension = $staff ? $this->anyExtension($slug) : $this->managedExtension($request, $slug);

        $input = $request->validate([
            'organization' => ['required', 'string', 'max:191'],
            'keep_access' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            'immediate' => ['sometimes', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        if ($request->boolean('immediate') && blank($input['reason'] ?? null)) {
            throw ValidationException::withMessages(['reason' => 'Say why this extension is transferred without acceptance.']);
        }

        $organization = Organization::query()
            ->where(fn (Builder $q) => $q->where('slug', $input['organization'])->orWhere('public_id', $input['organization']))
            ->first() ?? throw ValidationException::withMessages(['organization' => "No organization {$input['organization']}."]);

        $options = ['keep_access' => $request->boolean('keep_access'), 'note' => $input['note'] ?? null];

        if ($request->boolean('immediate')) {
            if (! $staff) {
                throw new AccessDeniedHttpException('Only Fleetbase staff can transfer an extension without the receiving organization accepting it.');
            }

            $transfer = $this->transfers->transferNow($extension, $organization, $this->account($request), $input['reason'], $options);
        } else {
            $options['note'] ??= $staff ? ($input['reason'] ?? null) : null;
            $transfer = $this->transfers->offer($extension, $organization, $this->account($request), $options, $staff);
        }

        return response()->json($this->present($request, $transfer, $staff ? [] : $this->managedOrganizations($request), $staff), 201);
    }

    /**
     * DELETE …/extensions/{slug}/transfer — cancel the open offer.
     */
    public function destroy(Request $request, string $slug): JsonResponse
    {
        $staff = $request->routeIs('v1.admin.*');
        $extension = $staff ? $this->anyExtension($slug) : $this->managedExtension($request, $slug);
        $this->transfers->expireDue();

        $transfer = $extension->transfers()->pending()->first() ?? throw new NotFoundHttpException('This extension has no open transfer offer.');
        $transfer = $this->transfers->cancel($transfer, $this->account($request));

        return response()->json($this->present($request, $transfer, $staff ? [] : $this->managedOrganizations($request), $staff));
    }

    /**
     * POST /v1/publisher/transfers/{transfer}/accept — `{keep_trusted_publishers?}`: an owner or
     * admin of the receiving organization takes the listing. Trusted publishers are removed
     * unless `keep_trusted_publishers` is true; kept ones publish as the accepting account.
     */
    public function accept(Request $request, string $transfer): JsonResponse
    {
        $request->validate(['keep_trusted_publishers' => ['sometimes', 'boolean']]);
        $managed = $this->managedOrganizations($request);
        $model = $this->incoming($transfer, $managed);

        $model = $this->transfers->accept($model, $this->account($request), $request->boolean('keep_trusted_publishers'));

        return response()->json($this->present($request, $model, $managed));
    }

    /**
     * POST /v1/publisher/transfers/{transfer}/decline — optional `reason`.
     */
    public function decline(Request $request, string $transfer): JsonResponse
    {
        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $managed = $this->managedOrganizations($request);
        $model = $this->incoming($transfer, $managed);

        $model = $this->transfers->decline($model, $this->account($request), $request->input('reason'));

        return response()->json($this->present($request, $model, $managed));
    }

    /**
     * Organizations the caller owns or administers, honouring the token's organization pin.
     *
     * @return list<string> organization uuids
     */
    protected function managedOrganizations(Request $request): array
    {
        $account = $this->account($request);
        $pinned = $account->currentToken()?->organization_uuid;

        return Membership::query()
            ->where('account_uuid', $account->uuid)
            ->whereIn('role', self::MANAGING_ROLES)
            ->when($pinned, fn (Builder $q) => $q->where('organization_uuid', $pinned))
            ->pluck('organization_uuid')
            ->all();
    }

    /**
     * @param  list<string>  $managed
     */
    protected function present(Request $request, ExtensionTransfer $transfer, array $managed, bool $staff = false): array
    {
        $transfer->loadMissing(TransferExtension::RELATIONS);
        $open = $transfer->isPending() && ! $transfer->isDue();
        $receives = in_array($transfer->to_organization_uuid, $managed, true);
        $offers = in_array($transfer->from_organization_uuid, $managed, true);

        return (new ExtensionTransferResource($transfer))->resolve($request) + [
            'direction' => $receives ? 'incoming' : 'outgoing',
            'can_accept' => $open && $receives,
            'can_cancel' => $open && ($offers || $staff),
        ];
    }

    /**
     * A transfer either side of which the caller manages; others answer 404.
     *
     * @param  list<string>  $managed
     */
    protected function transfer(string $id, array $managed): ExtensionTransfer
    {
        $transfer = ExtensionTransfer::findById($id, TransferExtension::RELATIONS);

        if ($transfer === null || (! in_array($transfer->to_organization_uuid, $managed, true) && ! in_array($transfer->from_organization_uuid, $managed, true))) {
            throw new NotFoundHttpException('Transfer not found.');
        }

        return $transfer;
    }

    /**
     * A transfer offered to an organization the caller manages.
     *
     * @param  list<string>  $managed
     */
    protected function incoming(string $id, array $managed): ExtensionTransfer
    {
        $transfer = $this->transfer($id, $managed);

        if (! in_array($transfer->to_organization_uuid, $managed, true)) {
            throw new AccessDeniedHttpException('Only owners and admins of the receiving organization can answer this offer.');
        }

        return $transfer;
    }

    protected function managedExtension(Request $request, string $slug): Extension
    {
        $extension = $this->findExtension($request, $slug);

        if (! in_array($this->account($request)->roleIn($extension->organization_uuid), self::MANAGING_ROLES, true)) {
            throw new AccessDeniedHttpException('Only organization owners and admins can transfer this extension.');
        }

        return $extension;
    }

    protected function anyExtension(string $slug): Extension
    {
        return Extension::query()
            ->where(fn (Builder $q) => $q->where('slug', $slug)->orWhere('public_id', $slug))
            ->first() ?? throw new NotFoundHttpException('Extension not found.');
    }
}
