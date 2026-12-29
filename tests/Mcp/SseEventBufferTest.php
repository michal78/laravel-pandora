<?php

declare(strict_types=1);

use Pandora\Mcp\Transport\SseEventBuffer;

/**
 * The SSE format ends a line with LF, CRLF or a lone CR. The buffer split on
 * LF only, so a CR-framed stream produced no events at all and the client
 * refused a valid answer, or read until the timeout.
 */
function sseEvents(string ...$chunks): array
{
    $buffer = new SseEventBuffer;
    $events = [];

    foreach ($chunks as $chunk) {
        array_push($events, ...$buffer->push($chunk));
    }

    $last = $buffer->finish();

    return $last === null ? $events : [...$events, $last];
}

it('reads events framed with each line ending', function (string $eol): void {
    $stream = ":keep-alive{$eol}{$eol}data: {\"a\":1}{$eol}{$eol}event: message{$eol}data: {\"b\":2}{$eol}{$eol}";

    expect(sseEvents($stream))->toBe(['{"a":1}', '{"b":2}']);
})->with([
    'LF' => "\n",
    'CRLF' => "\r\n",
    'lone CR' => "\r",
]);

it('reads a CRLF split across two chunks as one line ending, not two', function (): void {
    // Read as two endings, the CR and LF would make an empty line between
    // the two data lines and end the event after the first.
    expect(sseEvents("data: one\r", "\ndata: two\r\n\r\n"))->toBe(["one\ntwo"]);
});

it('reads a lone CR at the end of a chunk once the next chunk shows it was not a CRLF', function (): void {
    expect(sseEvents("data: one\r", "\rdata: two\r\r"))->toBe(['one', 'two']);
});

it('reads an event whose stream ends on its own lone CR', function (): void {
    expect(sseEvents("data: last\r\r"))->toBe(['last']);
});

it('joins multi-line data with LF whatever the framing', function (): void {
    expect(sseEvents("data: a\rdata: b\r\r"))->toBe(["a\nb"]);
});
