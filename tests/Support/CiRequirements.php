<?php

declare(strict_types=1);

namespace Pandora\Tests\Support;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;

/**
 * What the current CI leg has promised to exercise.
 *
 * Every infrastructure-dependent test in this suite SKIPS when its
 * infrastructure is absent, and that is right on a laptop: a contributor
 * without MinIO should see "skipped", not a red suite. It is wrong in CI. A
 * leg that exists to run the pgvector tests and quietly skips them — because
 * the image changed, the extension failed to install, or an env var was
 * renamed — reads exactly like a leg that passed.
 *
 * So a leg declares what it is for, in `PANDORA_CI_REQUIRES` (a comma list of
 * {@see self::CAPABILITIES}), and every skip site goes through
 * {@see self::skipUnless()}. A capability the leg did not declare skips as
 * before; one it did declare FAILS the test instead. Unset — the local case —
 * nothing is required and nothing changes.
 *
 * An unknown name in the variable is itself a failure: a typo there would
 * silently require nothing, which is the bug this class exists to prevent.
 */
final class CiRequirements
{
    /**
     * `server-db` — a shared server engine: row locks and real concurrency.
     * `pgvector`  — PostgreSQL with the vector extension installed.
     * `s3`        — a reachable S3-compatible endpoint.
     */
    public const array CAPABILITIES = ['server-db', 'pgvector', 's3'];

    /**
     * @param list<string> $required
     */
    private function __construct(private readonly array $required) {}

    public static function current(): self
    {
        $raw = getenv('PANDORA_CI_REQUIRES');

        return self::fromString(is_string($raw) ? $raw : '');
    }

    public static function fromString(string $raw): self
    {
        $names = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $name): bool => $name !== '',
        ));

        foreach ($names as $name) {
            if (! in_array($name, self::CAPABILITIES, true)) {
                throw new InvalidArgumentException(sprintf(
                    'PANDORA_CI_REQUIRES names an unknown capability "%s"; known: %s.',
                    $name,
                    implode(', ', self::CAPABILITIES),
                ));
            }
        }

        return new self($names);
    }

    public function requires(string $capability): bool
    {
        $this->assertKnown($capability);

        return in_array($capability, $this->required, true);
    }

    /**
     * @return list<string>
     */
    public function required(): array
    {
        return $this->required;
    }

    /**
     * Skip the running test unless `$available` — or fail it, when this leg
     * declared `$capability` as something it must exercise.
     */
    public function skipUnless(string $capability, bool $available, string $reason): void
    {
        if ($available) {
            return;
        }

        if ($this->requires($capability)) {
            Assert::fail(sprintf(
                'This CI leg requires "%s" (PANDORA_CI_REQUIRES), but it is unavailable: %s',
                $capability,
                $reason,
            ));
        }

        Assert::markTestSkipped($reason);
    }

    private function assertKnown(string $capability): void
    {
        if (! in_array($capability, self::CAPABILITIES, true)) {
            throw new InvalidArgumentException(sprintf('Unknown CI capability "%s".', $capability));
        }
    }
}
