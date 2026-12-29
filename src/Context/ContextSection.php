<?php

declare(strict_types=1);

namespace Pandora\Context;

use Pandora\Providers\Data\ChatMessage;

/**
 * One provider's contribution to a model request.
 *
 * A `required` section is never dropped for budget. It is counted first,
 * whatever its position in the pipeline, and a request whose required
 * sections alone exceed the budget fails rather than going out without them.
 * Reserved for the framework's own boundary -- see SystemInstructionsProvider.
 */
final readonly class ContextSection
{
    /**
     * @param list<ChatMessage> $messages
     */
    public function __construct(
        public string $key,
        public array $messages,
        public int $estimatedTokens,
        public bool $required = false,
    ) {}

    /**
     * @param list<ChatMessage> $messages
     */
    public static function of(string $key, array $messages, bool $required = false): self
    {
        $characters = array_sum(array_map(
            static fn (ChatMessage $m): int => mb_strlen($m->content),
            $messages,
        ));

        // ~4 characters per token. Deliberately crude: the budget is a
        // guardrail, and a provider-accurate tokeniser would add a dependency
        // for precision the guardrail does not need.
        return new self($key, $messages, (int) ceil($characters / 4), $required);
    }
}
