<?php

declare(strict_types=1);

use Pandora\Agents\AgentRegistry;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Tests\Fixtures\EchoAgent;
use Pandora\Tests\Support\MakesRuns;

uses(MakesRuns::class);

/**
 * The registry is a singleton that outlives a tenant switch (queue worker,
 * console loop, Octane). Slugs are unique only per tenant. Its cache used to
 * be keyed by slug alone, so the second tenant to ask for "support" got the
 * first tenant's agent.
 */
it('resolves the same database slug to each tenant\'s own agent', function (): void {
    inTenant('acme', fn () => $this->makeAgent(['slug' => 'support', 'name' => 'Acme support']));
    inTenant('globex', fn () => $this->makeAgent(['slug' => 'support', 'name' => 'Globex support']));
    $registry = app(AgentRegistry::class);

    $first = inTenant('acme', fn () => $registry->get('support'));
    $second = inTenant('globex', fn () => $registry->get('support'));

    expect($first->name)->toBe('Acme support')
        ->and($second->name)->toBe('Globex support')
        ->and($second->getAttribute('tenant_id'))->toBe('globex');
});

it('syncs a class definition into every tenant that uses it', function (): void {
    $registry = app(AgentRegistry::class)->define(EchoAgent::class);
    $slug = array_key_first($registry->definitions());

    $acme = inTenant('acme', fn () => $registry->get($slug));
    $globex = inTenant('globex', fn () => $registry->get($slug));

    expect($acme->getAttribute('tenant_id'))->toBe('acme')
        ->and($globex->getAttribute('tenant_id'))->toBe('globex')
        ->and($acme->getKey())->not->toBe($globex->getKey());
});

it('syncs all definitions per tenant, not once per process', function (): void {
    $registry = app(AgentRegistry::class)->define(EchoAgent::class);

    inTenant('acme', fn () => $registry->all());
    $globexAgents = inTenant('globex', fn () => $registry->all());

    expect($globexAgents)->toHaveCount(1)
        ->and($globexAgents->first()?->getAttribute('tenant_id'))->toBe('globex');
});

it('keeps single-tenant behaviour when there is no tenant', function (): void {
    $this->makeAgent(['slug' => 'support', 'name' => 'Only support']);

    expect(app(TenantManager::class)->currentId())->toBeNull()
        ->and(app(AgentRegistry::class)->get('support')->name)->toBe('Only support');
});
