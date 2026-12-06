<?php

declare(strict_types=1);

namespace Pandora\Mcp\Transport;

use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\McpServer;

/**
 * Splits a stdio server's output into newline-delimited messages, within the
 * response cap.
 *
 * The cap is enforced on each message as it accumulates, not on a finished
 * document: a server that writes one endless line is refused once that line
 * passes `pandora.mcp.client.max_response_bytes`, without the line ever being
 * held whole. Lines already split off are bounded the same way.
 *
 * stderr is a server's log, and the spec lets it write anything there. It is
 * never parsed and never kept beyond a short tail, which is what a refusal
 * quotes when the process dies without answering.
 */
final class StdioLineBuffer
{
    private const STDERR_TAIL_CHARS = 200;

    private string $partial = '';

    private string $stderr = '';

    /** @var list<string> */
    private array $lines = [];

    public function __construct(
        private readonly McpServer $server,
        private readonly int $maxBytes,
    ) {}

    /**
     * Take a chunk of output.
     *
     * @throws McpDenied
     */
    public function absorb(bool $isStderr, string $data): void
    {
        if ($isStderr) {
            $this->stderr = substr($this->stderr.$data, -self::STDERR_TAIL_CHARS * 4);

            return;
        }

        $this->partial .= $data;

        while (($newline = strpos($this->partial, "\n")) !== false) {
            $line = substr($this->partial, 0, $newline);
            $this->partial = substr($this->partial, $newline + 1);

            $this->refuseOversized($line);
            $this->lines[] = $line;
        }

        $this->refuseOversized($this->partial);
    }

    public function nextLine(): ?string
    {
        return array_shift($this->lines);
    }

    public function hasLines(): bool
    {
        return $this->lines !== [];
    }

    public function stderrTail(): string
    {
        return mb_substr(trim(mb_scrub($this->stderr, 'UTF-8')), -self::STDERR_TAIL_CHARS);
    }

    /**
     * @throws McpDenied
     */
    private function refuseOversized(string $message): void
    {
        if (strlen($message) > $this->maxBytes) {
            throw McpDenied::responseTooLarge($this->server->slug, $this->maxBytes);
        }
    }
}
