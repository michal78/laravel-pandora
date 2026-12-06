<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Mcp\Transport\StdioTransport;
use Pandora\Tests\Support\McpHttpFake;

/**
 * JSON-RPC 2.0 says `params`, when present, is an object or an array, and MCP
 * methods take an object. PHP encodes an empty array as `[]`, so `tools/list`
 * went out as `"params":[]` — which Home Assistant's built-in MCP server
 * rejects with HTTP 400 "Request must be a JSON-RPC message", and Discovery
 * reported as an unavailable server.
 *
 * These tests use the real `HttpTransport` against `Http::fake()` and read the
 * raw request body, because a decoded array cannot tell `[]` from `{}`.
 */
beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger',
        'slug' => 'ledger',
        'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    $this->server = $server;

    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(['tools' => [], 'content' => []])]);
});

it('sends tools/list params as a JSON object, not an empty array', function (): void {
    app(HttpTransport::class)->listTools($this->server);

    $body = McpHttpFake::sentBody('tools/list');

    // The raw bytes are the contract. `"params":[]` is the 400.
    expect($body)->toContain('"params":{}')
        ->and($body)->not->toContain('"params":[]')
        ->and(json_decode($body, false, 64, JSON_THROW_ON_ERROR)->params)->toBeInstanceOf(stdClass::class);
});

it('leaves non-empty params unchanged', function (): void {
    app(HttpTransport::class)->callTool($this->server, 'lookup_invoice', ['number' => 'INV-42']);

    $decoded = json_decode(McpHttpFake::sentBody('tools/call'), true, 64, JSON_THROW_ON_ERROR);

    expect($decoded['params'])->toBe([
        'name' => 'lookup_invoice',
        'arguments' => ['number' => 'INV-42'],
    ]);
});

it('still sends empty tool arguments as a JSON object', function (): void {
    app(HttpTransport::class)->callTool($this->server, 'lookup_invoice', []);

    expect(McpHttpFake::sentBody('tools/call'))->toContain('"arguments":{}');
});

/**
 * The same defect, on the other transport. v0.2.1 fixed `params` in
 * HttpTransport only, so a stdio server still received `"params":[]`.
 *
 * Run against a real child process -- the strict stub server, on the PHP
 * binary running this suite -- which writes the exact lines it was sent to a
 * file, because the raw request is the contract and nothing decoded can tell
 * `[]` from `{}`.
 */
it('sends stdio tools/list params as a JSON object, not an empty array', function (): void {
    $captured = tempnam(sys_get_temp_dir(), 'pandora-stdio-');

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Local',
        'slug' => 'local',
        'namespace' => 'local',
        'transport' => 'stdio',
        'command' => PHP_BINARY,
        'command_arguments' => [dirname(__DIR__).'/Fixtures/Mcp/stdio-server.php', '--capture='.$captured],
    ]);

    try {
        (new StdioTransport)->listTools($server);

        $lines = array_values(array_filter(
            explode("\n", (string) file_get_contents($captured)),
            static fn (string $line): bool => str_contains($line, '"method":"tools\\/list"'),
        ));

        expect($lines)->toHaveCount(1);

        $body = $lines[0];

        expect($body)->toContain('"params":{}')
            ->and($body)->not->toContain('"params":[]')
            ->and(json_decode($body, false, 64, JSON_THROW_ON_ERROR)->params)->toBeInstanceOf(stdClass::class);
    } finally {
        @unlink($captured);
    }
});
