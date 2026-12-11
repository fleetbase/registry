<?php

namespace App\Http\Controllers\Instance;

use App\Actions\RegisterAccount;
use App\Auth\SessionGuard;
use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Instances\ClaimUnavailable;
use App\Instances\OwnerClaims;
use App\Models\Account;
use App\Models\InstanceClaim;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * The link emailed to the address an instance named as its owner (`OwnerClaims`). Holding the
 * link is the proof of reading that mailbox, so these routes take no other credential, except
 * that an address which already has an account must be signed in as it to confirm.
 *
 * - no account for the address: `account` creates it (verified, with the password given), makes
 *   it the owner of the instance's organization and signs it in on the website;
 * - an account for the address: `confirm`, signed in as that account;
 * - either way: `decline` ("this wasn't me") ends the link and stops this instance writing to
 *   the address again.
 */
class InstanceClaimController extends Controller
{
    /**
     * GET /v1/instance-claims/{token} — what the link is for. Always 200: `state` is `open` or
     * `unavailable` (used, expired, replaced, or the instance is gone or already has an owner).
     */
    public function show(Request $request, string $token): JsonResponse
    {
        $claim = $this->open($token);
        if ($claim === null) {
            return response()->json(['state' => 'unavailable']);
        }

        /** @var Account|null $viewer */
        $viewer = Auth::guard('web')->user();
        $account = Account::withTrashed()->where('email', $claim->email)->first();

        return response()->json([
            'state' => 'open',
            'instance' => ['name' => $claim->instance->name, 'host' => $claim->instance->hostname()],
            'email' => $claim->email,
            'name' => $claim->name,
            'has_account' => $account !== null,
            'signed_in' => $viewer !== null,
            'signed_in_as_owner' => $viewer !== null && $account !== null && $viewer->is($account),
            'expires_at' => $claim->expires_at,
        ]);
    }

    /**
     * POST /v1/instance-claims/{token}/account — `name` and `password` (the sign-up rule).
     * Creates the account for the link's address (its email is verified: the link proved it),
     * makes it the owner of the instance's organization, links the instance and signs the
     * account in on the website. 409 `account_exists` when the address already has an account.
     */
    public function account(Request $request, string $token, RegisterAccount $registerAccount, OwnerClaims $claims): JsonResponse
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers(), 'max:128'],
        ]);

        $claim = $this->open($token);
        if ($claim === null) {
            return $this->unavailable();
        }

        if (Account::withTrashed()->where('email', $claim->email)->exists()) {
            return response()->error('This address already has a registry account. Sign in to confirm.', 409, ['code' => 'account_exists']);
        }

        try {
            [$account, $instance] = DB::transaction(function () use ($claim, $input, $registerAccount, $claims, $request) {
                $account = $registerAccount([
                    'name' => $input['name'],
                    'email' => $claim->email,
                    'password' => $input['password'],
                    'email_verified' => true,
                ], $request->ip());

                return [$account, $claims->confirm($claim, $account, $request->ip())];
            });
        } catch (ClaimUnavailable) {
            return $this->unavailable();
        } catch (UniqueConstraintViolationException) {
            return response()->error('This address already has a registry account. Sign in to confirm.', 409, ['code' => 'account_exists']);
        }

        if ($request->hasSession()) {
            SessionGuard::signIn($request, $account, 'instance_link');
        }

        return response()->json([
            'account' => (new AccountResource($account->load('organizations')))->resolve($request),
            'organization' => ['slug' => $instance->organization->slug, 'name' => $instance->organization->name],
            'instance' => ['id' => $instance->public_id, 'name' => $instance->name, 'host' => $instance->hostname()],
        ], 201);
    }

    /**
     * POST /v1/instance-claims/{token}/confirm — signed in on the website as the account that
     * has the link's address: it becomes the owner of the instance's organization and the
     * instance is linked. 403 `wrong_account` for any other account.
     */
    public function confirm(Request $request, string $token, OwnerClaims $claims): JsonResponse
    {
        /** @var Account $account */
        $account = $request->user();

        $claim = $this->open($token);
        if ($claim === null) {
            return $this->unavailable();
        }

        if (Str::lower((string) $account->email) !== $claim->email) {
            return response()->error('This link was sent to another address. Sign in as the account that uses it.', 403, ['code' => 'wrong_account']);
        }

        try {
            $instance = $claims->confirm($claim, $account, $request->ip());
        } catch (ClaimUnavailable) {
            return $this->unavailable();
        }

        return response()->json([
            'organization' => ['slug' => $instance->organization->slug, 'name' => $instance->organization->name],
            'instance' => ['id' => $instance->public_id, 'name' => $instance->name, 'host' => $instance->hostname()],
        ]);
    }

    /**
     * POST /v1/instance-claims/{token}/decline — "this wasn't me". 200 whatever the link's state.
     */
    public function decline(Request $request, string $token, OwnerClaims $claims): JsonResponse
    {
        $claim = InstanceClaim::findByToken($token);
        if ($claim !== null) {
            $claims->decline($claim, $request->ip());
        }

        return response()->json(['declined' => true]);
    }

    /**
     * The claim behind the link while it can still be used: live, with its address, on an active
     * instance that has no owner yet.
     */
    protected function open(string $token): ?InstanceClaim
    {
        $claim = InstanceClaim::findByToken($token);
        $instance = $claim?->instance;

        if ($claim === null || ! $claim->isLive() || ! filled($claim->email) || $instance === null || ! $instance->isActive() || $instance->isLinked()) {
            return null;
        }

        return $claim;
    }

    protected function unavailable(): JsonResponse
    {
        return response()->error((new ClaimUnavailable)->getMessage(), 410, ['code' => 'link_unavailable']);
    }
}
