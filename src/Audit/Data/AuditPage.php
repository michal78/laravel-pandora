<?php

declare(strict_types=1);

namespace Pandora\Audit\Data;

final readonly class AuditPage
{
    /**
     * @param list<AuditEntry> $entries
     */
    public function __construct(
        public array $entries,
        public int $total,
        public int $page,
        public int $perPage,
    ) {}

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / max(1, $this->perPage)));
    }

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage();
    }
}
