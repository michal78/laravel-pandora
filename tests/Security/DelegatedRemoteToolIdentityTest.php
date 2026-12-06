<?php

declare(strict_types=1);

use Pandora\Delegation\AbilityIntersection;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\McpTool;
use Pandora\Mcp\McpToolApproval;
use Pandora\Mcp\SchemaHash;
use Pandora\Tests\Support\MakesTools;

/**
 * T8 at the MCP boundary: a delegated child gets a remote tool only if it is
 * the SAME tool the parent was approved for, not merely the same name.
 *
 * Before shared global namespaces were refused at creation, two servers could
 * both offer `ledger-lookup_invoice`, and `RemoteToolResolver` picks the row
 * by each agent's own approvals. The intersection compared names, so a parent
 * approved for server A's tool and a child approved for server B's put the
 * name in the child's frozen list, and the child then called B.
 */
uses(MakesTools::class);

beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);

    $server = static function (string $slug): McpServer {
        /** @var McpServer $server */
        $server = McpServer::query()->create([
            'name' => ucfirst($slug), 'slug' => $slug, 'namespace' => $slug,
            'endpoint' => "https://{$slug}.example.test/rpc",
        ]);

        return $server;
    };

    $first = $server('ledger');
    $second = $server('billing');

    // The legacy duplicate, written below the model on purpose: creation
    // refuses it now, but rows from before that still exist.
    McpServer::query()->whereKey($second->getKey())->update(['namespace' => 'ledger']);

    $tool = static function (McpServer $server): McpTool {
        /** @var McpTool $tool */
        $tool = McpTool::query()->create([
            'server_id' => $server->getKey(),
            'remote_name' => 'lookup_invoice',
            'namespaced_name' => 'ledger-lookup_invoice',
            'description' => 'Look up.',
            'input_schema' => null,
            'schema_hash' => SchemaHash::of('lookup_invoice', 'ledger-lookup_invoice', 'Look up.', null),
            'available' => true,
        ]);

        return $tool;
    };

    $this->onA = $tool($first);
    $this->onB = $tool($second);

    $this->approve = static function (string $agentId, McpTool $tool): void {
        McpToolApproval::query()->create([
            'agent_id' => $agentId,
            'mcp_tool_id' => $tool->getKey(),
            'approved_schema_hash' => $tool->schema_hash,
            'approved_at' => now(),
        ]);
    };
});

it('keeps a shared remote name out of a delegation when parent and child are approved for different servers', function (): void {
    $parent = $this->makeAgent();
    $child = $this->makeAgent();
    ($this->approve)((string) $parent->getKey(), $this->onA);
    ($this->approve)((string) $child->getKey(), $this->onB);

    $parentRun = $this->makeRun(['agent_id' => $parent->getKey()]);

    expect(app(AbilityIntersection::class)->between($parentRun, $parent, $child))
        ->not->toContain('ledger-lookup_invoice');
});

it('still passes a shared remote name down when both sides are approved for the same server', function (): void {
    $parent = $this->makeAgent();
    $child = $this->makeAgent();
    ($this->approve)((string) $parent->getKey(), $this->onA);
    ($this->approve)((string) $child->getKey(), $this->onA);

    $parentRun = $this->makeRun(['agent_id' => $parent->getKey()]);

    expect(app(AbilityIntersection::class)->between($parentRun, $parent, $child))
        ->toContain('ledger-lookup_invoice');
});
