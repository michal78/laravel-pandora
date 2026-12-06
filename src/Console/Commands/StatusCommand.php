<?php

declare(strict_types=1);

namespace Pandora\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Pandora\Agents\AgentRegistry;
use Pandora\Automation\Automation;
use Pandora\Contracts\TenantResolver;
use Pandora\Conversations\Conversation;
use Pandora\Core\Tenancy\NullTenantResolver;
use Pandora\Core\Tenancy\TenantManager;
use Pandora\Pandora;
use Pandora\Providers\ProviderManager;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Runs\RunLock;
use Pandora\UI\LiveUpdates;

final class StatusCommand extends Command
{
    protected $signature = 'pandora:status';

    protected $description = 'Show Pandora installation status, agents, runs and configuration.';

    public function handle(
        AgentRegistry $agents,
        ProviderManager $providers,
        RunLock $locks,
    ): int {
        $this->components->info('Pandora status');

        $prefix = (string) config('pandora.database.table_prefix', 'pandora_');

        if (! Schema::hasTable($prefix.'runs')) {
            $this->components->error('Pandora tables are missing. Run: php artisan pandora:install');

            return self::FAILURE;
        }

        $this->components->twoColumnDetail('<fg=gray>Version</>', app(Pandora::class)->version());
        $this->components->twoColumnDetail('<fg=gray>Default provider</>', (string) config('pandora.providers.default'));
        $this->components->twoColumnDetail('<fg=gray>Default model</>', (string) config('pandora.models.default'));
        // Two separate facts. "Control center updates" is what the packaged
        // UI actually does: it polls unless BOTH broadcasting is on and the
        // host has named an Echo client for its layout (`ui.vite` or
        // `ui.head_view`) -- a flag alone once made this read "enabled" for a
        // UI that loaded no client and never streamed. Whether a broadcaster
        // is really reachable is something this command cannot see, which is
        // why the live mode still says it falls back to polling.
        $pollMs = LiveUpdates::pollIntervalMs();

        $this->components->twoColumnDetail(
            '<fg=gray>Control center updates</>',
            match (true) {
                LiveUpdates::enabled() => sprintf('live via broadcasting <fg=gray>(polling fallback every %d ms)</>', $pollMs),
                LiveUpdates::clientConfigured() => sprintf('polling every %d ms <fg=gray>(Echo client configured, but broadcasting is off)</>', $pollMs),
                default => sprintf('polling every %d ms <fg=gray>(set pandora.ui.vite to go live)</>', $pollMs),
            },
        );
        $this->components->twoColumnDetail(
            '<fg=gray>Broadcast events</>',
            match (true) {
                ! LiveUpdates::broadcasting() => '<fg=gray>off</>',
                LiveUpdates::clientConfigured() => 'emitted <fg=gray>(for the control center and any host frontend)</>',
                default => 'emitted <fg=gray>(for a host frontend with its own Echo client)</>',
            },
        );
        // Three states, not two. The config flag says whether the control
        // center is WANTED; `Livewire` says whether it can exist. The provider
        // returns early without registering a single route when the class is
        // missing, so a stock install that has not required Livewire reported
        // "enabled" and answered /pandora with a 404 — the package's most
        // visual feature, silently absent, on the exact path the installer
        // tells you to open.
        $this->components->twoColumnDetail(
            '<fg=gray>Control center</>',
            match (true) {
                ! config('pandora.ui.enabled') => '<fg=yellow>headless</>',
                ! class_exists(Livewire::class) => '<fg=red>unavailable</> <fg=gray>— needs composer require livewire/livewire</>',
                default => '<fg=green>enabled</>',
            },
        );
        // Tenancy is whatever the bound resolver says, and strictness is what
        // the TenantManager actually enforces -- not what a config key claims.
        // `pandora.tenancy.enabled` gates nothing anywhere in the package, so
        // it is deliberately not consulted: reporting "enabled" from it
        // described a switch that does not exist, and a null resolver with
        // that flag on is still single-tenant.
        $tenants = app(TenantManager::class);
        $resolver = app(TenantResolver::class);
        $multiTenant = ! $resolver instanceof NullTenantResolver;

        $this->components->twoColumnDetail(
            '<fg=gray>Tenancy</>',
            match (true) {
                $multiTenant && $tenants->strict() => 'multi-tenant, strict <fg=gray>('.$resolver::class.')</>',
                $multiTenant => 'multi-tenant <fg=yellow>(not strict)</> <fg=gray>('.$resolver::class.')</>',
                $tenants->strict() => 'single-tenant, strict <fg=gray>(null resolver: only global rows)</>',
                default => 'single-tenant <fg=gray>(null resolver)</>',
            },
        );

        $this->newLine();
        $this->components->info('Providers');

        foreach ($providers->configuredKeys() as $key) {
            $this->components->twoColumnDetail(
                $key,
                $key === $providers->default() ? '<fg=green>default</>' : '<fg=gray>configured</>',
            );
        }

        $this->newLine();
        $this->components->info('Agents');

        $all = $agents->all();

        if ($all->isEmpty()) {
            $this->components->warn('No agents registered. This is the default -- Pandora creates none for you.');
        } else {
            foreach ($all as $agent) {
                $this->components->twoColumnDetail(
                    $agent->name.' <fg=gray>('.$agent->slug.')</>',
                    $agent->enabled ? '<fg=green>enabled</>' : '<fg=yellow>disabled</>',
                );
            }
        }

        $this->newLine();
        $this->components->info('Automation');

        $enabled = Automation::query()->where('enabled', true)->count();

        $this->components->twoColumnDetail(
            '<fg=gray>Enabled automations</>',
            $enabled === 0 ? '<fg=gray>none</>' : (string) $enabled,
        );

        /** @var Automation|null $next */
        $next = Automation::query()
            ->where('enabled', true)
            ->whereNotNull('next_run_at')
            ->orderBy('next_run_at')
            ->first();

        // The two facts that answer "why hasn't anything run": whether
        // anything is scheduled, and whether the scheduler has ever been
        // heard from. A cron entry nobody added is by far the likeliest
        // cause, and it is invisible from inside the application.
        $this->components->twoColumnDetail(
            '<fg=gray>Next occurrence</>',
            $next === null || $next->next_run_at === null
                ? '<fg=gray>nothing scheduled</>'
                // In the automation's own zone, because that is the one the
                // person who configured it was thinking in.
                : $next->next_run_at->setTimezone($next->timezone)->toDateTimeString().' '.$next->timezone,
        );

        /** @var Automation|null $lastFired */
        $lastFired = Automation::query()->whereNotNull('last_run_at')->latest('last_run_at')->first();

        $this->components->twoColumnDetail(
            '<fg=gray>Last fired</>',
            $lastFired?->last_run_at?->diffForHumans()
                ?? ($enabled > 0
                    ? '<fg=yellow>never -- is `schedule:run` running every minute?</>'
                    : '<fg=gray>never</>'),
        );

        $this->newLine();
        $this->components->info('Runs');

        $counts = Run::query()
            ->selectRaw('state, count(*) as aggregate')
            ->groupBy('state')
            ->pluck('aggregate', 'state');

        if ($counts->isEmpty()) {
            $this->components->twoColumnDetail('<fg=gray>total</>', '0');
        } else {
            foreach (RunState::cases() as $state) {
                $count = (int) ($counts[$state->value] ?? 0);

                if ($count > 0) {
                    $this->components->twoColumnDetail($state->label(), (string) $count);
                }
            }
        }

        $this->components->twoColumnDetail('<fg=gray>Conversations</>', (string) Conversation::query()->count());

        $stalled = $locks->stalledRuns()->count();

        if ($stalled > 0) {
            $this->newLine();
            $this->components->warn(
                "{$stalled} run(s) appear stalled -- executing with an expired ownership lease. "
                .'A worker was probably killed mid-iteration.',
            );
        }

        return self::SUCCESS;
    }
}
