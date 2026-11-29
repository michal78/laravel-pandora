<?php

declare(strict_types=1);

namespace Pandora\Tools\Http;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response;
use Pandora\Contracts\HostResolver;
use Pandora\Exceptions\EgressDenied;

/**
 * The only supported way for a tool to make an outbound HTTP request (T6a).
 *
 * Every request, and every redirect hop, is checked before a connection is
 * made:
 *
 *  - https only;
 *  - the host must be on the tool's EgressPolicy allowlist (deny by default);
 *  - the host is resolved, and every address must be public: loopback,
 *    private, link-local (cloud metadata lives at 169.254.169.254),
 *    carrier-grade NAT, multicast, reserved, unique-local and IPv4-mapped
 *    IPv6 ranges are refused;
 *  - the connection is pinned to a vetted address (CURLOPT_RESOLVE), so a
 *    second DNS answer cannot move it (DNS rebinding);
 *  - redirects are never followed automatically: each Location is checked
 *    as a new request, up to the policy's limit, and credentials are dropped
 *    when a redirect leaves the original host;
 *  - the body is capped while it downloads (the transfer is aborted past the
 *    cap) and checked again when complete, under connect and total timeouts.
 */
final class EgressClient
{
    /**
     * Ranges no tool may reach, in addition to what PHP's private and
     * reserved filters already exclude.
     */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16',
        '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001:db8::/32',
        'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    private const REDIRECTS = [301, 302, 303, 307, 308];

    public function __construct(
        private readonly HttpFactory $http,
        private readonly HostResolver $resolver,
    ) {}

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $json request body, sent as JSON
     * @param array<string, scalar> $query
     */
    public function send(
        EgressPolicy $policy,
        string $method,
        string $url,
        array $headers = [],
        ?array $json = null,
        array $query = [],
    ): EgressResponse {
        $originalHost = null;

        for ($hop = 0; ; $hop++) {
            [$host, $port, $ip] = $this->vet($policy, $url);
            $originalHost ??= $host;

            if ($host !== $originalHost) {
                $headers = array_filter(
                    $headers,
                    static fn (string $name): bool => ! in_array(strtolower($name), ['authorization', 'cookie', 'proxy-authorization'], true),
                    ARRAY_FILTER_USE_KEY,
                );
            }

            $pinned = str_contains($ip, ':') ? '['.$ip.']' : $ip;
            $exceeded = false;

            $request = $this->http
                ->withHeaders($headers)
                ->timeout($policy->timeoutSeconds)
                ->connectTimeout($policy->connectTimeoutSeconds)
                ->withOptions([
                    'allow_redirects' => false,
                    // Pin the connection to the vetted address. This needs
                    // the curl handler, which is why the body is not streamed:
                    // Guzzle's stream handler ignores curl options.
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"]],
                    // Abort the transfer as soon as it passes the cap,
                    // instead of buffering an unbounded body first.
                    'progress' => static function (mixed $downloadTotal, mixed $downloaded) use ($policy, &$exceeded): void {
                        if ((is_int($downloadTotal) && $downloadTotal > $policy->maxBytes) || (is_int($downloaded) && $downloaded > $policy->maxBytes)) {
                            $exceeded = true;

                            throw new \RuntimeException('egress size cap');
                        }
                    },
                ]);

            $options = [];

            if ($json !== null) {
                $options['json'] = $json;
            }

            if ($query !== [] && $hop === 0) {
                $options['query'] = $query;
            }

            try {
                $response = $request->send(strtoupper($method), $url, $options);
            } catch (ConnectionException|\RuntimeException) {
                // Transfer errors other than connecting surface as the HTTP
                // library's runtime exceptions; the size-cap abort is one.
                // Vendor exception types stay out of this module (see
                // Architecture/ModuleBoundaryTest).
                throw $exceeded ? EgressDenied::tooLarge($host, $policy->maxBytes) : EgressDenied::failed($host);
            }

            if (in_array($response->status(), self::REDIRECTS, true)) {
                if ($hop >= $policy->maxRedirects) {
                    throw EgressDenied::tooManyRedirects($host);
                }

                $url = $this->redirectTarget($url, $response->header('Location'));

                if ($response->status() === 303) {
                    $method = 'GET';
                    $json = null;
                }

                continue;
            }

            return new EgressResponse($response->status(), $response->headers(), $this->readCapped($response, $policy->maxBytes, $host));
        }
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $query
     */
    public function get(EgressPolicy $policy, string $url, array $headers = [], array $query = []): EgressResponse
    {
        return $this->send($policy, 'GET', $url, $headers, null, $query);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $json
     */
    public function post(EgressPolicy $policy, string $url, array $json, array $headers = []): EgressResponse
    {
        return $this->send($policy, 'POST', $url, $headers, $json);
    }

    /**
     * @return array{0: string, 1: int, 2: string} host, port, vetted address
     */
    private function vet(EgressPolicy $policy, string $url): array
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw EgressDenied::malformed($url);
        }

        if (strtolower($parts['scheme']) !== 'https') {
            throw EgressDenied::scheme($url);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw EgressDenied::malformed($url);
        }

        $host = EgressPolicy::normalise(trim($parts['host'], '[]'));

        // An IP literal is never on an allowlist of names.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false || ! $policy->permits($host)) {
            throw EgressDenied::host($host);
        }

        $addresses = $this->resolver->resolve($host);

        if ($addresses === []) {
            throw EgressDenied::unresolvable($host);
        }

        foreach ($addresses as $address) {
            if (! self::isPublic($address)) {
                throw EgressDenied::privateAddress($host);
            }
        }

        return [$host, $parts['port'] ?? 443, $addresses[0]];
    }

    private function redirectTarget(string $current, ?string $location): string
    {
        if ($location === null || $location === '') {
            throw EgressDenied::malformed((string) $location);
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }

        if (str_starts_with($location, '/') && ! str_starts_with($location, '//')) {
            $parts = parse_url($current);
            $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

            return $origin.$location;
        }

        throw EgressDenied::malformed($location);
    }

    private function readCapped(Response $response, int $maxBytes, string $host): string
    {
        $declared = $response->header('Content-Length');

        if ($declared !== '' && is_numeric($declared) && (int) $declared > $maxBytes) {
            throw EgressDenied::tooLarge($host, $maxBytes);
        }

        $body = $response->body();

        if (strlen($body) > $maxBytes) {
            throw EgressDenied::tooLarge($host, $maxBytes);
        }

        return $body;
    }

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        foreach (self::BLOCKED_CIDRS as $cidr) {
            if (self::inCidr($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $ipBytes = @inet_pton($ip);
        $networkBytes = @inet_pton($network);

        if ($ipBytes === false || $networkBytes === false || strlen($ipBytes) !== strlen($networkBytes)) {
            return false;
        }

        $bits = (int) $bits;
        $fullBytes = intdiv($bits, 8);

        if (substr($ipBytes, 0, $fullBytes) !== substr($networkBytes, 0, $fullBytes)) {
            return false;
        }

        $remainder = $bits % 8;

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBytes[$fullBytes]) & $mask) === (ord($networkBytes[$fullBytes]) & $mask);
    }
}
