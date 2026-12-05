<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Pandora\Automation\Automation;
use Pandora\Tests\Fixtures\AutomationFactory;
use Pandora\Tests\Support\MakesRuns;
use Pandora\UI\Livewire\AgentDetail;
use Pandora\UI\Livewire\AutomationDetail;

/**
 * `pandora.prompts.view` -- the views hid the instructions and the prompt,
 * and the components copied both into public properties regardless.
 *
 * A Livewire public property is serialised into the component snapshot that
 * is sent to the browser on every response, rendered or not. So a user
 * without the ability had the text in their page source the whole time.
 * `assertDontSee` strips the snapshot before it looks, which is how a view
 * test passed over this -- these tests read the snapshot itself.
 *
 * Both fail with `fillFrom()` copying the text unconditionally.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    $this->actingAsUser();
    Gate::define('pandora.prompts.view', static fn (): bool => false);
});

it('keeps an agent\'s instructions out of the snapshot of a user who may not read them', function (): void {
    $agent = $this->makeAgent([
        'system_instructions' => 'SYSTEM-PROMPT-SENTINEL',
        'role_instructions' => 'ROLE-PROMPT-SENTINEL',
    ]);

    $component = Livewire::test(AgentDetail::class, ['agent' => $agent->slug])
        ->assertOk()
        ->call('selectTab', 'instructions');

    $snapshot = (string) json_encode($component->snapshot);

    expect($component->get('systemInstructions'))->toBe('')
        ->and($component->get('roleInstructions'))->toBe('')
        ->and($snapshot)->not->toContain('SYSTEM-PROMPT-SENTINEL')
        ->and($snapshot)->not->toContain('ROLE-PROMPT-SENTINEL')
        ->and($component->html())->not->toContain('ROLE-PROMPT-SENTINEL');
});

it('still loads the instructions for a user who may read them', function (): void {
    Gate::define('pandora.prompts.view', static fn (): bool => true);

    $agent = $this->makeAgent(['role_instructions' => 'ROLE-PROMPT-SENTINEL']);

    expect(Livewire::test(AgentDetail::class, ['agent' => $agent->slug])->get('roleInstructions'))
        ->toBe('ROLE-PROMPT-SENTINEL');
});

it('keeps an automation\'s prompt out of the snapshot of a user who may not read it', function (): void {
    $automation = AutomationFactory::make(['prompt' => 'AUTOMATION-PROMPT-SENTINEL']);

    $component = Livewire::test(AutomationDetail::class, ['automation' => $automation->slug])->assertOk();

    expect($component->get('prompt'))->toBe('')
        ->and((string) json_encode($component->snapshot))->not->toContain('AUTOMATION-PROMPT-SENTINEL');
});

it('does not wipe a prompt it hid when the overview is saved', function (): void {
    // The emptied field must not be written back over the real prompt.
    Gate::define('pandora.automations.manage', static fn (): bool => true);

    $automation = AutomationFactory::make(['prompt' => 'AUTOMATION-PROMPT-SENTINEL']);

    Livewire::test(AutomationDetail::class, ['automation' => $automation->slug])
        ->call('startEditing')
        ->set('name', 'Renamed automation')
        ->call('save')
        ->assertHasNoErrors();

    $fresh = Automation::query()->findOrFail($automation->getKey());

    expect($fresh->name)->toBe('Renamed automation')
        ->and($fresh->prompt)->toBe('AUTOMATION-PROMPT-SENTINEL');
});
