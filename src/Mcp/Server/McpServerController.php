<?php

declare(strict_types=1);

namespace Pandora\Mcp\Server;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Pandora\Agents\Agent;
use Pandora\Audit\AuditLogger;
use Pandora\Contracts\ActorResolver;
use Pandora\Conversations\Session;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Pandora;
use Pandora\Providers\Data\ToolCall;
use Pandora\Runs\Run;
use Pandora\Tools\Enums\AuthorizationLayer;
use Pandora\Tools\Schema\RuleSchemaGenerator;
use Pandora\Tools\Tool;
use Pandora\Tools\ToolContext;
use Pandora\Tools\ToolDecision;
use Pandora\Tools\ToolGatekeeper;

/**
 * Pandora as an MCP server: our tools, exposed to somebody else's agent.
 *
 * Off unless a deployment turns it on, and serving nothing unless a deployment
 * names it. Installing a package should expose nothing at all (ADR-0014).
 *
 * The property this class exists for is that **a valid token is not an
 * authorization**. Two questions, in order, and they are answered by different
 * things:
 *
 *   1. is this tool exposed?              — the allowlist, in configuration
 *   2. may THIS ACTOR make THIS CALL?     — ToolGatekeeper, every layer of it
 *
 * The second used to be the tool's own authorize() and nothing else, which
 * skipped the tenant restriction, the deployment's ToolPolicy and the risk
 * floor: an exposed `high` tool ran over this surface with no approval at all,
 * though the same call from an agent run would have paused for a human. Only
 * the gatekeeper decides a tool call, so it decides this one too.
 *
 * There is nobody to approve on this surface -- no run to pause and no card a
 * human resolves -- so a call the gatekeeper would PAUSE (approval or
 * confirmation) is refused rather than executed. An operator who wants a
 * high-risk tool callable over MCP says so in a ToolPolicy that waives
 * approval for it: a decision made where decisions about tools are made, not a
 * side door.
 *
 * Tools only. No resources, no prompts, and above all no sampling — a remote
 * server asking us to spend a model call on its behalf is a budget hole with a
 * protocol around it. The handshake (`initialize`, `notifications/initialized`,
 * `ping`) is answered, because a spec-compliant client sends it before
 * anything else and gives up when it is refused.
 */
final readonly class McpServerController
{
    /**
     * The protocol revisions this server can speak, newest first. A client
     * asking for one of these gets it back; anything else gets the newest, and
     * the client decides whether it can live with that -- the negotiation the
     * MCP lifecycle specifies.
     */
    public const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(
        private Exposure $exposure,
        private ActorResolver $actors,
        private TenantManager $tenants,
        private AuditLogger $audit,
        private RuleSchemaGenerator $schemas,
        private ToolGatekeeper $gatekeeper,
    ) {}

    public function __invoke(Request $request): JsonResponse|Response
    {
        if (! $this->exposure->enabled()) {
            // 404 rather than 403: a server that is off should not confirm it
            // exists and could be turned on.
            abort(404);
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $request->json()->all();
        $id = $payload['id'] ?? null;
        $method = is_string($payload['method'] ?? null) ? $payload['method'] : '';

        // A notification carries no id and must not be answered with a body
        // (JSON-RPC 2.0 §4.1); over HTTP the MCP transport acknowledges one
        // with 202 Accepted. `notifications/initialized` is the one every
        // client sends. Any other notification is accepted and ignored, for
        // the same reason: refusing a notification has nobody to tell.
        if (! array_key_exists('id', $payload) && str_starts_with($method, 'notifications/')) {
            return new Response('', 202);
        }

        return match ($method) {
            'initialize' => $this->initialize($payload, $id),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->listTools($id),
            'tools/call' => $this->callTool($payload, $id),
            default => $this->error($id, -32601, 'Method not found. This server exposes tools only.'),
        };
    }

    /**
     * The MCP handshake.
     *
     * Advertises `tools` and nothing else: no resources, no prompts and no
     * sampling, because what this server does not claim a client never asks
     * for. `listChanged` is not claimed either -- the allowlist is
     * configuration, and nothing here pushes a change to a connected client.
     *
     * @param array<string, mixed> $payload
     */
    private function initialize(array $payload, mixed $id): JsonResponse
    {
        /** @var array<string, mixed> $params */
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $requested = $params['protocolVersion'] ?? null;

        $version = is_string($requested) && in_array($requested, self::PROTOCOL_VERSIONS, true)
            ? $requested
            : self::PROTOCOL_VERSIONS[0];

        return $this->result($id, [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => new \stdClass],
            'serverInfo' => ['name' => 'pandora', 'version' => Pandora::VERSION],
        ]);
    }

    private function listTools(mixed $id): JsonResponse
    {
        $tools = [];

        foreach ($this->exposure->tools() as $tool) {
            // Listed if exposed, regardless of who is asking. What a caller
            // may CALL is decided per call, against the actor, and a listing
            // narrowed per actor would leak the shape of our permission model
            // to anybody with a token.
            $tools[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'inputSchema' => $tool->schema($this->schemas),
            ];
        }

        return $this->result($id, ['tools' => $tools]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function callTool(array $payload, mixed $id): JsonResponse
    {
        /** @var array<string, mixed> $params */
        $params = (array) ($payload['params'] ?? []);
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';

        /** @var array<string, mixed> $arguments */
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $tool = $this->exposure->find($name);

        if ($tool === null) {
            // The same answer for "not exposed" and "does not exist". A caller
            // learns what this server serves, not what this installation has.
            return $this->error($id, -32602, 'No such tool.');
        }

        $actor = $this->actors->current();

        if ($actor === null || $actor->isSystem()) {
            // A system actor here would mean a request that authenticated as
            // nobody in particular, and every authorize() that asks "may this
            // person" would get an answer about a process instead.
            return $this->denied($id, $tool, 'no actor');
        }

        $context = $this->contextFor($actor);

        // Every layer, through the one class allowed to decide a tool call.
        $decision = $this->gatekeeper->evaluate(
            new ToolCall(id: $context->toolCallId, name: $tool->name(), arguments: $arguments),
            $context,
        );

        if ($decision->isDenied()) {
            return $this->refuse($id, $tool, $decision);
        }

        if ($decision->pausesRun()) {
            // There is no run to pause and no human on this surface to resolve
            // an approval card. Executing anyway is the defect this replaced;
            // refusing is the only answer that keeps the approval meaningful.
            return $this->denied(
                $id,
                $tool,
                'requires_approval',
                'This tool call requires human approval, which cannot be granted over MCP.',
                -32001,
            );
        }

        $input = $decision->input;

        if ($input === null) {
            // A decision that proceeds always carries validated input. One
            // without it is a gatekeeper bug, and it fails closed.
            return $this->denied($id, $tool, 'no input');
        }

        try {
            $result = $tool->handle($input, $context);
        } catch (\Throwable $e) {
            // Most of these are one specific mistake: exposing a tool that
            // needs a RUN. `inspect_run_status` reads the run it is inside;
            // over this surface there is no run, so it reaches for state that
            // is not there. That is an operator misconfiguration and it must
            // read as one -- a stack trace to a protocol client tells the
            // caller about our internals and tells the operator nothing.
            report($e);

            $this->audit->record(
                action: 'mcp.server_call',
                targetType: 'tool',
                targetId: $tool->name(),
                severity: 'warning',
                metadata: [
                    'tool' => $tool->name(),
                    'ok' => false,
                    'error' => 'The tool failed. Tools that need a run cannot be exposed over MCP.',
                ],
            );

            return $this->error(
                $id,
                -32000,
                'That tool cannot be called over MCP. It needs a run, and this surface has none.',
            );
        }

        $this->audit->record(
            action: 'mcp.server_call',
            targetType: 'tool',
            targetId: $tool->name(),
            metadata: [
                'tool' => $tool->name(),
                // The tenant is recorded because tenancy on this surface is
                // ambient: it comes from the host's own resolution of the
                // request, never from anything the caller sent.
                'tenant_id' => $this->tenants->currentId(),
                'ok' => $result->ok,
                // Said when it happened: a policy may narrow a call's
                // arguments, and the caller is not told, so the record is.
                'arguments_modified' => $decision->wasModified(),
            ],
        );

        return $this->result($id, [
            'content' => [['type' => 'text', 'text' => $result->content]],
            'isError' => ! $result->ok,
        ]);
    }

    /**
     * A context for a call that has no run behind it.
     *
     * The tool is being called by a person through a protocol rather than by
     * an agent inside a loop, so there is no persisted run, session or agent.
     * The gatekeeper still needs all three, and each is built to mean exactly
     * what this surface is:
     *
     * - the AGENT is unsaved and its allowlist is the exposure allowlist,
     *   because that is what decides what a protocol caller may ask for -- the
     *   part an agent's own allowlist plays inside a run. It carries no
     *   approval policy, so nothing is pre-approved;
     * - the RUN is unsaved and carries the ambient tenant, so the tenant
     *   restriction (layer 3) is applied to the tenant the host resolved and
     *   never to one the caller named. It carries no autonomy level: the
     *   caller is an authenticated person, and anything that would pause for
     *   a human is refused above rather than leashed here.
     *
     * Tools that need a real run say so through `authorize()` or fail in
     * `handle()`, and both are refused: `delegate_to_agent` over MCP would be
     * a way to start a run from outside every budget that governs runs.
     */
    private function contextFor(ActorContext $actor): ToolContext
    {
        $agent = new Agent;
        $agent->forceFill([
            'slug' => 'mcp-server',
            'name' => 'MCP server',
            'tool_policy' => ['allow' => $this->exposure->allowlist()],
        ]);

        $run = new Run;
        $run->forceFill(['tenant_id' => $this->tenants->currentId()]);

        return new ToolContext(
            run: $run,
            agent: $agent,
            session: new Session,
            actor: $actor,
            toolCallId: 'mcp_'.bin2hex(random_bytes(6)),
        );
    }

    /**
     * A gatekeeper refusal, translated for a protocol client.
     *
     * Invalid arguments are the caller's mistake and say what was wrong
     * (-32602). Everything else is one undifferentiated "not authorized":
     * which layer refused is an operator fact about our configuration, and it
     * goes to the audit trail rather than to whoever holds the token.
     */
    private function refuse(mixed $id, Tool $tool, ToolDecision $decision): JsonResponse
    {
        if ($decision->layer === AuthorizationLayer::Validation) {
            return $this->error($id, -32602, (string) $decision->reason);
        }

        return $this->denied(
            $id,
            $tool,
            $decision->layer === AuthorizationLayer::Tool
                ? 'not authorized'
                : 'refused by '.$decision->layer->value,
        );
    }

    private function denied(
        mixed $id,
        Tool $tool,
        string $reason,
        string $message = 'Not authorized to call this tool.',
        int $code = -32000,
    ): JsonResponse {
        $this->audit->record(
            action: 'mcp.exposure_denied',
            targetType: 'tool',
            targetId: $tool->name(),
            severity: 'warning',
            metadata: ['tool' => $tool->name(), 'reason' => $reason],
        );

        return $this->error($id, $code, $message);
    }

    /**
     * @param array<string, mixed>|\stdClass $result
     */
    private function result(mixed $id, array|\stdClass $result): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
    }

    private function error(mixed $id, int $code, string $message): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }
}
