<?php

declare(strict_types=1);

namespace Pandora\Audit;

use Illuminate\Database\Eloquent\Builder;
use Pandora\Audit\Data\AuditEntry;
use Pandora\Audit\Data\AuditPage;
use Pandora\Audit\Data\AuditQuery;
use Pandora\Contracts\AuditTrail;
use Pandora\Core\Actor\ActorManager;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\UI\PandoraGate;

final class EloquentAuditTrail implements AuditTrail
{
    private const int MAX_PER_PAGE = 200;

    public function __construct(
        private readonly AuditLogger $logger,
        private readonly ActorManager $actors,
    ) {}

    public function record(
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        string $severity = 'info',
        array $metadata = [],
    ): AuditEntry {
        return AuditEntry::fromModel($this->logger->record(
            action: $action,
            targetType: $targetType,
            targetId: $targetId,
            severity: $severity,
            metadata: $metadata,
        ));
    }

    public function paginate(AuditQuery $query, int $perPage = 50, int $page = 1): AuditPage
    {
        $this->authorize();

        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);

        /** @var Builder<AuditLog> $builder */
        $builder = AuditLog::query()->where(
            'tenant_id',
            app(TenantManager::class)->currentId(),
        );
        $this->filter($builder, $query);

        $total = (clone $builder)->count();

        $entries = array_values($builder
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->forPage($page, $perPage)
            ->get()
            ->map(static fn (AuditLog $log): AuditEntry => AuditEntry::fromModel($log))
            ->all());

        return new AuditPage($entries, $total, $page, $perPage);
    }

    private function authorize(): void
    {
        $user = $this->actors->current()?->authorizable;

        if ($user === null || ! PandoraGate::forUser($user, 'audit.view')) {
            throw AuthorizationDenied::forAbility(PandoraGate::ability('audit.view'));
        }
    }

    /**
     * @param Builder<AuditLog> $builder
     */
    private function filter(Builder $builder, AuditQuery $query): void
    {
        if ($query->actionPrefix !== null) {
            // An explicit ESCAPE character: SQLite has no default, so a
            // backslash escape would silently stop working there.
            $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query->actionPrefix).'%';
            $builder->whereRaw("action LIKE ? ESCAPE '!'", [$pattern]);
        }

        foreach ([
            'actor_id' => $query->actorId,
            'target_type' => $query->targetType,
            'target_id' => $query->targetId,
            'run_id' => $query->runId,
            'severity' => $query->severity,
        ] as $column => $value) {
            if ($value !== null) {
                $builder->where($column, $value);
            }
        }

        if ($query->since !== null) {
            $builder->where('created_at', '>=', $query->since);
        }

        if ($query->until !== null) {
            $builder->where('created_at', '<=', $query->until);
        }
    }
}
