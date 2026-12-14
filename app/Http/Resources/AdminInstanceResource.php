<?php

namespace App\Http\Resources;

use App\Models\Event;
use App\Models\Install;
use App\Models\Instance;
use App\Models\LicenceActivation;

/**
 * An instance as Fleetbase staff see it in the admin console: its organization, host, versions
 * and when it was last seen; on its own page also who registered it, the extensions installed on
 * it, the licence seats it holds and its history.
 *
 * Never the token or its hash. No email addresses: people are named by id, name and username.
 * `last_seen_ip` is only on the instance's own page (a detailed resource), never in the list.
 */
class AdminInstanceResource extends FleetbaseResource
{
    /** @var array{installs: iterable<Install>, activations: iterable<LicenceActivation>, events: iterable<Event>}|null */
    protected ?array $detail = null;

    /**
     * The instance with its installs, the seats it holds and its events.
     *
     * @param  iterable<Install>  $installs
     * @param  iterable<LicenceActivation>  $activations
     * @param  iterable<Event>  $events
     */
    public static function detailed(Instance $instance, iterable $installs, iterable $activations, iterable $events): static
    {
        $resource = new static($instance);
        $resource->detail = ['installs' => $installs, 'activations' => $activations, 'events' => $events];

        return $resource;
    }

    public function toArray($request): array
    {
        /** @var Instance $instance */
        $instance = $this->resource;

        $data = [
            'id' => $instance->public_id,
            'name' => $instance->name,
            'host' => $instance->host,
            // localhost, a `.test` name, a loopback address…: a developer's machine or a CI run, not an install
            'placeholder_host' => $instance->hasPlaceholderHost(),
            'kind' => $instance->kind,
            // The Fleetbase Cloud instance, which serves every cloud company.
            'is_platform' => $instance->isPlatform(),
            'console_version' => $instance->console_version,
            'api_version' => $instance->api_version,
            // A removed instance cannot sign in either: it reads as revoked.
            'status' => $instance->trashed() ? Instance::STATUS_REVOKED : $instance->status,
            // False for an instance that registered itself until its owner confirms from the emailed
            // link; `owner_status` is then `pending` (a link is out) or `none`. Never the address.
            'linked' => $instance->isLinked(),
            'owner_status' => match (true) {
                $instance->isLinked() => Instance::OWNER_CONFIRMED,
                isset($instance->owner_pending) => $instance->owner_pending ? Instance::OWNER_PENDING : Instance::OWNER_NONE,
                default => $instance->ownerStatus(),
            },
            'organization' => $this->whenLoaded('organization', fn () => AdminRefs::organization($instance->organization)),
            'installs_count' => $this->whenCounted('installs', fn () => (int) $instance->installs_count),
            'seats_count' => $this->whenCounted('activations', fn () => (int) $instance->activations_count),
            'last_seen_at' => $instance->last_seen_at,
            'created_at' => $instance->created_at,
        ];

        if ($this->detail === null) {
            return $data;
        }

        return $data + [
            'last_seen_ip' => $instance->meta['last_seen_ip'] ?? null,
            // A removed instance cannot be reinstated: it has to register again.
            'removed_at' => $instance->deleted_at,
            'registered_by' => AdminRefs::person($instance->relationLoaded('registeredBy') ? $instance->registeredBy : null),
            'installs' => collect($this->detail['installs'])->map(fn (Install $install) => [
                'id' => $install->uuid,
                'extension' => AdminRefs::extension($install->extension),
                'release' => $install->release?->version,
                'status' => $install->status,
                // The cloud instance installs for the company it acts for; any other, for its own.
                'organization' => AdminRefs::organization($install->organization),
                'error' => $install->error,
                'installed_at' => $install->installed_at,
                'created_at' => $install->created_at,
            ])->values()->all(),
            'activations' => collect($this->detail['activations'])->map(fn (LicenceActivation $activation) => [
                'id' => $activation->uuid,
                'licence' => $activation->licence ? [
                    'id' => $activation->licence->public_id,
                    'kind' => $activation->licence->kind,
                    'status' => $activation->licence->status,
                    'organization' => AdminRefs::organization($activation->licence->organization),
                ] : null,
                'extension' => AdminRefs::extension($activation->licence?->extension),
                'release' => $activation->release?->version,
                'activated_at' => $activation->activated_at,
            ])->values()->all(),
            // What happened and who did it; payloads and IP addresses stay out.
            'events' => collect($this->detail['events'])->map(fn (Event $event) => AdminRefs::event($event))->values()->all(),
        ];
    }
}
