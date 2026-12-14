<?php

namespace App\Http\Middleware;

use App\Models\Account;
use App\Models\Token;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `website` — the request is signed in through the website's cookie session, not with a
 * personal token. The admin console's writes need it: a token that leaks from a script or a
 * laptop cannot revoke an instance or suspend an account.
 */
class EnsureWebsiteSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->user();

        if (! $account instanceof Account || $account->currentToken()?->prefix !== Token::PREFIX_SESSION) {
            return response()->error('Do this in the admin console, signed in on the website: a token cannot.', 403);
        }

        return $next($request);
    }
}
