<?php

declare(strict_types=1);

namespace Pandora\Exceptions;

/**
 * An outbound request from a tool was refused before or while it was made.
 *
 * The message names the host the caller asked for, never the address it
 * resolved to: confirming what is behind an internal name is itself a leak.
 */
final class EgressDenied extends PandoraException
{
    private function __construct(string $message, public readonly string $reason)
    {
        parent::__construct($message);
    }

    public static function scheme(string $url): self
    {
        return new self("Only https requests are allowed [{$url}].", 'scheme');
    }

    public static function malformed(string $url): self
    {
        return new self("[{$url}] is not a valid URL.", 'malformed');
    }

    public static function host(string $host): self
    {
        return new self("Host [{$host}] is not on this tool's allowlist.", 'host');
    }

    public static function unresolvable(string $host): self
    {
        return new self("Host [{$host}] does not resolve.", 'unresolvable');
    }

    public static function privateAddress(string $host): self
    {
        return new self("Host [{$host}] resolves to an address tools may not reach.", 'private_address');
    }

    public static function tooManyRedirects(string $host): self
    {
        return new self("Too many redirects from [{$host}].", 'redirects');
    }

    public static function tooLarge(string $host, int $maxBytes): self
    {
        return new self("The response from [{$host}] exceeded {$maxBytes} bytes.", 'too_large');
    }

    public static function failed(string $host): self
    {
        return new self("The request to [{$host}] failed.", 'failed');
    }

    public function userMessage(): string
    {
        return $this->getMessage();
    }
}
