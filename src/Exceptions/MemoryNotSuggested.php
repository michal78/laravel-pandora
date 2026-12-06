<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

/**
 * Only a suggested memory can be approved or rejected.
 *
 * Approval is the human gate between "the agent proposed this" and "the agent
 * will repeat this". Letting it apply to any status meant a rejected or
 * expired memory could be brought back to life by a stale click, and two
 * reviewers on one queue could both decide the same item.
 */
final class MemoryNotSuggested extends PandoraException
{
    private function __construct(
        string $message,
        public readonly string $status,
    ) {
        parent::__construct($message);
    }

    public static function make(string $memoryId, string $status): self
    {
        return new self(
            "Memory [{$memoryId}] is [{$status}], not suggested, and cannot be reviewed again.",
            $status,
        );
    }

    public function userMessage(): string
    {
        return 'This memory is no longer awaiting review.';
    }
}
