<?php

declare(strict_types=1);

use Pandora\Console\Commands\AgentRunCommand;
use Pandora\Providers\Data\ToolCall;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Tests\Support\MakesTools;
use Pandora\Tools\Enums\RiskLevel;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolInput;
use Pandora\Tools\ToolResult;

/**
 * `pandora:agent:run` exits non-zero when the run is parked for approval.
 *
 * It returned 0 whenever no error message was recorded, so a run that stopped
 * at `waiting_for_approval` -- nothing done, a human needed -- read to a script
 * or a CI step exactly like a run that finished.
 */
final class ConsoleApprovalProbe extends Tool
{
    public function name(): string
    {
        return 'console_probe';
    }

    public function description(): string
    {
        return 'High risk, and allowed for the console actor, so it pauses for approval.';
    }

    public function risk(): RiskLevel
    {
        return RiskLevel::High;
    }

    public function authorize(ToolInput $input, ToolContext $context): bool
    {
        return true;
    }

    public function handle(ToolInput $input, ToolContext $context): ToolResult
    {
        return ToolResult::success('done');
    }
}

uses(MakesTools::class);

it('exits with the waiting code when the run pauses for approval', function (): void {
    $this->registerTools([ConsoleApprovalProbe::class]);
    $agent = $this->agentAllows(['console_probe']);

    $this->fakeProvider()
        ->willRequestTools([new ToolCall('call_1', 'console_probe', [])])
        ->willRespondWith('Done.');

    $this->artisan('pandora:agent:run', ['agent' => $agent->slug, 'prompt' => 'Go.'])
        ->expectsOutputToContain('waiting for approval')
        ->assertExitCode(AgentRunCommand::WAITING);

    expect(Run::query()->latest()->firstOrFail()->state)->toBe(RunState::WaitingForApproval)
        ->and(AgentRunCommand::WAITING)->not->toBe(0)
        ->and(AgentRunCommand::WAITING)->not->toBe(1);
});

it('still exits 0 for a run that completes', function (): void {
    $agent = $this->agent();

    $this->fakeProvider()->willRespondWith('All done.');

    $this->artisan('pandora:agent:run', ['agent' => $agent->slug, 'prompt' => 'Go.'])
        ->assertExitCode(0);
});
