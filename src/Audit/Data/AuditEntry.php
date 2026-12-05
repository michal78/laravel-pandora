<?php

declare(strict_types=1);

namespace Pandora\Audit\Data;

use Carbon\CarbonImmutable;
use Pandora\Audit\AuditLog;

final readonly class AuditEntry
{
    /**
     * @param array<string, mixed> $metadata already redacted
     */
    public function __construct(
        public string $id,
        public string $action,
        public string $severity,
        public ?string $actorType,
        public ?string $actorId,
        public ?string $targetType,
        public ?string $targetId,
        public ?string $runId,
        public ?string $correlationId,
        public array $metadata,
        public CarbonImmutable $createdAt,
    ) {}

    public static function fromModel(AuditLog $log): self
    {
        /** @var array<string, mixed>|null $metadata */
        $metadata = $log->getAttribute('metadata');
        $createdAt = $log->getAttribute('created_at');

        return new self(
            id: self::nullableString($log->getKey()) ?? '',
            action: self::nullableString($log->getAttribute('action')) ?? '',
            severity: self::nullableString($log->getAttribute('severity')) ?? 'info',
            actorType: self::nullableString($log->getAttribute('actor_type')),
            actorId: self::nullableString($log->getAttribute('actor_id')),
            targetType: self::nullableString($log->getAttribute('target_type')),
            targetId: self::nullableString($log->getAttribute('target_id')),
            runId: self::nullableString($log->getAttribute('run_id')),
            correlationId: self::nullableString($log->getAttribute('correlation_id')),
            metadata: $metadata ?? [],
            createdAt: $createdAt instanceof \DateTimeInterface
                ? CarbonImmutable::instance($createdAt)
                : CarbonImmutable::now(),
        );
    }

    private static function nullableString(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
