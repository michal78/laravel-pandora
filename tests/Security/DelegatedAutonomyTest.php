<?php

declare(strict_types=1);

use Pandora\Agents\AgentRunner;
use Pandora\Approvals\Approval;
use Pandora\Approvals\ApprovalManager;
use Pandora\Core\Actor\ActorContext;
use Pandora\Providers\Data\ToolCall;
use Pandora\Runs\Enums\AutonomyLevel;
use Pandora\Runs\Run;
use Pandora\Tests\Support\MakesDelegations;
use Pandora\Tools\Enums\RiskLevel;
use Pandora\Tools\Enums\ToolExecutionStatus;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolExecution;
use Pandora\Tools\ToolInput;
use Pandora\Tools\ToolResult;

/**
 * A delegated child run is never more autonomous than its parent (ADR-0009).
 *
 * The child used to be created with no `autonomy_level`, which the gatekeeper
 * reads as "interactive, a human is watching". So after ONE approved
 * delegation, the child of an `act_with_approval` run could call every
 * mutating tool its intersection held without anyone being asked -- the
 * autonomy clamp had a way out, one hop long.
 *
 * The tool is medium risk on purpose: below the default approval floor, so the
 * only thing that can pause it is the autonomy clamp. A high-risk tool would
 * pause on risk alone and the test would pass with the fix reverted.
 */
final class DelegatedMutatingTool extends Tool
{
    /** @var list<string> */
    public static array $written = [];

    public function name(): string
    {
        return 'delegated_mutate';
    }

    public function description(): string
    {
        return 'Change something.';
    }

    public function rules(): array
    {
        return ['text' => 'required|string|max:200'];
    }

    public function risk(): RiskLevel
    {
        return RiskLevel::Medium;
    }

    public function authorize(ToolInput $input, ToolContext $context): bool
    {
        return true;
    }

    public function handle(ToolInput $input, ToolContext $context): ToolResult
    {
        self::$written[] = (string) $input->string('text');

        return ToolResult::success('Changed.');
    }
}

uses(MakesDelegations::class);

beforeEach(function (): void {
    DelegatedMutatingTool::$written = [];
    $this->registerDelegationTools([DelegatedMutatingTool::class]);

    $this->runAutonomousParent = fn (AutonomyLevel $level): Run => app(AgentRunner::class)
        ->agent($this->agent())
        ->forUser($this->toolUser())
        ->inConversation($this->makeConversation($this->agent()))
        ->autonomous($level)
        ->run('Handle this for me.');

    $this->mutateCall = new ToolCall('call_mutate', 'delegated_mutate', ['text' => 'changed']);
});

it('makes the child of an act_with_approval parent ask before it mutates', function (): void {
    [, $child] = $this->makeDelegationPair(
        parentTools: ['delegate_to_agent', 'delegated_mutate'],
        childTools: ['delegated_mutate'],
    );
    // The child agent on its own may act freely. Its parent may not, so
    // neither may it when acting for that parent.
    $child->forceFill(['autonomy_level' => AutonomyLevel::ActWithinPolicy->value])->save();

    $this->fakeProvider()
        // Parent delegates; the delegation itself is mutating and pauses.
        ->willRequestTools([$this->delegateCall()])
        // Child reaches straight for the mutating tool.
        ->willRequestTools([$this->mutateCall])
        ->willRespondWith('Waiting.')
        ->willRespondWith('Done.');

    $parent = ($this->runAutonomousParent)(AutonomyLevel::ActWithApproval);

    // A human approves the DELEGATION -- and only the delegation.
    /** @var Approval $approval */
    $approval = Approval::query()->where('run_id', $parent->getKey())->firstOrFail();
    app(ApprovalManager::class)->approve($approval, ActorContext::forUser($this->toolUser()), authorize: false);

    $childRun = $this->childOf($parent);

    expect($childRun)->not->toBeNull();

    /** @var ToolExecution $attempt */
    $attempt = ToolExecution::query()
        ->where('run_id', $childRun->getKey())
        ->where('tool_name', 'delegated_mutate')
        ->firstOrFail();

    expect($childRun->autonomy_level)->toBe(AutonomyLevel::ActWithApproval)
        ->and($attempt->status)->toBe(ToolExecutionStatus::AwaitingApproval)
        ->and(DelegatedMutatingTool::$written)->toBe([]);
});

it('narrows to the child agent when the child agent is the stricter of the two', function (): void {
    [, $child] = $this->makeDelegationPair(
        parentTools: ['delegate_to_agent', 'delegated_mutate'],
        childTools: ['delegated_mutate'],
    );
    $child->forceFill(['autonomy_level' => AutonomyLevel::Suggest->value])->save();

    $this->fakeProvider()
        ->willRequestTools([$this->delegateCall()])
        ->willRequestTools([$this->mutateCall])
        ->willRespondWith('I proposed it instead.')
        ->willRespondWith('Done.');

    $parent = ($this->runAutonomousParent)(AutonomyLevel::ActWithinPolicy);
    $childRun = $this->childOf($parent);

    /** @var ToolExecution $attempt */
    $attempt = ToolExecution::query()
        ->where('run_id', $childRun?->getKey())
        ->where('tool_name', 'delegated_mutate')
        ->firstOrFail();

    expect($childRun?->autonomy_level)->toBe(AutonomyLevel::Suggest)
        ->and($attempt->status)->toBe(ToolExecutionStatus::Denied)
        ->and(DelegatedMutatingTool::$written)->toBe([]);
});

it('leaves the child of an interactive parent interactive', function (): void {
    [, $child] = $this->makeDelegationPair(
        parentTools: ['delegate_to_agent', 'delegated_mutate'],
        childTools: ['delegated_mutate'],
    );
    $child->forceFill(['autonomy_level' => AutonomyLevel::Suggest->value])->save();

    $this->fakeProvider()
        ->willRequestTools([$this->delegateCall()])
        ->willRespondWith('Specialist answer.')
        ->willRespondWith('Done.');

    expect($this->childOf($this->runParent())?->autonomy_level)->toBeNull();
});
