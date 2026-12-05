<?php

declare(strict_types=1);

namespace Pandora\UI\Livewire;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Pandora\Runs\Run;
use Pandora\Runs\RunCanceller;
use Pandora\Runs\RunStep;
use Pandora\UI\LiveUpdates;
use Pandora\UI\PandoraGate;
use Pandora\UI\RunAccess;

/**
 * The run trace.
 *
 * `raw_meta` and internal error messages -- the run's and each step's -- are
 * shown only to holders of `pandora.runs.trace.view`, and tool arguments and
 * results only to holders of `pandora.tools.io.view`, the same split the chat
 * and approval pages make. The trace is the most sensitive surface in the
 * product, and "authenticated" is not the same as "entitled to read it".
 *
 * Which runs a person may open at all is `RunAccess`'s decision: a run inside
 * a conversation is refused to somebody the chat page would refuse that
 * conversation to.
 *
 * The page issues a bounded number of queries however long the trace is. The
 * steps are paginated, `raw_meta` is not even selected for a viewer who may
 * not see it, and delegated child runs are capped and counted rather than
 * loaded whole (Phase 9, criterion 28).
 */
final class RunDetail extends Component
{
    use WithPagination;

    public const STEPS_PER_PAGE = 50;

    public const CHILD_RUN_LIMIT = 25;

    /**
     * Locked: a public property is writable from the browser, and this one
     * decides which run the page reads.
     */
    #[Locked]
    public string $runId = '';

    private ?Run $resolved = null;

    private bool $wasResolved = false;

    /**
     * @throws AuthorizationException
     */
    public function mount(string $run): void
    {
        PandoraGate::authorize('access');

        $this->runId = $run;

        $found = $this->find();

        if ($found !== null && ! RunAccess::canView($found)) {
            throw new AuthorizationException('This run belongs to a conversation you cannot see.');
        }
    }

    /**
     * The run, or null when it does not exist or this viewer may not see it.
     *
     * Checked on every request rather than once at mount, because a Livewire
     * update is a fresh request and authority can change between the two.
     */
    public function run(): ?Run
    {
        if ($this->wasResolved) {
            return $this->resolved;
        }

        $run = $this->find();

        $this->resolved = $run !== null && RunAccess::canView($run) ? $run : null;
        $this->wasResolved = true;

        return $this->resolved;
    }

    public function cancel(): void
    {
        $run = $this->run();

        if ($run === null) {
            return;
        }

        if (! RunAccess::canCancel($run)) {
            throw new AuthorizationException('Only the person this run acts for may cancel it.');
        }

        app(RunCanceller::class)->cancel($run, 'Cancelled from the control center.');

        // Read again for the render that follows, which should show the
        // state the cancel produced rather than the one before it.
        $this->wasResolved = false;
    }

    /**
     * Built here rather than in an #[On] attribute so the channel follows
     * `realtime.channel_prefix`; and empty unless live updates are on, so a
     * page with no Echo client does not ask Livewire to subscribe with one.
     *
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        if (! LiveUpdates::enabled() || $this->runId === '') {
            return [];
        }

        return [
            'echo-private:'.LiveUpdates::channel('run', $this->runId).',.pandora.run.status_changed' => 'onStatusChanged',
        ];
    }

    public function onStatusChanged(): void
    {
        // Re-render; state is re-read from the database.
    }

    public function render(): View
    {
        $run = $this->run();
        $canViewTrace = PandoraGate::allows('runs.trace.view');
        $children = $run === null ? collect() : $this->children($run);

        return view('pandora::livewire.run-detail', [
            'run' => $run,
            'steps' => $run === null ? null : $this->steps($run, $canViewTrace),
            // Both directions. A child run reached from a list is otherwise a
            // run with no visible reason to exist, and a parent that spent its
            // budget on work it delegated shows the spend and not the work.
            //
            // The parent is only queried when there is one to find.
            'parentRun' => $run?->parent_run_id === null ? null : $run->parent()->with('agent')->first(),
            'childRuns' => $children,
            // Counted only when the cap was reached, so the usual page does
            // not pay for a number it already has.
            'childRunCount' => $run !== null && $children->count() >= self::CHILD_RUN_LIMIT
                ? $run->children()->count()
                : $children->count(),
            'canViewTrace' => $canViewTrace,
            'canViewToolIo' => PandoraGate::allows('tools.io.view'),
            'canCancel' => $run !== null && RunAccess::canCancel($run),
            'pollIntervalMs' => LiveUpdates::pollIntervalMs(),
            'liveUpdates' => LiveUpdates::enabled(),
        ])->layout('pandora::layouts.app', ['title' => 'Run detail']);
    }

    private function find(): ?Run
    {
        /** @var Run|null $run */
        $run = Run::query()->with('agent')->find($this->runId);

        return $run;
    }

    /**
     * One page of the trace.
     *
     * `raw_meta` is left out of the SELECT for a viewer who may not see it, so
     * the unmapped vendor fields never reach this process for them at all.
     *
     * @return LengthAwarePaginator<int, RunStep>
     */
    private function steps(Run $run, bool $canViewTrace): mixed
    {
        $columns = [
            'id', 'run_id', 'tenant_id', 'sequence', 'type', 'status', 'label', 'payload',
            'input_tokens', 'output_tokens', 'cost_minor', 'started_at', 'finished_at',
            'duration_ms', 'error_class', 'error_message', 'created_at',
        ];

        if ($canViewTrace) {
            $columns[] = 'raw_meta';
        }

        return $run->steps()->paginate(self::STEPS_PER_PAGE, $columns, 'steps');
    }

    /**
     * @return Collection<int, Run>
     */
    private function children(Run $run): Collection
    {
        /** @var Collection<int, Run> $children */
        $children = $run->children()
            ->with('agent')
            ->orderBy('created_at')
            ->limit(self::CHILD_RUN_LIMIT)
            ->get();

        return $children;
    }
}
