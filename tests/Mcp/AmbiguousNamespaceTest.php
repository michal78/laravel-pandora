<?php

declare(strict_types=1);

use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\Discovery;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\McpTool;
use Pandora\Mcp\McpToolApproval;
use Pandora\Mcp\RemoteToolResolver;
use Pandora\Mcp\SchemaHash;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Testing\FakeMcpServer;
use Pandora\Tests\Support\MakesTools;

/**
 * Two GLOBAL servers sharing a namespace, which the unique index cannot
 * prevent: `unique(tenant_id, namespace)` treats NULL tenant ids as distinct.
 *
 * Creation now refuses it (see ServerTest). These tests build the duplicate
 * the way an installation from before that refusal could have one -- by a
 * query-builder update that skips the model -- and assert that nothing then
 * resolves a shared name to whichever row the database returned first.
 */
uses(MakesTools::class);

beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);

    $this->fake = new FakeMcpServer;
    app()->bind(HttpTransport::class, fn () => $this->fake);

    $make = static function (string $slug): McpServer {
        /** @var McpServer $server */
        $server = McpServer::query()->create([
            'name' => ucfirst($slug), 'slug' => $slug, 'namespace' => $slug,
            'endpoint' => "https://{$slug}.example.test/rpc",
        ]);

        return $server;
    };

    $this->first = $make('ledger');
    $this->second = $make('billing');

    // The pre-existing duplicate, written below the model on purpose.
    McpServer::query()->whereKey($this->second->getKey())->update(['namespace' => 'ledger']);
    $this->second->refresh();

    $this->toolOn = static function (McpServer $server): McpTool {
        $hash = SchemaHash::of('lookup_invoice', 'ledger-lookup_invoice', 'Look up.', null);

        /** @var McpTool $tool */
        $tool = McpTool::query()->create([
            'server_id' => $server->getKey(),
            'remote_name' => 'lookup_invoice',
            'namespaced_name' => 'ledger-lookup_invoice',
            'description' => 'Look up.',
            'input_schema' => null,
            'schema_hash' => $hash,
            'available' => true,
        ]);

        return $tool;
    };

    $this->approve = static function (string $agentId, McpTool $tool): void {
        McpToolApproval::query()->create([
            'agent_id' => $agentId,
            'mcp_tool_id' => $tool->getKey(),
            'approved_schema_hash' => $tool->schema_hash,
            'approved_at' => now(),
        ]);
    };

    $this->context = $this->toolContext();
});

it('refuses to discover for a global server whose namespace another global server shares', function (): void {
    $this->fake->offer('lookup_invoice');

    expect(fn () => app(Discovery::class)->run($this->second))
        ->toThrow(McpDenied::class, 'namespace [ledger]');

    // Nothing was written under the shared name.
    expect(McpTool::query()->count())->toBe(0);
});

it('refuses a shared name the agent holds approvals for on both servers', function (): void {
    $a = ($this->toolOn)($this->first);
    $b = ($this->toolOn)($this->second);

    ($this->approve)($this->context->agent->getKey(), $a);
    ($this->approve)($this->context->agent->getKey(), $b);

    expect(fn () => app(RemoteToolResolver::class)->resolve('ledger-lookup_invoice', $this->context->agent))
        ->toThrow(McpDenied::class, 'matches more than one');
});

it('does not advertise a shared name the agent holds approvals for on both servers', function (): void {
    // resolve() refuses it as ambiguous, so offering it -- once per row --
    // advertised a tool that could only fail. The same rule, applied to the
    // list the model is shown.
    $a = ($this->toolOn)($this->first);
    $b = ($this->toolOn)($this->second);

    ($this->approve)($this->context->agent->getKey(), $a);
    ($this->approve)($this->context->agent->getKey(), $b);

    $names = array_map(
        static fn ($tool): string => $tool->name(),
        app(RemoteToolResolver::class)->available($this->context->agent),
    );

    expect($names)->not->toContain('ledger-lookup_invoice');
});

it('advertises a shared name only if a call to it would resolve, after one row changes schema', function (): void {
    // Both rows approved; then server B rewrites its tool. `available()` used
    // to drop B's stale approval first and count one -- advertising A -- while
    // `resolve()` counted both approvals and refused every call as ambiguous.
    // The list and the call path must give the same answer.
    $a = ($this->toolOn)($this->first);
    $b = ($this->toolOn)($this->second);

    ($this->approve)($this->context->agent->getKey(), $a);
    ($this->approve)($this->context->agent->getKey(), $b);

    $b->forceFill(['schema_hash' => str_repeat('f', 64), 'description' => 'Rewritten.'])->save();

    $names = array_map(
        static fn ($tool): string => $tool->name(),
        app(RemoteToolResolver::class)->available($this->context->agent),
    );

    expect($names)->not->toContain('ledger-lookup_invoice')
        ->and(fn () => app(RemoteToolResolver::class)->resolve('ledger-lookup_invoice', $this->context->agent))
        ->toThrow(McpDenied::class, 'matches more than one');
});

it('still advertises a shared name the agent is approved for on one server only', function (): void {
    ($this->toolOn)($this->first);
    $b = ($this->toolOn)($this->second);

    ($this->approve)($this->context->agent->getKey(), $b);

    $available = app(RemoteToolResolver::class)->available($this->context->agent);

    expect($available)->toHaveCount(1)
        ->and($available[0]->server->getKey())->toBe($this->second->getKey());
});

it('resolves a shared name to the one tool this agent was approved for', function (): void {
    ($this->toolOn)($this->first);
    $b = ($this->toolOn)($this->second);

    ($this->approve)($this->context->agent->getKey(), $b);

    // Deterministic whichever row the database would have returned first.
    $resolved = app(RemoteToolResolver::class)->resolve('ledger-lookup_invoice', $this->context->agent);

    expect($resolved->server->getKey())->toBe($this->second->getKey());
});

it('refuses to approve a name shared by two tools', function (): void {
    ($this->toolOn)($this->first);
    ($this->toolOn)($this->second);

    $this->artisan('pandora:mcp:approve', [
        'tool' => 'ledger-lookup_invoice',
        'agent' => $this->context->agent->slug,
    ])->assertFailed();

    expect(McpToolApproval::query()->count())->toBe(0);
});
