<?php

namespace App\Http\Controllers\Auth;

use App\Actions\RegisterAccount;
use App\Auth\FleetbaseProvider;
use App\Auth\Oidc\IdTokenInvalid;
use App\Auth\SessionGuard;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Event;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\InvalidStateException;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirect;
use Throwable;

/**
 * Sign in with Fleetbase (website only): the registry is an OpenID Connect client of the
 * Fleetbase API at `services.fleetbase.issuer`. Signed out, the callback signs in the account
 * linked to the Fleetbase user, else the account whose email equals the Fleetbase user's
 * verified email (and links it), else creates one. Signed in, it connects Fleetbase to the
 * current account instead. Problems go back to sign in (or the profile) as a flash message.
 */
class FleetbaseSignInController extends Controller
{
    public static function configured(): bool
    {
        return filled(config('services.fleetbase.issuer'))
            && filled(config('services.fleetbase.client_id'))
            && filled(config('services.fleetbase.client_secret'));
    }

    /**
     * GET /auth/fleetbase[?intended=/path] — off to Fleetbase. `intended` (a path on this site)
     * is where to land after signing in; otherwise the one `auth:web` remembered, else /studio.
     */
    public function redirect(Request $request): RedirectResponse|SymfonyRedirect
    {
        if (! static::configured()) {
            return $this->fail($request, 'Sign in with Fleetbase isn’t set up on this registry.');
        }

        $intended = $request->query('intended');
        if (is_string($intended) && str_starts_with($intended, '/') && ! str_starts_with($intended, '//') && ! str_contains($intended, '\\')) {
            $request->session()->put('url.intended', url($intended));
        }

        try {
            return $this->provider($request)->redirect();
        } catch (Throwable $e) {
            report($e);

            return $this->fail($request, 'Fleetbase couldn’t be reached. Try again.');
        }
    }

    /**
     * GET /auth/fleetbase/callback
     */
    public function callback(Request $request, RegisterAccount $registerAccount): RedirectResponse
    {
        if (! static::configured()) {
            return $this->fail($request, 'Sign in with Fleetbase isn’t set up on this registry.');
        }

        if ($request->filled('error')) {
            return $this->fail($request, $request->query('error') === 'access_denied'
                ? 'Fleetbase sign-in was cancelled.'
                : 'Fleetbase didn’t sign you in. Try again.');
        }

        try {
            $fleetbase = $this->provider($request)->user();
        } catch (InvalidStateException) {
            return $this->fail($request, 'That Fleetbase sign-in expired or started in another tab. Try again.');
        } catch (IdTokenInvalid $e) {
            report($e);

            return $this->fail($request, 'The registry couldn’t verify that Fleetbase sign-in. Try again.');
        } catch (Throwable $e) {
            report($e);

            return $this->fail($request, 'Fleetbase couldn’t be reached. Try again.');
        }

        /** @var Account|null $current */
        $current = Auth::guard('web')->user();

        return $current
            ? $this->connect($request, $current, $fleetbase)
            : $this->signIn($request, $fleetbase, $registerAccount);
    }

    /**
     * Signed in already: link the Fleetbase user to this account, unless another account has it.
     */
    protected function connect(Request $request, Account $account, SocialiteUser $fleetbase): RedirectResponse
    {
        $owner = Account::withTrashed()->where('fleetbase_sub', (string) $fleetbase->getId())->first();

        if ($owner && ! $owner->is($account)) {
            Event::record('account.fleetbase_conflict', $account, $account, ['fleetbase_sub' => (string) $fleetbase->getId()], $request->ip());

            return $this->fail($request, 'That Fleetbase account is connected to a different registry account. Disconnect it there first.');
        }

        $this->link($request, $account, $fleetbase);

        return redirect('/account/profile')->with('flash', ['type' => 'ok', 'message' => 'Fleetbase connected.']);
    }

    protected function signIn(Request $request, SocialiteUser $fleetbase, RegisterAccount $registerAccount): RedirectResponse
    {
        // The provider keeps the email only when Fleetbase has verified it.
        $email = $fleetbase->getEmail() ? Str::lower($fleetbase->getEmail()) : null;

        $account = Account::withTrashed()->where('fleetbase_sub', (string) $fleetbase->getId())->first();

        if (! $account && $email) {
            $account = Account::withTrashed()->where('email', $email)->first();

            if ($account?->fleetbase_sub) {
                return $this->fail($request, 'The registry account for '.$email.' is connected to a different Fleetbase account. Sign in with your email and password.');
            }

            if ($account && ! config('services.fleetbase.link_by_email', true)) {
                return $this->fail($request, 'A registry account for '.$email.' already exists. Sign in with your email and password, then connect Fleetbase from your profile.');
            }
        }

        if ($account?->trashed()) {
            return $this->fail($request, 'That registry account has been deleted.');
        }

        if (! $account) {
            if (! $email) {
                return $this->fail($request, 'Your Fleetbase email isn’t verified. Verify it in Fleetbase, or create an account with your email.');
            }

            $account = $registerAccount([
                'name' => $fleetbase->getName() ?: Str::before($email, '@'),
                'email' => $email,
                'email_verified' => true,
            ], $request->ip());
        }

        if ($account->status === Account::STATUS_SUSPENDED) {
            Event::record('account.login_failed', $account, null, ['via' => 'fleetbase', 'reason' => 'suspended'], $request->ip());

            return $this->fail($request, 'This account is suspended.');
        }

        $this->link($request, $account, $fleetbase);

        // The same address, verified by Fleetbase: that proves the owner reads it.
        if (! $account->hasVerifiedEmail() && $email === Str::lower((string) $account->email)) {
            $account->markEmailAsVerified();
        }

        if (! $account->isActive()) {
            return $this->fail($request, $account->status === Account::STATUS_PENDING_VERIFICATION
                ? 'Verify your registry email before signing in.'
                : 'This account is '.$account->status.'.');
        }

        SessionGuard::signIn($request, $account, 'fleetbase');

        return redirect()->intended('/studio');
    }

    protected function link(Request $request, Account $account, SocialiteUser $fleetbase): void
    {
        if ($account->fleetbase_sub === (string) $fleetbase->getId()) {
            return;
        }

        $account->forceFill(['fleetbase_sub' => (string) $fleetbase->getId()])->save();

        Event::record('account.fleetbase_connected', $account, $account, ['fleetbase_sub' => $account->fleetbase_sub], $request->ip());
    }

    /**
     * The `fleetbase` driver on this request. Socialite keeps one instance per process, so it is
     * given the request it is answering rather than the one it was built with.
     *
     * @return FleetbaseProvider
     */
    protected function provider(Request $request)
    {
        return Socialite::driver('fleetbase')->setRequest($request);
    }

    /**
     * Back to sign in with the message, or to the profile when someone is signed in.
     */
    protected function fail(Request $request, string $message): RedirectResponse
    {
        $to = Auth::guard('web')->check() ? '/account/profile' : '/sign-in';

        return redirect($to)->with('flash', ['type' => 'error', 'message' => $message]);
    }
}
