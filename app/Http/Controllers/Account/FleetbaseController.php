<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\Account;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account's Fleetbase connection. Connecting goes through the website's sign-in round trip
 * (GET /auth/fleetbase while signed in); this disconnects it.
 */
class FleetbaseController extends Controller
{
    /**
     * DELETE /v1/account/fleetbase — 422 when the account has no password to sign in with
     * afterwards.
     */
    public function destroy(Request $request): JsonResponse|AccountResource
    {
        /** @var Account $account */
        $account = $request->user();

        if ($account->fleetbase_sub === null) {
            return response()->error('Fleetbase isn’t connected to this account.', 422);
        }

        if (! $account->password) {
            return response()->error('Set a password before disconnecting Fleetbase, or you won’t be able to sign in. Use Forgot password on the sign-in page to set one.', 422, ['code' => 'password_required']);
        }

        $sub = $account->fleetbase_sub;
        $account->forceFill(['fleetbase_sub' => null])->save();
        Event::record('account.fleetbase_disconnected', $account, $account, ['fleetbase_sub' => $sub], $request->ip());

        return new AccountResource($account->load('organizations'));
    }
}
