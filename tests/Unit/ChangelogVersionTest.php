<?php

declare(strict_types=1);

use Pandora\Tests\Support\ChangelogVersion;

/**
 * `VersionTest` holds `Pandora::VERSION` to the version the release workflow
 * would tag. This holds that parsing to the workflow's own rules, against the
 * headings a release actually uses -- including the pre-release one the old
 * private pattern truncated to `1.0.0`.
 */
function changelogWith(string $heading): string
{
    return "# Changelog\n\n## Unreleased\n\n- Something.\n\n{$heading}\n\n- Shipped.\n\n## v0.1.0 — 2026-01-01\n";
}

it('reads a full release heading', function (): void {
    expect(ChangelogVersion::parse(changelogWith('## v1.0.0 — 2026-12-20')))->toBe('1.0.0');
});

it('reads a pre-release heading whole, as the workflow tags it', function (): void {
    expect(ChangelogVersion::parse(changelogWith('## v1.0.0-rc.1 — 2026-12-10')))->toBe('1.0.0-rc.1');
});

it('reads the current release heading', function (): void {
    expect(ChangelogVersion::parse(changelogWith('## v0.2.2 — 2026-12-05')))->toBe('0.2.2');
});

it('reads a bare heading with nothing after the version', function (): void {
    expect(ChangelogVersion::parse(changelogWith('## v1.0.0-rc.2')))->toBe('1.0.0-rc.2');
});

it('reads a pre-release whose identifiers contain hyphens, as SemVer allows', function (string $heading, string $version): void {
    expect(ChangelogVersion::parse(changelogWith($heading)))->toBe($version);
})->with([
    'hyphen inside a dotted identifier' => ['## v1.0.0-rc-test.1 — 2026-12-10', '1.0.0-rc-test.1'],
    'hyphen inside a single identifier' => ['## v1.0.0-alpha-beta — 2026-12-10', '1.0.0-alpha-beta'],
]);

it('refuses a heading the workflow refuses rather than stepping over it', function (string $heading): void {
    // The workflow fails on these; a parser that fell through to the older
    // `## v0.1.0` heading below would hold VERSION to a release already cut.
    expect(ChangelogVersion::parse(changelogWith($heading)))->toBeNull();
})->with([
    'build metadata' => '## v1.0.0+build.5 — 2026-12-10',
    'unseparated pre-release' => '## v1.0.0rc1 — 2026-12-10',
]);

it('takes its pattern from the release workflow itself', function (): void {
    // The point of the helper: one pattern, owned by the workflow. If the step
    // stops using grep -oP this fails rather than the two quietly diverging.
    $pattern = ChangelogVersion::workflowPattern();

    expect($pattern)->toStartWith('^## v')
        ->and((string) file_get_contents(ChangelogVersion::workflowPath()))->toContain("grep -m1 -oP '{$pattern}' CHANGELOG.md");
});
