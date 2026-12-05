<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Pandora\Tests\Support\CiRequirements;
use Pandora\Tests\Support\Concurrency\TestDatabase;

/**
 * Phase 9, criterion 23 — a matrix leg genuinely exercises its engine.
 *
 * `TestDatabase` falls back to in-memory SQLite whenever `DB_CONNECTION` is
 * unset or `testing`, which is right locally and dangerous in CI: a leg whose
 * env block lost a line would run the whole suite on SQLite, go green, and
 * still be called "mysql" in the checks list. Each leg therefore declares the
 * driver it is for in `PANDORA_CI_EXPECT_DRIVER`, and this test holds the
 * connection to it.
 *
 * Locally the variable is unset and the expectation is the driver the suite's
 * own config resolved — still a real check, because it is the connection the
 * tests actually got, not the one they were configured for.
 */
it('runs on the database driver this leg declares', function (): void {
    $declared = getenv('PANDORA_CI_EXPECT_DRIVER');
    $expected = is_string($declared) && $declared !== ''
        ? $declared
        : (string) TestDatabase::connectionConfig()['driver'];

    expect(DB::connection()->getDriverName())->toBe($expected);
});

it('is on an engine that can host what the leg requires', function (): void {
    // Parsing throws on an unknown capability name, so a typo in a workflow
    // fails here rather than requiring nothing.
    $requirements = CiRequirements::current();
    $driver = DB::connection()->getDriverName();

    expect(! $requirements->requires('server-db') || $driver !== 'sqlite')->toBeTrue(
        "This leg requires server-db but is running on {$driver}.",
    )->and(! $requirements->requires('pgvector') || $driver === 'pgsql')->toBeTrue(
        "This leg requires pgvector but is running on {$driver}.",
    );
});
