<?php

declare(strict_types=1);

namespace Pandora\Automation;

use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Pandora\Agents\Agent;
use Pandora\Agents\AgentRunner;
use Pandora\Audit\AuditLogger;
use Pandora\Automation\Enums\ConcurrencyPolicy;
use Pandora\Automation\Enums\DisabledBy;
use Pandora\Automation\Enums\OccurrenceStatus;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Exceptions\AutomationRefused;
use Pandora\Exceptions\PandoraException;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Runs\RunCanceller;
use Pandora\Support\Concerns\DetectsUniqueViolations;
use Pandora\Support\Redactor;
use Psr\Log\LoggerInterface;

/**
 * Turns one occurrence of an automation into at most one run.
 *
 * The sequence is fixed and each step is cheaper than the next:
 *
 *   claim  →  agent  →  condition  →  concurrency  →  autonomy  →  supersede  →  run
 *
 * `cancel_previous` supersedes the live run only after the autonomy budget has
 * agreed to a replacement. Cancelling first meant an exhausted budget left the
 * automation with neither the old run nor a new one.
 *
 * **The claim is an INSERT, and it is the whole concurrency story.** The
 * occurrence's idempotency key is derived deterministically from the
 * automation and the occurrence timestamp, and carries a unique index. Two
 * schedulers that both notice the 09:00 occurrence compute the same key, both
 * try to insert, and exactly one succeeds -- decided by the database, before
 * either has evaluated a condition or spent a token.
 *
 * The alternative everybody writes first is `if ($automation->last_run_at <
 * $due)`, which is a check-then-act race whose window is a database round
 * trip. It fails exactly under the load that made somebody run two schedulers.
 *
 * Every refusal after a successful claim UPDATES the claimed row rather than
 * deleting it, so the history distinguishes "never fired" from "fired and
 * declined". A silence looks identical to a scheduler that died last Tuesday.
 *
 * A dispatch that FAILS -- anything thrown after the claim that is not a
 * refusal -- marks the row `failed`, counts against the retry policy and is
 * rethrown so the queue retries it. A retry may re-claim a `failed` row (and
 * only a failed one) with a conditional update, so retries do real work
 * instead of bouncing off their own unique key.
 */
final class AutomationDispatcher
{
    use DetectsUniqueViolations;

    public function __construct(
        private readonly AgentRunner $agents,
        private readonly ConditionRegistry $conditions,
        private readonly AutonomyBudget $autonomy,
        private readonly AuditLogger $audit,
        private readonly TenantManager $tenants,
        private readonly RunCanceller $canceller,
        private readonly LoggerInterface $logger,
        private readonly Redactor $redactor,
    ) {}

    /**
     * Dispatch one occurrence.
     *
     * Returns the occurrence row, or null when this occurrence was already
     * claimed by somebody else -- which is a success, not an error: the run
     * exists, it just is not ours.
     *
     * @param array<string, mixed> $payload extra context, e.g. a webhook body
     */
    public function dispatch(
        Automation $automation,
        CarbonInterface $occurrence,
        array $payload = [],
        ?string $idempotencyKey = null,
        bool $synchronous = false,
    ): ?AutomationRun {
        $key = $idempotencyKey ?? AutomationRun::keyFor((string) $automation->getKey(), $occurrence);

        [$claim, $retry] = $this->claim($automation, $occurrence, $key);

        if ($claim === null) {
            return null;
        }

        try {
            $agent = $this->agentFor($automation);

            $this->assertConditionHolds($automation);
            $live = $this->liveRunsAllowedToContinue($automation);
            $this->autonomy->assert($automation);
            $this->supersede($live);

            $run = $this->createRun($automation, $agent, $key, $payload, $synchronous);
        } catch (AutomationRefused $e) {
            return $this->refuse($automation, $claim, $e);
        } catch (\Throwable $e) {
            // Not a refusal: the dispatch itself broke. Classified, logged,
            // recorded on the claim and counted -- then rethrown, so the queue
            // still sees a failed job and retries it.
            $this->fail($automation, $claim, $key, $e, countsAsNewFailure: ! $retry);

            throw $e;
        }

        $claim->forceFill([
            'status' => OccurrenceStatus::Dispatched,
            'run_id' => $run->getKey(),
        ])->save();

        $automation->forceFill([
            'last_run_at' => now(),
            'last_run_id' => $run->getKey(),
            'consecutive_failures' => 0,
        ])->save();

        $this->audit->record(
            action: 'automation.fired',
            targetType: 'automation',
            targetId: $automation->id,
            runId: (string) $run->getKey(),
            metadata: [
                'slug' => $automation->slug,
                'trigger' => $automation->trigger_type->value,
                'scheduled_for' => $occurrence->toIso8601String(),
                'autonomy_level' => $run->autonomy_level?->value,
            ],
        );

        return $claim;
    }

    /**
     * Insert the claim, or discover somebody else has it.
     *
     * A unique-constraint violation is the expected, healthy outcome under
     * concurrency, so it is caught here rather than allowed to fail a job.
     * Any other query error is a real problem and is left to propagate.
     *
     * The one exception is a claim whose dispatch FAILED: that is a retry of
     * our own occurrence, and it re-claims the row with a conditional update
     * so exactly one retrier wins. Every other status is final.
     *
     * @return array{0: AutomationRun|null, 1: bool} the claim, and whether it is a retry
     */
    private function claim(Automation $automation, CarbonInterface $occurrence, string $key): array
    {
        try {
            /** @var AutomationRun $claim */
            $claim = AutomationRun::query()->create([
                'tenant_id' => $automation->tenant_id ?? $this->tenants->currentId(),
                'automation_id' => $automation->getKey(),
                'scheduled_for' => $occurrence,
                'status' => OccurrenceStatus::Claimed->value,
                'idempotency_key' => $key,
            ]);

            return [$claim, false];
        } catch (QueryException $e) {
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }
        }

        $reclaimed = AutomationRun::query()
            ->where('automation_id', $automation->getKey())
            ->where('idempotency_key', $key)
            ->where('status', OccurrenceStatus::Failed->value)
            ->update([
                'status' => OccurrenceStatus::Claimed->value,
                'updated_at' => now(),
            ]);

        if ($reclaimed !== 1) {
            return [null, false];
        }

        /** @var AutomationRun $claim */
        $claim = AutomationRun::query()
            ->where('automation_id', $automation->getKey())
            ->where('idempotency_key', $key)
            ->firstOrFail();

        return [$claim, true];
    }

    private function agentFor(Automation $automation): Agent
    {
        /** @var Agent|null $agent */
        $agent = Agent::query()->find($automation->agent_id);

        if ($agent === null) {
            throw AutomationRefused::agentMissing($automation->slug);
        }

        if (! $agent->enabled) {
            throw AutomationRefused::agentDisabled($automation->slug, $agent->slug);
        }

        return $agent;
    }

    private function assertConditionHolds(Automation $automation): void
    {
        if ($this->conditions->evaluate($automation)) {
            return;
        }

        $name = $automation->condition['name'] ?? 'condition';

        throw AutomationRefused::conditionFalse($automation->slug, is_string($name) ? $name : 'condition');
    }

    /**
     * The concurrency policy, applied to runs this automation actually
     * started -- not to the agent's runs generally. An automation that shares
     * an agent with the chat page must not be blocked by somebody typing.
     *
     * Returns the live runs `cancel_previous` will supersede, WITHOUT
     * cancelling them: that waits until every remaining check has passed.
     *
     * @return list<Run>
     */
    private function liveRunsAllowedToContinue(Automation $automation): array
    {
        if ($automation->concurrency_policy === ConcurrencyPolicy::Allow) {
            return [];
        }

        /** @var list<Run> $live */
        $live = Run::query()
            ->where('automation_id', $automation->getKey())
            ->whereIn('state', RunState::liveStates())
            ->get()
            ->all();

        if ($live === []) {
            return [];
        }

        if ($automation->concurrency_policy === ConcurrencyPolicy::Skip) {
            throw AutomationRefused::alreadyRunning($automation->slug);
        }

        return $live;
    }

    /**
     * CancelPrevious: only the latest occurrence matters. Cancellation is
     * requested, not forced -- in-flight tool calls still finish, because
     * killing one mid-write is worse than letting it complete.
     *
     * @param list<Run> $live
     */
    private function supersede(array $live): void
    {
        foreach ($live as $run) {
            $this->canceller->cancel($run, 'Superseded by a later occurrence of this automation.');
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createRun(
        Automation $automation,
        Agent $agent,
        string $key,
        array $payload,
        bool $synchronous,
    ): Run {
        $pending = $this->agents->agent($agent)
            // A system actor carries no Authorizable, so any tool whose
            // authorization depends on a user is denied rather than quietly
            // allowed. An automation is not a person.
            ->asSystem('automation:'.$automation->slug)
            ->triggeredBy($automation->runTrigger())
            // On the row from the INSERT. Stamping it after dispatch() let a
            // synchronous run execute its whole tool loop with no autonomy
            // level -- i.e. as an interactive run, unclamped -- and hid it
            // from the concurrency check above while it did.
            ->autonomous($automation->effectiveAutonomy($agent), (string) $automation->getKey())
            ->idempotencyKey($key)
            ->withContext(array_merge(
                $automation->context ?? [],
                $payload === [] ? [] : ['payload' => $payload],
                ['automation' => ['slug' => $automation->slug, 'name' => $automation->name]],
            ));

        return $synchronous
            ? $pending->run($automation->instruction())
            : $pending->dispatch($automation->instruction());
    }

    /**
     * Record a dispatch that broke, and count it.
     *
     * Classified the way `RunFailer` classifies: a PandoraException carries a
     * stable code and is expected; anything else is unclassified, logged in
     * full (redacted) at error, and is the one an operator most needs to see.
     *
     * Only the first failure of an occurrence counts against the retry policy.
     * The queue retries one occurrence several times, and counting each
     * attempt would let one transient outage disable a healthy automation.
     */
    private function fail(
        Automation $automation,
        AutomationRun $claim,
        string $key,
        \Throwable $e,
        bool $countsAsNewFailure,
    ): void {
        $classified = $e instanceof PandoraException;
        $code = $classified ? $e->errorCode() : 'unclassified';
        $message = $this->redactor->redactText($e->getMessage());

        $this->logger->error('Pandora automation dispatch failed', [
            'automation_id' => $automation->getKey(),
            'occurrence_id' => $claim->getKey(),
            'exception' => $e::class,
            'message' => $message,
            'classified' => $classified,
        ]);

        // A synchronous run can throw after its row exists. Link it, so the
        // history points at the trace that explains the failure.
        $run = Run::query()->where('idempotency_key', $key)->first();

        $claim->forceFill([
            'status' => OccurrenceStatus::Failed,
            'reason' => mb_substr($code, 0, 191),
            'error' => $message,
            'run_id' => $run?->getKey() ?? $claim->run_id,
        ])->save();

        $this->audit->record(
            action: 'automation.failed',
            targetType: 'automation',
            targetId: $automation->id,
            runId: $run === null ? null : (string) $run->getKey(),
            severity: 'error',
            metadata: [
                'slug' => $automation->slug,
                'error_class' => $e::class,
                'error_code' => $code,
                'classified' => $classified,
            ],
        );

        if (! $countsAsNewFailure) {
            return;
        }

        $failures = $automation->consecutive_failures + 1;

        $automation->forceFill(['consecutive_failures' => $failures])->save();

        $limit = $automation->failureLimit();

        if ($limit !== null && $failures >= $limit) {
            $this->autonomy->disable($automation, sprintf(
                'Disabled after %d consecutive failures. The last was: %s',
                $failures,
                $message,
            ), DisabledBy::RetryPolicy);
        }
    }

    /**
     * Record why this occurrence produced nothing.
     *
     * `condition` and `unknown_condition` are `skipped`; a policy saying no is
     * `refused`. The distinction matters to whoever is reading the history at
     * 3am: a skip is the automation working, a refusal is the automation
     * being stopped.
     */
    private function refuse(Automation $automation, AutomationRun $claim, AutomationRefused $e): AutomationRun
    {
        $skipped = in_array($e->reason, ['condition', 'unknown_condition'], true);

        $claim->forceFill([
            'status' => $skipped ? OccurrenceStatus::Skipped : OccurrenceStatus::Refused,
            'reason' => $e->reason,
            'error' => $e->getMessage(),
        ])->save();

        $this->audit->record(
            action: 'automation.refused',
            targetType: 'automation',
            targetId: $automation->id,
            severity: $skipped ? 'info' : 'warning',
            metadata: [
                'slug' => $automation->slug,
                'reason' => $e->reason,
                'message' => $e->getMessage(),
            ],
        );

        return $claim;
    }
}
