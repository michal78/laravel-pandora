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
     * @return list<string>
     */
    public function push(string $chunk): array
    {
        $this->pending .= $chunk;
        $completed = [];

        while (($newline = strpos($this->pending, "\n")) !== false) {
            $line = rtrim(substr($this->pending, 0, $newline), "\r");
            $this->pending = substr($this->pending, $newline + 1);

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
            $this->line(rtrim($this->pending, "\r"));
            $this->pending = '';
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
