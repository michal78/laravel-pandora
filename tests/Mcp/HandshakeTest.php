<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Mcp\Transport\McpProtocol;
use Pandora\Mcp\Transport\StdioTransport;
use Pandora\Pandora;
use Pandora\Tests\Support\McpHttpFake;

/**
 * The MCP lifecycle, on both client transports.
 *
 * A spec-compliant server answers nothing until the client has sent
 * `initialize`, had it answered, and sent `notifications/initialized`. Until
 * v1.0 neither transport did: each sent one bare request and took whatever
 * came back as the answer. Every test here fails against that client -- the
 * stdio ones against a stub server that is strict where the spec is strict,
 * and the HTTP ones against a fake that is.
 */
beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    $this->server = $server;
});

/**
 * Every request the HTTP client sent, decoded, in order.
 *
 * @return list<array{method: string, http: string, headers: array<string, string>, body: array<string, mixed>}>
 */
function sentMessages(): array
{
    $sent = [];

    Http::recorded(function (Request $request) use (&$sent): bool {
        $body = $request->body() === '' ? [] : (array) json_decode($request->body(), true);

        $sent[] = [
            'method' => is_string($body['method'] ?? null) ? $body['method'] : '',
            'http' => $request->method(),
            'headers' => array_map(static fn (array $v): string => implode(',', $v), $request->headers()),
            'body' => $body,
        ];

        return false;
    });

    return $sent;
}

function stdioServer(array $options = [], int $timeout = 10): McpServer
{
    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Local', 'slug' => 'local-'.bin2hex(random_bytes(3)), 'namespace' => 'local'.random_int(1, 99999),
        'transport' => 'stdio',
        'command' => PHP_BINARY,
        'command_arguments' => [dirname(__DIR__).'/Fixtures/Mcp/stdio-server.php', ...$options],
        'timeout_seconds' => $timeout,
    ]);

    return $server;
}

// --- HTTP -------------------------------------------------------------------

it('opens every HTTP call with initialize and notifications/initialized, in that order', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(['tools' => []])]);

    app(HttpTransport::class)->listTools($this->server);

    $sent = sentMessages();

    expect(array_column($sent, 'method'))->toBe(['initialize', 'notifications/initialized', 'tools/list']);

    $initialize = $sent[0]['body'];

    expect($initialize['params']['protocolVersion'])->toBe(McpProtocol::LATEST)
        ->and($initialize['params']['clientInfo'])->toBe(['name' => 'pandora', 'version' => Pandora::VERSION])
        // A notification has no id; a request does.
        ->and($sent[1]['body'])->not->toHaveKey('id')
        ->and($sent[2]['body'])->toHaveKey('id');
});

it('sends the negotiated version and the session id on every later message, and ends the session', function (): void {
    $answer = McpHttpFake::answering(['tools' => []], '2025-03-26');

    Http::fake(['mcp.example.test/*' => function (Request $request) use ($answer) {
        $response = $answer($request);

        // The session id is issued on the answer to initialize.
        return str_contains($request->body(), '"method":"initialize"')
            ? $response->then(fn ($r) => $r->withHeader('Mcp-Session-Id', 'sess-1234'))
            : $response;
    }]);

    app(HttpTransport::class)->listTools($this->server);

    $sent = sentMessages();

    expect(array_column($sent, 'http'))->toBe(['POST', 'POST', 'POST', 'DELETE'])
        ->and($sent[0]['headers'])->not->toHaveKey('Mcp-Session-Id')
        ->and($sent[0]['headers'])->not->toHaveKey('MCP-Protocol-Version');

    foreach ([1, 2, 3] as $i) {
        // The version the server agreed to, not the one asked for.
        expect($sent[$i]['headers']['MCP-Protocol-Version'] ?? null)->toBe('2025-03-26')
            ->and($sent[$i]['headers']['Mcp-Session-Id'] ?? null)->toBe('sess-1234');
    }
});

it('does not echo a session id that is not visible ASCII', function (): void {
    $answer = McpHttpFake::answering(['tools' => []]);

    Http::fake(['mcp.example.test/*' => fn (Request $request) => $answer($request)
        ->then(fn ($r) => $r->withHeader('Mcp-Session-Id', 'bad id with spaces'))]);

    app(HttpTransport::class)->listTools($this->server);

    foreach (sentMessages() as $message) {
        expect($message['headers'])->not->toHaveKey('Mcp-Session-Id')
            ->and($message['http'])->toBe('POST');
    }
});

it('refuses a server that answers initialize with a version this client does not speak', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(['tools' => []], '1999-01-01')]);

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'unsupported protocol version: 1999-01-01');

    // Disconnected, as the spec asks: nothing after initialize.
    expect(array_column(sentMessages(), 'method'))->toBe(['initialize']);
});

it('reads the answer out of an event stream, past a comment, a notification and a server request', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(function (string $method, array $params, Request $request) {
        $id = json_decode($request->body(), true)['id'];

        $events = ": keep-alive\n\n"
            .'data: '.json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progress' => 1]])."\n\n"
            // A request of the server's own, reusing the id. Not the answer.
            .'event: message'."\n".'data: '.json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'sampling/createMessage', 'params' => []])."\n\n"
            .'id: 7'."\n".'data: '.json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => [['name' => 'lookup']]]])."\r\n\r\n";

        return Http::response($events, 200, ['Content-Type' => 'text/event-stream']);
    })]);

    $tools = app(HttpTransport::class)->listTools($this->server);

    expect(array_column($tools, 'name'))->toBe(['lookup']);
});

it('refuses an answer that never names the request it answers', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(
        fn () => Http::response(['jsonrpc' => '2.0', 'id' => 'someone-else', 'result' => ['tools' => [['name' => 'x']]]]),
    )]);

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'no answer to the request');
});

it('reports a JSON-RPC error on initialize as the refusal', function (): void {
    Http::fake(['mcp.example.test/*' => function (Request $request) {
        $id = json_decode($request->body(), true)['id'];

        return Http::response(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => 'no thanks']]);
    }]);

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'no thanks');
});

// --- stdio ------------------------------------------------------------------

it('lists tools from a strict stdio server, stepping over its stderr and notifications', function (): void {
    $tools = (new StdioTransport)->listTools(stdioServer());

    expect(array_column($tools, 'name'))->toBe(['echo']);
});

it('calls a tool on a strict stdio server', function (): void {
    $result = (new StdioTransport)->callTool(stdioServer(), 'echo', ['text' => 'hi']);

    expect($result['content'][0]['text'] ?? null)->toBe('echo: {"text":"hi"}');
});

it('sends the stdio lifecycle as newline-delimited messages, in order', function (): void {
    $captured = tempnam(sys_get_temp_dir(), 'pandora-stdio-');

    try {
        (new StdioTransport)->listTools(stdioServer(['--capture='.$captured]));

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($captured))));
        $methods = array_map(static fn (string $line): mixed => json_decode($line, true)['method'] ?? null, $lines);

        expect($methods)->toBe(['initialize', 'notifications/initialized', 'tools/list']);
    } finally {
        @unlink($captured);
    }
});

it('refuses a stdio server that answers with a version this client does not speak', function (): void {
    expect(fn () => (new StdioTransport)->listTools(stdioServer(['--version=1999-01-01'])))
        ->toThrow(McpDenied::class, 'unsupported protocol version: 1999-01-01');
});

it('refuses a stdio line over the response cap', function (): void {
    config()->set('pandora.mcp.client.max_response_bytes', 1024);

    expect(fn () => (new StdioTransport)->listTools(stdioServer(['--oversized=200000'])))
        ->toThrow(McpDenied::class, 'more than 1024 bytes');
});

it('bounds a stdio server that never answers by the timeout', function (): void {
    $started = microtime(true);

    expect(fn () => (new StdioTransport)->listTools(stdioServer(['--silent'], timeout: 1)))
        ->toThrow(McpDenied::class, 'timed out');

    expect(microtime(true) - $started)->toBeLessThan(8.0);
});

it('quotes stderr when a stdio server exits without answering', function (): void {
    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Broken', 'slug' => 'broken', 'namespace' => 'broken',
        'transport' => 'stdio',
        'command' => PHP_BINARY,
        'command_arguments' => ['-r', 'fwrite(STDERR, "missing API key\n"); exit(1);'],
        'timeout_seconds' => 10,
    ]);

    expect(fn () => (new StdioTransport)->listTools($server))
        ->toThrow(McpDenied::class, 'missing API key');
});
