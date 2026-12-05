<?php

declare(strict_types=1);

namespace Pandora\Support\Concerns;

use Pandora\Exceptions\ImmutableRecord;

/**
 * Append-only records: run steps and audit logs.
 *
 * Immutability is enforced here rather than left to convention, because a
 * trace that can be quietly rewritten is not a trace.
 *
 * This guards the MODEL: it throws on Eloquent's `updating` and `deleting`
 * events. A query-builder update or delete fires no model event and is not
 * stopped, so package code writes these tables only through the models. No
 * retention pruner ships; `pandora:flush` (a deliberate, operator-run table
 * delete) is the only deletion path. See ADR-0002's amendment.
 */
trait Immutable
{
    public static function bootImmutable(): void
    {
        static::updating(function (self $model): void {
            throw ImmutableRecord::cannotUpdate($model::class, (string) $model->getKey());
        });

        static::deleting(function (self $model): void {
            if (! $model->allowsPruning()) {
                throw ImmutableRecord::cannotDelete($model::class, (string) $model->getKey());
            }
        });
    }

    /**
     * Opt-in to a model delete, for a deliberate deletion path. Nothing in the
     * package calls it today; it exists so a future pruner has one.
     */
    protected bool $pruning = false;

    public function markForPruning(): static
    {
        $this->pruning = true;

        return $this;
    }

    public function allowsPruning(): bool
    {
        return $this->pruning;
    }
}
