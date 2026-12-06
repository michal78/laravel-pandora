<?php

declare(strict_types=1);

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Support\Facades\Http;
use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Tests\Support\McpHttpFake;

/**
 * The response cap is enforced WHILE reading, not after.
 *
 * HttpTransport used to call `$response->body()` and then compare its length
 * to the cap -- so a hostile server's whole body was already in the worker's
 * memory by the time it was refused, which is half of what the cap is for.
 * It now streams and stops pulling at the cap.
 *
 * These use the real transport against `Http::fake()`, with a body that
 * counts how much of it was actually read.
 */
beforeEach(function (): void {
    config()->set('pandora.mcp.client.enabled', true);
    config()->set('pandora.mcp.client.max_response_bytes', 1024);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    $this->server = $server;
});

it('stops reading an oversized body at the cap instead of buffering it', function (): void {
    $pulled = 0;

    // 4 MB on offer, no Content-Length: the size is only discoverable by
    // reading, which is the case the streaming read exists for.
    $body = new PumpStream(function (int $length) use (&$pulled): string|false {
        if ($pulled >= 4 * 1024 * 1024) {
            return false;
        }

        $pulled += $length;

        return str_repeat('x', $length);
    });

    Http::fake(fn () => Create::promiseFor(new PsrResponse(200, [], $body)));

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'more than 1024 bytes');

    // At most the cap plus a chunk or two -- not the 4 MB the server offered.
    expect($pulled)->toBeLessThan(64 * 1024);
});

it('refuses a declared Content-Length over the cap without reading the body', function (): void {
    $pulled = 0;

    $body = new PumpStream(function (int $length) use (&$pulled): string|false {
        if ($pulled >= 1024 * 1024) {
            return false;
        }

        $pulled += $length;

        return str_repeat('x', $length);
    });

    Http::fake(fn () => Create::promiseFor(new PsrResponse(200, ['Content-Length' => '999999'], $body)));

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'more than 1024 bytes');

    expect($pulled)->toBe(0);
});

it('still reads a body under the cap in full', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(
        ['tools' => [['name' => 'lookup_invoice', 'description' => 'Look up.']]],
    )]);

    $tools = app(HttpTransport::class)->listTools($this->server);

    expect($tools[0]['name'] ?? null)->toBe('lookup_invoice');
});

it('applies the cap to the answer after the handshake, not only to the first response', function (): void {
    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(
        fn () => Http::response(str_repeat('x', 4096)),
    )]);

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'more than 1024 bytes');
});

it('counts every event-stream byte toward the cap, skipped notifications included', function (): void {
    // A server that answers with an event stream and then talks forever
    // without ever answering is refused at the cap, not read to the timeout.
    $notification = 'data: '.json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => []])."\n\n";

    Http::fake(['mcp.example.test/*' => McpHttpFake::answering(
        fn () => Http::response(str_repeat($notification, 200), 200, ['Content-Type' => 'text/event-stream']),
    )]);

    expect(fn () => app(HttpTransport::class)->listTools($this->server))
        ->toThrow(McpDenied::class, 'more than 1024 bytes');
});
