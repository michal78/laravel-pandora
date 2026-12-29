<?php

declare(strict_types=1);

namespace Pandora\Realtime;

use Illuminate\Contracts\Events\Dispatcher;
use Pandora\Messages\Message;
use Pandora\Realtime\Events\AssistantDeltaReceived;
use Pandora\Realtime\Events\AssistantMessageCompleted;
use Pandora\Realtime\Events\MessageCreated;
use Pandora\Realtime\Events\RunStatusChanged;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Support\Redactor;

/**
 * The single place runs are announced.
 *
 * Concentrating this here means the redaction and versioning rules are applied
 * once, and a new call site cannot quietly skip them.
 */
final class RunBroadcaster
{
    /**
     * The longest tail held back waiting for a word to end. Bounds the delay a
     * held tail can add: past it the text is released (redacted) even mid-word,
     * so one unbroken run of characters can never stall the stream.
     */
    public const MAX_HELD_CHARS = 2048;

    /**
     * Matches the tail that must not be released yet: the trailing word, which
     * may still grow into a credential, plus a preceding `Bearer` and its
     * whitespace, because `Bearer <token>` only matches as a pair.
     */
    private const HELD_TAIL = '/(?:\bBearer\s+)?\S*$/iu';

    /** @var array<string, int> */
    private array $deltaSequences = [];

    /**
     * Raw text received for a message but not broadcast yet, keyed by message.
     *
     * @var array<string, string>
     */
    private array $heldText = [];

    public function __construct(
        private readonly Dispatcher $events,
        private readonly Redactor $redactor,
    ) {}

    public function stateChanged(Run $run, ?RunState $previous = null, ?string $safeError = null): void
    {
        $this->events->dispatch(RunStatusChanged::from($run, $previous, $safeError));
    }

    public function messageCreated(Message $message, ?string $correlationId = null): void
    {
        $this->events->dispatch(MessageCreated::from($message, $correlationId));
    }

    /**
     * Broadcast streamed text, redacted across chunk boundaries.
     *
     * Redacting each chunk on its own lets a credential split over two chunks
     * through: neither half matches a pattern. So the trailing word -- the only
     * part that can still turn into a credential -- is held back until the
     * text after it shows it has ended, and only text that ends on a word
     * boundary is redacted and released. The held tail is bounded by
     * MAX_HELD_CHARS and released by messageCompleted(), so it delays the
     * stream by at most one word and never loses text.
     */
    public function delta(Run $run, Message $message, string $delta): void
    {
        if ($delta === '' || $run->conversation_id === null) {
            return;
        }

        $messageId = (string) $message->getKey();
        $text = ($this->heldText[$messageId] ?? '').$delta;

        $split = $this->safeSplit($text);

        if (mb_strlen(substr($text, $split)) > self::MAX_HELD_CHARS) {
            $split = strlen($text);
        }

        $this->heldText[$messageId] = substr($text, $split);

        $this->dispatchDelta($run, $messageId, substr($text, 0, $split));
    }

    public function messageCompleted(Run $run, Message $message, bool $failed = false): void
    {
        $conversationId = $run->conversation_id;

        if ($conversationId === null) {
            return;
        }

        $messageId = (string) $message->getKey();

        // Whatever was held back is released now, still redacted, so the
        // broadcast deltas always add up to the whole (redacted) message.
        $this->dispatchDelta($run, $messageId, $this->heldText[$messageId] ?? '');

        unset($this->deltaSequences[$messageId], $this->heldText[$messageId]);

        $this->events->dispatch(new AssistantMessageCompleted(
            conversationId: $conversationId,
            messageId: $messageId,
            runId: (string) $run->getKey(),
            failed: $failed,
            correlationId: $run->correlation_id,
        ));
    }

    private function dispatchDelta(Run $run, string $messageId, string $text): void
    {
        if ($text === '' || $run->conversation_id === null) {
            return;
        }

        $sequence = $this->deltaSequences[$messageId] = ($this->deltaSequences[$messageId] ?? 0) + 1;

        $this->events->dispatch(new AssistantDeltaReceived(
            conversationId: $run->conversation_id,
            messageId: $messageId,
            runId: (string) $run->getKey(),
            delta: $this->redactor->redactText($text),
            sequence: $sequence,
            correlationId: $run->correlation_id,
        ));
    }

    /**
     * The byte offset up to which $text can be released: everything before
     * the tail HELD_TAIL matches. Every credential pattern is a single word or
     * `Bearer` plus a word, so text ending before that tail ends on a boundary
     * no pattern can span.
     */
    private function safeSplit(string $text): int
    {
        if (preg_match(self::HELD_TAIL, $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
            // Invalid UTF-8 defeats the /u pattern. Hold nothing back rather
            // than everything: the redactor still sees the whole chunk.
            return strlen($text);
        }

        return $match[0][1];
    }
}
