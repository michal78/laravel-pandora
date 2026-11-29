<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Pandora\Agents\Agent;
use Pandora\Agents\AgentManager;
use Pandora\Agents\AgentRegistry;
use Pandora\Audit\AuditLog;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\AgentChangeRefused;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Runs\Enums\AutonomyLevel;
use Pandora\Tests\Fixtures\EchoAgent;
use Pandora\Tests\Fixtures\TestUser;

/**
 * Run $callback as a user who holds the given Pandora abilities.
 *
 * @param list<string> $abilities
 */
function asAgentAdmin(Closure $callback, array $abilities = ['agents.manage', 'prompts.view']): mixed
{
    /** @var TestUser $user */
    $user = TestUser::query()->firstOrCreate(['email' => 'agent-admin@example.test'], ['name' => 'Agent Admin', 'password' => 'secret']);

    foreach (['agents.manage', 'prompts.view'] as $ability) {
        Gate::define('pandora.'.$ability, static fn (): bool => in_array($ability, $abilities, true));
    }

    return app(ActorManager::class)->with(ActorContext::forUser($user), $callback);
}

it('creates a disabled, observe-only agent with a unique slug, and audits it', function (): void {
    $agent = asAgentAdmin(fn () => app(AgentManager::class)->create('Support Desk', ['description' => 'Helps']));

    expect($agent->slug)->toBe('support-desk')
        ->and($agent->enabled)->toBeFalse()
        ->and($agent->autonomy_level)->toBe(AutonomyLevel::ObserveOnly)
        ->and(AuditLog::query()->where('action', 'agent.created')->where('target_id', $agent->id)->exists())->toBeTrue();
});

it('lets a host override the safe defaults explicitly', function (): void {
    $agent = asAgentAdmin(fn () => app(AgentManager::class)->create('Writer', [
        'enabled' => true,
        'role_instructions' => 'Write clearly.',
        'default_provider' => 'fake',
        'default_model' => 'fake-model',
        'approval_policy' => ['require_approval' => ['remember']],
    ]));

    expect($agent->enabled)->toBeTrue()
        ->and($agent->role_instructions)->toBe('Write clearly.')
        ->and($agent->approval_policy)->toBe(['require_approval' => ['remember']]);
});

it('never reuses a slug, not even a deleted agent\'s', function (): void {
    $manager = app(AgentManager::class);
    $first = asAgentAdmin(fn () => $manager->create('Support'));
    asAgentAdmin(fn () => $manager->delete($first));

    $second = asAgentAdmin(fn () => $manager->create('Support'));

    expect($second->slug)->toBe('support-2');
});

it('keeps slugs per tenant', function (): void {
    $acme = inTenant('acme', fn () => asAgentAdmin(fn () => app(AgentManager::class)->create('Support')));
    $globex = inTenant('globex', fn () => asAgentAdmin(fn () => app(AgentManager::class)->create('Support')));

    expect($acme->slug)->toBe('support')->and($globex->slug)->toBe('support')
        ->and($globex->getAttribute('tenant_id'))->toBe('globex');
});

it('refuses a name with no usable slug', function (): void {
    expect(fn () => asAgentAdmin(fn () => app(AgentManager::class)->create('!!!')))->toThrow(AgentChangeRefused::class);
});

it('updates only what changed, audits before and after, and flushes the registry', function (): void {
    $manager = app(AgentManager::class);
    $agent = asAgentAdmin(fn () => $manager->create('Support'));
    $cached = app(AgentRegistry::class)->get('support');

    asAgentAdmin(fn () => $manager->update($agent, ['name' => 'Support', 'max_iterations' => '20'], ['tab' => 'limits']));

    $entry = AuditLog::query()->where('action', 'agent.updated')->sole();
    expect($entry->metadata['changed'])->toBe(['max_iterations'])
        ->and($entry->metadata['tab'])->toBe('limits')
        ->and(app(AgentRegistry::class)->get('support'))->not->toBe($cached)
        ->and(app(AgentRegistry::class)->get('support')->max_iterations)->toBe(20);
});

it('does nothing and audits nothing for a no-op update', function (): void {
    $agent = asAgentAdmin(fn () => app(AgentManager::class)->create('Support'));

    asAgentAdmin(fn () => app(AgentManager::class)->update($agent, ['name' => 'Support', 'enabled' => false]));

    expect(AuditLog::query()->where('action', 'agent.updated')->exists())->toBeFalse();
});

it('refuses fields owned by a definition class, and deleting a class-defined agent', function (): void {
    $agent = app(AgentRegistry::class)->define(EchoAgent::class)->get(array_key_first(app(AgentRegistry::class)->definitions()));

    expect(fn () => asAgentAdmin(fn () => app(AgentManager::class)->update($agent, ['name' => 'Renamed'])))
        ->toThrow(AgentChangeRefused::class)
        ->and(fn () => asAgentAdmin(fn () => app(AgentManager::class)->delete($agent)))
        ->toThrow(AgentChangeRefused::class)
        ->and(Agent::query()->whereKey($agent->id)->exists())->toBeTrue();
});

it('refuses attributes outside the editable set', function (): void {
    $agent = asAgentAdmin(fn () => app(AgentManager::class)->create('Support'));

    expect(fn () => asAgentAdmin(fn () => app(AgentManager::class)->update($agent, ['tenant_id' => 'globex'])))
        ->toThrow(AgentChangeRefused::class)
        ->and(fn () => asAgentAdmin(fn () => app(AgentManager::class)->create('X', ['definition_class' => EchoAgent::class])))
        ->toThrow(AgentChangeRefused::class);
});

it('authorizes the current actor', function (): void {
    $manager = app(AgentManager::class);

    expect(fn () => $manager->create('No actor'))->toThrow(AuthorizationDenied::class)
        ->and(fn () => asAgentAdmin(fn () => $manager->create('No ability'), abilities: []))->toThrow(AuthorizationDenied::class)
        ->and(fn () => asAgentAdmin(fn () => $manager->create('No prompts', ['role_instructions' => 'x']), abilities: ['agents.manage']))->toThrow(AuthorizationDenied::class);

    $agent = $manager->create('Provisioned', authorize: false);
    expect($agent->slug)->toBe('provisioned');
});
