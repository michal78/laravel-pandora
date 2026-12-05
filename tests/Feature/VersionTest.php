<?php

declare(strict_types=1);

use Pandora\Pandora;

/**
 * The release workflow tags whatever the first `## vX.Y.Z` heading in the
 * CHANGELOG names. This holds `Pandora::VERSION` to the same heading, so the
 * version a host sees in `pandora:status` and the control center is the
 * version they installed -- not, as it was through v0.2.2, `0.1.0-dev`.
 */
function releasedVersion(): string
{
    $changelog = (string) file_get_contents(dirname(__DIR__, 2).'/CHANGELOG.md');

    expect(preg_match('/^## v(\d+\.\d+\.\d+)\b/m', $changelog, $match))->toBe(1);

    return $match[1];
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
