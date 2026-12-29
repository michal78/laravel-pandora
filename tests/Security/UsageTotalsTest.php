<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Pandora\UI\Livewire\UsageIndex;
use Pandora\Usage\UsageRecord;
use Symfony\Component\Uid\Ulid;

/**
 * The usage page's totals are the period's totals.
 *
 * They were summed over the newest hundred records -- the rows fetched for the
 * "Recent calls" list -- and labelled "This month" or "All time". Past a
 * hundred calls every figure on the page was an undercount that looked
 * authoritative, which matters most to the person reading it to decide what
 * to spend. Both tests fail with the totals derived from the list again.
 */
function bulkUsage(int $count, int $tokens, ?int $costMicro): void
{
    $now = Carbon::now();
    $rows = [];

    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'id' => (string) new Ulid,
            'provider_key' => 'openai',
            'model_key' => 'gpt-4o-mini',
            'input_tokens' => $tokens,
            'output_tokens' => 0,
            'cached_input_tokens' => 0,
            'cached_output_tokens' => 0,
            'reasoning_tokens' => 0,
            'total_tokens' => $tokens,
            'requests' => 1,
            'duration_ms' => 10,
            'cost_micro' => $costMicro,
            'currency' => 'USD',
            'pricing_stale' => false,
            'occurred_at' => $now,
            'created_at' => $now,
        ];
    }

    DB::connection((new UsageRecord)->getConnectionName())
        ->table((new UsageRecord)->getTable())
        ->insert($rows);
}

beforeEach(function (): void {
    Gate::define('pandora.usage.view', static fn (): bool => true);
    Gate::define('pandora.costs.view', static fn (): bool => true);
    $this->actingAsUser();
});

it('totals every call in the period, not the hundred most recent', function (): void {
    bulkUsage(250, 7, 1_000_000);

    $html = Livewire::test(UsageIndex::class)->html();

    // 250 calls x 7 tokens; the newest hundred would say 100 and 700.
    expect($html)->toContain('1,750')
        ->and($html)->toContain('250.0000 USD')
        ->and($html)->not->toContain('100.0000 USD');
});

it('counts every unpriced call in the period', function (): void {
    bulkUsage(130, 1, null);

    Livewire::test(UsageIndex::class)->assertSee('130 unpriced');
});
