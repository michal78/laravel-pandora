<?php

declare(strict_types=1);

use Pandora\Audit\AuditLog;
use Pandora\Contracts\ToolPolicy;
use Pandora\Mcp\Server\McpServerController;
use Pandora\Tools\Enums\RiskLevel;
use Pandora\Tools\PolicyDecision;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolInput;
use Pandora\Tools\ToolRegistry;
use Pandora\Tools\ToolResult;

/**
 * Pandora's own MCP server decides every `tools/call` through ToolGatekeeper.
 *
 * It used to ask only the tool's own authorize(), which skipped three layers a
 * call from inside a run cannot skip: the tenant restriction, the deployment's
 * ToolPolicy, and the risk floor that pauses a high or critical tool for a
 * human. An exposed `high` tool therefore ran over MCP with no approval, for
 * any authenticated actor its authorize() admitted -- the approval system was
 * bypassable by calling the same tool through a different door.
 *
 * Each test here exposes a tool whose authorize() says YES, so a refusal can
 * only have come from a layer the old code never consulted.
 */
final class McpHighRiskProbe extends Tool
{
    public static int $executions = 0;

    public function name(): string
    {
        return 'wire_funds';
    }

    public function description(): string
    {
        return 'Moves money. High risk on purpose.';
    }

    public function risk(): RiskLevel
    {
        return RiskLevel::High;
    }

    public function authorize(ToolInput $input, ToolContext $context): bool
    {
        return $context->user() !== null;
    }

    public function handle(ToolInput $input, ToolContext $context): ToolResult
    {
        self::$executions++;

        return ToolResult::success('wired');
    }
}

final class McpLowRiskProbe extends Tool
{
    public static int $executions = 0;

    public function name(): string
    {
        return 'read_balance';
    }

    public function description(): string
    {
        return 'Reads a balance.';
    }

    public function risk(): RiskLevel
    {
        return RiskLevel::Low;
    }

    public function authorize(ToolInput $input, ToolContext $context): bool
    {
        return $context->user() !== null;
    }

    public function handle(ToolInput $input, ToolContext $context): ToolResult
    {
        self::$executions++;

        return ToolResult::success('balance: 42');
    }
}

beforeEach(function (): void {
    McpHighRiskProbe::$executions = 0;
    McpLowRiskProbe::$executions = 0;

    config()->set('pandora.mcp.server.enabled', true);
    config()->set('pandora.mcp.server.exposed_tools', ['wire_funds', 'read_balance']);

    app(ToolRegistry::class)->flush()->registerMany([new McpHighRiskProbe, new McpLowRiskProbe]);

    app('router')->post('/pandora/mcp', McpServerController::class)
        ->middleware(['web', 'auth'])
        ->name('pandora.mcp.server.test');

    $this->call = fn (string $tool) => $this->postJson('/pandora/mcp', [
        'jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => []],
    ]);

    $this->actingAsUser();
});

it('refuses an exposed high-risk tool that would need approval, and does not run it', function (): void {
    $response = ($this->call)('wire_funds');

    expect($response->json('error.code'))->toBe(-32001)
        ->and($response->json('error.message'))->toContain('requires human approval')
        ->and($response->json('result'))->toBeNull()
        // The point: authorize() said yes, and the tool still did not run.
        ->and(McpHighRiskProbe::$executions)->toBe(0);

    /** @var AuditLog $entry */
    $entry = AuditLog::query()->where('action', 'mcp.exposure_denied')->firstOrFail();

    expect($entry->severity)->toBe('warning')
        ->and($entry->metadata['reason'] ?? null)->toBe('requires_approval');
});

it('still runs an exposed low-risk tool the gatekeeper allows', function (): void {
    $response = ($this->call)('read_balance');

    expect($response->json('result.content.0.text'))->toBe('balance: 42')
        ->and(McpLowRiskProbe::$executions)->toBe(1);
});

it('applies the deployment ToolPolicy to an MCP call', function (): void {
    app()->instance(ToolPolicy::class, new class implements ToolPolicy
    {
        public function evaluate(Tool $tool, ToolInput $input, ToolContext $context): PolicyDecision
        {
            return PolicyDecision::deny('Nothing over MCP today.');
        }
    });

    $response = ($this->call)('read_balance');

    expect($response->json('error.message'))->toBe('Not authorized to call this tool.')
        ->and(McpLowRiskProbe::$executions)->toBe(0);

    /** @var AuditLog $entry */
    $entry = AuditLog::query()->where('action', 'mcp.exposure_denied')->firstOrFail();

    // Which layer refused is recorded for the operator, not told to the caller.
    expect($entry->metadata['reason'] ?? null)->toBe('refused by policy');
});

it('applies the tenant tool restriction to the ambient tenant', function (): void {
    config()->set('pandora.tools.tenants', ['acme' => ['deny' => ['read_balance']]]);

    $response = inTenant('acme', fn () => ($this->call)('read_balance'));

    expect($response->json('error.message'))->toBe('Not authorized to call this tool.')
        ->and(McpLowRiskProbe::$executions)->toBe(0);

    // The same call from a tenant without the restriction proceeds.
    $allowed = inTenant('globex', fn () => ($this->call)('read_balance'));

    expect($allowed->json('result.content.0.text'))->toBe('balance: 42');
});

it('runs a high-risk tool only when a policy explicitly waives its approval', function (): void {
    // The supported way to make a risky tool callable over MCP: a decision in
    // the policy layer, where decisions about tools are made.
    app()->instance(ToolPolicy::class, new class implements ToolPolicy
    {
        public function evaluate(Tool $tool, ToolInput $input, ToolContext $context): PolicyDecision
        {
            return PolicyDecision::allowWithoutApproval('Operator pre-approved this over MCP.');
        }
    });

    $response = ($this->call)('wire_funds');

    expect($response->json('result.content.0.text'))->toBe('wired')
        ->and(McpHighRiskProbe::$executions)->toBe(1);
});
