<?php

declare(strict_types=1);

namespace Pandora\Mcp\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\McpServer;
use Pandora\Providers\Credentials\CredentialManager;
use Psr\Http\Message\ResponseInterface;

/**
 * MCP over Streamable HTTP, speaking JSON-RPC 2.0.
 *
 * Every call is a short session: `initialize`, `notifications/initialized`,
 * the request, and -- when the server issued an `Mcp-Session-Id` -- a DELETE
 * to end it. A response may come back as `application/json` or as a
 * `text/event-stream`; both are read, under the same cap. The `sse` transport
 * kind is this class too: it names a server that answers with event streams,
 * which Streamable HTTP covers. The older HTTP+SSE transport (protocol
 * 2024-11-05: a long-lived GET stream that announces a separate POST
 * endpoint) is not spoken, because its POST endpoint is chosen by the server
 * at run time and this class's destination is the operator's alone.
 *
 * Four things this class owes the layers above, and they are all about what
 * happens when the other end misbehaves rather than when it works:
 *
 * **A fixed destination.** The endpoint comes from the server row an operator
 * wrote and from nowhere else — not from a tool argument, not from model
 * output, and not from a `Location` header the far end sent back.
 *
 * **A timeout.** A remote server that hangs must cost one tool call, not one
 * worker. The bound comes from the server row, falling back to
 * `pandora.mcp.client.timeout_seconds` (`PANDORA_MCP_TIMEOUT`) when the row
 * names none -- see `McpServer::timeoutSeconds()`. It applies to each request
 * of the session.
 *
 * **A size cap.** A response is refused at the byte level before it is
 * decoded, because `json_decode` on a hostile 2GB body is the failure the cap
 * exists to prevent — checking the size after parsing is checking it too late.
 *
 * **No leaking exceptions.** Any transport failure becomes `McpDenied`, so a
 * connection reset arrives at the run as an ordinary tool error rather than as
 * a client library's exception thrown from the middle of a tool loop.
 *
 * The credential is resolved from the Phase 3 encrypted store by key. It is
 * never on the server row and never in a log line here.
 */
final readonly class HttpTransport implements McpTransportContract
{
    /** How much of a response body is pulled per read while enforcing the cap. */
    private const READ_CHUNK_BYTES = 8192;

    public function __construct(
        private HttpFactory $http,
        private CredentialManager $credentials,
    ) {}

    public function listTools(McpServer $server): array
    {
        $result = $this->rpc($server, 'tools/list', []);

        /** @var list<array<string, mixed>> $tools */
        $tools = array_values(array_filter(
            (array) ($result['tools'] ?? []),
            static fn (mixed $tool): bool => is_array($tool),
        ));

        return $tools;
    }

    public function callTool(McpServer $server, string $remoteName, array $arguments): array
    {
        return $this->rpc($server, 'tools/call', [
            'name' => $remoteName,
            'arguments' => $arguments === [] ? new \stdClass : $arguments,
        ]);
    }

    /**
     * One call, as a whole MCP session: `initialize`, its answer,
     * `notifications/initialized`, the request, its answer.
     *
     * Stateless per call, as stdio is. A spec-compliant server refuses any
     * request before `initialize`; one that issues an `Mcp-Session-Id` on the
     * answer expects it on every later message, and the negotiated version in
     * `MCP-Protocol-Version`. Opening a session per call keeps every one of
     * those facts inside this method -- no session id is cached where another
     * tenant's call, another worker or an expired session could find it -- at
     * the cost of two extra round trips per call.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     *
     * @throws McpDenied
     */
    private function rpc(McpServer $server, string $method, array $params): array
    {
        $endpoint = (string) $server->endpoint;

        if ($endpoint === '') {
            throw McpDenied::serverUnavailable($server->slug, 'no endpoint configured');
        }

        $initializeId = McpProtocol::newId();
        [$initialized, $sessionId] = $this->exchange(
            $server,
            $endpoint,
            McpProtocol::initialize($initializeId),
            $initializeId,
            $this->headers($server, null, null),
        );

        $version = McpProtocol::negotiatedVersion($server, McpProtocol::result($server, $initialized));
        $headers = $this->headers($server, $version, $sessionId);

        try {
            $this->notify($server, $endpoint, McpProtocol::initialized(), $headers);

            $id = McpProtocol::newId();
            [$response] = $this->exchange(
                $server,
                $endpoint,
                McpProtocol::request($id, $method, $params),
                $id,
                $headers,
            );

            return McpProtocol::result($server, $response);
        } finally {
            if ($sessionId !== null) {
                $this->endSession($server, $endpoint, $headers);
            }
        }
    }

    /**
     * POST one request and read the response to it, whichever way the server
     * chose to send it: a JSON body, or an event stream carrying it among
     * whatever else the server had to say first.
     *
     * @param array<string, mixed> $message
     * @param array<string, string> $headers
     * @return array{0: array<string, mixed>, 1: string|null}
     *
     * @throws McpDenied
     */
    private function exchange(McpServer $server, string $endpoint, array $message, string $id, array $headers): array
    {
        $psr = $this->postMessage($server, $endpoint, $message, $headers)->toPsrResponse();
        $maxBytes = (int) config('pandora.mcp.client.max_response_bytes', 262144);

        $found = str_starts_with(strtolower($psr->getHeaderLine('Content-Type')), 'text/event-stream')
            ? $this->responseFromEventStream($server, $psr, $id, $maxBytes)
            // Measured before decoding, and while reading. `json_decode` on a
            // hostile body is the thing the cap exists to prevent, and so is
            // holding that body in memory in the first place.
            : McpProtocol::responseIn(
                McpProtocol::decode($server, $this->boundedBody($server, $psr, $maxBytes)),
                $id,
            );

        if ($found === null) {
            throw McpDenied::callFailed($server->slug, 'malformed response: no answer to the request');
        }

        $sessionId = trim($psr->getHeaderLine('Mcp-Session-Id'));

        // Visible ASCII only, as the spec requires of a session id. Anything
        // else is not echoed back into a header.
        $valid = $sessionId !== '' && preg_match('/^[\x21-\x7E]{1,256}$/', $sessionId) === 1;

        return [$found, $valid ? $sessionId : null];
    }

    /**
     * POST a notification. The answer is `202 Accepted` with no body, and a
     * body is not read even if one comes.
     *
     * @param array<string, mixed> $message
     * @param array<string, string> $headers
     *
     * @throws McpDenied
     */
    private function notify(McpServer $server, string $endpoint, array $message, array $headers): void
    {
        $this->postMessage($server, $endpoint, $message, $headers)->toPsrResponse()->getBody()->close();
    }

    /**
     * Tell the server the session is over, as the spec asks a client that no
     * longer needs one to.
     *
     * Best effort, deliberately. The call's answer is already in hand, and a
     * server that cannot be reached to hear "goodbye" expires the session on
     * its own; failing a finished tool call over it would be wrong. Only a
     * connection failure is swallowed, and only here. Same fixed destination,
     * no redirects, same timeout.
     *
     * @param array<string, string> $headers
     */
    private function endSession(McpServer $server, string $endpoint, array $headers): void
    {
        try {
            $this->http
                ->timeout($server->timeoutSeconds())
                ->withOptions(['allow_redirects' => false, 'stream' => true])
                ->withHeaders($headers)
                ->delete($endpoint)
                ->toPsrResponse()
                ->getBody()
                ->close();
        } catch (ConnectionException) {
            // Unreachable for the goodbye; the server's own expiry covers it.
        }
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, string> $headers
     *
     * @throws McpDenied
     */
    private function postMessage(McpServer $server, string $endpoint, array $message, array $headers): Response
    {
        try {
            $body = json_encode($message, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw McpDenied::callFailed($server->slug, 'request could not be encoded: '.$e->getMessage());
        }

        try {
            $response = $this->http
                ->timeout($server->timeoutSeconds())
                // The destination is the operator's, and it stays the
                // operator's. Guzzle follows redirects by default, so before
                // this line a server answering `302 Location:
                // http://169.254.169.254/` had our POST re-sent to the cloud
                // metadata endpoint and its body returned to the model as tool
                // output — an HTTPS-to-HTTP downgrade into the private range,
                // chosen entirely by the far end. This is the one outbound
                // surface the package has, and T6b is the reason it now has a
                // fixed destination.
                //
                // `stream` so the body is NOT buffered by the client before we
                // see it: the size cap reads it in bounded chunks and stops at
                // the limit, instead of measuring a body that is already
                // wholly in memory. Twice as true of an event stream, which
                // need not end on its own.
                ->withOptions(['allow_redirects' => false, 'stream' => true])
                ->withHeaders($headers)
                ->withBody($body, 'application/json')
                ->post($endpoint);
        } catch (\Throwable $e) {
            // A timeout, a DNS failure, a reset connection. All the same thing
            // from here: the server did not answer.
            throw McpDenied::serverUnavailable($server->slug, $e->getMessage());
        }

        // Refused rather than followed, and named rather than folded into the
        // failure below: with redirects off a 3xx is a well-formed answer with
        // an empty body, which would otherwise arrive as "malformed response"
        // and read like a broken server instead of a server steering us.
        if ($response->redirect()) {
            throw McpDenied::redirected(
                $server->slug,
                mb_substr($response->header('Location'), 0, 200),
            );
        }

        if ($response->failed()) {
            throw McpDenied::serverUnavailable(
                $server->slug,
                'HTTP '.$response->status(),
            );
        }

        return $response;
    }

    /**
     * Read an SSE body until the event carrying the response to `$id`.
     *
     * Streamable HTTP lets a server answer a POST with `text/event-stream`
     * and send notifications or requests of its own before the response.
     * Each event's `data:` lines are joined and decoded as one JSON-RPC
     * message; anything that is not the response to `$id` is skipped. The
     * stream is closed as soon as the answer arrives -- it may otherwise stay
     * open -- and the cap counts every byte read from it, skipped events
     * included, so a server that streams notifications forever is refused at
     * the cap rather than read until the timeout.
     *
     * @return array<string, mixed>|null
     *
     * @throws McpDenied
     */
    private function responseFromEventStream(McpServer $server, ResponseInterface $response, string $id, int $maxBytes): ?array
    {
        $declared = $response->getHeaderLine('Content-Length');

        if ($declared !== '' && ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw McpDenied::responseTooLarge($server->slug, $maxBytes);
        }

        $stream = $response->getBody();
        $events = new SseEventBuffer;
        $read = 0;

        try {
            while (! $stream->eof()) {
                $chunk = $stream->read(self::READ_CHUNK_BYTES);

                if ($chunk === '') {
                    break;
                }

                $read += strlen($chunk);

                if ($read > $maxBytes) {
                    $stream->close();

                    throw McpDenied::responseTooLarge($server->slug, $maxBytes);
                }

                foreach ($events->push($chunk) as $data) {
                    $found = McpProtocol::responseIn(McpProtocol::decode($server, $data), $id);

                    if ($found !== null) {
                        $stream->close();

                        return $found;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            if ($e instanceof McpDenied) {
                throw $e;
            }

            // The connection went away mid-stream. From here that is the
            // same fact as never answering.
            throw McpDenied::serverUnavailable($server->slug, $e->getMessage());
        }

        $last = $events->finish();

        return $last === null ? null : McpProtocol::responseIn(McpProtocol::decode($server, $last), $id);
    }

    /**
     * Read at most `$maxBytes` of the body, and refuse the moment there is
     * more.
     *
     * A declared `Content-Length` over the cap is refused without reading a
     * byte. Otherwise the stream is pulled in chunks and abandoned as soon as
     * the running total crosses the cap, so a hostile server can cost this
     * worker at most the cap plus one chunk -- not whatever it chose to send.
     *
     * @throws McpDenied
     */
    private function boundedBody(McpServer $server, ResponseInterface $response, int $maxBytes): string
    {
        $declared = $response->getHeaderLine('Content-Length');

        if ($declared !== '' && ctype_digit($declared) && (int) $declared > $maxBytes) {
            throw McpDenied::responseTooLarge($server->slug, $maxBytes);
        }

        $stream = $response->getBody();
        $body = '';

        try {
            while (! $stream->eof()) {
                $chunk = $stream->read(self::READ_CHUNK_BYTES);

                if ($chunk === '') {
                    // A stream that is not at EOF and yields nothing has
                    // nothing more to give right now; treating it as the end
                    // keeps a stalled body from spinning this loop.
                    break;
                }

                $body .= $chunk;

                if (strlen($body) > $maxBytes) {
                    $stream->close();

                    throw McpDenied::responseTooLarge($server->slug, $maxBytes);
                }
            }
        } catch (\RuntimeException $e) {
            if ($e instanceof McpDenied) {
                throw $e;
            }

            // The connection went away mid-body. From here that is the same
            // fact as never answering.
            throw McpDenied::serverUnavailable($server->slug, $e->getMessage());
        }

        return $body;
    }

    /**
     * @return array<string, string>
     */
    private function headers(McpServer $server, ?string $protocolVersion, ?string $sessionId): array
    {
        // Both, always: a Streamable HTTP server chooses per response whether
        // to answer with JSON or with an event stream, and may refuse a client
        // that does not accept the one it chose.
        $headers = ['Accept' => 'application/json, text/event-stream'];

        // After negotiation, the version agreed -- not the one asked for.
        if ($protocolVersion !== null) {
            $headers['MCP-Protocol-Version'] = $protocolVersion;
        }

        if ($sessionId !== null) {
            $headers['Mcp-Session-Id'] = $sessionId;
        }

        if ($server->credential_key === null || $server->credential_key === '') {
            return $headers;
        }

        $credential = $this->credentials->resolve($server->credential_key);

        if ($credential === null) {
            return $headers;
        }

        // Read here and nowhere else. The secret is not logged, not returned,
        // and not put on the server row.
        $headers['Authorization'] = 'Bearer '.$credential->secret();

        return $headers;
    }
}
