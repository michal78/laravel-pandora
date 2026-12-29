<?php

declare(strict_types=1);

namespace Pandora\Memory;

use Illuminate\Support\Facades\Date;
use Pandora\Audit\AuditLogger;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Exceptions\MemoryNotSuggested;
use Pandora\Memory\Embeddings\MemoryEmbedder;
use Pandora\Memory\Enums\MemoryStatus;
use Pandora\UI\PandoraGate;

/**
 * The human half of memory: approving, rejecting, forgetting, expiring.
 *
 * Every method here is an operator action behind `pandora.memory.manage`,
 * except the expiry sweep, which is a scheduled job and belongs to nobody.
 *
 * The asymmetry with `MemoryWriter` is deliberate and is the point of the
 * whole curation model. An agent may *propose* that something be remembered.
 * Only a person can make it something the agent will repeat.
 */
final class MemoryCurator
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly MemoryEmbedder $embedder,
    ) {}

    /**
     * Promote a suggested memory to active.
     *
     * Only from `suggested`, and conditionally on the row still being
     * suggested: a rejected or expired memory must not come back to life on a
     * stale click, and of two reviewers deciding one item only the first wins.
     *
     * @throws AuthorizationDenied
     * @throws MemoryNotSuggested
     */
    public function approve(MemoryItem $item, ?string $comment = null): MemoryItem
    {
        PandoraGate::authorize('memory.manage');

        $this->decide($item, MemoryStatus::Active, array_filter([
            'approval_comment' => $comment,
            'approved_at' => Date::now()->toIso8601String(),
        ]));

        // Embedded only now. Embedding on write would put an unapproved claim
        // into the vector index, where the scope re-filter would keep it out
        // of answers but a store dump would still contain it.
        $this->embedder->embed($item);

        $this->audit->record(
            action: 'memory.approved',
            targetType: 'memory_item',
            targetId: (string) $item->getKey(),
            metadata: ['scope' => $item->scope->value, 'comment' => $comment],
        );

        return $item;
    }

    /**
     * Refuse a suggested memory.
     *
     * Kept as `rejected` rather than deleted, so the same suggestion is not
     * re-proposed and re-reviewed forever. Only from `suggested`, like
     * approval; an active memory is removed with `forget()`, which also drops
     * its vector.
     *
     * @throws AuthorizationDenied
     * @throws MemoryNotSuggested
     */
    public function reject(MemoryItem $item, ?string $comment = null): MemoryItem
    {
        PandoraGate::authorize('memory.manage');

        $this->decide($item, MemoryStatus::Rejected, array_filter([
            'rejection_comment' => $comment,
            'rejected_at' => Date::now()->toIso8601String(),
        ]));

        $this->audit->record(
            action: 'memory.rejected',
            targetType: 'memory_item',
            targetId: (string) $item->getKey(),
            metadata: ['scope' => $item->scope->value, 'comment' => $comment],
        );

        return $item;
    }

    /**
     * Move a suggested item to its decided status, or refuse.
     *
     * A conditional UPDATE, so the status check and the write are one
     * statement and a concurrent decision cannot slip between them.
     *
     * @param array<string, string> $metadata
     *
     * @throws MemoryNotSuggested
     */
    private function decide(MemoryItem $item, MemoryStatus $to, array $metadata): void
    {
        $merged = array_merge($item->metadata ?? [], $metadata);

        $updated = MemoryItem::acrossAllTenants()
            ->whereKey($item->getKey())
            ->where('status', MemoryStatus::Suggested->value)
            ->update([
                'status' => $to->value,
                'metadata' => json_encode($merged, JSON_THROW_ON_ERROR),
            ]);

        if ($updated !== 1) {
            $item->refresh();

            throw MemoryNotSuggested::make((string) $item->getKey(), $item->status->value);
        }

        $item->refresh();
    }

    /**
     * Forget a memory.
     *
     * The vector is hard-deleted while the row is only soft-deleted, and that
     * asymmetry is the feature. "Forget that" has to remove the thing that
     * makes a memory retrievable; the row is kept so an audit can still show
     * what was forgotten and when.
     *
     * @throws AuthorizationDenied
     */
    public function forget(MemoryItem $item, ?string $reason = null): void
    {
        PandoraGate::authorize('memory.manage');

        $this->embedder->forget($item);

        $this->audit->record(
            action: 'memory.forgotten',
            targetType: 'memory_item',
            targetId: (string) $item->getKey(),
            metadata: [
                'scope' => $item->scope->value,
                'type' => $item->type->value,
                'reason' => $reason,
            ],
        );

        $item->delete();
    }

    /**
     * Expire everything past its date.
     *
     * Housekeeping, not the guarantee. Retrieval already excludes an expired
     * item by predicate, so a sweep that has not run for a week costs index
     * size and nothing else -- which is exactly the property that lets this be
     * a scheduled job rather than something on the read path.
     *
     * @return int how many were expired
     */
    public function sweepExpired(int $limit = 1000): int
    {
        $due = MemoryItem::acrossAllTenants()
            ->whereIn('status', [MemoryStatus::Active->value, MemoryStatus::Suggested->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Date::now())
            ->limit($limit)
            ->get();

        foreach ($due as $item) {
            // The vector goes even though the row stays. An expired memory
            // with a live vector is still findable by the path that matters.
            $this->embedder->forget($item);

            $item->update(['status' => MemoryStatus::Expired->value]);

            $this->audit->record(
                action: 'memory.expired',
                targetType: 'memory_item',
                targetId: (string) $item->getKey(),
                metadata: ['scope' => $item->scope->value, 'type' => $item->type->value],
            );
        }

        return $due->count();
    }
}
