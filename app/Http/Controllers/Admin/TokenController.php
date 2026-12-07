<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ActsAsStaff;
use App\Http\Controllers\Controller;
use App\Models\Token;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Staff revoke an account's token or website session from the admin console: a leaked token, a
 * session on a lost laptop. Needs the `admin` scope, a staff organization and the website
 * session.
 */
class TokenController extends Controller
{
    use ActsAsStaff;

    /**
     * POST /v1/admin/tokens/{id}/revoke {reason} — the token stops working at once. Recorded as
     * `token.revoked_by_staff` about the token's account.
     */
    public function revoke(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['reason' => self::REASON]);
        $found = Token::query()->where('public_id', $token)->with(['account' => fn ($q) => $q->withTrashed()])->first();

        if ($found === null) {
            return response()->error('Token not found.', 404);
        }

        if ($found->isRevoked()) {
            throw new ConflictHttpException('This token is already revoked.');
        }

        $this->act($request, 'token.revoked_by_staff', $found->account ?? $found, ['token' => $found->public_id, 'reason' => $data['reason']], fn () => $found->revoke());

        return response()->json(['id' => $found->public_id, 'status' => 'revoked', 'revoked_at' => $found->revoked_at]);
    }
}
