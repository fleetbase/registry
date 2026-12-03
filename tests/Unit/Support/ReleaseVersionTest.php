<?php

use App\Support\ReleaseVersion;

function composerFileWith(string $contents): string
{
    $file = tempnam(sys_get_temp_dir(), 'composer-');
    file_put_contents($file, $contents);

    return $file;
}

it('reads the version from composer.json', function () {
    $file = composerFileWith('{"name": "fleetbase/registry", "version": " 2.4.1 "}');

    expect(ReleaseVersion::read($file))->toBe('2.4.1');

    unlink($file);
});

it('reports an unknown version when the file names none', function (string $contents) {
    $file = composerFileWith($contents);

    expect(ReleaseVersion::read($file))->toBe(ReleaseVersion::UNKNOWN);

    unlink($file);
})->with([
    'no version key' => ['{"name": "fleetbase/registry"}'],
    'empty version' => ['{"version": ""}'],
    'version is not a string' => ['{"version": 2}'],
    'not json' => ['not json'],
    'not an object' => ['"2.0.0"'],
]);

it('reports an unknown version when the file is missing', function () {
    expect(ReleaseVersion::read(sys_get_temp_dir().'/no-such-composer.json'))->toBe(ReleaseVersion::UNKNOWN);
});

it('ships a composer.json that names a release version', function () {
    $version = ReleaseVersion::read(dirname(__DIR__, 3).'/composer.json');

    expect($version)->toMatch('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/')
        ->and(config('registry.version'))->toBe($version);
});
