<?php

namespace App\Http\Resources;

use App\Models\Extension;
use App\Models\Instance;
use App\Models\Licence;
use App\Models\Membership;
use App\Models\Organization;

/**
 * An organization as Fleetbase staff see it in the admin console: what kind it is, its flags and
 * how much hangs off it; on its own page also its members, instances, extensions and the
 * licences it holds.
 *
 * Never the Stripe account id (`has_stripe_account` says whether there is one). Member email
 * addresses are only on the organization's own page (a detailed resource).
 */
class AdminOrganizationResource extends FleetbaseResource
{
    /** @var array{members: iterable<Membership>, instances: iterable, extensions: iterable<Extension>, licences: iterable<Licence>}|null */
    protected ?array $detail = null;

    /**
     * @param  iterable<Membership>  $members
     * @param  iterable<Instance>  $instances
     * @param  iterable<Extension>  $extensions
     * @param  iterable<Licence>  $licences
     */
    public static function detailed(Organization $organization, iterable $members, iterable $instances, iterable $extensions, iterable $licences): static
    {
        $resource = new static($organization);
        $resource->detail = ['members' => $members, 'instances' => $instances, 'extensions' => $extensions, 'licences' => $licences];

        return $resource;
    }

    public function toArray($request): array
    {
        /** @var Organization $organization */
        $organization = $this->resource;

        $data = [
            'id' => $organization->public_id,
            'slug' => $organization->slug,
            'name' => $organization->name,
            'is_personal' => (bool) $organization->is_personal,
            'is_staff' => (bool) $organization->is_staff,
            'is_verified' => $organization->verified_at !== null,
            // Created by an instance that registered itself; unclaimed while nobody is a member
            'self_registered' => ($organization->meta['auto_registered'] ?? false) === true,
            'unclaimed' => ($organization->meta['auto_registered'] ?? false) === true && $this->whenCounted('memberships', fn () => (int) $organization->memberships_count === 0, fn () => ! $organization->memberships()->exists()),
            'verified_at' => $organization->verified_at,
            'payout_status' => $organization->payout_status,
            'has_stripe_account' => $organization->hasStripeAccount(),
            'members_count' => $this->whenCounted('memberships', fn () => (int) $organization->memberships_count),
            'instances_count' => $this->whenCounted('instances', fn () => (int) $organization->instances_count),
            'extensions_count' => $this->whenCounted('extensions', fn () => (int) $organization->extensions_count),
            'licences_count' => $this->whenCounted('licences', fn () => (int) $organization->licences_count),
            'removed_at' => $organization->deleted_at,
            'created_at' => $organization->created_at,
        ];

        if ($this->detail === null) {
            return $data;
        }

        return $data + [
            'website' => $organization->website,
            'members' => collect($this->detail['members'])->map(fn (Membership $membership) => [
                'id' => $membership->account?->public_id,
                'name' => $membership->account?->name,
                'username' => $membership->account?->username,
                'email' => $membership->account?->email,
                'status' => $membership->account?->status,
                'role' => $membership->role,
                'joined_at' => $membership->created_at,
            ])->values()->all(),
            'instances' => AdminInstanceResource::collection(collect($this->detail['instances']))->resolve($request),
            'extensions' => collect($this->detail['extensions'])->map(fn (Extension $extension) => [
                'id' => $extension->public_id,
                'slug' => $extension->slug,
                'name' => $extension->name,
                'status' => $extension->status,
                'visibility' => $extension->visibility ?? Extension::VISIBILITY_PUBLIC,
                'latest_version' => $extension->relationLoaded('latestRelease') ? $extension->latestRelease?->version : null,
                'installs_count' => (int) ($extension->installs_count ?? 0),
            ])->values()->all(),
            'licences' => collect($this->detail['licences'])->map(fn (Licence $licence) => [
                'id' => $licence->public_id,
                'extension' => AdminRefs::extension($licence->extension),
                'kind' => $licence->kind,
                'status' => $licence->status,
                'seats_used' => (int) ($licence->active_activations_count ?? 0),
                'max_activations' => $licence->max_activations,
                'expires_at' => $licence->expires_at,
                'created_at' => $licence->created_at,
            ])->values()->all(),
        ];
    }
}
