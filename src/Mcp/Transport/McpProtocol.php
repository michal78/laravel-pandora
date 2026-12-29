<?php

declare(strict_types=1);

namespace Pandora\Mcp\Transport;

use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\McpServer;
use Pandora\Pandora;

/**
 * The parts of the MCP lifecycle both client transports share.
 *
 * A spec-compliant server (protocol 2025-03-26 and 2025-06-18) answers
 * nothing until the client has sent `initialize`, had it answered, and sent
 * `notifications/initialized`. Until v1.0 neither transport did any of that:
 * each sent one bare request and treated whatever came back as the answer,
 * which worked only against servers lenient enough to skip the handshake.
 *
 * Messages are matched to the request that asked for them by `id`. Anything
 * else a server sends on the way -- a log notification, a progress update, a
 * request of its own (sampling, roots, elicitation, which ADR-0014 keeps out
 * of scope) -- is not the answer and is ignored.
 */
final class McpProtocol
{
    /** The version this client asks for. */
    public const LATEST = '2025-06-18';

    /**
     * Versions this client will speak if a server answers `initialize` with
     * one of them. The client's use of the protocol -- `tools/list` and
     * `tools/call` -- is the same in each.
     */
    public const SUPPORTED = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public static function newId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * A JSON-RPC request.
     *
     * `params` is always an object, never `[]`. JSON-RPC 2.0 wants a
     * structured value and MCP methods take an object, and PHP encodes an
     * empty array as a list -- which strict servers (Home Assistant's
     * `/api/mcp`) reject outright.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function request(string $id, string $method, array $params): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'method' => $method,
            'params' => $params === [] ? new \stdClass : $params,
        ];
    }

    /**
     * The first message of every session.
     *
     * No capabilities: this client offers a server nothing to call back into
     * -- no sampling, no roots, no elicitation (ADR-0014, decision 10).
     *
     * @return array<string, mixed>
     */
    public static function initialize(string $id): array
    {
        return self::request($id, 'initialize', [
            'protocolVersion' => self::LATEST,
            'capabilities' => new \stdClass,
            'clientInfo' => ['name' => 'pandora', 'version' => Pandora::VERSION],
        ]);
    }

    /**
     * Sent once `initialize` has been answered, before any request.
     *
     * @return array<string, mixed>
     */
    public static function initialized(): array
    {
        return ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'];
    }

    /**
     * Whether a decoded message is the response to the request with this id.
     *
     * A response carries the id and a `result` or an `error`, and no
     * `method` -- a server's own request may reuse an id from its own
     * sequence, and is still not an answer.
     */
    public static function isResponseTo(mixed $message, string $id): bool
    {
        if (! is_array($message) || array_key_exists('method', $message)) {
            return false;
        }

        $messageId = $message['id'] ?? null;

        if (! is_string($messageId) && ! is_int($messageId)) {
            return false;
        }

        return (string) $messageId === $id
            && (array_key_exists('result', $message) || array_key_exists('error', $message));
    }

    /**
     * The version the server answered `initialize` with, if this client
     * speaks it.
     *
     * @param array<string, mixed> $result
     *
     * @throws McpDenied
     */
    public static function negotiatedVersion(McpServer $server, array $result): string
    {
        $version = $result['protocolVersion'] ?? null;

        if (! is_string($version) || ! in_array($version, self::SUPPORTED, true)) {
            // The spec's instruction to a client that does not speak the
            // server's version is to disconnect, which is what refusing here
            // does.
            throw McpDenied::callFailed(
                $server->slug,
                'unsupported protocol version: '.mb_substr(is_string($version) ? $version : 'none', 0, 40),
            );
        }

        return $version;
    }

    /**
     * The `result` of a response, or the refusal its `error` amounts to.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     *
     * @throws McpDenied
     */
    public static function result(McpServer $server, array $response): array
    {
        if (isset($response['error'])) {
            $error = is_array($response['error']) ? $response['error'] : [];
            $message = is_string($error['message'] ?? null) ? $error['message'] : 'unknown error';

            throw McpDenied::callFailed($server->slug, mb_substr($message, 0, 200));
        }

        /** @var array<string, mixed> $result */
        $result = is_array($response['result'] ?? null) ? $response['result'] : [];

        return $result;
    }

    /**
     * Decode one JSON-RPC message (or batch) from the wire.
     *
     * @throws McpDenied
     */
    public static function decode(McpServer $server, string $json): mixed
    {
        try {
            return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw McpDenied::callFailed($server->slug, 'malformed response: '.$e->getMessage());
        }
    }

    /**
     * Find the response to `$id` in a decoded body: a single message, or a
     * batch (2025-03-26 allowed servers to answer with one).
     *
     * @return array<string, mixed>|null
     */
    public static function responseIn(mixed $decoded, string $id): ?array
    {
        if (self::isResponseTo($decoded, $id)) {
            /** @var array<string, mixed> $decoded */
            return $decoded;
        }

        if (is_array($decoded) && array_is_list($decoded)) {
            foreach ($decoded as $message) {
                if (self::isResponseTo($message, $id)) {
                    /** @var array<string, mixed> $message */
                    return $message;
                }
            }
        }

        return null;
    }
}
