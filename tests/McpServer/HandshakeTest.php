<?php

declare(strict_types=1);

use Pandora\Mcp\Server\McpServerController;
use Pandora\Pandora;

/**
 * The MCP lifecycle: a client sends `initialize`, reads the answer, sends
 * `notifications/initialized`, and only then lists tools. This server used to
 * answer `initialize` with -32601, so every spec-compliant client gave up
 * before it ever reached `tools/list`.
 */
beforeEach(function (): void {
    config()->set('pandora.mcp.server.enabled', true);
    config()->set('pandora.mcp.server.exposed_tools', []);

    app('router')->post('/pandora/mcp', McpServerController::class)
        ->middleware(['web', 'auth'])
        ->name('pandora.mcp.server.test');

    $this->actingAsUser();
});

it('answers initialize with a protocol version, tools capability and server info', function (): void {
    $response = $this->postJson('/pandora/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new stdClass,
            'clientInfo' => ['name' => 'test-client', 'version' => '1.0'],
        ],
    ]);

    $response->assertOk();

    expect($response->json('error'))->toBeNull()
        ->and($response->json('id'))->toBe(1)
        ->and($response->json('result.protocolVersion'))->toBe('2025-06-18')
        ->and($response->json('result.serverInfo.name'))->toBe('pandora')
        ->and($response->json('result.serverInfo.version'))->toBe(Pandora::VERSION);

    // `tools` must be an object, and only tools are claimed.
    expect($response->getContent())->toContain('"capabilities":{"tools":{}}');
});

it('echoes a supported older protocol version a client asks for', function (): void {
    $response = $this->postJson('/pandora/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2024-11-05'],
    ]);

    expect($response->json('result.protocolVersion'))->toBe('2024-11-05');
});

it('offers its newest version to a client asking for one it does not know', function (): void {
    $response = $this->postJson('/pandora/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '1999-01-01'],
    ]);

    expect($response->json('result.protocolVersion'))->toBe(McpServerController::PROTOCOL_VERSIONS[0]);
});

it('accepts notifications/initialized with 202 and no body', function (): void {
    $response = $this->postJson('/pandora/mcp', [
        'jsonrpc' => '2.0', 'method' => 'notifications/initialized',
    ]);

    // A notification is never answered with a JSON-RPC body.
    $response->assertStatus(202);

    expect($response->getContent())->toBe('');
});

it('answers ping with an empty object', function (): void {
    $response = $this->postJson('/pandora/mcp', ['jsonrpc' => '2.0', 'id' => 'p', 'method' => 'ping']);

    expect($response->getContent())->toContain('"result":{}');
});
