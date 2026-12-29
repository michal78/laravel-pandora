<?php

declare(strict_types=1);

namespace Pandora\Tests\Support;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;

/**
 * An MCP server behind `Http::fake()` that speaks the lifecycle.
 *
 * The HTTP transport now opens every call with `initialize` and
 * `notifications/initialized`, and matches the response by id. Tests that
 * are about something else -- where a request was sent, how big a body may
 * be, how `params` is encoded -- answer those two the way a server would and
 * get on with their own question.
 *
 * `$answer` is the result for every request after the handshake, or a closure
 * `(string $method, array $params, Request $request)` returning a result
 * array or a ready-made fake response.
 */
final class McpHttpFake
{
    /**
     * @param array<string, mixed>|Closure(string, array<string, mixed>, Request): (array<string, mixed>|PromiseInterface) $answer
     */
    public static function answering(array|Closure $answer, string $protocolVersion = '2025-06-18'): Closure
    {
        return static function (Request $request) use ($answer, $protocolVersion): PromiseInterface {
            if ($request->method() === 'DELETE') {
                return Http::response('', 200);
            }

            /** @var array<string, mixed> $message */
            $message = json_decode($request->body(), true, 64, JSON_THROW_ON_ERROR);
            $method = is_string($message['method'] ?? null) ? $message['method'] : '';

            if (! array_key_exists('id', $message)) {
                return Http::response('', 202);
            }

            if ($method === 'initialize') {
                return Http::response([
                    'jsonrpc' => '2.0',
                    'id' => $message['id'],
                    'result' => [
                        'protocolVersion' => $protocolVersion,
                        'capabilities' => ['tools' => new \stdClass],
                        'serverInfo' => ['name' => 'fake', 'version' => '1.0.0'],
                    ],
                ]);
            }

            /** @var array<string, mixed> $params */
            $params = is_array($message['params'] ?? null) ? $message['params'] : [];
            $result = $answer instanceof Closure ? $answer($method, $params, $request) : $answer;

            if ($result instanceof PromiseInterface) {
                return $result;
            }

            return Http::response(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result]);
        };
    }

    /**
     * The raw body of the one request sent for `$method`.
     */
    public static function sentBody(string $method): string
    {
        $bodies = [];

        Http::recorded(function (Request $request) use ($method, &$bodies): bool {
            $decoded = json_decode($request->body(), true);

            if (is_array($decoded) && ($decoded['method'] ?? null) === $method) {
                $bodies[] = $request->body();
            }

            return false;
        });

        Assert::assertCount(1, $bodies, "Expected exactly one [{$method}] request.");

        return $bodies[0];
    }
}
