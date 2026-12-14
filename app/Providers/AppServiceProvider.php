<?php

namespace App\Providers;

use App\Auth\FleetbaseProvider;
use App\Auth\SessionGuard;
use App\Auth\TokenGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ServiceProvider;
use Laravel\Socialite\Facades\Socialite;
use Stripe\StripeClient;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(StripeClient::class, function () {
            // stripe-php reads this from the process environment (not Laravel's env repository) and
            // otherwise raises each Stripe-Notice as an E_USER_WARNING, which would fail a request
            // Stripe has already completed, such as creating a Connect account.
            if (config('services.stripe.suppress_notices')) {
                putenv('STRIPE_SUPPRESS_NOTICES=true');
            }

            return new StripeClient([
                'api_key' => (string) config('services.stripe.secret'),
                'max_network_retries' => 2,
            ]);
        });
    }

    public function boot(): void
    {
        // Fleetbase resources are returned unwrapped; paginated lists get { data, meta }.
        JsonResource::withoutWrapping();

        Model::shouldBeStrict(! $this->app->isProduction());

        $this->registerAuthGuard();
        $this->registerResponseMacros();
        $this->registerRateLimiters();

        // Sign in with Fleetbase: an OpenID Connect driver beside Socialite's own `github`.
        Socialite::extend('fleetbase', fn () => Socialite::buildProvider(FleetbaseProvider::class, (array) config('services.fleetbase')));

        // Package metadata embeds absolute download URLs; pin them behind proxies.
        if ($publicUrl = config('registry.public_url')) {
            URL::forceRootUrl($publicUrl);
            URL::forceScheme(parse_url($publicUrl, PHP_URL_SCHEME) ?: 'https');
        }
    }

    /**
     * `auth:token` resolves personal tokens (flbp_…) to accounts;
     * `auth:instance` resolves instance tokens (flbi_…) to instances;
     * `auth:web` resolves the website's cookie session to its session token (flbs_…).
     */
    protected function registerAuthGuard(): void
    {
        Auth::viaRequest('registry-token', new TokenGuard(TokenGuard::KIND_PERSONAL));
        Auth::viaRequest('registry-instance-token', new TokenGuard(TokenGuard::KIND_INSTANCE));
        Auth::viaRequest('registry-session', new SessionGuard);
    }

    /**
     * `response()->error('message', 422)` → { "errors": ["message"], ...extra }
     */
    protected function registerResponseMacros(): void
    {
        Response::macro('error', function ($error, int $statusCode = 400, array $data = []): JsonResponse {
            if ($error instanceof MessageBag) {
                $error = $error->all();
            }

            return Response::json(array_merge(['errors' => is_array($error) ? array_values($error) : [$error]], $data), $statusCode);
        });

        // Package routes add npm's `error` string (shown by the npm CLI) beside the envelope.
        Response::macro('packageError', function (string $message, int $statusCode, array $headers = []): JsonResponse {
            return Response::json(['errors' => [$message], 'error' => $message], $statusCode, $headers);
        });
    }

    protected function registerRateLimiters(): void
    {
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by($request->ip()),
            Limit::perMinute(5)->by('email:'.strtolower((string) $request->input('email')).':'.$request->ip()),
        ]);

        // The redirect to a sign-in provider and its callback: two requests per sign-in.
        RateLimiter::for('sso', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // GitHub-hosted runners share addresses; a release workflow exchanges once per run.
        RateLimiter::for('oidc', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->uuid ?: $request->ip()));

        RateLimiter::for('instances', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->uuid ?: $request->ip()));

        RateLimiter::for('instance-register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // No code and no account stand behind a self-registration, so it is held per address.
        RateLimiter::for('instance-auto-register', fn (Request $request) => [
            Limit::perMinute(max(1, (int) config('registry.instances.auto_register_per_minute', 5)))->by('auto-register:'.$request->ip()),
            Limit::perDay(max(1, (int) config('registry.instances.auto_register_per_day', 30)))->by('auto-register-day:'.$request->ip()),
        ]);

        // Opening a confirmation link, creating the account behind it, confirming and declining.
        RateLimiter::for('instance-claim', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        RateLimiter::for('publish', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->uuid ?: $request->ip()));

        // Release uploads carry up to two 50 MB archives and a dist.
        RateLimiter::for('upload', fn (Request $request) => Limit::perHour(60)->by($request->user()?->uuid ?: $request->ip()));

        // Stripe retries and bursts (a refund sends several events at once).
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by($request->ip()));

        RateLimiter::for('catalog', fn (Request $request) => Limit::perMinute(300)->by($request->ip()));

        // npm and Composer fetch metadata and archives in bursts during an install.
        RateLimiter::for('packages', fn (Request $request) => Limit::perMinute(1200)->by($request->bearerToken() ? sha1($request->bearerToken()) : $request->ip()));
    }
}
