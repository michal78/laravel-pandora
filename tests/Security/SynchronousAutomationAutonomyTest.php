<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Pandora\Automation\AutomationDispatcher;
use Pandora\Automation\Enums\OccurrenceStatus;
use Pandora\Automation\EventTriggerRegistry;
use Pandora\Providers\Data\ToolCall;
use Pandora\Runs\Enums\AutonomyLevel;
use Pandora\Runs\Run;
use Pandora\Tests\Fixtures\AgentFactory;
use Pandora\Tests\Fixtures\AutomationFactory;
use Pandora\Tests\Fixtures\OrderShipped;
use Pandora\Tools\Enums\RiskLevel;
use Pandora\Tools\Enums\ToolExecutionStatus;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolExecution;
use Pandora\Tools\ToolInput;
use Pandora\Tools\ToolRegistry;
use Pandora\Tools\ToolResult;

/**
 * ADR-0009's clamp must hold for a run that executes INSIDE dispatch().
 *
 * The autonomy level used to be stamped on the run after `dispatch()` /
 * `run()` returned. On the `sync` queue driver -- and for
 * `pandora:automation:run --sync` -- the whole tool loop has finished by then,
 * so the run executed with `autonomy_level = null`, which the gatekeeper reads
 * as "interactive, a human is watching": no clamp at all. An `observe_only`
 * automation could change things.
 *
 * The tool here authorizes a system actor on purpose. A tool that denied the
 * system actor at layer 5 would hide a missing autonomy clamp behind a
 * different refusal, and the test would pass for the wrong reason.
 */
final class SystemMutatingTool extends Tool
{
    /** @var list<string> */
    public static array $written = [];

    public function name(): string
    {
        return 'system_mutate';
    }

    public function description(): string
    {
        return 'Change something, on behalf of anyone.';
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

beforeEach(function (): void {
    SystemMutatingTool::$written = [];
    app(ToolRegistry::class)->register(SystemMutatingTool::class);

    $this->fakeProvider()
        ->willRequestTools([new ToolCall('call_1', 'system_mutate', ['text' => 'changed'])])
        ->willRespondWith('Done.');
});

it('denies a mutating tool inside a synchronous observe_only automation run', function (): void {
    $agent = AgentFactory::database([
        'slug' => 'sync-watcher',
        'autonomy_level' => AutonomyLevel::ActWithinPolicy->value,
        'tool_policy' => ['allow' => ['system_mutate']],
    ]);

    $automation = AutomationFactory::due([
        'autonomy_level' => AutonomyLevel::ObserveOnly->value,
    ], $agent);

    $occurrence = app(AutomationDispatcher::class)->dispatch($automation, Carbon::now(), synchronous: true);

    /** @var Run $run */
    $run = Run::query()->findOrFail($occurrence->run_id);

    /** @var ToolExecution $execution */
    $execution = ToolExecution::query()->where('run_id', $run->getKey())->firstOrFail();

    expect(SystemMutatingTool::$written)->toBe([])
        ->and($execution->status)->toBe(ToolExecutionStatus::Denied)
        ->and($run->autonomy_level)->toBe(AutonomyLevel::ObserveOnly)
        ->and($run->automation_id)->toBe((string) $automation->getKey())
        ->and($occurrence->status)->toBe(OccurrenceStatus::Dispatched);
});

it('denies a mutating tool inside an observe_only event binding run on the sync queue', function (): void {
    // phpunit.xml.dist runs the suite on QUEUE_CONNECTION=sync, so a code
    // binding's dispatch() executes the run before it returns.
    AgentFactory::database([
        'slug' => 'event-watcher',
        'autonomy_level' => AutonomyLevel::ActWithinPolicy->value,
        'tool_policy' => ['allow' => ['system_mutate']],
    ]);

    $registry = app(EventTriggerRegistry::class);
    $registry->on(OrderShipped::class)->autonomy(AutonomyLevel::ObserveOnly)->run('event-watcher');
    $registry->listen();

    app(Dispatcher::class)->dispatch(new OrderShipped('ORD-1'));

    /** @var Run $run */
    $run = Run::query()->firstOrFail();

    expect(SystemMutatingTool::$written)->toBe([])
        ->and(ToolExecution::query()->where('run_id', $run->getKey())->firstOrFail()->status)
        ->toBe(ToolExecutionStatus::Denied)
        ->and($run->autonomy_level)->toBe(AutonomyLevel::ObserveOnly);
});
