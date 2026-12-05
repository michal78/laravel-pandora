<?php

declare(strict_types=1);

namespace Pandora\Audit\Data;

use Carbon\CarbonImmutable;

/**
 * Filters for reading the audit log. Deliberately has no tenant field: the
 * tenant is always the current one.
 */
final readonly class AuditQuery
{
    public function __construct(
        public ?string $actionPrefix = null,
        public ?string $actorId = null,
        public ?string $targetType = null,
        public ?string $targetId = null,
        public ?string $runId = null,
        public ?string $severity = null,
        public ?CarbonImmutable $since = null,
        public ?CarbonImmutable $until = null,
    ) {}
}
