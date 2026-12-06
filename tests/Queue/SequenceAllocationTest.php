<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Pandora\Messages\Message;
use Pandora\Messages\MessageWriter;
use Pandora\Runs\Enums\RunStepStatus;
use Pandora\Runs\Enums\RunStepType;
use Pandora\Runs\RunStep;
use Pandora\Runs\RunStepRecorder;
use Pandora\Tests\Support\MakesRuns;

/**
 * Append-only sequences under a concurrent writer.
 *
 * Messages and run steps are numbered max()+1 with a unique index on
 * (parent, sequence). Parallel ExecuteToolCall jobs on one run -- or a reply
 * landing while a run streams -- could read the same max, and the loser's
 * INSERT failed its job on the index. Writers now lock the parent row and, if
 * the index still refuses, retry with a fresh max.
 *
 * SQLite cannot run two writers at once, so the competing writer's row is
 * inserted in the gap: in the `creating` hook of the row being written, after
 * its sequence was read and before it is inserted. That row shares the
 * writer's transaction, so the rollback before the retry removes it too --
 * which is why the sequences below end at 2. What is proved is the part that
 * failed before: the lost race is retried instead of failing the job.
 */
uses(MakesRuns::class);

it('retries a step whose sequence a concurrent writer took', function (): void {
    $run = $this->makeRun();
    $recorder = app(RunStepRecorder::class);

    $recorder->record($run, RunStepType::ContextRetrieval);

    $raced = false;

    RunStep::creating(function (RunStep $step) use (&$raced): void {
        if ($raced) {
            return;
        }

        $raced = true;

        // The other writer, holding the same max, inserts first.
        $step->replicate()->saveQuietly();
    });

    $step = $recorder->record($run, RunStepType::ContextRetrieval, RunStepStatus::Succeeded);

    expect($raced)->toBeTrue()
        ->and($step->exists)->toBeTrue()
        ->and(RunStep::query()->where('run_id', $run->getKey())->orderBy('sequence')->pluck('sequence')->all())
        ->toBe([1, 2]);
});

it('retries a message whose sequence a concurrent writer took', function (): void {
    $conversation = $this->makeConversation();
    $writer = app(MessageWriter::class);

    $writer->userMessage($conversation, 'session-1', 'first');

    $raced = false;

    Message::creating(function (Message $message) use (&$raced): void {
        if ($raced) {
            return;
        }

        $raced = true;

        $message->replicate()->saveQuietly();
    });

    $message = $writer->userMessage($conversation, 'session-1', 'second');

    expect($raced)->toBeTrue()
        ->and($message->content)->toBe('second')
        ->and(Message::query()->where('conversation_id', $conversation->getKey())->orderBy('sequence')->pluck('content')->all())
        ->toBe(['first', 'second']);
});

it('does not retry a unique violation inside a caller\'s transaction', function (): void {
    // On PostgreSQL the failed statement has poisoned the caller's
    // transaction; retrying inside it would only fail differently. The
    // violation goes back to whoever owns the transaction.
    $run = $this->makeRun();
    $recorder = app(RunStepRecorder::class);

    RunStep::creating(static function (RunStep $step): void {
        $step->replicate()->saveQuietly();
    });

    expect(fn () => app('pandora.db')->transaction(
        fn () => $recorder->record($run, RunStepType::ContextRetrieval),
    ))->toThrow(QueryException::class);
});
