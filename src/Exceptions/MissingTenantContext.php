<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

/**
 * A tenant-owned record was about to be written with no tenant in context,
 * while strict tenancy is on.
 *
 * Without strict tenancy such a record would be stamped `tenant_id = null`,
 * which makes it a *global* row: visible to every no-tenant code path and, for
 * some models, retrieved for every tenant. In a multi-tenant host that is a
 * leak waiting for a missing context, so strict mode refuses instead.
 * Intentional global writes go through `TenantManager::global()`.
 */
final class MissingTenantContext extends PandoraException
{
    /**
     * @param class-string $model
     */
    public static function forModel(string $model): self
    {
        return new self(
            "Refusing to create [{$model}] without a tenant: strict tenancy is on. "
            .'Run it inside a tenant context, or wrap an intentional global write in TenantManager::global().',
        );
    }
}
