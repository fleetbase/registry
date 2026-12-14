<?php

namespace App\Http\Resources;

use App\Models\Extension;

/**
 * A listing as Fleetbase staff see it in the admin console's list: whatever its status or
 * visibility, with its publisher, its latest published version and how many instances run it.
 */
class AdminExtensionResource extends FleetbaseResource
{
    public function toArray($request): array
    {
        /** @var Extension $extension */
        $extension = $this->resource;
        $suspension = $extension->status === Extension::STATUS_SUSPENDED ? ($extension->meta['suspension'] ?? null) : null;

        return [
            'id' => $extension->public_id,
            'slug' => $extension->slug,
            'name' => $extension->name,
            'status' => $extension->status,
            'visibility' => $extension->visibility ?? Extension::VISIBILITY_PUBLIC,
            'is_featured' => $extension->isFeatured(),
            'is_paid' => $extension->relationLoaded('price') ? $extension->isPaid() : null,
            'organization' => $this->whenLoaded('organization', fn () => AdminRefs::organization($extension->organization)),
            'latest_version' => $extension->relationLoaded('latestRelease') ? $extension->latestRelease?->version : null,
            'installs_count' => $this->whenCounted('installs', fn () => (int) $extension->installs_count),
            'licences_count' => $this->whenCounted('licences', fn () => (int) $extension->licences_count),
            // Why staff suspended the listing, while it is suspended.
            'suspension_reason' => is_array($suspension) ? ($suspension['reason'] ?? null) : null,
            'published_at' => $extension->published_at,
            'removed_at' => $extension->deleted_at,
            'created_at' => $extension->created_at,
        ];
    }
}
