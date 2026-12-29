<?php

declare(strict_types=1);

namespace Pandora\Mcp;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Pandora\Core\Tenancy\Concerns\BelongsToTenant;
use Pandora\Exceptions\McpDenied;
use Pandora\Mcp\Enums\McpTransport;
use Pandora\Mcp\Enums\ServerHealth;
use Pandora\Support\Concerns\PandoraModel;

/**
 * A remote MCP server: somewhere tools live that we did not write.
 *
 * The row holds where the server is and how to reach it, and deliberately
 * holds no secret — the credential lives in `pandora_provider_credentials`,
 * encrypted, resolved by the Phase 3 resolver (ADR-0014). Nothing in the
 * control center or the API ever renders one.
 *
 * `namespace` is operator configuration and is the reason remote tools can be
 * named at all. A server's own idea of its name is attacker-controlled input
 * being used as an identity, so it is never read from the wire.
 *
 * @property string $id
 * @property string|null $tenant_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string $namespace
 * @property McpTransport $transport
 * @property string|null $endpoint
 * @property string|null $command
 * @property list<string>|null $command_arguments
 * @property string|null $credential_key
 * @property ServerHealth $health
 * @property string|null $health_message
 * @property CarbonInterface|null $last_probed_at
 * @property CarbonInterface|null $last_discovered_at
 * @property int|null $timeout_seconds
 * @property bool $enabled
 * @property array<string, mixed>|null $metadata
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
final class McpServer extends Model
{
    use BelongsToTenant;
    use PandoraModel;

    protected string $pandoraTable = 'mcp_servers';

    /** @var array<string, mixed> */
    protected $attributes = [
        'transport' => 'http',
        'health' => 'unknown',
        'enabled' => true,
    ];

    /**
     * No credential field of any kind, and that is enforced by a test.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tenant_id', 'name', 'slug', 'description', 'namespace', 'transport', 'endpoint',
        'command', 'command_arguments', 'credential_key', 'health', 'health_message',
        'last_probed_at', 'last_discovered_at', 'timeout_seconds', 'enabled', 'metadata',
    ];

    /**
     * Overridden from `BelongsToTenant` only to carry the precise builder type.
     *
     * The deliberate cross-tenant reads here are the global-identity checks:
     * a global row's namespace must be unique among global rows, which no
     * tenant-scoped query can see.
     *
     * @return Builder<self>
     */
    public static function acrossAllTenants(): Builder
    {
        return self::query()->withoutGlobalScope('pandora_tenant');
    }

    protected static function booted(): void
    {
        // `creating` rather than `saving`: BelongsToTenant fills tenant_id in
        // its own `creating` listener, registered before this one, and the
        // check below has to see the tenant the row will actually have.
        self::creating(static function (self $server): void {
            // No timeout on the row means the deployment's, not a literal 30
            // nobody chose. PANDORA_MCP_TIMEOUT used to be read by nothing.
            if ($server->timeout_seconds === null) {
                $server->timeout_seconds = self::configuredTimeout();
            }

            $server->refuseDuplicateGlobalIdentity();
        });

        self::updating(static function (self $server): void {
            if ($server->isDirty(['namespace', 'slug', 'tenant_id'])) {
                $server->refuseDuplicateGlobalIdentity();
            }
        });
    }

    /**
     * How long one call to this server may take, in seconds.
     *
     * The row's own value when it has one, otherwise
     * `pandora.mcp.client.timeout_seconds`. Never below one: a zero would read
     * to both transports as "no timeout", which is the hang this bound exists
     * to prevent.
     */
    public function timeoutSeconds(): int
    {
        $own = (int) ($this->timeout_seconds ?? 0);

        return max(1, $own > 0 ? $own : self::configuredTimeout());
    }

    private static function configuredTimeout(): int
    {
        return max(1, (int) config('pandora.mcp.client.timeout_seconds', 30));
    }

    /**
     * A second GLOBAL server with the same namespace or slug is refused.
     *
     * The database cannot say this. `unique(tenant_id, namespace)` treats two
     * NULL tenant ids as distinct on every engine we support, so two global
     * rows could both claim `ledger` -- and every remote tool name derived from
     * it would then resolve to whichever row the database returned first. The
     * namespace is the identity a remote tool's approval hangs off, so it is
     * checked here, across all tenants' visibility, before the row exists.
     *
     * @throws McpDenied
     */
    private function refuseDuplicateGlobalIdentity(): void
    {
        if ($this->tenant_id !== null) {
            return;
        }

        foreach (['namespace', 'slug'] as $column) {
            $taken = self::acrossAllTenants()
                ->whereNull('tenant_id')
                ->where($column, $this->getAttribute($column))
                ->when($this->exists, fn ($query) => $query->whereKeyNot($this->getKey()))
                ->exists();

            if ($taken) {
                throw McpDenied::duplicateIdentity($column, (string) $this->getAttribute($column));
            }
        }
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'transport' => McpTransport::class,
            'health' => ServerHealth::class,
            'command_arguments' => 'array',
            'last_probed_at' => 'datetime',
            'last_discovered_at' => 'datetime',
            'timeout_seconds' => 'integer',
            'enabled' => 'boolean',
            'metadata' => 'array',
        ];
    }

    /**
     * @return HasMany<McpTool, $this>
     */
    public function tools(): HasMany
    {
        return $this->hasMany(McpTool::class, 'server_id');
    }

    /**
     * Usable right now: enabled, and answering when last asked.
     *
     * An unhealthy server's tools are unavailable rather than slow — the same
     * rule Phase 3 applies to a degraded provider, and right for the same
     * reason. A run that waits on a server known to be down has converted a
     * clear failure into a timeout.
     */
    public function isUsable(): bool
    {
        return $this->enabled && $this->health !== ServerHealth::Unhealthy;
    }
}
