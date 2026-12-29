<?php

declare(strict_types=1);

use Pandora\Agents\Agent;
use Pandora\Core\Tenancy\NullTenantResolver;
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
    strictTenancy();

    $this->artisan('pandora:status')->expectsOutputToContain('single-tenant, strict')->assertSuccessful();
});

/**
 * `(bool) 'off'` is true. The strict switch used to be read with a plain cast,
 * so `PANDORA_TENANCY_STRICT=off` (or `no`, or `0` -- which env() leaves as
 * strings) turned strict mode ON, the opposite of what the operator wrote.
 */
it('reads the strict switch as an operator wrote it', function (mixed $value, bool $strict): void {
    expect((new TenantManager(new NullTenantResolver, $value))->strict())->toBe($strict);
})->with([
    'off' => ['off', false],
    'no' => ['no', false],
    'string false' => ['false', false],
    'string zero' => ['0', false],
    'empty' => ['', false],
    'null' => [null, false],
    'on' => ['on', true],
    'yes' => ['yes', true],
    'string one' => ['1', true],
    'bool true' => [true, true],
    'int one' => [1, true],
    'typo falls back to off' => ['sometimes', false],
]);

/**
 * `pandora.tenancy.enabled` gates nothing in the package. Status used to print
 * "enabled" from it alone, describing multi-tenancy that was not happening:
 * tenancy is the bound resolver, and the null resolver is single-tenant.
 */
it('does not report tenancy as enabled from the unused enabled flag', function (): void {
    config()->set('pandora.tenancy.enabled', true);
    strictTenancy(false);

    $this->artisan('pandora:status')
        ->expectsOutputToContain('single-tenant')
        ->doesntExpectOutputToContain('multi-tenant')
        ->assertSuccessful();
});

/**
 * The container builds the manager, so the switch has to reach it unconverted:
 * a `(bool)` cast in the binding turned `off` into strict mode before the
 * manager ever saw the word.
 */
it('reads the configured strict switch through the container binding', function (): void {
    config()->set('pandora.tenancy.strict', 'off');
    app()->forgetInstance(TenantManager::class);

    expect(app(TenantManager::class)->strict())->toBeFalse();

    config()->set('pandora.tenancy.strict', 'on');
    app()->forgetInstance(TenantManager::class);

    expect(app(TenantManager::class)->strict())->toBeTrue();
});
