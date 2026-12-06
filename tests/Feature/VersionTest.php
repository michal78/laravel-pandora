<?php

declare(strict_types=1);

use Pandora\Pandora;
use Pandora\Tests\Support\ChangelogVersion;

/**
 * The release workflow tags whatever the first `## vX.Y.Z[-pre.release]`
 * heading in the CHANGELOG names. This holds `Pandora::VERSION` to the same
 * heading, so the version a host sees in `pandora:status` and the control
 * center is the version they installed -- not, as it was through v0.2.2,
 * `0.1.0-dev`.
 *
 * Parsed with the workflow's own pattern (`ChangelogVersion`). This file used
 * to carry a private `\d+\.\d+\.\d+\b`, which reads `## v1.0.0-rc.1` as
 * `1.0.0` while the workflow tags `v1.0.0-rc.1` -- so an RC would have been
 * held to the wrong VERSION, green.
 */
function releasedVersion(): string
{
    $version = ChangelogVersion::parse((string) file_get_contents(dirname(__DIR__, 2).'/CHANGELOG.md'));

    expect($version)->not->toBeNull();

    return (string) $version;
}

it('reports the version of the latest release heading in the changelog', function (): void {
    expect(Pandora::VERSION)->toBe(releasedVersion())
        ->and(app(Pandora::class)->version())->toBe(releasedVersion())
        ->and(\Pandora\Facades\Pandora::version())->toBe(releasedVersion());
});

it('shows that version in the status command', function (): void {
    $this->artisan('pandora:status')
        ->expectsOutputToContain(releasedVersion())
        ->assertSuccessful();
});
