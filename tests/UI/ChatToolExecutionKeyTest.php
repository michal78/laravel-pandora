<?php

declare(strict_types=1);

use Livewire\Livewire;
use Pandora\Messages\Message;
use Pandora\Runs\Run;
use Pandora\Tests\Support\MakesRuns;
use Pandora\Tools\Enums\ToolExecutionStatus;
use Pandora\Tools\ToolExecution;
use Pandora\UI\Livewire\Chat;

/**
 * A tool card finds ITS execution.
 *
 * A provider's call ids are unique within one response, not across a
 * conversation: two runs can both have a `call_1`. Keyed by call id alone, the
 * later run's execution was shown on the earlier run's card too. And a retried
 * call has one row per attempt; the card shows the latest.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    $this->user = $this->actingAsUser();
});

function keyedChatExecution(Run $run, string $tool, ToolExecutionStatus $status, int $attempt): void
{
    ToolExecution::query()->create([
        'run_id' => $run->getKey(),
        'tool_name' => $tool,
        'tool_version' => '1.0',
        'tool_call_id' => 'call_1',
        'status' => $status->value,
        'risk_level' => 'low',
        'idempotency_key' => $tool.$attempt,
        'attempt' => $attempt,
    ]);
}

it('keys executions by run and call id, and shows the latest attempt', function (): void {
    $agent = $this->makeAgent();
    $conversation = $this->makeConversation($agent, [
        'created_by_type' => $this->user::class,
        'created_by_id' => (string) $this->user->getKey(),
    ]);

    $first = $this->makeRun(['agent_id' => $agent->getKey(), 'conversation_id' => $conversation->getKey()]);
    $second = $this->makeRun(['agent_id' => $agent->getKey(), 'conversation_id' => $conversation->getKey()]);

    keyedChatExecution($first, 'alpha_tool', ToolExecutionStatus::Denied, 1);
    keyedChatExecution($second, 'beta_tool', ToolExecutionStatus::Failed, 1);
    keyedChatExecution($second, 'beta_tool', ToolExecutionStatus::Succeeded, 2);

    foreach ([[$first, 1], [$second, 2]] as [$run, $sequence]) {
        Message::query()->create([
            'conversation_id' => $conversation->getKey(),
            'run_id' => $run->getKey(),
            'role' => 'tool',
            'type' => 'text',
            'sequence' => $sequence,
            'content' => 'result '.$sequence,
            'tool_call_id' => 'call_1',
        ]);
    }

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertSee('alpha_tool')
        ->assertSee('beta_tool')
        ->assertSee('Denied')
        ->assertSee('Succeeded')
        ->assertDontSee('Failed');
});
