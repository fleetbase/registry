<?php

use App\Models\Account;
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
