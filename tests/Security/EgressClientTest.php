<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Pandora\Contracts\HostResolver;
use Pandora\Exceptions\EgressDenied;
use Pandora\Tools\Http\EgressClient;
use Pandora\Tools\Http\EgressPolicy;

/**
 * T6a -- SSRF from a tool. The EgressClient is the control; these are the
 * attacks it exists for.
 *
 * @param array<string, list<string>> $answers host => addresses
 */
function fakeDns(array $answers): void
{
    app()->instance(HostResolver::class, new class($answers) implements HostResolver
    {
        /** @param array<string, list<string>> $answers */
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers[$host] ?? [];
        }
    });
    app()->forgetInstance(EgressClient::class);
}

function egress(): EgressClient
{
    return app(EgressClient::class);
}

function githubPolicy(): EgressPolicy
{
    return EgressPolicy::allow(['api.github.com', '*.githubusercontent.com']);
}

it('sends an allowed request to a public address and returns the body', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6']]);
    Http::fake(['https://api.github.com/*' => Http::response(['login' => 'octocat'], 200)]);

    $response = egress()->get(githubPolicy(), 'https://api.github.com/user', ['Authorization' => 'Bearer t'], ['per_page' => 5]);

    expect($response->successful())->toBeTrue()->and($response->json())->toBe(['login' => 'octocat']);
    Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer t') && str_contains($r->url(), 'per_page=5'));
});

it('refuses plain http, IP literals, credentials in the URL and hosts off the allowlist', function (string $url, string $reason): void {
    fakeDns(['api.github.com' => ['140.82.112.6'], 'evil.example' => ['93.184.216.34']]);
    Http::fake();

    try {
        egress()->get(githubPolicy(), $url);
        $this->fail('expected a refusal');
    } catch (EgressDenied $denied) {
        expect($denied->reason)->toBe($reason);
    }

    Http::assertNothingSent();
})->with([
    'http' => ['http://api.github.com/user', 'scheme'],
    'ip literal' => ['https://140.82.112.6/user', 'host'],
    'ipv6 literal' => ['https://[2606:4700::1]/', 'host'],
    'userinfo' => ['https://user:pass@api.github.com/', 'malformed'],
    'other host' => ['https://evil.example/', 'host'],
    'lookalike' => ['https://api.github.com.evil.example/', 'host'],
    'wildcard apex' => ['https://githubusercontent.com/', 'host'],
]);

it('matches a wildcard against subdomains only', function (): void {
    $policy = githubPolicy();

    expect($policy->permits('raw.githubusercontent.com'))->toBeTrue()
        ->and($policy->permits('RAW.GitHubUserContent.com.'))->toBeTrue()
        ->and($policy->permits('githubusercontent.com'))->toBeFalse()
        ->and($policy->permits('evilgithubusercontent.com'))->toBeFalse();
});

it('refuses an allowed name that resolves to an address tools may not reach', function (string $address): void {
    fakeDns(['api.github.com' => [$address]]);
    Http::fake();

    expect(fn () => egress()->get(githubPolicy(), 'https://api.github.com/'))
        ->toThrow(EgressDenied::class, 'resolves to an address tools may not reach');
    Http::assertNothingSent();
})->with([
    'loopback' => '127.0.0.1',
    'cloud metadata' => '169.254.169.254',
    'private 10' => '10.0.0.5',
    'private 172' => '172.20.1.1',
    'private 192' => '192.168.1.1',
    'carrier-grade nat' => '100.64.0.1',
    'unspecified' => '0.0.0.0',
    'ipv6 loopback' => '::1',
    'ipv6 unique local' => 'fd00::1',
    'ipv6 link local' => 'fe80::1',
    'ipv4-mapped loopback' => '::ffff:127.0.0.1',
    'nat64 of private' => '64:ff9b::a00:1',
]);

it('refuses when any of several answers is private', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6', '10.0.0.1']]);
    Http::fake();

    expect(fn () => egress()->get(githubPolicy(), 'https://api.github.com/'))->toThrow(EgressDenied::class);
    Http::assertNothingSent();
});

it('refuses a name that does not resolve', function (): void {
    fakeDns([]);
    Http::fake();

    expect(fn () => egress()->get(githubPolicy(), 'https://api.github.com/'))->toThrow(EgressDenied::class, 'does not resolve');
});

it('checks every redirect as a new request', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6'], 'metadata.internal' => ['169.254.169.254']]);
    Http::fake([
        'https://api.github.com/a' => Http::response('', 302, ['Location' => 'https://metadata.internal/latest/meta-data']),
        'https://api.github.com/b' => Http::response('', 302, ['Location' => 'http://api.github.com/c']),
    ]);

    expect(fn () => egress()->get(githubPolicy(), 'https://api.github.com/a'))->toThrow(EgressDenied::class, 'not on this tool\'s allowlist')
        ->and(fn () => egress()->get(githubPolicy(), 'https://api.github.com/b'))->toThrow(EgressDenied::class, 'Only https');

    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), 'metadata'));
});

it('follows an allowed redirect and drops credentials when the host changes', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6'], 'objects.githubusercontent.com' => ['185.199.108.133']]);
    Http::fake([
        'https://api.github.com/zip' => Http::response('', 302, ['Location' => 'https://objects.githubusercontent.com/file']),
        'https://objects.githubusercontent.com/file' => Http::response('payload', 200),
    ]);

    $response = egress()->get(githubPolicy(), 'https://api.github.com/zip', ['Authorization' => 'Bearer secret']);

    expect($response->body)->toBe('payload');
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://objects.githubusercontent.com/file' && ! $r->hasHeader('Authorization'));
});

it('stops after the redirect limit', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6']]);
    Http::fake(['https://api.github.com/*' => Http::response('', 302, ['Location' => '/loop'])]);

    expect(fn () => egress()->get(new EgressPolicy(['api.github.com'], maxRedirects: 2), 'https://api.github.com/start'))
        ->toThrow(EgressDenied::class, 'Too many redirects');
    Http::assertSentCount(3);
});

it('caps the response size, declared or not', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6']]);
    Http::fake([
        'https://api.github.com/declared' => Http::response('x', 200, ['Content-Length' => '999999']),
        'https://api.github.com/undeclared' => Http::response(str_repeat('x', 5000), 200),
    ]);
    $policy = new EgressPolicy(['api.github.com'], maxBytes: 1000);

    expect(fn () => egress()->get($policy, 'https://api.github.com/declared'))->toThrow(EgressDenied::class, 'exceeded')
        ->and(fn () => egress()->get($policy, 'https://api.github.com/undeclared'))->toThrow(EgressDenied::class, 'exceeded');
});

it('reports a connection failure without the address', function (): void {
    fakeDns(['api.github.com' => ['140.82.112.6']]);
    Http::fake(['*' => Http::failedConnection()]);

    expect(fn () => egress()->get(githubPolicy(), 'https://api.github.com/'))->toThrow(EgressDenied::class, 'The request to [api.github.com] failed');
});

it('classifies public and non-public addresses', function (string $ip, bool $public): void {
    expect(EgressClient::isPublic($ip))->toBe($public);
})->with([
    ['140.82.112.6', true], ['8.8.8.8', true], ['2606:4700:4700::1111', true],
    ['127.0.0.1', false], ['169.254.169.254', false], ['100.127.255.255', false], ['198.18.0.1', false],
    ['::1', false], ['fd12:3456::1', false], ['::ffff:10.0.0.1', false], ['not-an-ip', false],
]);
