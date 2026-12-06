<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Pandora\Mcp\McpServer;
use Pandora\Mcp\McpTool;
use Pandora\Tests\Support\MakesChannels;
use Pandora\UI\Livewire\AgentDetail;
use Pandora\UI\Livewire\ChannelLink;
use Pandora\UI\Livewire\ChannelsIndex;
use Pandora\UI\Livewire\McpIndex;
use Pandora\Usage\UsageRecord;

/**
 * Pages whose query count grew with the number of rows they list.
 *
 * Each list called a relation per row from the view -- the agent behind a
 * channel account, the account behind a linked identity, the tool count of an
 * MCP server -- and the agent usage tab hydrated every usage record an agent
 * ever produced to add them up. Each test renders the page at two sizes and
 * asserts the same number of queries; each fails with the eager load (or the
 * SQL aggregate) removed.
 */
uses(MakesChannels::class);

beforeEach(function (): void {
    $this->user = $this->actingAsUser();
});

function queriesFor(Closure $render): int
{
    $render(); // warm view compilation

    $count = 0;

    DB::listen(function () use (&$count): void {
        $count++;
    });

    $render();

    return $count;
}

it('lists channel accounts in a constant number of queries', function (): void {
    Gate::define('pandora.channels.view', static fn (): bool => true);

    $render = fn () => Livewire::test(ChannelsIndex::class)->assertOk();

    $this->makeChannelAccount(['name' => 'One', 'external_id' => 'W-one']);
    $few = queriesFor($render);

    for ($i = 0; $i < 10; $i++) {
        $this->makeChannelAccount(['name' => 'Account '.$i, 'external_id' => 'W-'.$i]);
    }

    expect(queriesFor($render))->toBe($few);
});

it('lists a user\'s linked identities in a constant number of queries', function (): void {
    $render = fn () => Livewire::test(ChannelLink::class)->assertOk();

    $this->makeIdentity($this->makeChannelAccount(['external_id' => 'W-0']), 'U-0', $this->user);
    $few = queriesFor($render);

    for ($i = 1; $i <= 10; $i++) {
        $this->makeIdentity($this->makeChannelAccount(['external_id' => 'W-'.$i]), 'U-'.$i, $this->user);
    }

    expect(queriesFor($render))->toBe($few);
});

it('lists MCP servers in a constant number of queries', function (): void {
    Gate::define('pandora.mcp.manage', static fn (): bool => true);

    $render = fn () => Livewire::test(McpIndex::class)->assertOk();

    $makeServer = function (int $i): void {
        /** @var McpServer $server */
        $server = McpServer::query()->create([
            'name' => 'Server '.$i, 'slug' => 'server-'.$i, 'namespace' => 'ns'.$i,
            'endpoint' => 'https://server-'.$i.'.example.test/rpc',
        ]);

        McpTool::query()->create([
            'server_id' => $server->getKey(),
            'remote_name' => 'tool',
            'namespaced_name' => 'ns'.$i.'.tool',
            'schema_hash' => str_repeat('a', 64),
            'available' => true,
        ]);
    };

    $makeServer(0);
    $few = queriesFor($render);

    for ($i = 1; $i <= 10; $i++) {
        $makeServer($i);
    }

    expect(queriesFor($render))->toBe($few)
        ->and(Livewire::test(McpIndex::class)->html())->toContain('Server 10');
});

it('sums an agent\'s usage in the database rather than hydrating every record', function (): void {
    $agent = $this->makeAgent();

    foreach ([300_000, 200_000, null] as $cost) {
        UsageRecord::query()->create([
            'agent_id' => $agent->getKey(),
            'provider_key' => 'openai',
            'model_key' => 'gpt-4o-mini',
            'input_tokens' => 1_000,
            'output_tokens' => 234,
            'total_tokens' => 1_234,
            'requests' => 1,
            'duration_ms' => 10,
            'cost_micro' => $cost,
            'currency' => 'USD',
            'occurred_at' => now(),
        ]);
    }

    Gate::define('pandora.costs.view', static fn (): bool => true);

    $hydrated = 0;

    Event::listen('eloquent.retrieved: '.UsageRecord::class, function () use (&$hydrated): void {
        $hydrated++;
    });

    Livewire::test(AgentDetail::class, ['agent' => $agent->slug])
        ->call('selectTab', 'usage')
        ->assertSee('3,702')     // total tokens, all three
        ->assertSee('0.5000')    // priced cost only
        ->assertSee('1 unpriced');

    expect($hydrated)->toBe(0);
});
