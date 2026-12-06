<?php

use App\Models\Account;
use App\Models\Event;
use App\Models\Token;

/**
 * Sign in as a staff member holding a token with the `admin` scope.
 */
function actingAsAdmin(): Account
{
    $staff = staffAccount();
    actingAsAccount($staff, [Token::SCOPE_ADMIN]);

    return $staff;
}

/**
 * Assert that the admin console's read routes turn away everyone but staff with the `admin` scope.
 *
 * @param  list<string>  $urls
 */
function assertAdminOnly(array $urls): void
{
    $test = test();

    foreach ($urls as $url) {
        $test->getJson($url)->assertStatus(401);
    }

    // Staff, but a token that only reviews releases.
    $staff = staffAccount();
    actingAsAccount($staff, [Token::SCOPE_REVIEW]);
    foreach ($urls as $url) {
        $test->getJson($url)->assertStatus(403)->assertExactJson(['errors' => ["This token does not have the 'admin' scope."]]);
    }

    // Every scope, but not staff.
    $test->flushHeaders();
    [$publisher] = publisher();
    actingAsAccount($publisher, [Token::SCOPE_ALL]);
    foreach ($urls as $url) {
        $test->getJson($url)->assertStatus(403)->assertExactJson(['errors' => ['Only Fleetbase staff can do this.']]);
    }

    $test->flushHeaders();
}

/**
 * Sign in to the admin console as a staff member: the website session its writes need.
 */
function actingInAdminConsole(?Account $staff = null): Account
{
    $staff ??= staffAccount();
    actingOnWebsite($staff);
    // JSON requests send the session cookie, as the browser does.
    test()->withCredentials();

    return $staff;
}

/**
 * Assert that the admin console's writes turn away a personal token (whatever its scopes),
 * publishers and signed-out visitors, and that nothing was recorded.
 *
 * @param  array<string, array<string, mixed>>  $posts  URL => body
 */
function assertAdminConsoleOnly(array $posts): void
{
    $test = test();
    $events = Event::count();

    foreach ($posts as $url => $body) {
        $test->postJson($url, $body)->assertStatus(401);
    }

    // Staff with every scope, but a personal token: not the website session.
    actingAsAccount(staffAccount(), [Token::SCOPE_ALL]);
    foreach ($posts as $url => $body) {
        $test->postJson($url, $body)->assertStatus(403)->assertExactJson(['errors' => ['Do this in the admin console, signed in on the website: a token cannot.']]);
    }

    // The website session of someone who is not staff.
    $test->flushHeaders();
    [$publisher] = publisher();
    actingOnWebsite($publisher);
    $test->withCredentials();
    foreach ($posts as $url => $body) {
        $test->postJson($url, $body)->assertStatus(403)->assertExactJson(['errors' => ['Only Fleetbase staff can do this.']]);
    }

    $test->flushHeaders();
    expect(Event::count())->toBe($events);
}
