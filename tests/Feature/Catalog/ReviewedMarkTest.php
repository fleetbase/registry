<?php

use App\Models\Extension;
use App\Models\Release;
use App\Models\Review;
use App\Support\CatalogCache;

/*
 * `reviewed` on a release: a person at Fleetbase approved it. The website's "Reviewed by
 * Fleetbase" mark follows it, not merely that a release is published.
 */

function reviewedRelease(Extension $extension, string $version, ?string $approvedBy, string $publishedAt): Release
{
    $release = Release::factory()->published()->create([
        'extension_uuid' => $extension->uuid, 'version' => $version, 'compat' => [], 'published_at' => $publishedAt,
    ]);

    if ($approvedBy !== null) {
        Review::create([
            'release_uuid' => $release->uuid, 'actor' => $approvedBy, 'action' => Review::ACTION_APPROVE,
            'from_status' => Release::STATUS_IN_REVIEW, 'to_status' => Release::STATUS_APPROVED,
        ]);
    }

    return $release;
}

it('marks a release reviewed only when staff approved it', function () {
    $extension = Extension::factory()->published()->withPackages()->free()->create(['slug' => 'routes']);
    reviewedRelease($extension, '1.0.0', Review::ACTOR_STAFF, '2026-11-01 00:00:00');
    reviewedRelease($extension, '1.1.0', Review::ACTOR_SYSTEM, '2026-12-01 00:00:00');

    $this->getJson('/v1/catalog/extensions/routes/releases')->assertOk()
        ->assertJsonPath('releases.0.version', '1.1.0')
        ->assertJsonPath('releases.0.reviewed', false)
        ->assertJsonPath('releases.1.version', '1.0.0')
        ->assertJsonPath('releases.1.reviewed', true);

    $this->getJson('/v1/catalog/extensions')->assertOk()
        ->assertJsonPath('data.0.latest_release.version', '1.1.0')
        ->assertJsonPath('data.0.latest_release.reviewed', false);

    reviewedRelease($extension, '1.2.0', Review::ACTOR_STAFF, '2026-12-05 00:00:00');
    CatalogCache::flush();

    $this->getJson('/v1/catalog/extensions/routes')->assertOk()
        ->assertJsonPath('latest_release.version', '1.2.0')
        ->assertJsonPath('latest_release.reviewed', true);
});

it('counts a release imported from the old registry as reviewed there', function () {
    $extension = Extension::factory()->published()->withPackages()->free()->create();
    $release = reviewedRelease($extension, '1.0.0', null, '2026-01-01 00:00:00');
    $release->forceFill(['source_uuid' => 'old-bundle-uuid'])->save();

    expect($release->fresh()->wasReviewedByStaff())->toBeTrue()
        ->and(reviewedRelease($extension, '1.0.1', null, '2026-02-01 00:00:00')->wasReviewedByStaff())->toBeFalse();
});
