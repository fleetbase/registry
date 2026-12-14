<?php

namespace App\Support;

/**
 * The version of the service, read from the `version` key of its composer.json.
 *
 * That file is the one place the version is written: a release branch sets it, and the release
 * workflow (.github/workflows/release.yml) refuses to tag unless it matches the branch name.
 */
class ReleaseVersion
{
    /** Reported when the file is missing or names no version, so a broken build is visible. */
    public const UNKNOWN = '0.0.0-unknown';

    public static function read(string $composerFile): string
    {
        $manifest = is_file($composerFile) ? json_decode((string) file_get_contents($composerFile), true) : null;
        $version = is_array($manifest) ? ($manifest['version'] ?? null) : null;

        return is_string($version) && trim($version) !== '' ? trim($version) : self::UNKNOWN;
    }
}
