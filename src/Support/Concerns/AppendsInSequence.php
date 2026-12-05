<?php

declare(strict_types=1);

namespace Pandora\Support\Concerns;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;

/**
 * Append a row numbered max()+1 under a parent, safely under concurrency.
 *
 * Messages (per conversation) and run steps (per run) are append-only and
 * numbered by `max(sequence) + 1`, with a unique index on (parent, sequence)
 * as the real guarantee. Two writers -- parallel ExecuteToolCall jobs on one
 * run, a channel reply landing while a run streams -- could read the same max
 * and the second INSERT failed the job on that index.
 *
 * Two layers, because neither holds alone on every engine:
 *
 *  1. The write locks the PARENT row first (`lockForUpdate()`), so writers to
 *     one parent queue behind each other rather than racing. This is the same
 *     serialisation point the run loop already uses.
 *  2. If the unique index still refuses the insert -- MySQL's repeatable-read
 *     snapshot can hand a stale max to a transaction that read before taking
 *     the lock -- and this write owns the outermost transaction, it is rolled
 *     back and retried with a fresh max. Inside a caller's transaction it is
 *     NOT retried: on PostgreSQL the failed statement has poisoned that
 *     transaction, and retrying inside it would only fail differently.
 *
 * Nothing is ever renumbered or updated: the retry re-runs the INSERT, so the
 * rows stay immutable and append-only.
 */
trait AppendsInSequence
{
    use DetectsUniqueViolations;

    /**
     * @template TResult
     *
     * @param \Closure(): TResult $write must lock the parent, then read max() and insert
     * @return TResult
     */
    private function appendInSequence(ConnectionInterface $connection, \Closure $write): mixed
    {
        $attempts = $connection->transactionLevel() === 0 ? 3 : 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                return $connection->transaction($write);
            } catch (QueryException $e) {
                if ($attempt >= $attempts || ! $this->isUniqueViolation($e)) {
                    throw $e;
                }
            }
        }
    }
}
