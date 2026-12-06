<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\Enums\McpTransport;
use Pandora\Mcp\Enums\ServerHealth;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\Transport\HttpTransport;
use Pandora\Tests\Support\McpHttpFake;

/**
 * Phase 6, criterion 14 — a server persists, and its credential does not live
 * here.
 *
 * The credential half is the reason this is a criterion rather than a model
 * test. The pressure to add "just an endpoint and a token field" arrives the
 * first time somebody registers a second server, and a field that accepts a
 * token is a field that shows one back. ADR-0014 keeps the secret in the
 * Phase 3 encrypted store; this row names a key and knows nothing else.
 */
it('persists a server with its transport, endpoint and health', function (): void {
    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger',
        'slug' => 'ledger',
        'namespace' => 'ledger',
        'transport' => McpTransport::Http->value,
        'endpoint' => 'https://mcp.example.test/rpc',
        'credential_key' => 'mcp.ledger',
    ]);

    expect($server->transport)->toBe(McpTransport::Http)
        ->and($server->health)->toBe(ServerHealth::Unknown)
        ->and($server->enabled)->toBeTrue()
        ->and($server->timeout_seconds)->toBe(30);
});

it('starts unknown rather than healthy', function (): void {
    // A server nobody has probed has not been shown to work. Defaulting to
    // healthy makes the first failure look like a bug in the run rather than
    // a server that was never reachable.
    expect((new McpServer)->health)->toBe(ServerHealth::Unknown);
});

it('has no credential column of any kind', function (): void {
    $columns = Schema::connection(config('pandora.database.connection'))
        ->getColumnListing((new McpServer)->getTable());

    foreach ($columns as $column) {
        expect($column)->not->toMatch('/secret|token|password|api_key|access_key|bearer/i');
    }
});

it('has no credential attribute a request could fill', function (): void {
    foreach ((new McpServer)->getFillable() as $attribute) {
        expect($attribute)->not->toMatch('/secret|token|password|api_key|access_key|bearer/i');
    }
});

it('names a credential key and nothing more', function (): void {
    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger',
        'slug' => 'ledger',
        'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
        'credential_key' => 'mcp.ledger',
    ]);

    // Everything a reader of this row learns about how to authenticate: the
    // name of a key, which is useless without the application's own encrypted
    // store.
    expect(json_encode($server->toArray(), JSON_THROW_ON_ERROR))
        ->not->toContain('secret')
        ->and($server->credential_key)->toBe('mcp.ledger');
});

it('treats an unhealthy server as unusable rather than slow', function (): void {
    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    expect($server->isUsable())->toBeTrue();

    $server->update(['health' => ServerHealth::Unhealthy->value]);

    // A run that waits on a server known to be down has converted a clear
    // failure into a timeout.
    expect($server->fresh()->isUsable())->toBeFalse();

    $server->update(['health' => ServerHealth::Healthy->value, 'enabled' => false]);

    expect($server->fresh()->isUsable())->toBeFalse();
});

it('keeps one tenant\'s servers out of another\'s', function (): void {
    inTenant('acme', function (): void {
        McpServer::query()->create([
            'name' => 'Acme ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
            'endpoint' => 'https://acme.example.test/rpc',
        ]);
    });

    inTenant('globex', function (): void {
        expect(McpServer::query()->count())->toBe(0);
    });
});

it('takes its timeout from PANDORA_MCP_TIMEOUT when the row names none', function (): void {
    // `pandora.mcp.client.timeout_seconds` used to be read by nothing: every
    // row got a literal 30 from the model and the env var changed no call.
    config()->set('pandora.mcp.client.timeout_seconds', 7);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    expect($server->timeout_seconds)->toBe(7)
        ->and($server->refresh()->timeoutSeconds())->toBe(7);
});

it('keeps a timeout the row names itself', function (): void {
    config()->set('pandora.mcp.client.timeout_seconds', 7);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc', 'timeout_seconds' => 45,
    ]);

    expect($server->timeoutSeconds())->toBe(45);
});

it('falls back to configuration for a row whose timeout is zero', function (): void {
    // Zero reads to both transports as "no timeout" -- the hang the bound is
    // for. A row carrying one is treated as naming none.
    config()->set('pandora.mcp.client.timeout_seconds', 9);

    expect((new McpServer(['timeout_seconds' => 0]))->timeoutSeconds())->toBe(9);
});

it('passes the configured timeout to the HTTP client', function (): void {
    config()->set('pandora.mcp.client.timeout_seconds', 11);
    config()->set('pandora.mcp.client.enabled', true);

    /** @var McpServer $server */
    $server = McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    $seen = [];
    $mcp = McpHttpFake::answering(['tools' => []]);

    Http::fake(function ($request, array $options) use (&$seen, $mcp) {
        $seen[] = $options['timeout'] ?? null;

        return $mcp($request);
    });

    app(HttpTransport::class)->listTools($server);

    // Every request of the session -- initialize, initialized, tools/list --
    // carries the bound, not only the first.
    expect($seen)->toBe([11, 11, 11]);
});

it('refuses a second global server claiming a namespace already taken', function (): void {
    // unique(tenant_id, namespace) does not constrain two NULL tenant ids on
    // any engine, so the refusal is the application's.
    McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    expect(fn () => McpServer::query()->create([
        'name' => 'Ledger two', 'slug' => 'ledger-two', 'namespace' => 'ledger',
        'endpoint' => 'https://other.example.test/rpc',
    ]))->toThrow(McpDenied::class, 'namespace [ledger]');

    expect(McpServer::query()->count())->toBe(1);
});

it('refuses renaming a global server onto a namespace already taken', function (): void {
    McpServer::query()->create([
        'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
        'endpoint' => 'https://mcp.example.test/rpc',
    ]);

    /** @var McpServer $other */
    $other = McpServer::query()->create([
        'name' => 'Billing', 'slug' => 'billing', 'namespace' => 'billing',
        'endpoint' => 'https://other.example.test/rpc',
    ]);

    expect(fn () => $other->update(['namespace' => 'ledger']))->toThrow(McpDenied::class);

    // Saving without touching the identity is not a collision with itself.
    $other->refresh()->update(['name' => 'Billing renamed']);

    expect($other->refresh()->name)->toBe('Billing renamed');
});

it('lets two tenants use the same namespace', function (): void {
    foreach (['acme', 'globex'] as $tenant) {
        McpServer::query()->create([
            'tenant_id' => $tenant, 'name' => 'Ledger', 'slug' => 'ledger', 'namespace' => 'ledger',
            'endpoint' => 'https://mcp.example.test/rpc',
        ]);
    }

    expect(McpServer::acrossAllTenants()->count())->toBe(2);
});
