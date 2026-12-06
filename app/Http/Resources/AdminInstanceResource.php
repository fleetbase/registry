<?php

namespace App\Http\Resources;

use App\Models\Account;
use App\Models\Event;
use App\Models\Install;
use App\Models\Instance;
use App\Models\LicenceActivation;
use App\Models\Organization;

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
            'kind' => $instance->kind,
            // The Fleetbase Cloud instance, which serves every cloud company.
            'is_platform' => $instance->isPlatform(),
            'console_version' => $instance->console_version,
            'api_version' => $instance->api_version,
            // A removed instance cannot sign in either: it reads as revoked.
            'status' => $instance->trashed() ? Instance::STATUS_REVOKED : $instance->status,
            'organization' => $this->whenLoaded('organization', fn () => static::organization($instance->organization)),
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
            'registered_by' => static::person($instance->relationLoaded('registeredBy') ? $instance->registeredBy : null),
            'installs' => collect($this->detail['installs'])->map(fn (Install $install) => [
                'id' => $install->uuid,
                'extension' => $install->extension ? (new ExtensionReferenceResource($install->extension))->resolve($request) : null,
                'release' => $install->release?->version,
                'status' => $install->status,
                // The cloud instance installs for the company it acts for; any other, for its own.
                'organization' => static::organization($install->organization),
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
                    'organization' => static::organization($activation->licence->organization),
                ] : null,
                'extension' => $activation->licence?->extension ? (new ExtensionReferenceResource($activation->licence->extension))->resolve($request) : null,
                'release' => $activation->release?->version,
                'activated_at' => $activation->activated_at,
            ])->values()->all(),
            // What happened and who did it; payloads and IP addresses stay out.
            'events' => collect($this->detail['events'])->map(fn (Event $event) => [
                'id' => $event->uuid,
                'kind' => $event->kind,
                'actor' => static::person($event->actor instanceof Account ? $event->actor : null),
                'created_at' => $event->created_at,
            ])->values()->all(),
        ];
    }

    /**
     * @return array{id: string, slug: string, name: string}|null
     */
    protected static function organization(?Organization $organization): ?array
    {
        return $organization ? ['id' => $organization->public_id, 'slug' => $organization->slug, 'name' => $organization->name] : null;
    }

    /**
     * @return array{id: string, name: string|null, username: string|null}|null
     */
    protected static function person(?Account $account): ?array
    {
        return $account ? ['id' => $account->public_id, 'name' => $account->name, 'username' => $account->username] : null;
    }
}
