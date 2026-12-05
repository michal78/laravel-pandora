<?php

declare(strict_types=1);

namespace Pandora\Tests\Support;

use RuntimeException;

/**
 * The version the release workflow would tag, read the way it reads it.
 *
 * `.github/workflows/release.yml` decides the release from the first
 * `## vX.Y.Z[-pre.release]` heading in CHANGELOG.md, with a `grep -oP`
 * pattern. This class does not keep its own copy of that pattern: it lifts
 * the pattern out of the workflow file, so the version `Pandora::VERSION` is
 * held to and the tag the workflow cuts cannot drift apart. A test that kept
 * a private regex stopped at the patch number for an RC heading
 * (`## v1.0.0-rc.1` read as `1.0.0`) while the workflow tagged
 * `v1.0.0-rc.1`.
 */
final class ChangelogVersion
{
    public static function workflowPath(): string
    {
        return dirname(__DIR__, 2).'/.github/workflows/release.yml';
    }

    /**
     * The `grep -oP` pattern the workflow's version step runs.
     */
    public static function workflowPattern(): string
    {
        $workflow = (string) file_get_contents(self::workflowPath());

        if (preg_match('/version="\$\(grep -m1 -oP \'([^\']+)\' CHANGELOG\.md/', $workflow, $match) !== 1) {
            throw new RuntimeException('The release workflow no longer reads the version with grep -oP.');
        }

        return $match[1];
    }

    /**
     * The version the workflow would release from this changelog text, or
     * null where the workflow would fail.
     *
     * Mirrors both halves of the step: the first line the pattern matches
     * (`grep -m1`), and the guard that the first `## v<digit>` heading is
     * that same heading, so a malformed newer heading is refused rather than
     * stepped over in favour of an older one.
     */
    public static function parse(string $changelog, ?string $pattern = null): ?string
    {
        $pattern ??= self::workflowPattern();

        // `grep` works line by line, so `^` and `$` are per line here too.
        if (preg_match('~'.$pattern.'~m', $changelog, $match) !== 1) {
            return null;
        }

        $version = $match[0];

        preg_match('~^## v[0-9].*~m', $changelog, $first);
        $first = rtrim($first[0] ?? '', "\r");

        if ($first !== '## v'.$version && ! str_starts_with($first, '## v'.$version.' ')) {
            return null;
        }

        return $version;
    }
}
