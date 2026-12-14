<?php

namespace App\Http\Resources;

use App\Actions\TransferExtension;
use App\Models\ExtensionTransfer;
use App\Models\Organization;
use App\Support\Http;

/**
 * A transfer of a listing between organizations, as both sides and staff see it. While it is
 * pending it also shows what accepting would do: the listing's package names with whether each
 * namespace comes along, and the trusted publishers the accepter may keep.
 */
class ExtensionTransferResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        /** @var ExtensionTransfer $transfer */
        $transfer = $this->resource;
        $extension = $transfer->relationLoaded('extension') ? $transfer->extension : null;
        $to = $transfer->relationLoaded('to') ? $transfer->to : null;
        $pending = $transfer->isPending() && ! $transfer->isDue();

        $organization = fn (?Organization $organization) => $organization ? [
            'id' => $organization->public_id,
            'slug' => $organization->slug,
            'name' => $organization->name,
        ] : null;

        return [
            'id' => $this->when(Http::isInternalRequest(), $transfer->id, $transfer->public_id),
            'status' => $transfer->isDue() ? ExtensionTransfer::STATUS_EXPIRED : $transfer->status,
            'extension' => $extension ? [
                'id' => $extension->public_id,
                'slug' => $extension->slug,
                'name' => $extension->name,
                'status' => $extension->status,
                'visibility' => $extension->visibility,
            ] : null,
            'from' => $organization($transfer->relationLoaded('from') ? $transfer->from : null),
            'to' => $organization($to),
            'offered_by' => $this->whenLoaded('offeredBy', fn () => $transfer->offeredBy ? ['name' => $transfer->offeredBy->name] : null),
            'decided_by' => $this->whenLoaded('decidedBy', fn () => $transfer->decidedBy ? ['name' => $transfer->decidedBy->name] : null),
            'by_staff' => (bool) $transfer->by_staff,
            'immediate' => (bool) $transfer->immediate,
            'keep_access' => (bool) $transfer->keep_access,
            'note' => $transfer->note,
            'packages' => $pending && $extension && $to ? app(TransferExtension::class)->packages($extension, $to) : [],
            'trusted_publishers' => $pending && $extension && $extension->relationLoaded('trustedPublishers')
                ? $extension->trustedPublishers->map(fn ($publisher) => ['repository' => $publisher->repository, 'workflow' => $publisher->workflow])->values()->all()
                : [],
            'outcome' => $transfer->status === ExtensionTransfer::STATUS_ACCEPTED ? [
                'guest_packages' => $transfer->meta['guest_packages'] ?? [],
                'previous_owner_access' => (bool) ($transfer->meta['previous_owner_access'] ?? false),
                'trusted_publishers' => $transfer->meta['trusted_publishers'] ?? 'none',
            ] : null,
            'expires_at' => $transfer->expires_at,
            'decided_at' => $transfer->decided_at,
            'created_at' => $transfer->created_at,
        ];
    }
}
