<?php

declare(strict_types=1);

namespace Pandora\UI\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;
use Pandora\UI\PandoraGate;
use Pandora\Usage\UsageRecord;

/**
 * What has been spent, by whom, on which model.
 *
 * Two abilities, not one. `pandora.usage.view` shows volume -- calls, tokens,
 * which models an application is actually leaning on. `pandora.costs.view`
 * shows money. Plenty of organisations want an engineer to see the first and
 * not the second, so the split is real rather than cosmetic, and the cost
 * columns are omitted from the query rather than hidden in the markup.
 */
final class UsageIndex extends Component
{
    #[Url(as: 'period', except: 'month')]
    public string $period = 'month';

    public function mount(): void
    {
        PandoraGate::authorize('usage.view');
    }

    public function render(): View
    {
        $canViewCosts = PandoraGate::allows('costs.view');
        $since = $this->since();

        // The recent-calls list is the newest hundred. The totals are NOT
        // derived from it: they are aggregated in SQL over the whole period,
        // because a sum over the newest hundred rows labelled "This month" is
        // a wrong number with a right-looking heading.
        $records = UsageRecord::query()
            ->when($since !== null, static fn ($query) => $query->where('occurred_at', '>=', $since))
            ->orderByDesc('occurred_at')
            ->limit(100)
            ->get($canViewCosts ? ['*'] : self::VOLUME_COLUMNS);

        $byModel = $this->byModel($since, $canViewCosts);

        return view('pandora::livewire.usage-index', [
            'records' => $records,
            'byModel' => $byModel,
            'canViewCosts' => $canViewCosts,
            'totalTokens' => $byModel->sum('total_tokens'),
            'totalCalls' => $byModel->sum('calls'),
            'periodLabel' => $this->periodLabel(),
        ])->layout('pandora::layouts.app', ['title' => 'Usage']);
    }

    /**
     * The columns a viewer without `pandora.costs.view` is served.
     *
     * @var list<string>
     */
    private const VOLUME_COLUMNS = [
        'id', 'tenant_id', 'run_id', 'agent_id', 'provider_key', 'model_key',
        'input_tokens', 'output_tokens', 'total_tokens', 'requests', 'duration_ms', 'occurred_at',
    ];

    /**
     * Per-model totals for the whole period, aggregated by the database.
     *
     * The cost sum is only selected for a viewer who may see it.
     *
     * @return Collection<int, array{reference: string, calls: int, input_tokens: int, output_tokens: int, total_tokens: int, cost_micro: int, unpriced: int, stale: int}>
     */
    private function byModel(?Carbon $since, bool $canViewCosts): Collection
    {
        $select = 'provider_key, model_key, '
            .'SUM(requests) AS calls, SUM(input_tokens) AS input_tokens, '
            .'SUM(output_tokens) AS output_tokens, SUM(total_tokens) AS total_tokens';

        if ($canViewCosts) {
            // SUM ignores NULLs, so an unpriced call contributes nothing
            // rather than zero, and is counted separately so the view says
            // "unpriced" rather than printing a total that is quietly partial.
            $select .= ', SUM(cost_micro) AS cost_micro, '
                .'SUM(CASE WHEN cost_micro IS NULL THEN 1 ELSE 0 END) AS unpriced, '
                .'SUM(CASE WHEN pricing_stale THEN 1 ELSE 0 END) AS stale';
        }

        return UsageRecord::query()
            ->when($since !== null, static fn ($query) => $query->where('occurred_at', '>=', $since))
            ->selectRaw($select)
            ->groupBy('provider_key', 'model_key')
            ->orderBy('provider_key')
            ->orderBy('model_key')
            ->toBase()
            ->get()
            ->map(static fn (object $row): array => [
                'reference' => $row->provider_key.'/'.$row->model_key,
                'calls' => (int) $row->calls,
                'input_tokens' => (int) $row->input_tokens,
                'output_tokens' => (int) $row->output_tokens,
                'total_tokens' => (int) $row->total_tokens,
                'cost_micro' => (int) ($row->cost_micro ?? 0),
                'unpriced' => (int) ($row->unpriced ?? 0),
                'stale' => (int) ($row->stale ?? 0),
            ])
            ->values();
    }

    public function formatCost(?int $micro, string $currency = 'USD'): string
    {
        if ($micro === null || $micro === 0) {
            return '—';
        }

        return number_format($micro / 1_000_000, 4).' '.$currency;
    }

    private function since(): ?Carbon
    {
        return match ($this->period) {
            'day' => Carbon::now()->startOfDay(),
            'week' => Carbon::now()->startOfWeek(),
            'month' => Carbon::now()->startOfMonth(),
            default => null,
        };
    }

    private function periodLabel(): string
    {
        return match ($this->period) {
            'day' => 'Today',
            'week' => 'This week',
            'month' => 'This month',
            default => 'All time',
        };
    }
}
