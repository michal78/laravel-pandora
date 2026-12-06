<?php

declare(strict_types=1);

namespace Pandora\Mcp\Transport;

/**
 * Turns `text/event-stream` bytes into the data of each event, as they
 * complete.
 *
 * Only what MCP needs from the SSE format: an event's `data:` lines are joined
 * with newlines, a blank line ends the event, and a line starting with `:` is
 * a comment (a keep-alive, usually). `event`, `id` and `retry` say nothing
 * about which JSON-RPC message an event carries -- the message itself does --
 * and are ignored. The caller bounds how many bytes are pushed; this buffer
 * holds at most what has been pushed and not yet completed.
 */
final class SseEventBuffer
{
    private string $pending = '';

    /** @var list<string> */
    private array $data = [];

    /**
     * Take a chunk; return the data of every event it completed, in order.
     *
     * Lines end in LF, CRLF or a lone CR, as the SSE format allows. A CR that
     * ends the chunk is held back: it is a line ending either way, but whether
     * the next chunk's first byte is the LF of a CRLF is not known yet, and
     * consuming it twice would read one line ending as two -- an empty line,
     * which ends an event early.
     *
     * @return list<string>
     */
    public function push(string $chunk): array
    {
        $this->pending .= $chunk;
        $completed = [];

        while (($end = strcspn($this->pending, "\r\n")) < strlen($this->pending)) {
            $terminator = $this->pending[$end];

            if ($terminator === "\r" && $end + 1 === strlen($this->pending)) {
                break; // a CR at the very end: wait for the next byte
            }

            $length = $terminator === "\r" && $this->pending[$end + 1] === "\n" ? 2 : 1;
            $line = substr($this->pending, 0, $end);
            $this->pending = substr($this->pending, $end + $length);

            $event = $this->line($line);

            if ($event !== null) {
                $completed[] = $event;
            }
        }

        return $completed;
    }

    /**
     * The data of an event the stream ended without terminating, if any.
     */
    public function finish(): ?string
    {
        if ($this->pending !== '') {
            // A held-back CR is a line ending; the line before it, if any,
            // still counts.
            $event = $this->line(rtrim($this->pending, "\r"));
            $this->pending = '';

            if ($event !== null) {
                return $event;
            }
        }

        return $this->dispatch();
    }

    private function line(string $line): ?string
    {
        if ($line === '') {
            return $this->dispatch();
        }

        if (str_starts_with($line, ':')) {
            return null;
        }

        [$field, $value] = array_pad(explode(':', $line, 2), 2, '');

        if ($field === 'data') {
            $this->data[] = str_starts_with($value, ' ') ? substr($value, 1) : $value;
        }

        return null;
    }

    private function dispatch(): ?string
    {
        if ($this->data === []) {
            return null;
        }

        $data = implode("\n", $this->data);
        $this->data = [];

        return $data;
    }
}
