<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Pandora\Messages\Message;
use Pandora\Realtime\Events\AssistantDeltaReceived;
use Pandora\Realtime\Events\AssistantMessageCompleted;
use Pandora\Realtime\RunBroadcaster;
use Pandora\Runs\Run;

/**
 * Streamed text is broadcast in chunks, and a credential the model echoes can
 * straddle two of them. Redacting each chunk on its own misses it: neither
 * half matches a pattern. These assert against every serialised payload AND
 * against the concatenation of the deltas, which is what a client renders.
 *
 * Ablation (2026-12-05): with RunBroadcaster::delta() reverted to broadcasting
 * each chunk as it arrives (no held tail, per-chunk redaction kept), the four
 * redaction cases fail -- the halves of the key appear in separate payloads
 * and rejoin in the concatenation. The bound and ordering cases still pass, as
 * they should: they guard the fix against stalling, not against leaking.
 */
beforeEach(function (): void {
    Event::fake([AssistantDeltaReceived::class, AssistantMessageCompleted::class]);

    $this->run = (new Run)->forceFill([
        'id' => '01RUNSTREAMREDACTION000000',
        'conversation_id' => '01CONVSTREAMREDACTION00000',
        'correlation_id' => '01CORRSTREAMREDACTION00000',
    ]);
    $this->message = (new Message)->forceFill(['id' => '01MSGSTREAMREDACTION000000']);

    $this->stream = function (array $chunks): array {
        $broadcaster = app(RunBroadcaster::class);

        foreach ($chunks as $chunk) {
            $broadcaster->delta($this->run, $this->message, $chunk);
        }

        $broadcaster->messageCompleted($this->run, $this->message);

        return collect(Event::dispatched(AssistantDeltaReceived::class))
            ->map(fn (array $e): array => $e[0]->broadcastWith())
            ->all();
    };
});

/**
 * @param list<array<string, mixed>> $payloads
 */
function joinedDeltas(array $payloads): string
{
    return collect($payloads)->map(fn (array $p): string => $p['data']['delta'])->implode('');
}

it('redacts a key split across two deltas, in every payload and in their concatenation', function (): void {
    $payloads = ($this->stream)(['Your key is sk-abcdefghij', 'klmnopqrstuvwxyz, keep it safe.']);

    foreach ($payloads as $payload) {
        $json = (string) json_encode($payload);

        expect($json)->not->toContain('abcdefghij')
            ->and($json)->not->toContain('klmnopqrstuvwxyz');
    }

    expect(joinedDeltas($payloads))
        ->not->toContain('sk-abcdefghijklmnopqrstuvwxyz')
        ->toBe('Your key is [redacted], keep it safe.');
});

it('redacts a bearer token whose scheme and token arrive in different deltas', function (): void {
    $payloads = ($this->stream)(['Send Authorization: Bearer', ' abcdefghijklmnopqrstuvwxyz0123 next.']);

    expect((string) json_encode($payloads))->not->toContain('abcdefghijklmnopqrstuvwxyz0123')
        ->and(joinedDeltas($payloads))->toBe('Send Authorization: [redacted] next.');
});

it('redacts a key split over many small deltas', function (): void {
    $payloads = ($this->stream)(['token: ', 'ghp_', 'ABCDEFGHIJ', 'KLMNOPQRST', 'UVWXYZ', ' done']);

    expect((string) json_encode($payloads))->not->toContain('KLMNOPQRST')
        ->and(joinedDeltas($payloads))->toBe('token: [redacted] done');
});

it('releases a held tail on completion, still redacted', function (): void {
    // The stream ends mid-key: nothing after it ever proves the word ended.
    $payloads = ($this->stream)(['the key is sk-', 'abcdefghijklmnopqrstuvwxyz']);

    expect((string) json_encode($payloads))->not->toContain('abcdefghijklmnop')
        ->and(joinedDeltas($payloads))->toBe('the key is [redacted]');

    // Released BEFORE the completed event, so a client sees the whole text
    // and then the completion -- never a completion followed by more text.
    Event::assertDispatched(AssistantMessageCompleted::class);
});

it('holds back at most a bounded tail, so an unbroken word cannot stall the stream', function (): void {
    $broadcaster = app(RunBroadcaster::class);
    $word = str_repeat('a', RunBroadcaster::MAX_HELD_CHARS + 1);

    $broadcaster->delta($this->run, $this->message, $word);

    Event::assertDispatched(AssistantDeltaReceived::class, 1);
});

it('keeps sequences contiguous and loses no text when nothing needs redacting', function (): void {
    $payloads = ($this->stream)(['One two', ' three four', ' five.']);

    expect(collect($payloads)->map(fn (array $p): int => $p['data']['sequence'])->all())
        ->toBe(range(1, count($payloads)))
        ->and(joinedDeltas($payloads))->toBe('One two three four five.');
});
