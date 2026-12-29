<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Enums\RunStepStatus;
use Pandora\Runs\Enums\RunStepType;
use Pandora\Runs\Run;
use Pandora\Runs\RunStep;
use Pandora\Tests\Support\MakesRuns;
use Pandora\UI\Livewire\RunDetail;
use Symfony\Component\Uid\Ulid;

/**
 * Phase 9, criterion 28 -- a 500-step trace renders and paginates, and the run
 * detail page issues a bounded number of queries regardless of trace length.
 *
 * The page used to load every step, payload and `raw_meta` included, on every
 * render and every poll. One query, so a query count alone would never have
 * caught it -- which is why the number of step MODELS hydrated is asserted as
 * well as the number of queries.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    $this->user = $this->actingAsUser();
});

/**
 * A run with $count steps, inserted in bulk. Building 500 steps through the
 * recorder would make the setup the slow part of a performance test.
 */
function runWithSteps(object $test, int $count): Run
{
    /** @var Run $run */
    $run = $test->makeRun([
        'state' => RunState::Completed->value,
        'actor_type' => $test->user::class,
        'actor_id' => (string) $test->user->getKey(),
    ]);

    $table = (new RunStep)->getTable();
    $now = now();
    $rows = [];

    for ($sequence = 1; $sequence <= $count; $sequence++) {
        $rows[] = [
            'id' => (string) new Ulid,
            'run_id' => $run->getKey(),
            'sequence' => $sequence,
            'type' => RunStepType::Event->value,
            'status' => RunStepStatus::Succeeded->value,
            'label' => sprintf('trace-step-%04d', $sequence),
            'payload' => json_encode(['n' => $sequence]),
            'raw_meta' => json_encode(['vendor' => 'secret-vendor-field']),
            'started_at' => $now,
            'created_at' => $now,
        ];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        DB::connection((new RunStep)->getConnectionName())->table($table)->insert($chunk);
    }

    return $run;
}

/**
 * @return array{queries: int, steps: int}
 */
function measureRunDetail(Run $run): array
{
    $queries = 0;
    $steps = 0;

    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    Event::listen('eloquent.retrieved: '.RunStep::class, function () use (&$steps): void {
        $steps++;
    });

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertOk();

    return ['queries' => $queries, 'steps' => $steps];
}

it('issues the same number of queries for a 10-step and a 500-step trace', function (): void {
    $short = runWithSteps($this, 10);
    $long = runWithSteps($this, 500);

    // Warm anything the first render pays for once per process (view
    // compilation, gate resolution), so the comparison is like for like.
    Livewire::test(RunDetail::class, ['run' => (string) $short->getKey()]);

    $a = measureRunDetail($short);
    $b = measureRunDetail($long);

    expect($b['queries'])->toBe($a['queries'])
        // Bounded in absolute terms too, not just equal to itself.
        ->and($b['queries'])->toBeLessThanOrEqual(12);
});

it('hydrates one page of steps, not the whole trace', function (): void {
    $run = runWithSteps($this, 500);

    $measured = measureRunDetail($run);

    expect($measured['steps'])->toBeLessThanOrEqual(RunDetail::STEPS_PER_PAGE);
});

it('renders the first page and reports the full count', function (): void {
    $run = runWithSteps($this, 500);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertOk()
        ->assertSee('trace-step-0001')
        ->assertSee('trace-step-0050')
        ->assertDontSee('trace-step-0051')
        ->assertSee('500 steps');
});

it('paginates to the next page of steps', function (): void {
    $run = runWithSteps($this, 500);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->call('nextPage', 'steps')
        ->assertSee('trace-step-0051')
        ->assertDontSee('trace-step-0001')
        ->assertDontSee('trace-step-0101');
});

it('does not even select raw provider metadata for a viewer who may not see it', function (): void {
    $run = runWithSteps($this, 3);

    $retrieved = [];

    Event::listen('eloquent.retrieved: '.RunStep::class, function (RunStep $step) use (&$retrieved): void {
        $retrieved[] = $step;
    });

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertDontSee('secret-vendor-field');

    expect($retrieved)->not->toBeEmpty();

    foreach ($retrieved as $step) {
        expect(array_key_exists('raw_meta', $step->getAttributes()))->toBeFalse();
    }

    // And an administrator still gets it.
    Gate::define('pandora.runs.trace.view', static fn (): bool => true);

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertSee('secret-vendor-field');
});

it('skips the parent query for a run that was not delegated', function (): void {
    $run = runWithSteps($this, 1);

    $parentQueries = 0;

    DB::listen(function ($query) use (&$parentQueries): void {
        // A parent lookup is a select on runs keyed by a parent id; with no
        // parent it would be `where id is null`.
        $sql = strtolower(str_replace(['"', '`'], '', $query->sql));

        if (str_contains($sql, (new Run)->getTable()) && str_contains($sql, '.id is null')) {
            $parentQueries++;
        }
    });

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->assertOk();

    expect($parentQueries)->toBe(0);
});

it('caps the delegated runs it loads and says how many there are', function (): void {
    $parent = runWithSteps($this, 1);

    for ($i = 0; $i < RunDetail::CHILD_RUN_LIMIT + 3; $i++) {
        $this->makeRun([
            'agent_id' => $parent->agent_id,
            'parent_run_id' => $parent->getKey(),
            'delegation_depth' => 1,
        ]);
    }

    Livewire::test(RunDetail::class, ['run' => (string) $parent->getKey()])
        ->assertOk()
        ->assertSee('Showing the first '.RunDetail::CHILD_RUN_LIMIT.' of '.(RunDetail::CHILD_RUN_LIMIT + 3).' delegated runs');
});
