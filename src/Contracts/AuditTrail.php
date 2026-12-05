<?php

declare(strict_types=1);

namespace Pandora\Contracts;

use Pandora\Audit\Data\AuditEntry;
use Pandora\Audit\Data\AuditPage;
use Pandora\Audit\Data\AuditQuery;
use Pandora\Exceptions\AuthorizationDenied;

/**
 * The public way for a host to write to and read Pandora's audit log.
 *
 * Writing stamps the current tenant, actor, correlation id and request, and
 * redacts metadata, exactly as Pandora's own entries are recorded. That makes
 * one log for the agent runtime and the host application.
 *
 * Reading is scoped to the current tenant (never a parameter) and requires the
 * current actor to hold `pandora.audit.view`. Entries come back as immutable
 * DTOs, never as models a caller could save.
 */
interface AuditTrail
{
    /**
     * @param array<string, mixed> $metadata
     */
    public function record(
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        string $severity = 'info',
        array $metadata = [],
    ): AuditEntry;

    /**
     * Newest first.
     *
     * @throws AuthorizationDenied when the current actor lacks `audit.view`
     */
    public function paginate(AuditQuery $query, int $perPage = 50, int $page = 1): AuditPage;
}
