<?php

declare(strict_types=1);

namespace Pandora\Contracts;

/**
 * Resolves a host name to its IP addresses (IPv4 and IPv6).
 *
 * A contract so that egress checks can be tested against hostile DNS answers
 * without a network, and so a host can plug in its own resolver.
 */
interface HostResolver
{
    /**
     * @return list<string> IP addresses; empty when the name does not resolve
     */
    public function resolve(string $host): array;
}
