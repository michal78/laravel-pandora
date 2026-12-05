<?php

declare(strict_types=1);

namespace Pandora\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Database\Connection;

/**
 * Delete Pandora's activity: conversations, runs, traces, tool executions,
 * approvals and usage.
 *
 * For clearing out a development database, or a staging one after a demo. It
 * is deliberately narrow by default: what it removes is what an agent DID,
 * not what the deployment IS. Agents, credentials, the model catalog and
 * settings survive, because losing them turns "clear the chats" into "set the
 * whole thing up again".
 *
 * `--all` is not "everything". It adds the audit log and the configuration in
 * CONFIGURATION below. Memory, embeddings, skills, workspaces, MCP servers and
 * their approvals, and channel accounts are never touched by this command, and
 * the warning says so rather than promising a clean slate it does not deliver.
 *
 * `--tenant` deletes only rows that carry that tenant's id. A table with no
 * `tenant_id` column -- the model catalog and provider health are
 * deployment-wide -- is SKIPPED under `--tenant`, because "this tenant's rows"
 * of a table that has no tenants is every row, and deleting it would take the
 * catalog away from every other tenant.
 *
 * Deletes go through the query builder rather than Eloquent on purpose. Run
 * steps, audit entries and usage records are immutable at the model layer --
 * that is the point of them -- and this is the dedicated prune path their
 * docblocks refer to.
 */
final class FlushCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'pandora:flush
                            {--audit : Also delete the audit log}
                            {--all : Also delete the audit log, agents, automations, credentials, the model catalog, provider health and settings (not memory, skills, workspaces, MCP or channels)}
                            {--tenant= : Only this tenant\'s data}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Delete Pandora conversations, runs and usage';

    /**
     * Activity: what an agent did. Ordered child-first, so a run that is
     * interrupted half way leaves no rows pointing at something gone.
     *
     * @var list<string>
     */
    private const ACTIVITY = [
        'run_steps',
        'automation_runs',
        'webhook_deliveries',
        'observations',
        'tool_executions',
        'approvals',
        'usage_records',
        'messages',
        'runs',
        'conversation_participants',
        'conversations',
        'sessions',
    ];

    /**
     * Configuration: what the deployment IS. Only with `--all`.
     *
     * @var list<string>
     */
    private const CONFIGURATION = [
        'provider_health',
        'models',
        'provider_credentials',
        'settings',
        // Before agents: an automation binds to one, and leaving orphaned
        // automations behind would mean every occurrence refused forever.
        'automations',
        'agents',
    ];

    /**
     * What no option of this command deletes, named in its output so `--all`
     * is not mistaken for a clean slate.
     */
    private const NEVER_FLUSHED = 'memory, embeddings, skills, workspaces, MCP servers and approvals, or channel accounts';

    public function handle(Connection $connection): int
    {
        /** @var string|null $tenant */
        $tenant = $this->option('tenant');

        $tables = self::ACTIVITY;

        if ($this->option('audit') === true || $this->option('all') === true) {
            $tables[] = 'audit_logs';
        }

        if ($this->option('all') === true) {
            $tables = [...$tables, ...self::CONFIGURATION];
        }

        $this->warnAboutScope($tenant);

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $deleted = 0;

        foreach ($tables as $table) {
            $name = $this->tableName($table);

            if (! $connection->getSchemaBuilder()->hasTable($name)) {
                continue;
            }

            $query = $connection->table($name);

            if ($tenant !== null) {
                if (! $connection->getSchemaBuilder()->hasColumn($name, 'tenant_id')) {
                    // Deployment-wide. Unfiltered, this delete used to empty
                    // the table for every tenant on a single tenant's flush.
                    $this->components->twoColumnDetail($name, '<fg=gray>kept: not tenant-scoped</>');

                    continue;
                }

                $query->where('tenant_id', $tenant);
            }

            $rows = $query->delete();
            $deleted += $rows;

            $this->components->twoColumnDetail($name, $rows === 0 ? '<fg=gray>empty</>' : "{$rows} row(s)");
        }

        $this->components->info(sprintf('Deleted %s row(s).', number_format($deleted)));

        $kept = $this->option('all') === true
            ? self::NEVER_FLUSHED
            : 'agents, automations, credentials, models, settings, '.self::NEVER_FLUSHED;

        $this->components->twoColumnDetail('<fg=gray>Kept</>', "<fg=gray>{$kept}</>");

        return self::SUCCESS;
    }

    private function warnAboutScope(?string $tenant): void
    {
        $scope = $tenant === null ? 'every tenant' : "tenant [{$tenant}]";

        $this->components->warn($this->option('all') === true
            ? 'This deletes Pandora activity, the audit log, agents, automations, credentials, models, '
                ."provider health and settings for {$scope}. It does NOT delete ".self::NEVER_FLUSHED.'.'
            : "This deletes Pandora conversations, runs and usage for {$scope}.");

        if ($tenant !== null) {
            $this->components->warn(
                'Deployment-wide tables (the model catalog, provider health) are kept under --tenant.',
            );
        }
    }

    private function tableName(string $table): string
    {
        /** @var string $prefix */
        $prefix = config('pandora.database.table_prefix', 'pandora_');

        return $prefix.$table;
    }
}
