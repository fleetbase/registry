<?php

namespace App\Http\Resources;

use App\Models\Account;
use App\Models\Event;
use App\Models\Membership;
use App\Models\Token;

/**
 * An account as Fleetbase staff see it in the admin console. In a list the email address is
 * masked; the account's own page (a detailed resource) carries it in full, with the account's
 * organizations, its tokens (masked: prefix and last four) and its history.
 *
 * Never the password, a token or its hash, or a verification code.
 */
class AdminAccountResource extends FleetbaseResource
{
    /** @var array{memberships: iterable<Membership>, tokens: iterable<Token>, events: iterable<Event>}|null */
    protected ?array $detail = null;

    /**
     * @param  iterable<Membership>  $memberships
     * @param  iterable<Token>  $tokens
     * @param  iterable<Event>  $events
     */
    public static function detailed(Account $account, iterable $memberships, iterable $tokens, iterable $events): static
    {
        $resource = new static($account);
        $resource->detail = ['memberships' => $memberships, 'tokens' => $tokens, 'events' => $events];

        return $resource;
    }

    /**
     * `removed` for a deleted account, else its status.
     */
    public static function status(Account $account): string
    {
        return $account->trashed() ? 'removed' : (string) $account->status;
    }

    public function toArray($request): array
    {
        /** @var Account $account */
        $account = $this->resource;

        $data = [
            'id' => $account->public_id,
            'name' => $account->name,
            'username' => $account->username,
            'email' => $this->detail === null ? AdminRefs::maskEmail($account->email) : $account->email,
            'email_verified' => $account->hasVerifiedEmail(),
            'status' => static::status($account),
            'is_staff' => (bool) ($account->is_staff ?? false),
            'organizations_count' => $this->whenCounted('memberships', fn () => (int) $account->memberships_count),
            'last_login_at' => $account->last_login_at,
            'created_at' => $account->created_at,
        ];

        if ($this->detail === null) {
            return $data;
        }

        $suspension = $account->status === Account::STATUS_SUSPENDED ? ($account->meta['suspension'] ?? null) : null;

        return $data + [
            'email_verified_at' => $account->email_verified_at,
            'github_login' => $account->github_login,
            'timezone' => $account->timezone,
            'last_login_ip' => $account->last_login_ip,
            'removed_at' => $account->deleted_at,
            // Why staff suspended the account, when it is suspended.
            'suspension' => is_array($suspension) ? [
                'reason' => $suspension['reason'] ?? null,
                'by' => $suspension['by'] ?? null,
                'at' => $suspension['at'] ?? null,
            ] : null,
            'organizations' => collect($this->detail['memberships'])->map(fn (Membership $membership) => [
                'id' => $membership->organization?->public_id,
                'slug' => $membership->organization?->slug,
                'name' => $membership->organization?->name,
                'is_personal' => (bool) $membership->organization?->is_personal,
                'is_staff' => (bool) $membership->organization?->is_staff,
                'role' => $membership->role,
                'joined_at' => $membership->created_at,
            ])->values()->all(),
            'tokens' => collect($this->detail['tokens'])->map(fn (Token $token) => [
                'id' => $token->public_id,
                'name' => $token->name,
                'masked' => $token->masked,
                'kind' => match ($token->prefix) {
                    Token::PREFIX_SESSION => 'session',
                    Token::PREFIX_TRUSTED => 'trusted',
                    default => 'personal',
                },
                'scopes' => $token->scopes ?? [],
                'organization' => AdminRefs::organization($token->relationLoaded('organization') ? $token->organization : null),
                'status' => $token->isRevoked() ? 'revoked' : ($token->isExpired() ? 'expired' : 'active'),
                'expires_at' => $token->expires_at,
                'last_used_at' => $token->last_used_at,
                'last_used_ip' => $token->last_used_ip,
                'revoked_at' => $token->revoked_at,
                'created_at' => $token->created_at,
            ])->values()->all(),
            'events' => collect($this->detail['events'])->map(fn (Event $event) => AdminRefs::event($event))->values()->all(),
        ];
    }
}
