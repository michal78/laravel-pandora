<?php

declare(strict_types=1);

use Pandora\Agents\Agent;
use Pandora\Delegation\AbilityIntersection;
use Pandora\Mcp\Discovery;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\McpTool;
use Pandora\Mcp\McpToolApproval;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Providers\Data\ToolCall;
use Pandora\Providers\Data\ToolDefinition;
use Pandora\Testing\FakeMcpServer;
use Pandora\Tests\Fixtures\Tools\LookupOrderTool;
use Pandora\Tests\Support\MakesTools;
use Pandora\Tools\Enums\AuthorizationLayer;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolGatekeeper;

/**
 * An approved remote tool skips the agent ALLOWLIST -- the approval is its
 * allowlist -- and nothing else in layer 2.
 *
 * The gatekeeper used to return "allowed" for any remote tool before it read
 * the agent's deny list or the delegation intersection. Two consequences:
 *
 *   - an operator who denied `group:mcp` (or one namespaced name) on an agent
 *     was ignored for as long as an approval for that agent existed;
 *   - a delegated child reached every remote tool ITS agent was approved for,
 *     whatever the parent held -- T8 had a hole exactly the shape of MCP.
 *
 * The intersection now carries remote tool names (both sides must hold an
 * approval), so narrowing a child does not make remote tools unreachable to it
 * either -- the last test is the control for that.
 */
uses(MakesTools::class);

beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);

    $this->registerTools([LookupOrderTool::class]);

    $fake = new FakeMcpServer;
    app()->bind(HttpTransport::class, fn () => $fake);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    $fake->offer('lookup_invoice', 'Look up an invoice.')->returns('lookup_invoice', 'INV-42');
    app(Discovery::class)->run($server);

    $this->approveFor = function (Agent $agent): void {
        /** @var McpTool $tool */
        $tool = McpTool::query()->firstOrFail();

        McpToolApproval::query()->create([
            'agent_id' => $agent->getKey(),
            'mcp_tool_id' => $tool->getKey(),
            'approved_schema_hash' => $tool->schema_hash,
            'approved_at' => now(),
        ]);
    };

    $this->call = fn (ToolContext $context) => app(ToolGatekeeper::class)->evaluate(
        new ToolCall(id: 'call_1', name: 'ledger-lookup_invoice', arguments: ['arguments' => []]),
        $context,
    );

    $this->advertised = fn (ToolContext $context): array => array_map(
        static fn (ToolDefinition $definition): string => $definition->name,
        app(ToolGatekeeper::class)->advertise($context),
    );
});

it('honours the agent deny list for an approved remote tool', function (string $reference): void {
    $context = $this->toolContext();
    ($this->approveFor)($context->agent);
    $context->agent->forceFill(['tool_policy' => ['allow' => ['lookup_order'], 'deny' => [$reference]]])->save();

    $decision = ($this->call)($context);

    expect($decision->isAllowed())->toBeFalse()
        ->and($decision->layer)->toBe(AuthorizationLayer::Agent)
        ->and(($this->advertised)($context))->not->toContain('ledger-lookup_invoice');
})->with([
    'by name' => ['ledger-lookup_invoice'],
    'by group' => ['group:mcp'],
]);

it('refuses a remote tool to a delegated run whose intersection does not hold it', function (): void {
    $context = $this->toolContext();
    // The child agent itself is approved for the remote tool...
    ($this->approveFor)($context->agent);
    // ...but the delegation that created this run handed down only a lookup.
    $context->run->forceFill(['effective_tools' => ['lookup_order']])->save();

    $decision = ($this->call)($context);

    expect($decision->isAllowed())->toBeFalse()
        ->and($decision->layer)->toBe(AuthorizationLayer::Agent)
        ->and(($this->advertised)($context))->not->toContain('ledger-lookup_invoice');
});

it('puts a remote tool in the intersection only when parent and child both hold it', function (): void {
    $parent = $this->makeAgent(['tool_policy' => ['allow' => ['lookup_order']]]);
    $child = $this->makeAgent(['tool_policy' => ['allow' => ['lookup_order']]]);
    $parentRun = $this->makeRun(['agent_id' => $parent->getKey()]);
    $abilities = app(AbilityIntersection::class);

    ($this->approveFor)($child);

    expect($abilities->between($parentRun, $parent, $child))->toBe(['lookup_order'])
        ->and($abilities->withheld($parentRun, $parent, $child))->toBe(['ledger-lookup_invoice']);

    ($this->approveFor)($parent);

    expect($abilities->between($parentRun, $parent, $child))->toBe(['ledger-lookup_invoice', 'lookup_order']);
});

it('still lets a delegated run reach a remote tool its intersection holds', function (): void {
    $context = $this->toolContext();
    ($this->approveFor)($context->agent);
    $context->run->forceFill(['effective_tools' => ['ledger-lookup_invoice', 'lookup_order']])->save();

    expect(($this->call)($context)->isAllowed())->toBeTrue()
        ->and(($this->advertised)($context))->toContain('ledger-lookup_invoice');
});
