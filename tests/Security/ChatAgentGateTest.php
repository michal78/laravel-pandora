<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Pandora\Agents\Agent;
use Pandora\Agents\AgentRegistry;
use Pandora\Runs\Run;
use Pandora\Tests\Fixtures\EchoAgent;
use Pandora\Tests\Support\MakesRuns;
use Pandora\UI\Livewire\Chat;

/**
 * `pandora.chat.agent.{slug}` -- documented as a gate, and consulted by an
 * expression that discarded its answer: `allows(...) || true`. A host that
 * defined it to keep people away from an agent was ignored.
 *
 * It is now enforced when the host defines it, and imposes nothing when it
 * does not, which is the behaviour every installation without it already had.
 * Each test below fails with the `|| true` put back, or with `resolveAgent()`
 * reading the slug from the registry at large again.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    Queue::fake();
    app(AgentRegistry::class)->define(EchoAgent::class)->syncAll(force: true);
    $this->user = $this->actingAsUser();

    $this->secret = $this->makeAgent(['name' => 'Payroll', 'slug' => 'payroll']);
    app(AgentRegistry::class)->flush();
});

it('does not offer an agent the host has closed to this user', function (): void {
    Gate::define('pandora.chat.agent.payroll', static fn (): bool => false);

    Livewire::test(Chat::class)
        ->assertOk()
        ->assertDontSeeHtml('value="payroll"');
});

it('still offers every enabled agent when the host defines no per-agent gate', function (): void {
    Livewire::test(Chat::class)->assertSeeHtml('value="payroll"');
});

it('refuses a forged slug naming a closed agent', function (): void {
    Gate::define('pandora.chat.agent.payroll', static fn (): bool => false);

    Livewire::test(Chat::class)
        ->set('agentSlug', 'payroll')
        ->set('composer', 'Show me salaries.')
        ->call('send');

    expect(Run::query()->where('agent_id', $this->secret->getKey())->exists())->toBeFalse();
});

it('refuses a forged slug naming a disabled agent', function (): void {
    $this->secret->forceFill(['enabled' => false])->save();
    app(AgentRegistry::class)->flush();

    Livewire::test(Chat::class)
        ->set('agentSlug', 'payroll')
        ->set('composer', 'Show me salaries.')
        ->call('send');

    expect(Run::query()->where('agent_id', $this->secret->getKey())->exists())->toBeFalse();
});

it('refuses to continue a conversation with an agent the host has since closed', function (): void {
    $conversation = $this->makeConversation($this->secret, [
        'created_by_type' => $this->user::class,
        'created_by_id' => (string) $this->user->getKey(),
    ]);

    Gate::define('pandora.chat.agent.payroll', static fn (): bool => false);

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->set('composer', 'And bonuses?')
        ->call('send')
        ->assertHasErrors('composer');

    expect(Run::query()->where('agent_id', $this->secret->getKey())->exists())->toBeFalse();
});

it('lets the user chat with an agent the host has opened to them', function (): void {
    Gate::define('pandora.chat.agent.payroll', static fn (): bool => true);

    Livewire::test(Chat::class)
        ->set('agentSlug', 'payroll')
        ->set('composer', 'Show me my payslip.')
        ->call('send');

    expect(Run::query()->where('agent_id', $this->secret->getKey())->exists())->toBeTrue();
    expect(Agent::query()->where('slug', 'payroll')->exists())->toBeTrue();
});
