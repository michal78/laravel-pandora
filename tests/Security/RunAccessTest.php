<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Pandora\Conversations\ConversationParticipant;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Enums\RunStepStatus;
use Pandora\Runs\Enums\RunStepType;
use Pandora\Runs\Run;
use Pandora\Runs\RunStepRecorder;
use Pandora\Tests\Fixtures\EmailIdentifiedUser;
use Pandora\Tests\Fixtures\TestUser;
use Pandora\Tests\Support\MakesRuns;
use Pandora\UI\Livewire\RunDetail;
use Pandora\UI\Livewire\RunsIndex;

/**
 * T13 -- the run page answers to more than `pandora.access`.
 *
 * Before this, the run detail page showed any run to anyone who could open the
 * control center: tool arguments and results in step payloads (which the chat
 * and approval pages put behind `tools.io.view`), each step's internal error
 * (which the same page hid at run level behind `runs.trace.view`), and runs
 * from conversations the chat page refuses to anyone but their creator and
 * participants. And any `access` holder could cancel any run, from the detail
 * page or the list.
 *
 * Every test here was run with its mitigation removed and failed.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    $this->viewer = $this->actingAsUser();

    $this->owner = TestUser::create([
        'name' => 'Owner',
        'email' => 'owner'.uniqid().'@example.test',
        'password' => 'secret',
    ]);
});

function ownedConversationRun(object $test, array $attributes = []): Run
{
    $agent = $test->makeAgent();
    $conversation = $test->makeConversation($agent, [
        'created_by_type' => $test->owner::class,
        'created_by_id' => (string) $test->owner->getKey(),
    ]);

    return $test->makeRun(array_merge([
        'agent_id' => $agent->getKey(),
        'conversation_id' => $conversation->getKey(),
        'actor_type' => $test->owner::class,
        'actor_id' => (string) $test->owner->getKey(),
        'state' => RunState::Running->value,
    ], $attributes));
}

// ------------------------------------------------------------ ownership

it('refuses a run from a conversation the viewer cannot see', function (): void {
    $run = ownedConversationRun($this);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertForbidden();
});

it('shows that run to a participant of the conversation', function (): void {
    $run = ownedConversationRun($this);

    ConversationParticipant::query()->create([
        'conversation_id' => $run->conversation_id,
        'participant_type' => $this->viewer::class,
        'participant_id' => (string) $this->viewer->getKey(),
        'role' => 'member',
        'joined_at' => now(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertOk();
});

it('shows that run to its own creator', function (): void {
    $this->actingAs($this->owner);

    $run = ownedConversationRun($this);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertOk();
});

it('shows that run to a holder of runs.trace.view', function (): void {
    Gate::define('pandora.runs.trace.view', static fn (): bool => true);

    $run = ownedConversationRun($this);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertOk();
});

it('will not let the browser re-point the page at another run', function (): void {
    // The page decides which run to read from `runId`, a public property --
    // writable from the browser unless locked.
    $mine = $this->makeRun();
    $theirs = ownedConversationRun($this);

    expect(fn () => Livewire::test(RunDetail::class, ['run' => (string) $mine->getKey()])
        ->set('runId', (string) $theirs->getKey()))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

// ------------------------------------------------------------ delegated children

it('refuses a delegated child of a run the viewer cannot see', function (): void {
    // The delegator gives children no conversation, on purpose. Without the
    // parent check, "no conversation" read as "visible to every access
    // holder", and a private conversation's delegated trace was open to all.
    $parent = ownedConversationRun($this);
    $child = $this->makeRun([
        'agent_id' => $parent->agent_id,
        'parent_run_id' => $parent->getKey(),
        'conversation_id' => null,
        'actor_type' => $this->owner::class,
        'actor_id' => (string) $this->owner->getKey(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $child->getKey()])->assertForbidden();
});

it('shows a delegated child to whoever may see its parent', function (): void {
    $parent = ownedConversationRun($this);
    $child = $this->makeRun([
        'agent_id' => $parent->agent_id,
        'parent_run_id' => $parent->getKey(),
        'conversation_id' => null,
        'actor_type' => $this->owner::class,
        'actor_id' => (string) $this->owner->getKey(),
    ]);

    ConversationParticipant::query()->create([
        'conversation_id' => $parent->conversation_id,
        'participant_type' => $this->viewer::class,
        'participant_id' => (string) $this->viewer->getKey(),
        'role' => 'member',
        'joined_at' => now(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $child->getKey()])->assertOk();
});

it('refuses a child whose parent no longer exists rather than treating it as conversationless', function (): void {
    $child = $this->makeRun([
        'parent_run_id' => (string) Str::ulid(),
        'conversation_id' => null,
        'actor_type' => $this->owner::class,
        'actor_id' => (string) $this->owner->getKey(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $child->getKey()])->assertForbidden();
});

// ------------------------------------------------------------ identity

it('recognises the own run of a user whose auth identifier is not its key', function (): void {
    // Runs record `ActorContext::forUser()`, which is `getKey()`. The page
    // compared `getAuthIdentifier()`, so this user could not stop their own
    // run here while the chat page let them.
    $user = EmailIdentifiedUser::create([
        'name' => 'Email', 'email' => 'email'.uniqid().'@example.test', 'password' => 'secret',
    ]);
    $this->actingAs($user);

    $run = $this->makeRun([
        'state' => RunState::Running->value,
        'actor_type' => $user::class,
        'actor_id' => (string) $user->getKey(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->call('cancel')
        ->assertOk();

    expect(Run::query()->find($run->getKey())->state)->toBe(RunState::Cancelling);
});

// ------------------------------------------------------------ tool I/O

function runWithToolStep(object $test): Run
{
    $run = $test->makeRun([
        'actor_type' => $test->viewer::class,
        'actor_id' => (string) $test->viewer->getKey(),
    ]);

    app(RunStepRecorder::class)->record(
        $run,
        RunStepType::ToolRequest,
        payload: ['tool' => 'lookup_order', 'decided_by' => 'policy', 'arguments' => ['reference' => 'ARG-SENTINEL-77']],
        label: 'lookup_order',
    );

    app(RunStepRecorder::class)->record(
        $run,
        RunStepType::ToolResult,
        payload: ['tool' => 'lookup_order', 'result' => ['data' => ['address' => 'RESULT-SENTINEL-88']]],
        label: 'lookup_order',
    );

    return $run;
}

it('hides tool arguments and results in the trace from a user without tools.io.view', function (): void {
    $run = runWithToolStep($this);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertOk()
        ->assertDontSee('ARG-SENTINEL-77')
        ->assertDontSee('RESULT-SENTINEL-88')
        // The rest of the step stays: which tool, which layer decided.
        ->assertSee('lookup_order')
        ->assertSee('policy');
});

it('shows tool arguments and results to a holder of tools.io.view', function (): void {
    Gate::define('pandora.tools.io.view', static fn (): bool => true);

    $run = runWithToolStep($this);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertSee('ARG-SENTINEL-77')
        ->assertSee('RESULT-SENTINEL-88');
});

it('hides the values of a policy-modified argument from a user without tools.io.view', function (): void {
    $run = $this->makeRun([
        'actor_type' => $this->viewer::class,
        'actor_id' => (string) $this->viewer->getKey(),
    ]);

    app(RunStepRecorder::class)->record(
        $run,
        RunStepType::ToolRequest,
        payload: ['tool' => 'lookup_order', 'decided_by' => 'policy', 'argument_diff' => [
            ['field' => 'reference', 'from' => 'DIFF-FROM-SENTINEL', 'to' => 'DIFF-TO-SENTINEL'],
        ]],
        label: 'lookup_order',
    );

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertOk()
        ->assertDontSee('DIFF-FROM-SENTINEL')
        ->assertDontSee('DIFF-TO-SENTINEL')
        // That a policy acted, and on which field, is not tool I/O.
        ->assertSee('Arguments changed by policy')
        ->assertSee('reference');

    Gate::define('pandora.tools.io.view', static fn (): bool => true);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertSee('DIFF-FROM-SENTINEL')
        ->assertSee('DIFF-TO-SENTINEL');
});

// ------------------------------------------------------------ step errors

it('hides a step\'s internal error from a user without runs.trace.view', function (): void {
    $run = $this->makeRun();

    app(RunStepRecorder::class)->record(
        $run,
        RunStepType::ToolExecution,
        RunStepStatus::Failed,
        label: 'lookup_order',
        errorClass: 'App\\Secret\\InternalFailure',
        errorMessage: 'STEP-STACK-DETAIL /var/www/app/Secret.php:42',
    );

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertOk()
        ->assertDontSee('STEP-STACK-DETAIL')
        ->assertDontSee('InternalFailure')
        ->assertSee('administrators only');

    Gate::define('pandora.runs.trace.view', static fn (): bool => true);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertSee('STEP-STACK-DETAIL');
});

// ------------------------------------------------------------ cancel

it('refuses to cancel somebody else\'s run from the detail page', function (): void {
    // Visible (no conversation), but not the viewer's to stop.
    $run = $this->makeRun([
        'state' => RunState::Running->value,
        'actor_type' => $this->owner::class,
        'actor_id' => (string) $this->owner->getKey(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertDontSeeHtml('wire:click="cancel"')
        ->call('cancel')
        ->assertForbidden();

    expect(Run::query()->find($run->getKey())->state)->toBe(RunState::Running);
});

it('refuses to cancel somebody else\'s run from the list', function (): void {
    $run = $this->makeRun([
        'state' => RunState::Running->value,
        'actor_type' => $this->owner::class,
        'actor_id' => (string) $this->owner->getKey(),
    ]);

    Livewire::test(RunsIndex::class)
        ->assertDontSeeHtml("cancel('{$run->getKey()}')")
        ->call('cancel', (string) $run->getKey())
        ->assertForbidden();

    expect(Run::query()->find($run->getKey())->state)->toBe(RunState::Running);
});

it('lets the run\'s own actor cancel it from the detail page', function (): void {
    $run = $this->makeRun([
        'state' => RunState::Running->value,
        'actor_type' => $this->viewer::class,
        'actor_id' => (string) $this->viewer->getKey(),
    ]);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->call('cancel')
        ->assertOk();

    expect(Run::query()->find($run->getKey())->state)->toBe(RunState::Cancelling);
});

it('lets a holder of runs.trace.view cancel any run', function (): void {
    Gate::define('pandora.runs.trace.view', static fn (): bool => true);

    $run = ownedConversationRun($this);

    Livewire::test(RunsIndex::class)
        ->call('cancel', (string) $run->getKey())
        ->assertOk();

    expect(Run::query()->find($run->getKey())->state)->toBe(RunState::Cancelling);
});
