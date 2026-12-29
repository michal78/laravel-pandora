<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Phase 9, criterion 22 — the CI step that asserts the skip count.
 *
 * `bin/ci/assert-junit.php` is what makes a leg red when tests that should
 * have run were skipped instead. It runs after the suite in CI, so nothing
 * else would notice if it started passing everything; these run it against
 * hand-written reports in the shape Pest writes.
 */
function junitFixture(string $cases): string
{
    $path = sys_get_temp_dir().'/pandora-junit-'.bin2hex(random_bytes(6)).'.xml';

    file_put_contents($path, <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="Pandora">
            {$cases}
          </testsuite>
        </testsuites>
        XML);

    return $path;
}

function junitCase(string $file, string $name, string $outcome = ''): string
{
    $body = match ($outcome) {
        'skipped' => '<skipped/>',
        'failure' => '<failure type="x">boom</failure>',
        default => '',
    };

    return "<testcase name=\"{$name}\" file=\"{$file}::{$name}\" class=\"X\" classname=\"X\">{$body}</testcase>";
}

/**
 * @param list<string> $arguments
 * @return array{0: int, 1: string}
 */
function assertJunit(array $arguments): array
{
    $process = new Process(
        [PHP_BINARY, __DIR__.'/../../bin/ci/assert-junit.php', ...$arguments],
        env: ['GITHUB_STEP_SUMMARY' => ''],
    );
    $process->run();

    return [(int) $process->getExitCode(), $process->getOutput().$process->getErrorOutput()];
}

beforeEach(function (): void {
    $this->report = junitFixture(implode("\n", [
        junitCase('tests/Memory/PgvectorTest.php', 'one'),
        junitCase('tests/Memory/PgvectorTest.php', 'two'),
        junitCase('tests/Workspaces/StorageContractTest.php', 'three', 'skipped'),
        junitCase('tests/Unit/FooTest.php', 'four'),
    ]));
});

it('passes when the skip count matches and required files ran', function (): void {
    [$code, $output] = assertJunit([
        'check', $this->report, '--leg=pgvector', '--expect-skipped=1',
        '--require-ran=tests/Memory/PgvectorTest.php',
    ]);

    expect($code)->toBe(0, $output)
        ->and($output)->toContain('4 tests, 1 skipped (expected 1)');
});

it('fails on a skip count that does not match', function (): void {
    [$code, $output] = assertJunit(['check', $this->report, '--leg=sqlite', '--expect-skipped=0']);

    expect($code)->toBe(1)
        ->and($output)->toContain('expected exactly 0 skipped test(s), found 1');
});

it('fails when a file that must run here skipped', function (): void {
    [$code, $output] = assertJunit([
        'check', $this->report, '--leg=object-storage', '--expect-skipped=1',
        '--require-ran=tests/Workspaces/StorageContractTest.php',
    ]);

    expect($code)->toBe(1)
        ->and($output)->toContain('StorageContractTest.php must run on this leg but skipped 1 of 1');
});

it('fails when a file that must run here never registered', function (): void {
    [$code, $output] = assertJunit([
        'check', $this->report, '--leg=mysql', '--expect-skipped=1',
        '--require-ran=tests/Security/ExactlyOnceUnderLockTest.php',
    ]);

    expect($code)->toBe(1)
        ->and($output)->toContain('ExactlyOnceUnderLockTest.php must run on this leg but contributed no tests');
});

it('fails on a report with failures, or with no tests at all', function (): void {
    $failing = junitFixture(junitCase('tests/Unit/FooTest.php', 'x', 'failure'));
    $empty = junitFixture('');

    expect(assertJunit(['check', $failing, '--leg=a', '--expect-skipped=0'])[0])->toBe(1)
        ->and(assertJunit(['check', $empty, '--leg=a', '--expect-skipped=0'])[0])->toBe(1);
});

it('distrusts a report whose totals contradict its testcases', function (): void {
    // The shape Pest 4.7 writes after a failure inside beforeEach: later
    // files' testcases vanish while the root keeps counting.
    $path = sys_get_temp_dir().'/pandora-junit-'.bin2hex(random_bytes(6)).'.xml';
    file_put_contents($path, '<?xml version="1.0"?><testsuites>'
        .'<testsuite name="all" tests="1" failures="3" errors="0" skipped="0">'
        .junitCase('tests/Unit/FooTest.php', 'x', 'failure')
        .'</testsuite></testsuites>');

    [$code, $output] = assertJunit(['check', $path, '--leg=a', '--expect-skipped=0']);

    expect($code)->toBe(1)
        ->and($output)->toContain('report contradicts itself (failures: report says 3, testcases show 1)');
});

it('compares the test count across legs', function (): void {
    $same = junitFixture(implode("\n", array_map(
        fn (int $i): string => junitCase('tests/Unit/FooTest.php', "t{$i}"),
        range(1, 4),
    )));
    $fewer = junitFixture(junitCase('tests/Unit/FooTest.php', 'only'));

    expect(assertJunit(['totals', $this->report, $same])[0])->toBe(0);

    [$code, $output] = assertJunit(['totals', $this->report, $same, $fewer]);

    expect($code)->toBe(1)
        ->and($output)->toContain('did not run the same number of tests');
});

it('refuses to run without the arguments it needs', function (): void {
    expect(assertJunit(['check', $this->report, '--leg=a'])[0])->toBe(2)
        ->and(assertJunit(['check', '/nonexistent.xml', '--leg=a', '--expect-skipped=0'])[0])->toBe(2)
        ->and(assertJunit(['nonsense'])[0])->toBe(2);
});
