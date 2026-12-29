<?php

declare(strict_types=1);

/*
 * Asserts what a CI leg actually ran, from the JUnit report Pest wrote.
 *
 * Phase 9, criterion 22: "a skipped test is reported as skipped in CI output,
 * and the count is asserted — a leg that stops running must not read as a leg
 * that passed". Pest exits 0 when a test skips, so a leg whose MinIO never
 * came up, or whose database env fell back to SQLite, is green on its own.
 * This script is what turns that into red.
 *
 *   php bin/ci/assert-junit.php check <junit.xml> --leg=<name> --expect-skipped=<n>
 *       [--require-ran=<test file>]...
 *
 *     Fails unless the report holds at least one test, no failures or errors,
 *     exactly <n> skipped tests, and every --require-ran file contributed at
 *     least one test and skipped none of them.
 *
 *   php bin/ci/assert-junit.php totals <junit.xml> <junit.xml>...
 *
 *     Fails unless every report holds the same number of tests. Every leg runs
 *     the same suite; a leg with fewer tests lost some to a load error or a
 *     filter, and a skip count cannot see a test that never registered.
 *
 * Both write a table to $GITHUB_STEP_SUMMARY when it is set, so the skips are
 * on the run page rather than in a log nobody opens.
 *
 * Lives outside tests/ on purpose: it judges the suite, so it must not be
 * part of what it judges. It is analysed by PHPStan with the package.
 */

final class JunitReport
{
    /**
     * @param array<string, array{tests: int, skipped: int}> $files
     */
    private function __construct(
        public readonly string $path,
        public readonly int $tests,
        public readonly int $skipped,
        public readonly int $failures,
        public readonly int $errors,
        public readonly array $files,
        public readonly ?string $inconsistency,
    ) {}

    public static function read(string $path): self
    {
        if (! is_file($path)) {
            throw new RuntimeException("JUnit report not found: {$path}");
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path);
        libxml_use_internal_errors($previous);

        if ($xml === false) {
            throw new RuntimeException("JUnit report is not valid XML: {$path}");
        }

        $files = [];
        $tests = $skipped = $failures = $errors = 0;

        foreach ($xml->xpath('//testcase') ?: [] as $case) {
            // Pest writes `file="tests/X/YTest.php::it does a thing"`; PHPUnit
            // writes the bare path. Either way the part before `::` is the file.
            $file = explode('::', (string) $case['file'], 2)[0];
            $file = $file !== '' ? $file : (string) $case['classname'];

            $files[$file] ??= ['tests' => 0, 'skipped' => 0];
            $files[$file]['tests']++;
            $tests++;

            if (isset($case->skipped)) {
                $files[$file]['skipped']++;
                $skipped++;
            }

            if (isset($case->failure)) {
                $failures++;
            }

            if (isset($case->error)) {
                $errors++;
            }
        }

        ksort($files);

        return new self($path, $tests, $skipped, $failures, $errors, $files, self::inconsistency(
            $xml->testsuite[0] ?? null,
            ['tests' => $tests, 'skipped' => $skipped, 'failures' => $failures, 'errors' => $errors],
        ));
    }

    /**
     * Compare the testcases actually present with the totals the report
     * claims for itself.
     *
     * They disagree in practice: Pest 4.7's JUnit logger drops every later
     * file's testcases after a test fails inside `beforeEach`, while the root
     * totals keep counting. Such a run is red anyway, but its counts are not
     * to be trusted, and saying so beats a summary table that undercounts.
     *
     * @param array<string, int> $counted
     */
    private static function inconsistency(?SimpleXMLElement $root, array $counted): ?string
    {
        if ($root === null) {
            return null;
        }

        $mismatches = [];

        foreach ($counted as $attribute => $count) {
            if (isset($root[$attribute]) && (int) $root[$attribute] !== $count) {
                $mismatches[] = "{$attribute}: report says {$root[$attribute]}, testcases show {$count}";
            }
        }

        return $mismatches === [] ? null : implode('; ', $mismatches);
    }

    /**
     * @return array<string, int>
     */
    public function skippedByFile(): array
    {
        $skipped = [];

        foreach ($this->files as $file => $counts) {
            if ($counts['skipped'] > 0) {
                $skipped[$file] = $counts['skipped'];
            }
        }

        return $skipped;
    }
}

final class AssertJunit
{
    /** @var list<string> */
    private array $summary = [];

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $command = $argv[1] ?? '';
        $arguments = array_slice($argv, 2);

        try {
            $problems = match ($command) {
                'check' => $this->check($arguments),
                'totals' => $this->totals($arguments),
                default => throw new InvalidArgumentException(
                    'Usage: assert-junit.php check <junit.xml> --leg=<name> --expect-skipped=<n> [--require-ran=<file>]...'
                    ."\n       assert-junit.php totals <junit.xml>...",
                ),
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            fwrite(STDERR, $e->getMessage().PHP_EOL);

            return 2;
        }

        $this->flushSummary($problems);

        foreach ($problems as $problem) {
            fwrite(STDERR, "::error::{$problem}".PHP_EOL);
        }

        return $problems === [] ? 0 : 1;
    }

    /**
     * @param list<string> $arguments
     * @return list<string>
     */
    private function check(array $arguments): array
    {
        $path = null;
        $leg = null;
        $expectSkipped = null;
        $requireRan = [];

        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--leg=')) {
                $leg = substr($argument, 6);
            } elseif (str_starts_with($argument, '--expect-skipped=')) {
                $value = substr($argument, 17);

                if (! ctype_digit($value)) {
                    throw new InvalidArgumentException("--expect-skipped must be a whole number, got \"{$value}\".");
                }

                $expectSkipped = (int) $value;
            } elseif (str_starts_with($argument, '--require-ran=')) {
                $requireRan[] = substr($argument, 14);
            } elseif (str_starts_with($argument, '--')) {
                throw new InvalidArgumentException("Unknown option {$argument}.");
            } elseif ($path === null) {
                $path = $argument;
            } else {
                throw new InvalidArgumentException("Unexpected argument {$argument}.");
            }
        }

        if ($path === null || $leg === null || $leg === '' || $expectSkipped === null) {
            throw new InvalidArgumentException('check needs a report path, --leg and --expect-skipped.');
        }

        $report = JunitReport::read($path);
        $problems = [];

        if ($report->inconsistency !== null) {
            $problems[] = "[{$leg}] the JUnit report contradicts itself ({$report->inconsistency}); "
                .'its counts are unreliable — read the Pest log for this leg.';
        }

        if ($report->tests === 0) {
            $problems[] = "[{$leg}] the report holds no tests at all.";
        }

        if ($report->failures > 0 || $report->errors > 0) {
            $problems[] = "[{$leg}] {$report->failures} failure(s) and {$report->errors} error(s) in the report.";
        }

        if ($report->skipped !== $expectSkipped) {
            $problems[] = "[{$leg}] expected exactly {$expectSkipped} skipped test(s), found {$report->skipped}. "
                .'A skip that appeared is a test that stopped running; one that disappeared means the '
                .'expectation is stale. Either way, look before changing the number.';
        }

        foreach ($requireRan as $file) {
            $counts = $report->files[$file] ?? null;

            if ($counts === null || $counts['tests'] === 0) {
                $problems[] = "[{$leg}] {$file} must run on this leg but contributed no tests.";
            } elseif ($counts['skipped'] > 0) {
                $problems[] = "[{$leg}] {$file} must run on this leg but skipped {$counts['skipped']} of {$counts['tests']}.";
            }
        }

        $this->summary[] = "### Tests · {$leg}";
        $this->summary[] = '';
        $this->summary[] = "{$report->tests} tests, {$report->skipped} skipped (expected {$expectSkipped}), "
            ."{$report->failures} failures, {$report->errors} errors.";
        $this->summary[] = '';

        $skipped = $report->skippedByFile();

        if ($skipped !== []) {
            $this->summary[] = '| Skipped in | Count |';
            $this->summary[] = '|---|---:|';

            foreach ($skipped as $file => $count) {
                $this->summary[] = "| `{$file}` | {$count} |";
            }

            $this->summary[] = '';
        }

        if ($requireRan !== []) {
            $this->summary[] = '| Must run here | Ran | Skipped |';
            $this->summary[] = '|---|---:|---:|';

            foreach ($requireRan as $file) {
                $counts = $report->files[$file] ?? ['tests' => 0, 'skipped' => 0];
                $this->summary[] = "| `{$file}` | ".($counts['tests'] - $counts['skipped'])." | {$counts['skipped']} |";
            }

            $this->summary[] = '';
        }

        echo "[{$leg}] {$report->tests} tests, {$report->skipped} skipped (expected {$expectSkipped}).".PHP_EOL;

        return $problems;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function totals(array $paths): array
    {
        if (count($paths) < 2) {
            throw new InvalidArgumentException('totals needs at least two reports to compare.');
        }

        $totals = [];

        foreach ($paths as $path) {
            $totals[$path] = JunitReport::read($path)->tests;
        }

        $this->summary[] = '### Test count per leg';
        $this->summary[] = '';
        $this->summary[] = '| Report | Tests |';
        $this->summary[] = '|---|---:|';

        foreach ($totals as $path => $tests) {
            $this->summary[] = "| `{$path}` | {$tests} |";
            echo "{$path}: {$tests} tests".PHP_EOL;
        }

        $this->summary[] = '';

        if (count(array_unique($totals)) === 1) {
            return [];
        }

        return ['The legs did not run the same number of tests: '.implode(', ', array_map(
            static fn (string $path, int $tests): string => basename($path).'='.$tests,
            array_keys($totals),
            $totals,
        )).'.'];
    }

    /**
     * @param list<string> $problems
     */
    private function flushSummary(array $problems): void
    {
        $target = getenv('GITHUB_STEP_SUMMARY');

        if (! is_string($target) || $target === '') {
            return;
        }

        $lines = $this->summary;

        foreach ($problems as $problem) {
            $lines[] = "> **Failed:** {$problem}";
        }

        file_put_contents($target, implode(PHP_EOL, $lines).PHP_EOL.PHP_EOL, FILE_APPEND);
    }
}

/** @var list<string> $argv */
exit((new AssertJunit)->run($argv));
