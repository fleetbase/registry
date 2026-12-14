<?php

use App\Http\Controllers\Auth\FleetbaseSignInController;
use App\Http\Controllers\Auth\GithubSignInController;
use App\Http\Controllers\Web\AccountPageController;
use App\Http\Controllers\Web\AdminPageController;
use App\Http\Controllers\Web\CatalogPageController;
use App\Http\Controllers\Web\InstanceLinkPageController;
use App\Http\Controllers\Web\ReviewPageController;
use App\Http\Controllers\Web\StudioPageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Website (Inertia)
|--------------------------------------------------------------------------
|
| The registry website: public catalog pages, account pages, the publisher Studio, the staff
| review console and the staff admin console. Pages are rendered with Inertia (React) from the same controllers that
| serve /v1; writes go from the browser to /v1 with the session cookie and XSRF header.
| /v1, /npm, /composer and /up are API routes and never reach this file's fallback.
|
*/

Route::get('/', [CatalogPageController::class, 'home'])->name('home');
Route::get('extensions/{slug}', [CatalogPageController::class, 'extension'])->name('extensions.show');
Route::get('publishers/{slug}', [CatalogPageController::class, 'publisher'])->name('publishers.show');
Route::post('console', [CatalogPageController::class, 'console'])->name('console');

Route::get('sign-in', [AccountPageController::class, 'signIn'])->name('login');
Route::get('register', [AccountPageController::class, 'register'])->name('register');
Route::get('verify', [AccountPageController::class, 'verify'])->name('verify');
Route::get('forgot-password', [AccountPageController::class, 'forgotPassword'])->name('password.request');

// The link emailed to the administrator of an instance that registered itself.
Route::get('instances/link/{token}', [InstanceLinkPageController::class, 'show'])->middleware('throttle:instance-claim')->name('instances.link');

// Sign in with GitHub (also connects GitHub to the signed-in account).
Route::middleware('throttle:auth')->group(function () {
    Route::get('auth/github', [GithubSignInController::class, 'redirect'])->name('auth.github');
    Route::get('auth/github/callback', [GithubSignInController::class, 'callback'])->name('auth.github.callback');
});

// Sign in with Fleetbase (also connects Fleetbase to the signed-in account). One sign-in is two
// requests, so these have their own limit rather than the form limit of `auth`.
Route::middleware('throttle:sso')->group(function () {
    Route::get('auth/fleetbase', [FleetbaseSignInController::class, 'redirect'])->name('auth.fleetbase');
    Route::get('auth/fleetbase/callback', [FleetbaseSignInController::class, 'callback'])->name('auth.fleetbase.callback');
});

Route::middleware('auth:web')->group(function () {
    Route::redirect('account', '/account/organizations')->name('account');
    Route::get('account/profile', [AccountPageController::class, 'profile'])->name('account.profile');
    Route::get('account/organizations/{slug?}', [AccountPageController::class, 'organizations'])->name('account.organizations');
    Route::get('account/tokens', [AccountPageController::class, 'tokens'])->name('account.tokens');
    Route::get('account/billing/{slug?}', [AccountPageController::class, 'billing'])->name('account.billing');

    Route::get('studio', [StudioPageController::class, 'index'])->name('studio');
    Route::get('studio/new', [StudioPageController::class, 'create'])->name('studio.create');
    Route::get('studio/insights/{slug?}', [StudioPageController::class, 'insights'])->name('studio.insights');
    Route::get('studio/payouts/{slug?}', [StudioPageController::class, 'payouts'])->name('studio.payouts');
    Route::get('studio/{slug}', [StudioPageController::class, 'editor'])->name('studio.editor');
    Route::get('studio/{slug}/releases', [StudioPageController::class, 'releases'])->name('studio.releases');
    Route::get('studio/{slug}/releases/{release}', [StudioPageController::class, 'release'])->name('studio.release');
    Route::get('studio/{slug}/review', [StudioPageController::class, 'review'])->name('studio.review');
    Route::get('studio/{slug}/history', [StudioPageController::class, 'history'])->name('studio.history');
    Route::get('studio/{slug}/access', [StudioPageController::class, 'access'])->name('studio.access');

    Route::get('review', [ReviewPageController::class, 'queue'])->name('review');
    Route::get('review/publish', [ReviewPageController::class, 'pending'])->name('review.pending');
    Route::get('review/releases/{release}', [ReviewPageController::class, 'release'])->name('review.release');
    Route::get('review/finance', [ReviewPageController::class, 'finance'])->name('review.finance');

    Route::redirect('admin', '/admin/instances')->name('admin');
    Route::get('admin/instances', [AdminPageController::class, 'instances'])->name('admin.instances');
    Route::get('admin/instances/{instance}', [AdminPageController::class, 'instance'])->name('admin.instance');
    Route::get('admin/accounts', [AdminPageController::class, 'accounts'])->name('admin.accounts');
    Route::get('admin/accounts/{account}', [AdminPageController::class, 'account'])->name('admin.account');
    Route::get('admin/activity', [AdminPageController::class, 'activity'])->name('admin.activity');
    Route::get('admin/extensions', [AdminPageController::class, 'extensions'])->name('admin.extensions');
    Route::get('admin/licences', [AdminPageController::class, 'licences'])->name('admin.licences');
    Route::get('admin/organizations', [AdminPageController::class, 'organizations'])->name('admin.organizations');
    Route::get('admin/organizations/{organization}', [AdminPageController::class, 'organization'])->name('admin.organization');
});

// Everything else is a 404: an Inertia page on the website, the JSON envelope under /v1 (any
// method, so an unknown POST is a 404 rather than a 405).
Route::any('{path}', fn () => abort(404))->where('path', '.*')->fallback();
