<?php

declare(strict_types=1);

use Pandora\Agents\Agent;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Exceptions\MissingTenantContext;
use Pandora\Tests\Support\MakesRuns;

uses(MakesRuns::class);

/**
 * Strict tenancy (`pandora.tenancy.strict`).
 *
 * Without it, a null tenant disables every tenant scope: right for a
 * single-tenant app, and a cross-tenant leak in a multi-tenant one the moment
 * any code path runs without a context. Strict mode makes that path fail
 * closed instead.
 */
function strictTenancy(bool $strict = true): TenantManager
{
    config()->set('pandora.tenancy.strict', $strict);
    app()->forgetInstance(TenantManager::class);

    return app(TenantManager::class);
}

/**
 * @return array{acme: Agent, globex: Agent}
 */
function agentsInTwoTenants(object $test): array
{
    return [
        'acme' => inTenant('acme', fn () => $test->makeAgent(['name' => 'Acme agent'])),
        'globex' => inTenant('globex', fn () => $test->makeAgent(['name' => 'Globex agent'])),
    ];
}

it('is off by default, so a null tenant sees every tenant (single-tenant behaviour)', function (): void {
    expect(strictTenancy(false)->strict())->toBeFalse();
    agentsInTwoTenants($this);

    expect(Agent::query()->count())->toBe(2);
});

it('shows a null tenant only global rows when strict', function (): void {
    agentsInTwoTenants($this);
    $tenants = strictTenancy();
    $global = $tenants->global(fn () => $this->makeAgent(['name' => 'Global agent']));

    expect($global->tenant_id)->toBeNull()
        ->and(Agent::query()->pluck('name')->all())->toBe(['Global agent']);
});

it('keeps a tenant to its own rows when strict', function (): void {
    agentsInTwoTenants($this);
    strictTenancy();

    expect(inTenant('acme', fn () => Agent::query()->pluck('name')->all()))->toBe(['Acme agent']);
});

it('refuses to create a tenant-owned row without a tenant when strict', function (): void {
    strictTenancy();

    expect(fn () => $this->makeAgent())->toThrow(MissingTenantContext::class);
    expect(Agent::acrossAllTenants()->count())->toBe(0);
});

it('refuses an explicit null-tenant context too, unless it is global()', function (): void {
    $tenants = strictTenancy();

    expect(fn () => $tenants->with(null, fn () => $this->makeAgent()))->toThrow(MissingTenantContext::class);
    expect($tenants->global(fn () => $this->makeAgent())->tenant_id)->toBeNull();
});

it('stamps the tenant normally inside global() when a tenant is entered again', function (): void {
    $tenants = strictTenancy();

    $agent = $tenants->global(fn () => inTenant('acme', fn () => $this->makeAgent()));

    expect($agent->tenant_id)->toBe('acme')
        ->and($tenants->writingGlobally())->toBeFalse();
});

it('leaves the explicit cross-tenant path alone when strict', function (): void {
    agentsInTwoTenants($this);
    strictTenancy();

    expect(Agent::acrossAllTenants()->count())->toBe(2);
});

it('reports strict tenancy in pandora:status', function (): void {
    config()->set('pandora.tenancy.strict', true);

    $this->artisan('pandora:status')->expectsOutputToContain('enabled (strict)')->assertSuccessful();
});
