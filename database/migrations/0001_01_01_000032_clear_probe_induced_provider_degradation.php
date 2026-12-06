<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Pandora\Support\Concerns\ResolvesPandoraSchema;

/**
 * Undo the degradation an `unknown` health probe caused.
 *
 * Until v1.0 `ProviderHealthMonitor::record()` counted a probe that reported
 * `unknown` as a failure, storing the status itself as the reason. The
 * `laravel-ai` adapter always reports `unknown`, so every such connection
 * degraded after a few probes, and the router refused it. The monitor no
 * longer counts those probes -- but a row it already degraded stays degraded,
 * and a degraded provider is refused before a real call could succeed and
 * clear it.
 *
 * Those rows are recognisable: an `unknown` probe carries no message, so its
 * recorded reason is the literal `unknown`. A real failure records the
 * provider's error. Only rows whose last recorded failure is that literal are
 * reset, to the state of a provider nobody has probed yet; genuine failures
 * keep their history and their degradation.
 */
return new class extends Migration
{
    use ResolvesPandoraSchema;

    public const PROBE_REASON = 'unknown';

    public function up(): void
    {
        $this->schema()->getConnection()
            ->table($this->table('provider_health'))
            ->where('last_error', self::PROBE_REASON)
            ->update([
                'status' => 'unknown',
                'consecutive_failures' => 0,
                'last_error' => null,
                'degraded_since' => null,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Deliberately nothing. Restoring a degradation nothing caused would
        // reintroduce the outage this migration removes.
    }
};
