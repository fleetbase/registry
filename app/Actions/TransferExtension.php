<?php

namespace App\Actions;

use App\Access\Grants;
use App\Mail\ExtensionTransferMail;
use App\Models\Account;
use App\Models\Checkout;
use App\Models\Event;
use App\Models\Extension;
use App\Models\ExtensionPackage;
use App\Models\ExtensionTransfer;
use App\Models\Licence;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\Purchase;
use App\Models\Subscription;
use App\Models\Token;
use App\Releases\PackageNamespaces;
use App\Support\CatalogCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Moves a listing, with its releases, from one organization to another.
 *
 * Two steps: an owner or admin of the owning organization (or staff) offers the listing to
 * another organization; an owner or admin of that organization accepts or declines. An offer
 * expires after `registry.transfers.offer_days`; a listing has one open offer at a time. Staff
 * can also transfer directly, with a reason and without acceptance. Every rule is checked when
 * the offer is made and again when it is accepted.
 *
 * What cannot be transferred:
 *   - a suspended listing, except by staff;
 *   - a listing with a paid price, a sale (purchase, paid licence or subscription) or a checkout in progress:
 *     payouts, refunds and the finance report follow the listing's owner, so its sales would
 *     move with it;
 *   - a listing whose package names are reserved (`@fleetbase/*`, `fleetbase/*`), unless the
 *     receiving organization is a staff organization.
 *
 * What happens when it completes:
 *   - `extensions.organization_uuid` changes. The slug, public id, package names, releases and
 *     every other organization's licences stay, so installs keep working.
 *   - Package namespaces: a namespace comes with the listing only when the new owner could
 *     claim it itself (`PackageNamespaces`). Otherwise the listing is a guest in it
 *     (`meta.guest_packages`) and the previous owner keeps the namespace.
 *   - The new owner's access grant, if it has one, becomes its own licence with the seats its
 *     instances hold; an owner needs no grant.
 *   - The previous owner keeps no access, unless the offer said so (`keep_access`): then it
 *     receives a grant.
 *   - Trusted publishers are removed, or kept and handed to the accepting account when it asks
 *     (releases publish as the account that holds them). Publish tokens they issued are revoked.
 *   - The next public release goes to human review (`meta.review_after_transfer`).
 */
class TransferExtension
{
    public const DEFAULT_OFFER_DAYS = 14;

    public const RELATIONS = ['extension.packages', 'extension.trustedPublishers', 'from', 'to', 'offeredBy', 'decidedBy'];

    public function __construct(protected PackageNamespaces $namespaces, protected Grants $grants) {}

    /**
     * Why the listing cannot change owner right now, whoever receives it.
     *
     * @return list<string>
     */
    public function blockers(Extension $extension, bool $staff = false): array
    {
        $extension->loadMissing('price');
        $reasons = [];

        if ($extension->status === Extension::STATUS_SUSPENDED && ! $staff) {
            $reasons[] = "{$extension->name} is suspended; only Fleetbase staff can transfer it.";
        }

        if ($extension->price !== null && ! $extension->price->isFree()) {
            $reasons[] = "{$extension->name} is a paid listing; paid listings cannot be transferred yet.";
        } elseif (Purchase::withTrashed()->where('extension_uuid', $extension->uuid)->exists()
            || Licence::withTrashed()->where('extension_uuid', $extension->uuid)->where('kind', Licence::KIND_PAID)->exists()
            || Subscription::query()->where('extension_uuid', $extension->uuid)->exists()) {
            $reasons[] = "{$extension->name} has been sold; listings with sales cannot be transferred yet.";
        }

        $checkingOut = Checkout::query()
            ->where('extension_uuid', $extension->uuid)
            ->where('status', Checkout::STATUS_OPEN)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists();
        if ($checkingOut) {
            $reasons[] = "A checkout for {$extension->name} is in progress; try again when it has finished.";
        }

        return $reasons;
    }

    /**
     * Why the listing cannot go to this organization.
     *
     * @return list<string>
     */
    public function receiverProblems(Extension $extension, Organization $to): array
    {
        if ($to->uuid === $extension->organization_uuid) {
            return ["{$to->name} already owns {$extension->name}."];
        }

        $reasons = [];
        foreach ($extension->packages()->get() as $package) {
            if (ExtensionPackage::isReservedNamespace(ExtensionPackage::namespaceOf($package->kind, $package->name)) && ! $to->isStaff()) {
                $reasons[] = "The package name {$package->name} is reserved for Fleetbase, so {$extension->name} can only belong to a Fleetbase organization.";
            }
        }

        return $reasons;
    }

    /**
     * Each package of the listing, and whether its namespace would come with it to the
     * organization (`namespace_moves`; true for an unscoped name).
     *
     * @return list<array{kind: string, name: string, namespace: ?string, namespace_moves: bool}>
     */
    public function packages(Extension $extension, Organization $to): array
    {
        return $extension->packages()->orderBy('kind')->get()->map(function (ExtensionPackage $package) use ($extension, $to) {
            $namespace = ExtensionPackage::namespaceOf($package->kind, $package->name);

            return [
                'kind' => $package->kind,
                'name' => $package->name,
                'namespace' => $namespace === null ? null : ($package->kind === ExtensionPackage::KIND_NPM ? '@'.$namespace : $namespace),
                'namespace_moves' => $namespace === null || $this->namespaces->errors($to, $package->kind, $package->name, $extension) === [],
            ];
        })->values()->all();
    }

    /**
     * Offer the listing to an organization.
     *
     * @param  array{keep_access?: bool, note?: ?string}  $options
     *
     * @throws ValidationException|ConflictHttpException
     */
    public function offer(Extension $extension, Organization $to, ?Account $actor, array $options = [], bool $staff = false): ExtensionTransfer
    {
        $this->expireDue();
        $this->assertTransferable($extension, $to, $staff);

        $transfer = DB::transaction(function () use ($extension, $to, $actor, $options, $staff) {
            if (ExtensionTransfer::query()->pending()->where('extension_uuid', $extension->uuid)->lockForUpdate()->exists()) {
                throw new ConflictHttpException("{$extension->name} already has an open transfer offer; cancel it first.");
            }

            return ExtensionTransfer::create([
                'extension_uuid' => $extension->uuid,
                'from_organization_uuid' => $extension->organization_uuid,
                'to_organization_uuid' => $to->uuid,
                'offered_by_account_uuid' => $actor?->uuid,
                'status' => ExtensionTransfer::STATUS_PENDING,
                'by_staff' => $staff,
                'keep_access' => (bool) ($options['keep_access'] ?? false),
                'note' => $options['note'] ?? null,
                'expires_at' => now()->addDays(max(1, (int) config('registry.transfers.offer_days', self::DEFAULT_OFFER_DAYS))),
            ]);
        });

        Event::record('extension.transfer_offered', $extension, $actor, $this->eventPayload($transfer) + ['keep_access' => $transfer->keep_access]);
        $this->notify($transfer, ExtensionTransferMail::OFFERED, [$to]);

        return $this->present($transfer);
    }

    /**
     * Staff: move the listing now, without the receiving organization's acceptance. Trusted
     * publishers are removed (there is no accepting account to hold them).
     *
     * @param  array{keep_access?: bool}  $options
     *
     * @throws ValidationException
     */
    public function transferNow(Extension $extension, Organization $to, Account $staff, string $reason, array $options = []): ExtensionTransfer
    {
        $this->expireDue();
        $this->assertTransferable($extension, $to, true);

        $transfer = DB::transaction(function () use ($extension, $to, $staff, $reason, $options) {
            // A direct transfer replaces whatever offer was open.
            ExtensionTransfer::query()->pending()->where('extension_uuid', $extension->uuid)
                ->update(['status' => ExtensionTransfer::STATUS_CANCELLED, 'decided_by_account_uuid' => $staff->uuid, 'decided_at' => now(), 'updated_at' => now()]);

            $transfer = ExtensionTransfer::create([
                'extension_uuid' => $extension->uuid,
                'from_organization_uuid' => $extension->organization_uuid,
                'to_organization_uuid' => $to->uuid,
                'offered_by_account_uuid' => $staff->uuid,
                'status' => ExtensionTransfer::STATUS_PENDING,
                'by_staff' => true,
                'immediate' => true,
                'keep_access' => (bool) ($options['keep_access'] ?? false),
                'note' => $reason,
            ]);

            return $this->complete($transfer, $extension, $staff, keepTrustedPublishers: false);
        });

        return $this->completed($transfer, $staff);
    }

    /**
     * Accept an offer: the listing moves to the receiving organization.
     *
     * @throws ValidationException|ConflictHttpException
     */
    public function accept(ExtensionTransfer $transfer, Account $actor, bool $keepTrustedPublishers = false): ExtensionTransfer
    {
        $this->expireDue();
        $transfer->refresh();
        $this->assertOpen($transfer);

        $extension = $transfer->extension;
        if ($extension === null || $extension->organization_uuid !== $transfer->from_organization_uuid) {
            // The listing was deleted or already changed owner another way.
            $this->close($transfer, ExtensionTransfer::STATUS_CANCELLED, null);

            throw new ConflictHttpException('This offer is no longer open: the listing no longer belongs to the organization that offered it.');
        }

        $this->assertTransferable($extension, $transfer->to()->firstOrFail(), $transfer->by_staff);

        $transfer = DB::transaction(function () use ($transfer, $actor, $keepTrustedPublishers) {
            $locked = ExtensionTransfer::query()->lockForUpdate()->findOrFail($transfer->uuid);
            $this->assertOpen($locked);

            return $this->complete($locked, Extension::query()->lockForUpdate()->findOrFail($locked->extension_uuid), $actor, $keepTrustedPublishers);
        });

        return $this->completed($transfer, $actor);
    }

    /**
     * @throws ConflictHttpException
     */
    public function decline(ExtensionTransfer $transfer, ?Account $actor, ?string $reason = null): ExtensionTransfer
    {
        $this->expireDue();
        $transfer->refresh();
        $this->assertOpen($transfer);

        $this->close($transfer, ExtensionTransfer::STATUS_DECLINED, $actor, array_filter(['declined_reason' => $reason]));
        Event::record('extension.transfer_declined', $transfer->extension, $actor, $this->eventPayload($transfer) + array_filter(['reason' => $reason]));

        return $this->present($transfer);
    }

    /**
     * @throws ConflictHttpException
     */
    public function cancel(ExtensionTransfer $transfer, ?Account $actor): ExtensionTransfer
    {
        $this->expireDue();
        $transfer->refresh();
        $this->assertOpen($transfer);

        $this->close($transfer, ExtensionTransfer::STATUS_CANCELLED, $actor);
        Event::record('extension.transfer_cancelled', $transfer->extension, $actor, $this->eventPayload($transfer));

        return $this->present($transfer);
    }

    /**
     * Mark offers whose time ran out as expired. Runs before every read and action on
     * transfers, so no scheduler is needed.
     */
    public function expireDue(): int
    {
        $due = ExtensionTransfer::query()->pending()->whereNotNull('expires_at')->where('expires_at', '<=', now())->get();

        foreach ($due as $transfer) {
            $this->close($transfer, ExtensionTransfer::STATUS_EXPIRED, null);
            Event::record('extension.transfer_expired', $transfer->extension, null, $this->eventPayload($transfer));
        }

        return $due->count();
    }

    public function present(ExtensionTransfer $transfer): ExtensionTransfer
    {
        return $transfer->refresh()->load(self::RELATIONS);
    }

    /**
     * @throws ValidationException
     */
    protected function assertTransferable(Extension $extension, Organization $to, bool $staff): void
    {
        $errors = array_filter([
            'extension' => $this->blockers($extension, $staff),
            'organization' => $this->receiverProblems($extension, $to),
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @throws ConflictHttpException
     */
    protected function assertOpen(ExtensionTransfer $transfer): void
    {
        if (! $transfer->isPending() || $transfer->isDue()) {
            throw new ConflictHttpException("This offer is no longer open: it is {$transfer->status}.");
        }
    }

    protected function close(ExtensionTransfer $transfer, string $status, ?Account $actor, array $meta = []): void
    {
        $transfer->forceFill([
            'status' => $status,
            'decided_by_account_uuid' => $actor?->uuid,
            'decided_at' => now(),
            'meta' => array_merge((array) $transfer->meta, $meta) ?: null,
        ])->save();
    }

    /**
     * Change the owner and everything that follows from it. Runs inside a transaction.
     */
    protected function complete(ExtensionTransfer $transfer, Extension $extension, ?Account $actor, bool $keepTrustedPublishers): ExtensionTransfer
    {
        $from = Organization::withTrashed()->findOrFail($transfer->from_organization_uuid);
        $to = Organization::query()->findOrFail($transfer->to_organization_uuid);

        $guests = $this->moveNamespaces($extension, $from, $to);

        $meta = (array) $extension->meta;
        unset($meta['guest_packages']);
        if ($guests !== []) {
            $meta['guest_packages'] = $guests;
        }
        $meta['review_after_transfer'] = true;
        $extension->forceFill(['organization_uuid' => $to->uuid, 'meta' => $meta])->save();

        $licence = $this->ownerLicence($extension, $to, $transfer);

        $kept = false;
        if ($transfer->keep_access && ! $from->trashed()) {
            try {
                $this->grants->grant($extension, $from, ['note' => "Kept access when {$extension->name} was transferred to {$to->name}."], $actor);
                $kept = true;
            } catch (ConflictHttpException) {
                $kept = true; // it already holds a grant
            }
        }

        $publishers = $extension->trustedPublishers()->get();
        Token::query()->active()->where('extension_uuid', $extension->uuid)->update(['revoked_at' => now()]);
        $keepTrustedPublishers = $keepTrustedPublishers && $actor !== null && $publishers->isNotEmpty();
        if ($keepTrustedPublishers) {
            $extension->trustedPublishers()->update(['created_by_account_uuid' => $actor->uuid, 'updated_at' => now()]);
        } else {
            $extension->trustedPublishers()->delete();
        }

        $transfer->forceFill([
            'status' => ExtensionTransfer::STATUS_ACCEPTED,
            'decided_by_account_uuid' => $actor?->uuid,
            'decided_at' => now(),
            'meta' => array_merge((array) $transfer->meta, [
                'guest_packages' => $guests,
                'owner_licence' => $licence,
                'previous_owner_access' => $kept,
                'trusted_publishers' => $publishers->isEmpty() ? 'none' : ($keepTrustedPublishers ? 'kept' : 'removed'),
                'trusted_publisher_repositories' => $publishers->pluck('repository')->unique()->values()->all(),
            ]),
        ])->save();

        return $transfer;
    }

    /**
     * After the transaction: the audit event, the catalog cache and the emails.
     */
    protected function completed(ExtensionTransfer $transfer, ?Account $actor): ExtensionTransfer
    {
        $transfer = $this->present($transfer);

        Event::record('extension.transferred', $transfer->extension, $actor, $this->eventPayload($transfer) + [
            'immediate' => $transfer->immediate,
            'guest_packages' => $transfer->meta['guest_packages'] ?? [],
            'owner_licence' => $transfer->meta['owner_licence'] ?? null,
            'previous_owner_access' => $transfer->meta['previous_owner_access'] ?? false,
            'trusted_publishers' => $transfer->meta['trusted_publishers'] ?? 'none',
        ] + array_filter(['reason' => $transfer->immediate ? $transfer->note : null]));

        CatalogCache::flush();
        $this->notify($transfer, ExtensionTransferMail::COMPLETED, array_filter([$transfer->from, $transfer->to]));

        return $transfer;
    }

    /**
     * Decide, per package kind, whether the namespace comes with the listing. Returns the kinds
     * that stay guests. A namespace the previous owner held through this listing alone, and
     * that does not move, is written to its granted namespaces so it keeps it.
     *
     * @return list<string>
     */
    protected function moveNamespaces(Extension $extension, Organization $from, Organization $to): array
    {
        $wereGuests = $extension->guestPackageKinds();
        $guests = [];

        foreach ($extension->packages()->get() as $package) {
            $namespace = ExtensionPackage::namespaceOf($package->kind, $package->name);
            if ($namespace === null || $this->namespaces->errors($to, $package->kind, $package->name, $extension) === []) {
                continue;
            }

            $guests[] = $package->kind;

            $granted = array_map('strtolower', (array) data_get($from->meta, 'namespaces', []));
            $keeps = in_array($package->kind, $wereGuests, true)
                || $from->isStaff()
                || $namespace === strtolower((string) $from->slug)
                || in_array($namespace, $granted, true)
                || $this->namespaces->publishesUnder($from, $package->kind, $namespace, $extension);

            if (! $keeps) {
                $from->forceFill(['meta' => array_merge((array) $from->meta, ['namespaces' => [...$granted, $namespace]])])->save();
            }
        }

        return array_values(array_unique($guests));
    }

    /**
     * The new owner's own licence. Its active grant becomes one (unlimited, every instance, no
     * expiry) and keeps its seats. Without a grant, a licence is created only when a revoked
     * one would otherwise refuse the owner's installs (`ActivateLicence::freeLicence`).
     *
     * @return string|null `converted`, `created` or null
     */
    protected function ownerLicence(Extension $extension, Organization $to, ExtensionTransfer $transfer): ?string
    {
        $licences = Licence::query()->where('extension_uuid', $extension->uuid)->where('organization_uuid', $to->uuid);

        $grant = (clone $licences)->where('kind', Licence::KIND_GRANT)->where('status', Licence::STATUS_ACTIVE)->first();
        if ($grant !== null) {
            $grant->forceFill([
                'kind' => Licence::KIND_FREE,
                'max_activations' => null,
                'instance_uuids' => null,
                'expires_at' => null,
                'meta' => array_merge((array) $grant->meta, ['converted_from' => Licence::KIND_GRANT, 'transfer' => $transfer->public_id]),
            ])->save();

            return 'converted';
        }

        if ((clone $licences)->active()->exists() || ! (clone $licences)->where('status', Licence::STATUS_REVOKED)->exists()) {
            return null;
        }

        Licence::create([
            'extension_uuid' => $extension->uuid,
            'organization_uuid' => $to->uuid,
            'kind' => Licence::KIND_FREE,
            'max_activations' => null,
            'status' => Licence::STATUS_ACTIVE,
            'meta' => ['transfer' => $transfer->public_id],
        ]);

        return 'created';
    }

    /**
     * @return array{transfer: string, from: ?string, to: ?string, by_staff: bool}
     */
    protected function eventPayload(ExtensionTransfer $transfer): array
    {
        $transfer->loadMissing(['from' => fn ($q) => $q->withTrashed(), 'to' => fn ($q) => $q->withTrashed()]);

        return [
            'transfer' => $transfer->public_id,
            'from' => $transfer->from?->public_id,
            'to' => $transfer->to?->public_id,
            'by_staff' => (bool) $transfer->by_staff,
        ];
    }

    /**
     * Email the owners and admins of the organizations. Never fails the request.
     *
     * @param  array<int, Organization>  $organizations
     */
    protected function notify(ExtensionTransfer $transfer, string $event, array $organizations): void
    {
        try {
            foreach ($organizations as $organization) {
                foreach ($this->managers($organization) as $account) {
                    Mail::to($account)->queue(new ExtensionTransferMail($transfer, $event, $organization, $account->name));
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Active owners and admins of the organization.
     *
     * @return Collection<int, Account>
     */
    protected function managers(Organization $organization): Collection
    {
        return Account::query()
            ->whereIn('uuid', Membership::query()
                ->where('organization_uuid', $organization->uuid)
                ->whereIn('role', [Membership::ROLE_OWNER, Membership::ROLE_ADMIN])
                ->select('account_uuid'))
            ->get()
            ->filter(fn (Account $account) => $account->isActive() && filled($account->email))
            ->values();
    }
}
