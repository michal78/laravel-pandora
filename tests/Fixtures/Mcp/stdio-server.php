<?php

declare(strict_types=1);

/*
 * A small, strict MCP server over stdio, for the transport tests.
 *
 * Strict where the spec is strict, because a lenient stub is what let the
 * client go without a handshake for six releases:
 *
 * - newline-delimited JSON, one message per line, read as it arrives;
 * - every request before `initialize` is refused with a JSON-RPC error, and
 *   every request other than `ping` before `notifications/initialized`;
 * - before each answer it writes a log line to stderr and a notification to
 *   stdout, which a client must step over to find the response by id.
 *
 * Options:
 *   --capture=<file>   append every line received to <file>
 *   --version=<v>      answer `initialize` with protocol version <v>
 *   --oversized=<n>    answer `tools/list` with one line of <n> bytes
 *   --silent           read everything and answer nothing
 */

$options = getopt('', ['capture:', 'version:', 'oversized:', 'silent']);
$capture = is_string($options['capture'] ?? null) ? $options['capture'] : null;
$version = is_string($options['version'] ?? null) ? $options['version'] : null;
$oversized = is_string($options['oversized'] ?? null) ? (int) $options['oversized'] : null;
$silent = array_key_exists('silent', $options);

$initializedRequest = false;
$initializedNotification = false;

$write = static function (array $message): void {
    fwrite(STDOUT, json_encode($message, JSON_UNESCAPED_SLASHES)."\n");
    fflush(STDOUT);
};

$error = static function (mixed $id, int $code, string $message) use ($write): void {
    $write(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
};

while (($line = fgets(STDIN)) !== false) {
    if ($capture !== null) {
        file_put_contents($capture, $line, FILE_APPEND);
    }

    if ($silent) {
        continue;
    }

    $message = json_decode($line, true);

    if (! is_array($message)) {
        $error(null, -32700, 'Parse error');

        continue;
    }

    $method = $message['method'] ?? null;
    $id = $message['id'] ?? null;

    if (! array_key_exists('id', $message)) {
        // A notification.
        if ($method === 'notifications/initialized' && $initializedRequest) {
            $initializedNotification = true;
        }

        continue;
    }

    fwrite(STDERR, "[stub] handling {$method}\n");
    $write(['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => [
        'level' => 'info', 'data' => "about to answer {$method}",
    ]]);

    if ($method === 'initialize') {
        $params = $message['params'] ?? [];
        $initializedRequest = true;

        $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => [
            'protocolVersion' => $version ?? ($params['protocolVersion'] ?? '2025-06-18'),
            'capabilities' => ['tools' => new stdClass],
            'serverInfo' => ['name' => 'stub', 'version' => '1.0.0'],
            'echo' => ['clientInfo' => $params['clientInfo'] ?? null],
        ]]);

        continue;
    }

    if (! $initializedRequest) {
        $error($id, -32002, 'Server not initialized: send initialize first');

        continue;
    }

    if ($method === 'ping') {
        $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass]);

        continue;
    }

    if (! $initializedNotification) {
        $error($id, -32002, 'Server not initialized: notifications/initialized not received');

        continue;
    }

    if ($method === 'tools/list') {
        if ($oversized !== null) {
            fwrite(STDOUT, str_repeat('x', $oversized)."\n");
            fflush(STDOUT);

            continue;
        }

        $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => [[
            'name' => 'echo',
            'description' => 'Repeats what it is given.',
            'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]],
        ]]]]);

        continue;
    }

    if ($method === 'tools/call') {
        $params = $message['params'] ?? [];

        if (($params['name'] ?? null) !== 'echo') {
            $error($id, -32602, 'Unknown tool');

            continue;
        }

        $write(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [[
            'type' => 'text',
            'text' => 'echo: '.json_encode($params['arguments'] ?? null),
        ]]]]);

        continue;
    }

    $error($id, -32601, 'Method not found');
}
