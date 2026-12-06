<?php

declare(strict_types=1);

namespace Pandora\Core\Tenancy;

use Pandora\Contracts\TenantResolver;
use Pandora\Support\ConfigFlag;

/**
 * Holds the tenant for the current process.
 *
 * Queued jobs carry their tenant explicitly and re-enter it through `with()`,
 * because the request the tenant was originally resolved from is long gone by
 * the time a worker picks the job up.
 */
final class TenantManager implements TenantResolver
{
    private ?TenantContext $override = null;

    private bool $overridden = false;

    private bool $writingGlobally = false;

    private readonly bool $strict;

    /**
     * @param bool|int|string|null $strict When on, a null tenant fails closed:
     *                                     tenant scopes match only global
     *                                     (null-tenant) rows, and creating a
     *                                     tenant-owned row without a tenant
     *                                     throws unless it is inside global().
     *                                     See `pandora.tenancy.strict`. Read
     *                                     as an operator wrote it --
     *                                     `off`/`no`/`0` are off, not the
     *                                     truthy strings a `(bool)` cast
     *                                     makes of them -- via ConfigFlag.
     */
    public function __construct(
        private readonly TenantResolver $resolver,
        bool|int|string|null $strict = false,
    ) {
        $this->strict = ConfigFlag::cast($strict, false);
    }

    public function strict(): bool
    {
        return $this->strict;
    }

    /**
     * Run a callback that intentionally writes global (null-tenant) rows, such
     * as an operator seeding installation-wide memory or a deployment-wide
     * credential. Outside strict mode this is a plain no-tenant context.
     */
    public function global(\Closure $callback): mixed
    {
        $previous = $this->writingGlobally;
        $this->writingGlobally = true;

        try {
            return $this->with(null, $callback);
        } finally {
            $this->writingGlobally = $previous;
        }
    }

    public function writingGlobally(): bool
    {
        return $this->writingGlobally;
    }

    public function current(): ?TenantContext
    {
        return $this->overridden ? $this->override : $this->resolver->current();
    }

    public function currentId(): ?string
    {
        return $this->current()?->id;
    }

    public function with(?TenantContext $tenant, \Closure $callback): mixed
    {
        $previousOverride = $this->override;
        $previouslyOverridden = $this->overridden;

        $this->override = $tenant;
        $this->overridden = true;

        try {
            return $callback();
        } finally {
            $this->override = $previousOverride;
            $this->overridden = $previouslyOverridden;
        }
    }
}
