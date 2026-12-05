<?php

declare(strict_types=1);

namespace Pandora\Core\Tenancy\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Exceptions\MissingTenantContext;

/**
 * Scopes a model to the current tenant and stamps `tenant_id` on create.
 *
 * With the default null resolver both behaviours are inert, so single-tenant
 * applications pay nothing. When a tenant IS resolved the scope is applied
 * unconditionally -- including to direct `find()` calls, which is where
 * cross-tenant leaks usually come from.
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('pandora_tenant', function (Builder $query): void {
            $tenants = app(TenantManager::class);
            $tenantId = $tenants->currentId();
            $column = $query->getModel()->getTable().'.tenant_id';

            if ($tenantId !== null) {
                $query->where($column, $tenantId);
            } elseif ($tenants->strict()) {
                // Fail closed: with no tenant, see only global rows, never
                // every tenant's. Cross-tenant paths use acrossAllTenants().
                $query->whereNull($column);
            }
        });

        static::creating(function (self $model): void {
            if ($model->tenant_id === null) {
                $tenants = app(TenantManager::class);
                $model->tenant_id = $tenants->currentId();

                if ($model->tenant_id === null && $tenants->strict() && ! $tenants->writingGlobally()) {
                    throw MissingTenantContext::forModel($model::class);
                }
            }
        });
    }

    /**
     * Escape the tenant scope. Every call site is a potential cross-tenant
     * leak, so this is deliberately verbose and greppable.
     *
     * Left un-generic on purpose: `Builder<static>` does not type-check,
     * because Eloquent's `TModel` is not covariant. A model that needs the
     * precise type overrides this with `Builder<self>` -- see `MemoryItem`.
     */
    public static function acrossAllTenants(): Builder
    {
        return static::query()->withoutGlobalScope('pandora_tenant');
    }
}
