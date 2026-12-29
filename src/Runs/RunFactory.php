<?php

declare(strict_types=1);

namespace Pandora\Runs;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Pandora\Agents\Agent;
use Pandora\Conversations\Conversation;
use Pandora\Conversations\Session;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Runs\Enums\AutonomyLevel;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Enums\TriggerType;
use Pandora\Support\Concerns\DetectsUniqueViolations;
use Pandora\Support\CorrelationId;

/**
 * Creates runs in `pending`.
 *
 * Deadline and budgets are stamped at creation from the agent's configuration,
 * so a later change to the agent cannot retroactively extend a run that is
 * already in flight.
 *
 * Everything a run must carry before its first job can execute is written by
 * the INSERT, not stamped afterwards. A run dispatched on the `sync` queue
 * driver executes inside the caller's `dispatch()`, so a column set after it
 * returns is a column the whole run ran without -- for `autonomy_level` that
 * meant an automation ran as if a human were watching.
 *
 * A repeated idempotency key returns the existing run with
 * `wasRecentlyCreated === false`, and callers must treat that as "somebody
 * already did this": no message, no metadata, no job.
 */
final class RunFactory
{
    use DetectsUniqueViolations;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly TenantManager $tenants,
        private readonly CorrelationId $correlation,
    ) {}

    /**
     * @param array<string, mixed> $metadata
     */
    public function create(
        Agent $agent,
        Session $session,
        ?Conversation $conversation = null,
        ?ActorContext $actor = null,
        TriggerType $trigger = TriggerType::UserMessage,
        ?string $input = null,
        ?string $idempotencyKey = null,
        ?Run $parent = null,
        ?string $providerKey = null,
        ?string $modelKey = null,
        array $metadata = [],
        ?AutonomyLevel $autonomyLevel = null,
        ?string $automationId = null,
    ): Run {
        try {
            return $this->insert(
                $agent, $session, $conversation, $actor, $trigger, $input, $idempotencyKey, $parent,
                $providerKey, $modelKey, $metadata, $autonomyLevel, $automationId,
            );
        } catch (QueryException $e) {
            // Two deliveries with one key that both passed the lookup: the
            // unique index decided, and the loser returns the winner's run.
            // Any other query error is a real fault and propagates.
            if ($idempotencyKey === null || ! $this->isUniqueViolation($e)) {
                throw $e;
            }

            $existing = $this->existing($idempotencyKey);

            if ($existing === null) {
                throw $e;
            }

            return $existing;
        }
    }

    /**
     * The run already created for this idempotency key, if any.
     */
    public function existing(string $idempotencyKey): ?Run
    {
        /** @var Run|null $existing */
        $existing = Run::query()->where('idempotency_key', $idempotencyKey)->first();

        return $existing;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function insert(
        Agent $agent,
        Session $session,
        ?Conversation $conversation,
        ?ActorContext $actor,
        TriggerType $trigger,
        ?string $input,
        ?string $idempotencyKey,
        ?Run $parent,
        ?string $providerKey,
        ?string $modelKey,
        array $metadata,
        ?AutonomyLevel $autonomyLevel,
        ?string $automationId,
    ): Run {
        return $this->connection->transaction(function () use (
            $agent, $session, $conversation, $actor, $trigger, $input, $idempotencyKey, $parent,
            $providerKey, $modelKey, $metadata, $autonomyLevel, $automationId,
        ): Run {
            if ($idempotencyKey !== null) {
                $existing = $this->existing($idempotencyKey);

                if ($existing !== null) {
                    return $existing;
                }
            }

            /** @var Run $run */
            $run = Run::query()->create([
                'tenant_id' => $this->tenants->currentId(),
                'agent_id' => $agent->getKey(),
                'conversation_id' => $conversation?->getKey(),
                'session_id' => $session->getKey(),
                'parent_run_id' => $parent?->getKey(),
                'delegation_depth' => $parent !== null ? $parent->delegation_depth + 1 : 0,
                'state' => RunState::Pending->value,
                'trigger_type' => $trigger->value,
                'correlation_id' => $parent?->correlation_id ?? $this->correlation->current(),
                'idempotency_key' => $idempotencyKey,
                'actor_type' => $actor?->type,
                'actor_id' => $actor?->id,
                // Deliberately NOT stamped from the agent or the conversation.
                // These columns mean "the model this run is pinned to", and
                // the router reads them as a run-level override. Pre-filling
                // them with the agent's default would make every run look
                // pinned, put the agent and conversation precedence levels out
                // of reach, and label every routing decision wrongly on the
                // trace. Only an explicit override set by the caller lands
                // here; the model each call actually used is written later.
                'provider_key' => $providerKey,
                'model_key' => $modelKey,
                'metadata' => $metadata === [] ? null : $metadata,
                // Null means interactive. An automation's level must be on the
                // row before any job can read it -- see the class docblock.
                'autonomy_level' => $autonomyLevel?->value,
                'automation_id' => $automationId,
                'input' => $input,
                'currency' => $agent->currency ?? 'USD',
                // Stamped now so an agent edit cannot extend a live run.
                'deadline_at' => now()->addSeconds($agent->max_duration_seconds),
            ]);

            return $run;
        });
    }
}
