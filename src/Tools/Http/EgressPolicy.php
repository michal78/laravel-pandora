<?php

declare(strict_types=1);

namespace Pandora\Tools\Http;

/**
 * Where a tool may send requests, and how much it may take back.
 *
 * Written by the tool's author in code, never derived from model output or
 * tool arguments. `hosts` lists exact names ("api.github.com") or subdomain
 * wildcards ("*.githubusercontent.com", which does not match the apex).
 */
final readonly class EgressPolicy
{
    /**
     * @param list<string> $hosts
     */
    public function __construct(
        public array $hosts,
        public int $maxBytes = 2_097_152,
        public int $timeoutSeconds = 15,
        public int $connectTimeoutSeconds = 5,
        public int $maxRedirects = 3,
    ) {}

    /**
     * @param list<string> $hosts
     */
    public static function allow(array $hosts): self
    {
        return new self($hosts);
    }

    public function permits(string $host): bool
    {
        $host = self::normalise($host);

        foreach ($this->hosts as $allowed) {
            $allowed = self::normalise($allowed);

            if (str_starts_with($allowed, '*.')) {
                $suffix = substr($allowed, 1);

                if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                    return true;
                }
            } elseif ($host === $allowed) {
                return true;
            }
        }

        return false;
    }

    public static function normalise(string $host): string
    {
        return rtrim(strtolower(trim($host)), '.');
    }
}
