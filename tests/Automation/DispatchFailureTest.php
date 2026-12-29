<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Pandora\Audit\AuditLog;
use Pandora\Automation\AutomationDispatcher;
use Pandora\Automation\AutomationRun;
use Pandora\Automation\Enums\ConcurrencyPolicy;
use Pandora\Automation\Enums\OccurrenceStatus;
use Pandora\Jobs\RunAutomation;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Tests\Fixtures\AutomationFactory;

/**
 * A dispatch that breaks, as opposed to one that is refused.
 *
 * Before this, anything thrown after the claim other than AutomationRefused
 * left the occurrence row `claimed` forever (`failed` was never written), the
 * queue's retries bounced off their own unique key and did nothing, and only a
 * PandoraException counted toward `retry_policy.disable_after_failures` -- so
 * a database error, the commonest real failure, never tripped it.
 */
beforeEach(function (): void {
    $this->dispatcher = app(AutomationDispatcher::class);
    $this->explode = true;

    config()->set('pandora.automation.conditions', [
        'flaky' => function (array $arguments): bool {
            if ($this->explode) {
                throw new RuntimeException('connection reset by peer');
            }

            return true;
        },
    ]);
});

it('records a non-Pandora dispatch failure as failed, and rethrows it', function (): void {
    $automation = AutomationFactory::due(['condition' => ['name' => 'flaky']]);

    expect(fn () => $this->dispatcher->dispatch($automation, Carbon::parse('2026-07-01 09:00:00')))
        ->toThrow(RuntimeException::class, 'connection reset by peer');

    /** @var AutomationRun $claim */
    $claim = AutomationRun::query()->sole();

    expect($claim->status)->toBe(OccurrenceStatus::Failed)
        ->and($claim->reason)->toBe('unclassified')
        ->and($claim->error)->toContain('connection reset by peer')
        ->and($automation->refresh()->consecutive_failures)->toBe(1)
        ->and(AuditLog::query()->pluck('action')->all())->toContain('automation.failed');
});

it('lets a retry re-claim a failed occurrence and finish it', function (): void {
    $automation = AutomationFactory::due(['condition' => ['name' => 'flaky']]);
    $at = Carbon::parse('2026-07-01 09:00:00');

    expect(fn () => $this->dispatcher->dispatch($automation, $at))->toThrow(RuntimeException::class);

    $this->explode = false;

    $retried = $this->dispatcher->dispatch($automation->refresh(), $at);

    expect($retried)->not->toBeNull()
        ->and($retried->status)->toBe(OccurrenceStatus::Dispatched)
        ->and($retried->run_id)->not->toBeNull()
        ->and(AutomationRun::query()->count())->toBe(1)
        ->and($automation->refresh()->consecutive_failures)->toBe(0);
});

it('still refuses to re-claim an occurrence that did not fail', function (): void {
    $automation = AutomationFactory::due(['concurrency_policy' => ConcurrencyPolicy::Allow->value]);
    $at = Carbon::parse('2026-07-01 09:00:00');

    $this->dispatcher->dispatch($automation, $at);

    expect($this->dispatcher->dispatch($automation->refresh(), $at))->toBeNull()
        ->and(Run::query()->count())->toBe(1);
});

it('counts one failure per occurrence, however many times the queue retries it', function (): void {
    $automation = AutomationFactory::due(['condition' => ['name' => 'flaky']]);
    $at = Carbon::parse('2026-07-01 09:00:00');

    foreach (range(1, 3) as $attempt) {
        expect(fn () => $this->dispatcher->dispatch($automation->refresh(), $at))->toThrow(RuntimeException::class);
    }

    expect($automation->refresh()->consecutive_failures)->toBe(1);
});

it('counts a non-Pandora failure through the job and disables at the limit', function (): void {
    $automation = AutomationFactory::due([
        'condition' => ['name' => 'flaky'],
        'retry_policy' => ['disable_after_failures' => 2],
    ]);

    foreach (['2026-07-01 09:00:00', '2026-07-01 10:00:00'] as $occurrence) {
        $job = new RunAutomation(automationId: (string) $automation->getKey(), occurrence: $occurrence);

        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);
    }

    $automation->refresh();

    $actions = AuditLog::query()->pluck('action')->all();

    expect($automation->consecutive_failures)->toBe(2)
        ->and($automation->enabled)->toBeFalse()
        ->and($automation->disabled_reason)->toContain('2 consecutive failures')
        // Disabled by the retry policy, and the audit trail says so -- not
        // "budget exhausted", which sent readers looking at the wrong policy.
        ->and($actions)->toContain('automation.failure_limit_reached')
        ->and($actions)->not->toContain('automation.budget_exhausted');
});

it('does not cancel the previous run when the autonomy budget refuses its replacement', function (): void {
    $automation = AutomationFactory::due([
        'concurrency_policy' => ConcurrencyPolicy::CancelPrevious->value,
        'autonomy_budget_runs' => 1,
        'autonomy_budget_window_seconds' => 86400,
    ]);

    $first = $this->dispatcher->dispatch($automation, Carbon::parse('2026-07-01 09:00:00'));
    Run::query()->whereKey($first->run_id)->update(['state' => RunState::Running->value]);

    $second = $this->dispatcher->dispatch($automation->refresh(), Carbon::parse('2026-07-01 10:00:00'));

    /** @var Run $previous */
    $previous = Run::query()->findOrFail($first->run_id);

    expect($second->status)->toBe(OccurrenceStatus::Refused)
        ->and($second->reason)->toBe('autonomy_budget')
        // The only run this automation has is left to finish.
        ->and($previous->cancel_requested_at)->toBeNull();
});
