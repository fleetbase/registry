<?php

use App\Releases\InvalidReleaseTransition;

it('says what state the release is in, in words', function (string $status, string $message) {
    expect(InvalidReleaseTransition::make('submitted', $status)->getMessage())->toBe($message);
})->with([
    ['failed_checks', 'A release that failed its checks cannot be submitted.'],
    ['in_review', 'A release that is in review cannot be submitted.'],
    ['yanked', 'A release that was yanked cannot be submitted.'],
    ['something_new', 'A release that is something new cannot be submitted.'],
]);
