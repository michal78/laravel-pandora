<?php

declare(strict_types=1);

use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\Enums\McpTransport;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\McpTool;
use Pandora\Mcp\McpToolApproval;
use Pandora\Mcp\RemoteToolResolver;
use Pandora\Mcp\SchemaHash;
use Pandora\Mcp\Server\Exposure;
use Pandora\Mcp\Transport\TransportFactory;
use Pandora\Realtime\Events\RunStatusChanged;
use Pandora\Runs\Enums\RunState;
use Pandora\Tests\Support\MakesTools;
use Pandora\UI\Feature;

/**
 * "off" means off, for every switch.
 *
 * `env()` leaves `off`, `no` and `0` as strings, and `(bool) 'off'` is true.
 * `ConfigFlag` reads them as an operator meant them, and most switches moved
 * to it during the v1 audit -- these did not, so an operator who wrote
 * `PANDORA_MCP_STDIO=off` got the transport that executes local binaries
 * switched ON. The rest: the MCP client and server, the feature flags, and
 * broadcasting (which the UI, reading the same key correctly, stopped
 * listening to while events kept going out).
 */
uses(MakesTools::class);

dataset('off spellings', ['off', 'no', '0', 'false']);

it('keeps stdio refused when its switch is spelled off', function (string $off): void {
    config()->set('pandora.mcp.transports.stdio.enabled', $off);

    expect(McpTransport::Stdio->isEnabled())->toBeFalse();

    $server = new McpServer(['slug' => 'local', 'transport' => 'stdio', 'command' => '/bin/true']);

    expect(fn () => app(TransportFactory::class)->for($server))->toThrow(McpDenied::class);
})->with('off spellings');

it('keeps the MCP client off when its switch is spelled off', function (string $off): void {
    // A live approval, so a client read as ON would offer and resolve it.
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);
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
    $agent = $this->makeAgent();
    McpToolApproval::query()->create([
        'agent_id' => $agent->getKey(),
        'mcp_tool_id' => $tool->getKey(),
        'approved_schema_hash' => $tool->schema_hash,
        'approved_at' => now(),
    ]);

    config()->set('pandora.mcp.client.enabled', true);
    expect(app(RemoteToolResolver::class)->available($agent))->toHaveCount(1);

    config()->set('pandora.mcp.client.enabled', $off);

    expect(app(RemoteToolResolver::class)->available($agent))->toBe([])
        ->and(fn () => app(RemoteToolResolver::class)->resolve('ledger-lookup_invoice', $agent))
        ->toThrow(McpDenied::class);
})->with('off spellings');

it('keeps the MCP server off when its switch is spelled off', function (string $off): void {
    config()->set('pandora.mcp.server.enabled', $off);

    expect(app(Exposure::class)->enabled())->toBeFalse();
})->with('off spellings');

it('keeps a feature off when its flag is spelled off', function (string $off): void {
    config()->set('pandora.features.workspaces', $off);

    expect(Feature::enabled('workspaces'))->toBeFalse();
})->with('off spellings');

it('stops broadcasting when realtime is spelled off', function (string $off): void {
    config()->set('pandora.realtime.enabled', $off);

    $event = new RunStatusChanged('run-1', null, null, RunState::Running, RunState::Queued);

    expect($event->broadcastWhen())->toBeFalse();
})->with('off spellings');

it('still reads the on spellings as on', function (): void {
    config()->set('pandora.mcp.transports.stdio.enabled', 'on');
    config()->set('pandora.mcp.server.enabled', '1');
    config()->set('pandora.features.workspaces', 'yes');
    config()->set('pandora.realtime.enabled', 'true');

    expect(McpTransport::Stdio->isEnabled())->toBeTrue()
        ->and(app(Exposure::class)->enabled())->toBeTrue()
        ->and(Feature::enabled('workspaces'))->toBeTrue()
        ->and((new RunStatusChanged('run-1', null, null, RunState::Running, null))->broadcastWhen())->toBeTrue();
});

it('reads no pandora switch with a (bool) cast anywhere in src', function (): void {
    // The structural half: the five above were found by reading, and the next
    // one would be too. A cast of a `pandora.*` read is the bug's shape.
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        if (preg_match_all('/\(bool\)\s*(?:config\(|\$[\w>-]+->get\()\s*[\'"]pandora\./', $source, $m) > 0) {
            $offenders[] = $file->getPathname();
        }
    }

    expect($offenders)->toBe([]);
});
