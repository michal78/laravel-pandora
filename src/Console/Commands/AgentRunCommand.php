<?php

declare(strict_types=1);

namespace Pandora\Console\Commands;

use Illuminate\Console\Command;
use Pandora\Agents\AgentRunner;
use Pandora\Exceptions\AgentNotFound;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Enums\TriggerType;
use Pandora\Runs\Run;

/**
 * Exit codes, so a script can tell the outcomes apart:
 *
 *   0  the run completed
 *   1  the run failed, was cancelled or timed out, or the agent is unknown
 *   3  the run is WAITING -- for an approval, for the user, or paused. It has
 *      not failed and it has not finished; it holds no worker and resumes
 *      when somebody acts on it. (2 is skipped: Symfony reserves it for
 *      invalid usage.)
 *
 * The third used to be 0, so a CI step that ran an agent whose tool needed
 * approval reported success for work that had not happened.
 */
final class AgentRunCommand extends Command
{
    /** The run is parked waiting for a human, not finished and not failed. */
    public const WAITING = 3;

    protected $signature = 'pandora:agent:run
                            {agent : The agent slug}
                            {prompt : The message to send}
                            {--queue : Queue the run instead of waiting for it}
                            {--trace : Print the run trace afterwards}';

    protected $description = 'Run an agent from the console (exit 0 completed, 1 failed, 3 waiting for approval or input).';

    public function handle(AgentRunner $agents): int
    {
        /** @var string $slug */
        $slug = $this->argument('agent');
        /** @var string $prompt */
        $prompt = $this->argument('prompt');

        try {
            $pending = $agents->agent($slug);
        } catch (AgentNotFound $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $pending->asSystem('console')->triggeredBy(TriggerType::Console);

        if ($this->option('queue')) {
            $run = $pending->dispatch($prompt);
            $this->components->info("Run {$run->getKey()} queued.");

            return self::SUCCESS;
        }

        $this->components->info("Running agent [{$slug}]...");

        $run = $pending->run($prompt);

        $this->newLine();
        $this->line($run->output ?? '<fg=gray>(no output)</>');
        $this->newLine();

        $this->components->twoColumnDetail('<fg=gray>Run</>', (string) $run->getKey());
        $this->components->twoColumnDetail('<fg=gray>State</>', $run->state->label());
        $this->components->twoColumnDetail('<fg=gray>Iterations</>', (string) $run->iterations);
        $this->components->twoColumnDetail(
            '<fg=gray>Tokens</>',
            "{$run->input_tokens} in / {$run->output_tokens} out",
        );

        if ($run->error_message !== null) {
            $this->components->error($run->error_message);
        }

        if ($this->option('trace')) {
            $this->printTrace($run);
        }

        return $this->exitCodeFor($run);
    }

    private function exitCodeFor(Run $run): int
    {
        if ($run->error_message !== null) {
            return self::FAILURE;
        }

        if ($run->state->isWaiting()) {
            $this->components->warn(
                $run->state === RunState::WaitingForApproval
                    ? 'The run is waiting for approval. Resolve it in the control center and it will resume.'
                    : 'The run is waiting and has not finished. It resumes when somebody acts on it.',
            );

            return self::WAITING;
        }

        // A terminal state other than Completed is a failure even when no
        // error message was recorded: a cancelled or timed-out run did not do
        // what it was asked.
        return $run->state->isTerminal() && $run->state !== RunState::Completed
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function printTrace(Run $run): void
    {
        $this->newLine();
        $this->components->info('Trace');

        foreach ($run->steps()->get() as $step) {
            $this->components->twoColumnDetail(
                "<fg=gray>{$step->sequence}.</> {$step->type->label()}".
                    ($step->label !== null ? " <fg=gray>({$step->label})</>" : ''),
                $step->duration_ms !== null ? "{$step->duration_ms} ms" : $step->status->value,
            );
        }
    }
}
