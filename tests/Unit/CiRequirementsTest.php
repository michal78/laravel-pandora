<?php

declare(strict_types=1);

use Pandora\Tests\Support\CiRequirements;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\SkippedWithMessageException;

/**
 * Phase 9, criterion 22 — a leg that stops running must not read as a leg
 * that passed.
 *
 * Every infrastructure skip site goes through `CiRequirements::skipUnless()`.
 * These pin the one behaviour the criterion rests on: a capability the leg
 * declared turns the skip into a failure.
 */
it('skips when the capability is missing and not required', function (): void {
    $requirements = CiRequirements::fromString('');

    expect(fn () => $requirements->skipUnless('s3', false, 'no endpoint'))
        ->toThrow(SkippedWithMessageException::class, 'no endpoint');
});

it('fails instead of skipping when the leg requires the capability', function (): void {
    $requirements = CiRequirements::fromString('server-db, s3');
    $caught = null;

    try {
        $requirements->skipUnless('s3', false, 'no endpoint');
    } catch (AssertionFailedError $failure) {
        $caught = $failure;
    }

    // A skip is an AssertionFailedError too; which one arrives is the point.
    expect($caught)->toBeInstanceOf(AssertionFailedError::class)
        ->and($caught)->not->toBeInstanceOf(SkippedWithMessageException::class)
        ->and($caught?->getMessage())->toContain('requires "s3"')
        ->and($caught?->getMessage())->toContain('no endpoint');
});

it('does nothing when the capability is available, required or not', function (): void {
    CiRequirements::fromString('pgvector')->skipUnless('pgvector', true, 'unused');
    CiRequirements::fromString('')->skipUnless('pgvector', true, 'unused');

    expect(true)->toBeTrue();
});

it('only requires what the leg names', function (): void {
    $requirements = CiRequirements::fromString(' server-db ,pgvector,');

    expect($requirements->required())->toBe(['server-db', 'pgvector'])
        ->and($requirements->requires('server-db'))->toBeTrue()
        ->and($requirements->requires('s3'))->toBeFalse();
});

it('refuses an unknown capability rather than requiring nothing', function (): void {
    expect(fn () => CiRequirements::fromString('server-db,pgvectr'))
        ->toThrow(InvalidArgumentException::class, 'pgvectr')
        ->and(fn () => CiRequirements::fromString('')->requires('minio'))
        ->toThrow(InvalidArgumentException::class, 'minio');
});
