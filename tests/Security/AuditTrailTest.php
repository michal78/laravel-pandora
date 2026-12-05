<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;
use Pandora\Audit\AuditLog;
use Pandora\Audit\Data\AuditEntry;
use Pandora\Audit\Data\AuditQuery;
use Pandora\Contracts\AuditTrail;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Tests\Fixtures\TestUser;

/**
 * The AuditTrail contract: the host's way into Pandora's audit log.
 * Reading is tenant-scoped and gated by `audit.view`.
 */
function auditor(bool $allowed = true): TestUser
{
    /** @var TestUser $user */
    $user = TestUser::query()->firstOrCreate(
        ['email' => 'auditor@example.test'],
        ['name' => 'Auditor', 'password' => 'secret'],
    );

    Gate::define('pandora.audit.view', static fn (): bool => $allowed);

    return $user;
}

function asActor(TestUser $user, Closure $callback): mixed
{
    return app(ActorManager::class)->with(ActorContext::forUser($user), $callback);
}

it('records an entry stamped with the tenant and actor, and returns a DTO', function (): void {
    $user = auditor();

    $entry = inTenant('acme', fn () => asActor($user, fn () => app(AuditTrail::class)->record(
        'host.member.removed',
        targetType: 'user',
        targetId: '42',
        severity: 'warning',
        metadata: ['reason' => 'left the company'],
    )));

    expect($entry)->toBeInstanceOf(AuditEntry::class)
        ->and($entry->action)->toBe('host.member.removed')
        ->and($entry->severity)->toBe('warning')
        ->and($entry->actorId)->toBe((string) $user->getKey())
        ->and($entry->metadata)->toBe(['reason' => 'left the company'])
        ->and(AuditLog::acrossAllTenants()->sole()->getAttribute('tenant_id'))->toBe('acme');
});

it('redacts credential-shaped metadata on the way in', function (): void {
    $entry = inTenant('acme', fn () => app(AuditTrail::class)->record('host.key.rotated', metadata: ['api_key' => 'sk-live-123']));

    expect($entry->metadata['api_key'])->not->toBe('sk-live-123');
});

it('reads only the current tenant', function (): void {
    $user = auditor();
    inTenant('acme', fn () => app(AuditTrail::class)->record('host.acme.thing'));
    inTenant('globex', fn () => app(AuditTrail::class)->record('host.globex.thing'));

    $page = inTenant('acme', fn () => asActor($user, fn () => app(AuditTrail::class)->paginate(new AuditQuery)));

    expect(array_map(static fn (AuditEntry $e): string => $e->action, $page->entries))->toBe(['host.acme.thing'])
        ->and($page->total)->toBe(1);
});

it('refuses to read without audit.view', function (): void {
    $user = auditor(allowed: false);

    expect(fn () => inTenant('acme', fn () => asActor($user, fn () => app(AuditTrail::class)->paginate(new AuditQuery))))
        ->toThrow(AuthorizationDenied::class);
});

it('refuses to read with no user actor', function (): void {
    auditor();

    expect(fn () => inTenant('acme', fn () => app(AuditTrail::class)->paginate(new AuditQuery)))
        ->toThrow(AuthorizationDenied::class);

    expect(fn () => inTenant('acme', fn () => app(ActorManager::class)->with(
        ActorContext::system('nightly'),
        fn () => app(AuditTrail::class)->paginate(new AuditQuery),
    )))->toThrow(AuthorizationDenied::class);
});

it('filters, orders newest first and paginates', function (): void {
    $user = auditor();

    inTenant('acme', function (): void {
        CarbonImmutable::setTestNow('2026-11-01 10:00:00');
        app(AuditTrail::class)->record('host.a', targetType: 'user', targetId: '1');
        CarbonImmutable::setTestNow('2026-11-02 10:00:00');
        app(AuditTrail::class)->record('host.b', targetType: 'user', targetId: '2');
        CarbonImmutable::setTestNow('2026-11-03 10:00:00');
        app(AuditTrail::class)->record('other.c', severity: 'critical');
        CarbonImmutable::setTestNow();
    });

    $read = fn (AuditQuery $q, int $perPage = 50, int $page = 1) => inTenant('acme', fn () => asActor($user, fn () => app(AuditTrail::class)->paginate($q, $perPage, $page)));
    $actions = static fn ($page): array => array_map(static fn (AuditEntry $e): string => $e->action, $page->entries);

    expect($actions($read(new AuditQuery)))->toBe(['other.c', 'host.b', 'host.a'])
        ->and($actions($read(new AuditQuery(actionPrefix: 'host.'))))->toBe(['host.b', 'host.a'])
        ->and($actions($read(new AuditQuery(targetType: 'user', targetId: '1'))))->toBe(['host.a'])
        ->and($actions($read(new AuditQuery(severity: 'critical'))))->toBe(['other.c'])
        ->and($actions($read(new AuditQuery(since: CarbonImmutable::parse('2026-11-02 00:00:00')))))->toBe(['other.c', 'host.b']);

    $second = $read(new AuditQuery, perPage: 2, page: 2);

    expect($actions($second))->toBe(['host.a'])
        ->and($second->total)->toBe(3)
        ->and($second->lastPage())->toBe(2)
        ->and($second->hasMore())->toBeFalse();
});

it('treats LIKE wildcards in the action prefix literally', function (): void {
    $user = auditor();
    inTenant('acme', function (): void {
        app(AuditTrail::class)->record('host_x.created');
        app(AuditTrail::class)->record('hostAx.created');
    });

    $page = inTenant('acme', fn () => asActor($user, fn () => app(AuditTrail::class)->paginate(new AuditQuery(actionPrefix: 'host_'))));

    expect(array_map(static fn (AuditEntry $e): string => $e->action, $page->entries))->toBe(['host_x.created']);
});
