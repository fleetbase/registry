<?php

namespace App\Http\Resources;

use App\Models\Account;
use App\Models\Event;
use App\Models\Extension;
use App\Models\Organization;

/**
 * The short references the admin console's resources embed. A person is `{id, name, username}`:
 * never an email address, which only the account's own page and an organization's member list
 * carry.
 */
class AdminRefs
{
    /**
     * @return array{id: string, slug: string, name: string}|null
     */
    public static function organization(?Organization $organization): ?array
    {
        return $organization ? ['id' => $organization->public_id, 'slug' => $organization->slug, 'name' => $organization->name] : null;
    }

    /**
     * @return array{id: string, name: string|null, username: string|null}|null
     */
    public static function person(?Account $account): ?array
    {
        return $account ? ['id' => $account->public_id, 'name' => $account->name, 'username' => $account->username] : null;
    }

    /**
     * @return array{id: string, slug: string, name: string}|null
     */
    public static function extension(?Extension $extension): ?array
    {
        return $extension ? ['id' => $extension->public_id, 'slug' => $extension->slug, 'name' => $extension->name] : null;
    }

    /**
     * What happened, who did it and when. Payloads and IP addresses stay out.
     *
     * @return array{id: string, kind: string, actor: array|null, created_at: mixed}
     */
    public static function event(Event $event): array
    {
        return [
            'id' => $event->uuid,
            'kind' => $event->kind,
            'actor' => static::person($event->actor instanceof Account ? $event->actor : null),
            'created_at' => $event->created_at,
        ];
    }

    /**
     * `d•••@e•••.com`: enough to recognise an address in a list without showing it.
     */
    public static function maskEmail(?string $email): ?string
    {
        if (! is_string($email) || ! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $dot = strrpos($domain, '.');
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1).'•••@'.mb_substr($domain, 0, 1).'•••'.$tld;
    }
}
