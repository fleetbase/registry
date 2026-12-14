<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\CreateTokenRequest;
use App\Http\Resources\TokenResource;
use App\Models\Account;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Token;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokenController extends Controller
{
    /**
     * GET /v1/account/tokens — the caller's tokens, newest first, masked. Website session
     * tokens (`flbs_`) are not listed; they end with their session.
     */
    public function index(Request $request)
    {
        /** @var Account $account */
        $account = $request->user();

        $tokens = $account->tokens()
            ->with('organization')
            ->whereNull('revoked_at')
            ->whereNotIn('prefix', [Token::PREFIX_SESSION, Token::PREFIX_TRUSTED])
            ->orderByDesc('created_at')
            ->get();

        return TokenResource::collection($tokens);
    }

    /**
     * POST /v1/account/tokens — creates a token; the plaintext is only returned here.
     *
     * From the website session any scope can be asked for. From a personal token the new token
     * is never more than its creator: only scopes the creator holds (`*` only from `*`), the
     * creator's organization when it is pinned to one, and no later expiry than the creator's.
     * The new token records its creator, and revoking the creator revokes it.
     */
    public function store(CreateTokenRequest $request): JsonResponse
    {
        /** @var Account $account */
        $account = $request->user();

        $caller = $this->callingPersonalToken($account);
        $scopes = $request->input('scopes');

        if ($caller instanceof Token && ($missing = $caller->scopesItCannotGrant($scopes)) !== []) {
            return response()->error('This token cannot create a token with '.implode(', ', array_map(fn ($scope) => "'{$scope}'", $missing)).': a token can only pass on scopes it holds. Create it on the website instead.', 403);
        }

        $organizationUuid = null;
        if ($request->filled('organization')) {
            $organization = $account->organizations()
                ->where(fn ($q) => $q->where('organizations.public_id', $request->input('organization'))->orWhere('organizations.slug', $request->input('organization')))
                ->first();

            if (! $organization instanceof Organization) {
                return response()->error('You are not a member of that organization.', 422);
            }

            $organizationUuid = $organization->uuid;
        }

        $expiresAt = now()->addDays((int) ($request->input('expires_in_days') ?: Token::MAX_LIFETIME_DAYS));
        $attributes = [];

        if ($caller instanceof Token) {
            if ($caller->organization_uuid !== null) {
                if ($organizationUuid !== null && $organizationUuid !== $caller->organization_uuid) {
                    return response()->error('This token acts for one organization, so the tokens it creates act for that organization too.', 403);
                }
                $organizationUuid = $caller->organization_uuid;
            }

            if ($caller->expires_at !== null && $caller->expires_at->lessThan($expiresAt)) {
                $expiresAt = $caller->expires_at->copy();
            }

            $attributes['parent_uuid'] = $caller->uuid;
        }

        $token = Token::issue($account, $request->input('name'), $scopes, $expiresAt, $organizationUuid, Token::PREFIX_PERSONAL, $attributes);

        $token->load('organization');
        Event::record('token.created', $token, $account, ['scopes' => $token->scopes], $request->ip());

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->expires_at,
            'token_details' => (new TokenResource($token))->resolve($request),
        ], 201);
    }

    /**
     * DELETE /v1/account/tokens/{token} — revokes one of the caller's tokens.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        /** @var Account $account */
        $account = $request->user();

        $token = $account->tokens()
            ->whereNotIn('prefix', [Token::PREFIX_SESSION, Token::PREFIX_TRUSTED])
            ->where(fn ($q) => $q->where('public_id', $id)->orWhere('uuid', $id))
            ->first();

        if (! $token) {
            return response()->error('Token not found.', 404);
        }

        // A narrow token may revoke itself and the tokens it created, not the account's others.
        $caller = $this->callingPersonalToken($account);
        if ($caller instanceof Token && ! $caller->can(Token::SCOPE_ALL) && $token->uuid !== $caller->uuid && ! $token->descendsFrom($caller)) {
            return response()->error("This token can only revoke itself and the tokens it created. Revoke others on the website or with a token that has every scope ('*').", 403);
        }

        $token->revoke();
        Event::record('token.revoked', $token, $account, [], $request->ip());

        return response()->json(['revoked' => true, 'id' => $token->public_id]);
    }

    /**
     * The personal token making the request, or null for the website session.
     */
    protected function callingPersonalToken(Account $account): ?Token
    {
        $token = $account->currentToken();

        return $token instanceof Token && $token->prefix !== Token::PREFIX_SESSION ? $token : null;
    }
}
