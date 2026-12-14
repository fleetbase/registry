<?php

use App\Http\Controllers\Account\AccountController;
use App\Http\Controllers\Account\FleetbaseController as AccountFleetbaseController;
use App\Http\Controllers\Account\GithubController as AccountGithubController;
use App\Http\Controllers\Account\InstanceCodeController;
use App\Http\Controllers\Account\TokenController;
use App\Http\Controllers\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Admin\EventController as AdminEventController;
use App\Http\Controllers\Admin\ExtensionController as AdminExtensionController;
use App\Http\Controllers\Admin\FacilitatorFeeController;
use App\Http\Controllers\Admin\FinanceController;
use App\Http\Controllers\Admin\InstanceController as AdminInstanceController;
use App\Http\Controllers\Admin\LicenceController as AdminLicenceController;
use App\Http\Controllers\Admin\OrganizationController as AdminOrganizationController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\SubscriptionController as AdminSubscriptionController;
use App\Http\Controllers\Admin\TokenController as AdminTokenController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\TrustedPublishingController;
use App\Http\Controllers\Catalog\CatalogController;
use App\Http\Controllers\Instance\CompatibilityController;
use App\Http\Controllers\Instance\InstallController;
use App\Http\Controllers\Instance\InstanceClaimController;
use App\Http\Controllers\Instance\InstanceController;
use App\Http\Controllers\Instance\PurchaseController;
use App\Http\Controllers\Instance\ReleaseDistController;
use App\Http\Controllers\Instance\SubscriptionController as InstanceSubscriptionController;
use App\Http\Controllers\Organization\BillingController;
use App\Http\Controllers\Organization\OrganizationController;
use App\Http\Controllers\Organization\PayoutController;
use App\Http\Controllers\Organization\StatsController as OrganizationStatsController;
use App\Http\Controllers\Organization\StripeConnectController;
use App\Http\Controllers\Organization\SubscriptionController as OrganizationSubscriptionController;
use App\Http\Controllers\Packages\ComposerController;
use App\Http\Controllers\Packages\NpmController;
use App\Http\Controllers\Publisher\AccessController;
use App\Http\Controllers\Publisher\ExtensionController as PublisherExtensionController;
use App\Http\Controllers\Publisher\ListingMediaController;
use App\Http\Controllers\Publisher\ReleaseController as PublisherReleaseController;
use App\Http\Controllers\Publisher\StatsController as PublisherStatsController;
use App\Http\Controllers\Publisher\TransferController;
use App\Http\Controllers\Publisher\TrustedPublisherController;
use App\Http\Controllers\Purchase\CheckoutController;
use App\Http\Controllers\Webhook\StripeWebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Registry Service API (v1)
|--------------------------------------------------------------------------
|
| Public catalog: no auth.
| Account routes: Authorization: Bearer flbp_… (personal token), or the publisher
| website's cookie session (`web` guard: StatefulSession + CSRF, see auth/session).
| Package routes (/npm, /composer) sit outside /v1 because npm and Composer
| clients address them as registry roots.
| Instance routes: Authorization: Bearer flbi_… (instance token), except
| `instances/register`, which takes a registration code in the body,
| `instances/register/auto`, where an instance registers itself with no code and stays unlinked
| (free public extensions only) until its owner confirms from an emailed link
| (`instance-claims/{token}`), and `instances/register/cloud`, signed with the cloud platform
| secret. The cloud instance acts for one cloud company per request (`X-Registry-Tenant`).
| Publishing and checkout answer 503 while `registry:maintenance` is on (the cutover freeze).
| A release's prebuilt dist downloads from `instances/me/releases/{release}/dist` behind the
| licence check.
| Staff read any instance's pre-upgrade compatibility at `admin/instances/{id}/compatibility`.
| Publisher routes: personal token (or website session) with the `publish` scope and the
| owner, admin or publisher role in the listing's organization (access grants, visibility and
| trusted publishers: owner or admin). Transfers of a listing to another organization are
| offered by an owner or admin of its organization and accepted by one of the receiving
| organization (`transfers/{id}/accept`); staff offer or transfer any listing under `admin`.
| A trusted publishing token (`flbt_`, from
| `auth/oidc/github`) reaches only its extension's release routes (TokenGuard::TRUSTED_ROUTES),
| not its analytics. A listing's analytics are at `extensions/{slug}/stats`;
| `organizations/{slug}/stats` sums every listing of an organization for its owners, admins,
| publishers and billing members.
| Admin routes: personal token (or website session) with the `review` scope, member of an
| `is_staff` organization. Finance (`admin/finance`, refunds) sits behind the same middleware.
| The admin console (`admin/instances`, `organizations`, `accounts`, `extensions`, `events`)
| reads across every organization and needs the `admin` scope instead, with the same staff
| membership. Its writes (suspend an account, revoke an instance or a token, verify an
| organization) also need the website session: a personal token cannot make them.
| Account and organization routes: any personal token reads its account and lists its tokens,
| and creates tokens no wider than itself (its scopes, its organization, its expiry; revoking it
| revokes them). Organization reads and stats need `read`; changes to the account or an
| organization, members, Stripe Connect, payouts and billing need `*` (the website session has
| it); website checkout needs `install`.
| Commerce: checkout runs from an instance (flbi_) or the website; Stripe posts signed
| webhooks to `webhooks/stripe` (no session, no CSRF, no token).
|
*/

Route::prefix('v1')->name('v1.')->middleware('stateful')->group(function () {
    Route::get('/', fn () => response()->json([
        'service' => config('app.name'),
        'version' => config('registry.version'),
        'docs' => 'https://docs.fleetbase.io/registry',
        'catalog' => url('/v1/catalog/extensions'),
    ]))->withoutMiddleware('stateful')->name('info');

    // Public and cached: never starts a session.
    Route::prefix('catalog')->name('catalog.')->middleware('throttle:catalog')->withoutMiddleware('stateful')->group(function () {
        Route::get('extensions', [CatalogController::class, 'extensions'])->name('extensions');
        Route::get('extensions/{slug}', [CatalogController::class, 'extension'])->name('extension');
        Route::get('extensions/{slug}/releases', [CatalogController::class, 'releases'])->name('releases');
        Route::get('publishers/{slug}', [CatalogController::class, 'publisher'])->name('publisher');
        Route::get('categories', [CatalogController::class, 'categories'])->name('categories');
    });

    Route::prefix('auth')->name('auth.')->middleware('throttle:auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('verify', [AuthController::class, 'verify'])->name('verify');
        Route::post('verify/resend', [AuthController::class, 'resendVerification'])->name('verify.resend');
        Route::post('password/forgot', [PasswordResetController::class, 'forgot'])->name('password.forgot');
        Route::post('password/reset', [PasswordResetController::class, 'reset'])->name('password.reset');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:token')->withoutMiddleware('throttle:auth')->name('logout');

        // The publisher website's cookie session. Always stateful; POST and DELETE need X-XSRF-TOKEN.
        // Trusted publishing: a GitHub Actions OIDC token for a short-lived publish token.
        Route::post('oidc/github', [TrustedPublishingController::class, 'github'])->withoutMiddleware(['stateful', 'throttle:auth'])->middleware('throttle:oidc')->name('oidc.github');

        Route::get('session', [SessionController::class, 'show'])->withoutMiddleware('throttle:auth')->middleware('throttle:api')->name('session.show');
        Route::post('session', [SessionController::class, 'store'])->name('session.store');
        Route::delete('session', [SessionController::class, 'destroy'])->withoutMiddleware('throttle:auth')->middleware('throttle:api')->name('session.destroy');
    });

    // Any personal token reads its account and its tokens, and creates tokens no wider than itself
    // (TokenController). Everything else here names the scope it needs: `*` for changes to the
    // account or an organization, and for money.
    Route::middleware(['auth:token,web', 'throttle:api'])->group(function () {
        Route::get('account', [AccountController::class, 'show'])->name('account');
        Route::patch('account', [AccountController::class, 'update'])->middleware('scope:*')->name('account.update');
        Route::post('account/password', [AccountController::class, 'password'])->middleware('scope:*')->name('account.password');
        Route::delete('account/github', [AccountGithubController::class, 'destroy'])->middleware('scope:*')->name('account.github.destroy');
        Route::delete('account/fleetbase', [AccountFleetbaseController::class, 'destroy'])->middleware('scope:*')->name('account.fleetbase.destroy');
        Route::get('account/tokens', [TokenController::class, 'index'])->name('account.tokens.index');
        Route::post('account/tokens', [TokenController::class, 'store'])->name('account.tokens.store');
        Route::delete('account/tokens/{token}', [TokenController::class, 'destroy'])->name('account.tokens.destroy');
        Route::post('account/instance-codes', [InstanceCodeController::class, 'store'])->middleware('scope:instance:register')->name('account.instance-codes.store');

        Route::get('organizations', [OrganizationController::class, 'index'])->middleware('scope:read')->name('organizations.index');
        Route::post('organizations', [OrganizationController::class, 'store'])->middleware('scope:*')->name('organizations.store');
        Route::get('organizations/{slug}', [OrganizationController::class, 'show'])->middleware('scope:read')->name('organizations.show');
        Route::patch('organizations/{slug}', [OrganizationController::class, 'update'])->middleware('scope:*')->name('organizations.update');
        Route::post('organizations/{slug}/members', [OrganizationController::class, 'addMember'])->middleware('scope:*')->name('organizations.members.store');
        Route::patch('organizations/{slug}/members/{member}', [OrganizationController::class, 'updateMember'])->middleware('scope:*')->name('organizations.members.update');
        Route::delete('organizations/{slug}/members/{member}', [OrganizationController::class, 'removeMember'])->middleware('scope:*')->name('organizations.members.destroy');

        Route::get('organizations/{slug}/stripe', [StripeConnectController::class, 'show'])->middleware('scope:*')->name('organizations.stripe.show');
        Route::post('organizations/{slug}/stripe/account', [StripeConnectController::class, 'store'])->middleware('scope:*')->name('organizations.stripe.account');
        Route::post('organizations/{slug}/stripe/account-session', [StripeConnectController::class, 'session'])->middleware('scope:*')->name('organizations.stripe.session');
        Route::get('organizations/{slug}/payouts', [PayoutController::class, 'summary'])->middleware('scope:*')->name('organizations.payouts');
        Route::get('organizations/{slug}/payouts/transactions', [PayoutController::class, 'transactions'])->middleware('scope:*')->name('organizations.payouts.transactions');
        Route::get('organizations/{slug}/payouts/transactions.csv', [PayoutController::class, 'export'])->middleware('scope:*')->name('organizations.payouts.export');
        Route::get('organizations/{slug}/billing/purchases', [BillingController::class, 'purchases'])->middleware('scope:*')->name('organizations.billing.purchases');
        Route::get('organizations/{slug}/billing/licences', [BillingController::class, 'licences'])->middleware('scope:*')->name('organizations.billing.licences');
        Route::get('organizations/{slug}/billing/subscriptions', [OrganizationSubscriptionController::class, 'index'])->middleware('scope:*')->name('organizations.billing.subscriptions');
        Route::post('organizations/{slug}/billing/subscriptions/{subscription}/cancel', [OrganizationSubscriptionController::class, 'cancel'])->middleware(['scope:*', 'maintenance'])->name('organizations.billing.subscriptions.cancel');
        Route::post('organizations/{slug}/billing/subscriptions/{subscription}/resume', [OrganizationSubscriptionController::class, 'resume'])->middleware(['scope:*', 'maintenance'])->name('organizations.billing.subscriptions.resume');
        Route::post('organizations/{slug}/billing/portal', [OrganizationSubscriptionController::class, 'portal'])->middleware('scope:*')->name('organizations.billing.portal');
        Route::get('organizations/{slug}/stats', [OrganizationStatsController::class, 'show'])->middleware('scope:read')->name('organizations.stats');
        Route::get('organizations/{slug}/stats.csv', [OrganizationStatsController::class, 'export'])->middleware('scope:read')->name('organizations.stats.export');

        Route::post('purchases/checkout', [CheckoutController::class, 'checkout'])->middleware(['scope:install', 'maintenance'])->name('purchases.checkout');
        Route::get('purchases/{handoff}', [CheckoutController::class, 'show'])->middleware('scope:install')->name('purchases.show');
    });

    // Frozen (503) while `registry:maintenance` is on, reads excepted.
    Route::prefix('publisher')->name('publisher.')->middleware(['auth:token,web', 'throttle:publish', 'scope:publish', 'maintenance:write'])->group(function () {
        Route::get('extensions', [PublisherExtensionController::class, 'index'])->name('extensions.index');
        Route::post('extensions', [PublisherExtensionController::class, 'store'])->name('extensions.store');
        Route::get('packages/availability', [PublisherExtensionController::class, 'availability'])->name('packages.availability');
        Route::get('extensions/{slug}', [PublisherExtensionController::class, 'show'])->name('extensions.show');
        Route::patch('extensions/{slug}', [PublisherExtensionController::class, 'update'])->name('extensions.update');
        Route::put('extensions/{slug}/price', [PublisherExtensionController::class, 'price'])->name('extensions.price');
        Route::put('extensions/{slug}/listing-manifest', [PublisherExtensionController::class, 'manifestListing'])->name('extensions.listing-manifest');
        Route::get('extensions/{slug}/stats', [PublisherStatsController::class, 'show'])->name('extensions.stats');
        Route::get('extensions/{slug}/stats.csv', [PublisherStatsController::class, 'export'])->name('extensions.stats.export');
        Route::post('extensions/{slug}/icon', [ListingMediaController::class, 'storeIcon'])->middleware('throttle:upload')->name('extensions.icon.store');
        Route::delete('extensions/{slug}/icon', [ListingMediaController::class, 'destroyIcon'])->name('extensions.icon.destroy');
        Route::post('extensions/{slug}/screenshots', [ListingMediaController::class, 'storeScreenshot'])->middleware('throttle:upload')->name('extensions.screenshots.store');
        Route::patch('extensions/{slug}/screenshots', [ListingMediaController::class, 'reorderScreenshots'])->name('extensions.screenshots.reorder');
        Route::delete('extensions/{slug}/screenshots/{file}', [ListingMediaController::class, 'destroyScreenshot'])->name('extensions.screenshots.destroy');
        Route::get('extensions/{slug}/releases', [PublisherReleaseController::class, 'index'])->name('releases.index');
        Route::post('extensions/{slug}/releases', [PublisherReleaseController::class, 'store'])->middleware('throttle:upload')->name('releases.store');
        Route::get('releases/{release}', [PublisherReleaseController::class, 'show'])->name('releases.show');
        Route::post('releases/{release}/submit', [PublisherReleaseController::class, 'submit'])->name('releases.submit');
        Route::get('extensions/{slug}/access', [AccessController::class, 'show'])->name('extensions.access.show');
        Route::post('extensions/{slug}/access', [AccessController::class, 'store'])->name('extensions.access.store');
        Route::patch('extensions/{slug}/access/{grant}', [AccessController::class, 'update'])->name('extensions.access.update');
        Route::delete('extensions/{slug}/access/{grant}', [AccessController::class, 'destroy'])->name('extensions.access.destroy');
        Route::get('access/organizations/{organization}', [AccessController::class, 'organization'])->name('access.organization');
        Route::get('extensions/{slug}/trusted-publishers', [TrustedPublisherController::class, 'index'])->name('extensions.trusted-publishers.index');
        Route::post('extensions/{slug}/trusted-publishers', [TrustedPublisherController::class, 'store'])->name('extensions.trusted-publishers.store');
        Route::delete('extensions/{slug}/trusted-publishers/{id}', [TrustedPublisherController::class, 'destroy'])->name('extensions.trusted-publishers.destroy');
        Route::get('extensions/{slug}/transfers', [TransferController::class, 'forExtension'])->name('extensions.transfers.index');
        Route::post('extensions/{slug}/transfer', [TransferController::class, 'store'])->name('extensions.transfer.store');
        Route::delete('extensions/{slug}/transfer', [TransferController::class, 'destroy'])->name('extensions.transfer.destroy');
        Route::get('transfers', [TransferController::class, 'index'])->name('transfers.index');
        Route::get('transfers/{transfer}', [TransferController::class, 'show'])->name('transfers.show');
        Route::post('transfers/{transfer}/accept', [TransferController::class, 'accept'])->name('transfers.accept');
        Route::post('transfers/{transfer}/decline', [TransferController::class, 'decline'])->name('transfers.decline');
        Route::post('releases/{release}/withdraw', [PublisherReleaseController::class, 'withdraw'])->name('releases.withdraw');
        Route::post('releases/{release}/yank', [PublisherReleaseController::class, 'yank'])->name('releases.yank');
        Route::patch('releases/{release}', [PublisherReleaseController::class, 'update'])->name('releases.update');
    });

    Route::prefix('admin')->name('admin.')->middleware(['auth:token,web', 'throttle:api', 'scope:review', 'staff'])->group(function () {
        Route::get('review-items', [ReviewController::class, 'reviewItems'])->name('review-items');
        Route::get('releases', [ReviewController::class, 'queue'])->name('releases.queue');
        Route::get('releases/{release}', [ReviewController::class, 'show'])->name('releases.show');
        Route::get('releases/{release}/files/{kind}', [ReviewController::class, 'download'])->where('kind', 'engine|api|dist')->name('releases.files.download');
        Route::post('releases/{release}/claim', [ReviewController::class, 'claim'])->name('releases.claim');
        Route::post('releases/{release}/approve', [ReviewController::class, 'approve'])->middleware('maintenance')->name('releases.approve');
        Route::post('releases/{release}/reject', [ReviewController::class, 'reject'])->name('releases.reject');
        Route::post('releases/{release}/publish', [ReviewController::class, 'publish'])->middleware('maintenance')->name('releases.publish');
        Route::post('extensions/{slug}/suspend', [ReviewController::class, 'suspend'])->name('extensions.suspend');
        Route::post('extensions/{slug}/unsuspend', [ReviewController::class, 'unsuspend'])->name('extensions.unsuspend');
        Route::put('extensions/{slug}/featured', [ReviewController::class, 'feature'])->name('extensions.featured');
        Route::get('extensions/{slug}/access', [AccessController::class, 'show'])->name('extensions.access.show');
        Route::post('extensions/{slug}/access', [AccessController::class, 'store'])->name('extensions.access.store');
        Route::patch('extensions/{slug}/access/{grant}', [AccessController::class, 'update'])->name('extensions.access.update');
        Route::delete('extensions/{slug}/access/{grant}', [AccessController::class, 'destroy'])->name('extensions.access.destroy');
        Route::get('extensions/{slug}/transfers', [TransferController::class, 'forExtension'])->name('extensions.transfers.index');
        Route::post('extensions/{slug}/transfer', [TransferController::class, 'store'])->middleware('maintenance')->name('extensions.transfer.store');
        Route::delete('extensions/{slug}/transfer', [TransferController::class, 'destroy'])->name('extensions.transfer.destroy');
        Route::get('licences', [AdminLicenceController::class, 'index'])->name('licences.index');
        Route::post('licences/{licence}/revoke', [AdminLicenceController::class, 'revoke'])->name('licences.revoke');
        Route::post('licences/{licence}/reinstate', [AdminLicenceController::class, 'reinstate'])->name('licences.reinstate');
        Route::patch('licences/{licence}', [AdminLicenceController::class, 'update'])->name('licences.update');
        Route::get('facilitator-fees', [FacilitatorFeeController::class, 'index'])->name('facilitator-fees.index');
        Route::post('facilitator-fees', [FacilitatorFeeController::class, 'store'])->name('facilitator-fees.store');
        Route::get('finance', [FinanceController::class, 'summary'])->name('finance');
        Route::get('finance/purchases', [FinanceController::class, 'purchases'])->name('finance.purchases');
        Route::get('finance/monthly.csv', [FinanceController::class, 'export'])->name('finance.export');
        Route::post('purchases/{purchase}/refund', [FinanceController::class, 'refund'])->name('purchases.refund');
        Route::get('subscriptions', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
        Route::post('subscriptions/{subscription}/cancel', [AdminSubscriptionController::class, 'cancel'])->name('subscriptions.cancel');
        Route::get('instances/{instance}/compatibility', [CompatibilityController::class, 'show'])->name('instances.compatibility');
    });

    // The admin console: data across every organization, so its own scope rather than `review`.
    Route::prefix('admin')->name('admin.')->middleware(['auth:token,web', 'throttle:api', 'scope:admin', 'staff'])->group(function () {
        Route::get('events', [AdminEventController::class, 'index'])->name('events.index');
        Route::get('extensions', [AdminExtensionController::class, 'index'])->name('extensions.index');
        Route::get('instances', [AdminInstanceController::class, 'index'])->name('instances.index');
        Route::get('instances/{instance}', [AdminInstanceController::class, 'show'])->name('instances.show');
        Route::get('accounts', [AdminAccountController::class, 'index'])->name('accounts.index');
        Route::post('accounts/lookup', [AdminAccountController::class, 'lookup'])->name('accounts.lookup');
        Route::get('accounts/{account}', [AdminAccountController::class, 'show'])->name('accounts.show');
        Route::get('organizations', [AdminOrganizationController::class, 'index'])->name('organizations.index');
        Route::get('organizations/{organization}', [AdminOrganizationController::class, 'show'])->name('organizations.show');

        // Writes: only from the admin console's website session, each with its audit event.
        Route::middleware('website')->group(function () {
            Route::post('accounts/{account}/suspend', [AdminAccountController::class, 'suspend'])->name('accounts.suspend');
            Route::post('accounts/{account}/unsuspend', [AdminAccountController::class, 'unsuspend'])->name('accounts.unsuspend');
            Route::post('instances/{instance}/revoke', [AdminInstanceController::class, 'revoke'])->name('instances.revoke');
            Route::post('instances/{instance}/reinstate', [AdminInstanceController::class, 'reinstate'])->name('instances.reinstate');
            Route::post('organizations/{organization}/verify', [AdminOrganizationController::class, 'verify'])->name('organizations.verify');
            Route::post('organizations/{organization}/unverify', [AdminOrganizationController::class, 'unverify'])->name('organizations.unverify');
            Route::post('tokens/{token}/revoke', [AdminTokenController::class, 'revoke'])->name('tokens.revoke');
        });
    });

    // Instances authenticate with flbi_ tokens only: never a session or CSRF.
    Route::prefix('instances')->name('instances.')->withoutMiddleware('stateful')->group(function () {
        Route::post('register', [InstanceController::class, 'register'])->middleware('throttle:instance-register')->name('register');
        // An instance registering itself: no code, no account. It is unlinked until its owner confirms.
        Route::post('register/auto', [InstanceController::class, 'registerAuto'])->middleware('throttle:instance-auto-register')->name('register.auto');
        // The cloud console's API, signed with the platform secret instead of a registration code.
        Route::post('register/cloud', [InstanceController::class, 'registerCloud'])->middleware(['throttle:instance-register', 'platform'])->name('register.cloud');

        // `tenant`: the cloud instance acts for the company in X-Registry-Tenant.
        Route::middleware(['auth:instance', 'throttle:instances', 'tenant'])->group(function () {
            Route::get('me', [InstanceController::class, 'me'])->name('me');
            // After an upgrade: the versions it runs now, without a new token
            Route::patch('me', [InstanceController::class, 'update'])->name('me.update');
            Route::put('me/owner', [InstanceController::class, 'owner'])->name('me.owner');
            Route::get('me/updates', [InstanceController::class, 'updates'])->name('me.updates');
            Route::get('me/tenant-installs', [InstanceController::class, 'tenantInstalls'])->name('me.tenant-installs');
            Route::get('me/releases/{release}/dist', [ReleaseDistController::class, 'show'])->name('me.releases.dist');
            Route::get('me/compatibility', [CompatibilityController::class, 'me'])->name('me.compatibility');
            Route::post('me/installs', [InstallController::class, 'store'])->name('me.installs.store');
            Route::delete('me/installs/{extension}', [InstallController::class, 'destroy'])->where('extension', '.+')->name('me.installs.destroy');
            Route::post('me/purchases/checkout', [PurchaseController::class, 'checkout'])->middleware('maintenance')->name('me.purchases.checkout');
            Route::get('me/purchases/{handoff}', [PurchaseController::class, 'show'])->name('me.purchases.show');
            Route::get('me/subscriptions', [InstanceSubscriptionController::class, 'index'])->name('me.subscriptions');
            Route::post('me/subscriptions/{subscription}/cancel', [InstanceSubscriptionController::class, 'cancel'])->middleware('maintenance')->name('me.subscriptions.cancel');
            Route::post('me/subscriptions/{subscription}/resume', [InstanceSubscriptionController::class, 'resume'])->middleware('maintenance')->name('me.subscriptions.resume');
            Route::post('me/billing/portal', [InstanceSubscriptionController::class, 'portal'])->name('me.billing.portal');
        });
    });

    // The link emailed to the address a self-registered instance named as its owner. The link is
    // the credential; confirming for an address that has an account also needs its website session.
    Route::prefix('instance-claims')->name('instance-claims.')->middleware('throttle:instance-claim')->group(function () {
        Route::get('{token}', [InstanceClaimController::class, 'show'])->name('show');
        Route::post('{token}/account', [InstanceClaimController::class, 'account'])->name('account');
        Route::post('{token}/confirm', [InstanceClaimController::class, 'confirm'])->middleware('auth:web')->name('confirm');
        Route::post('{token}/decline', [InstanceClaimController::class, 'decline'])->name('decline');
    });

    // Signed by Stripe; never a session, CSRF or token.
    Route::post('webhooks/stripe', StripeWebhookController::class)->withoutMiddleware('stateful')->middleware('throttle:webhooks')->name('webhooks.stripe');
});

Route::prefix('npm')->name('npm.')->middleware('throttle:packages')->group(function () {
    Route::get('-/ping', [NpmController::class, 'ping'])->name('ping');
    Route::get('-/whoami', [NpmController::class, 'whoami'])->name('whoami');

    Route::get('{package}/-/dist/{version}', [NpmController::class, 'dist'])
        ->middleware('licence:npm')
        ->where(['package' => NpmController::NAME_PATTERN, 'version' => '[A-Za-z0-9.+_-]+'])
        ->name('dist');

    Route::get('{package}/-/{file}', [NpmController::class, 'tarball'])
        ->middleware('licence:npm')
        ->where(['package' => NpmController::NAME_PATTERN, 'file' => '[A-Za-z0-9._~+-]+\\.tgz'])
        ->name('tarball');

    Route::get('{package}', [NpmController::class, 'packument'])
        ->middleware('licence:npm')
        ->where('package', NpmController::NAME_PATTERN)
        ->name('packument');

    Route::match(['PUT', 'POST', 'DELETE', 'PATCH'], '{any}', [NpmController::class, 'readOnly'])
        ->where('any', '.*')
        ->name('read-only');
});

Route::prefix('composer')->name('composer.')->middleware('throttle:packages')->group(function () {
    Route::get('packages.json', [ComposerController::class, 'packages'])->name('packages');

    Route::get('p2/{vendor}/{package}.json', [ComposerController::class, 'versions'])
        ->middleware('licence:composer')
        ->where(['vendor' => ComposerController::VENDOR_PATTERN, 'package' => ComposerController::PACKAGE_PATTERN.'(?:~dev)?'])
        ->name('versions');

    Route::get('dist/{vendor}/{package}/{version}.tar', [ComposerController::class, 'dist'])
        ->middleware('licence:composer')
        ->where(['vendor' => ComposerController::VENDOR_PATTERN, 'package' => ComposerController::PACKAGE_PATTERN, 'version' => '[A-Za-z0-9.+_-]+'])
        ->name('dist');
});
