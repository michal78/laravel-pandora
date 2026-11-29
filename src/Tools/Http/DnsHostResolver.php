<?php

declare(strict_types=1);

namespace Pandora\Tools\Http;

use Pandora\Contracts\HostResolver;

final class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $ips = [];

        $v4 = gethostbynamel($host);

        if (is_array($v4)) {
            array_push($ips, ...$v4);
        }

        $v6 = @dns_get_record($host, DNS_AAAA);

        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
