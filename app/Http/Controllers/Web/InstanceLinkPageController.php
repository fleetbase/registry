<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Instance\InstanceClaimController;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /instances/link/{token} — where the email an instance's owner receives leads: confirm
 * that the install is theirs (creating the account for the address, or signed in as the account
 * that has it), or say it is not.
 */
class InstanceLinkPageController extends WebController
{
    public function show(Request $request, string $token): Response
    {
        $claim = $this->api($request, "/v1/instance-claims/{$token}", [], InstanceClaimController::class, 'show', ['token' => $token]);

        // An address with an account signs in first, and comes back here afterwards.
        if (($claim['state'] ?? null) === 'open' && $claim['has_account'] && ! $claim['signed_in']) {
            $request->session()->put('url.intended', $request->url());
        }

        // The link is a credential: keep it out of Referer headers and caches.
        return Inertia::render('Instances/Link', ['token' => $token, 'claim' => $claim])
            ->toResponse($request)
            ->header('Referrer-Policy', 'no-referrer')
            ->header('Cache-Control', 'no-store, private');
    }
}
