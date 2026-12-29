<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Pandora\Context\ContextBuilder;
use Pandora\Context\ContextRequest;
use Pandora\Conversations\Conversation;
use Pandora\Conversations\Session;
use Pandora\Messages\Message;
use Pandora\Runs\Run;
use Pandora\Tests\Support\MakesRuns;
use Pandora\Tools\Enums\ToolExecutionStatus;
use Pandora\Tools\ToolExecution;
use Pandora\UI\Livewire\Chat;
use Symfony\Component\Uid\Ulid;

/**
 * Phase 9, criterion 26 -- a conversation of 10,000 messages: the chat page
 * renders without loading all of them, and building the context for a run in
 * it stays within budget without hydrating the whole history.
 *
 * The chat page used to load every visible message on every render, and it
 * re-renders on every poll and every broadcast -- so the cost of a long
 * conversation was paid again each time a token streamed in. It now loads the
 * newest window. The number of Message MODELS hydrated is asserted as well as
 * the number of queries, because "all of them in one query" is still one
 * query.
 */
uses(MakesRuns::class);

beforeEach(function (): void {
    $this->user = $this->actingAsUser();
});

/**
 * @return array{conversation: Conversation, session: Session}
 */
function conversationWithMessages(object $test, int $count): array
{
    $agent = $test->makeAgent();
    $conversation = $test->makeConversation($agent, [
        'created_by_type' => $test->user::class,
        'created_by_id' => (string) $test->user->getKey(),
    ]);
    $session = $test->makeSession($agent);

    $table = (new Message)->getTable();
    $connection = DB::connection((new Message)->getConnectionName());
    $now = now();
    $rows = [];

    for ($sequence = 1; $sequence <= $count; $sequence++) {
        $rows[] = [
            'id' => (string) new Ulid,
            'conversation_id' => $conversation->getKey(),
            'session_id' => $session->getKey(),
            'role' => $sequence % 2 === 1 ? 'user' : 'assistant',
            'type' => 'text',
            'sequence' => $sequence,
            'content' => sprintf('message-%05d', $sequence),
            'content_format' => 'markdown',
            'streaming_state' => 'complete',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if (count($rows) === 500) {
            $connection->table($table)->insert($rows);
            $rows = [];
        }
    }

    if ($rows !== []) {
        $connection->table($table)->insert($rows);
    }

    return ['conversation' => $conversation, 'session' => $session];
}

/**
 * @return array{queries: int, messages: int, html: string}
 */
function measureChat(Conversation $conversation): array
{
    $queries = 0;
    $messages = 0;

    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    Event::listen('eloquent.retrieved: '.Message::class, function () use (&$messages): void {
        $messages++;
    });

    $html = Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertOk()
        ->html();

    return ['queries' => $queries, 'messages' => $messages, 'html' => $html];
}

it('renders the newest window of a 10,000-message conversation, not all of it', function (): void {
    ['conversation' => $conversation] = conversationWithMessages($this, 10_000);

    $measured = measureChat($conversation);

    $rendered = substr_count($measured['html'], 'wire:key="msg-');

    expect($rendered)->toBeLessThanOrEqual(Chat::MESSAGE_WINDOW + 1)
        ->and($rendered)->toBeGreaterThan(0)
        ->and($measured['messages'])->toBeLessThanOrEqual(Chat::MESSAGE_WINDOW + 1)
        ->and($measured['html'])->toContain('message-10000')
        ->and($measured['html'])->not->toContain('message-00001')
        ->and($measured['html'])->toContain('Load earlier messages');
});

it('issues the same number of queries at 100 and at 10,000 messages', function (): void {
    ['conversation' => $small] = conversationWithMessages($this, 100);
    ['conversation' => $large] = conversationWithMessages($this, 10_000);

    // Warm per-process costs (view compilation) before measuring.
    Livewire::test(Chat::class, ['conversation' => (string) $small->getKey()]);

    $a = measureChat($small);
    $b = measureChat($large);

    expect($b['queries'])->toBe($a['queries']);
});

it('loads earlier messages on request, and says when there are none', function (): void {
    ['conversation' => $conversation] = conversationWithMessages($this, Chat::MESSAGE_WINDOW + 10);

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertDontSee(sprintf('message-%05d', 1))
        ->call('loadEarlier')
        ->assertSee(sprintf('message-%05d', 1))
        ->assertSee(sprintf('message-%05d', Chat::MESSAGE_WINDOW + 10))
        ->assertDontSee('Load earlier messages');
});

it('will not let the browser widen the window itself', function (): void {
    ['conversation' => $conversation] = conversationWithMessages($this, 5);

    expect(fn () => Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->set('messageWindow', 100_000))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('loads only the tool executions behind the loaded messages', function (): void {
    ['conversation' => $conversation] = conversationWithMessages($this, 200);

    // Executions belonging to old runs in this conversation, none of whose
    // tool messages are in the loaded window.
    for ($i = 0; $i < 30; $i++) {
        /** @var Run $run */
        $run = $this->makeRun([
            'agent_id' => $conversation->agent_id,
            'conversation_id' => $conversation->getKey(),
        ]);

        ToolExecution::query()->create([
            'run_id' => $run->getKey(),
            'tool_name' => 'counting_tool',
            'tool_version' => '1.0',
            'tool_call_id' => 'call_'.$i,
            'status' => ToolExecutionStatus::Succeeded->value,
            'risk_level' => 'low',
            'idempotency_key' => 'k'.$i,
            'attempt' => 1,
        ]);
    }

    $retrieved = 0;

    Event::listen('eloquent.retrieved: '.ToolExecution::class, function () use (&$retrieved): void {
        $retrieved++;
    });

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])->assertOk();

    expect($retrieved)->toBe(0);
});

it('builds context for a run in a 10,000-message conversation from a bounded window', function (): void {
    // The model-facing half of criterion 26. Pandora\Context is not changed
    // here, only measured: RecentMessagesProvider reads the newest
    // `pandora.context.recent_messages.limit` messages of the session.
    ['conversation' => $conversation, 'session' => $session] = conversationWithMessages($this, 10_000);

    /** @var Run $run */
    $run = $this->makeRun([
        'agent_id' => $conversation->agent_id,
        'conversation_id' => $conversation->getKey(),
        'session_id' => $session->getKey(),
    ]);

    $hydrated = 0;

    Event::listen('eloquent.retrieved: '.Message::class, function () use (&$hydrated): void {
        $hydrated++;
    });

    $limit = (int) config('pandora.context.recent_messages.limit', 40);
    $budget = 8000;

    $context = app(ContextBuilder::class)->build(new ContextRequest(
        run: $run,
        agent: $run->agent,
        session: $session,
        tokenBudget: $budget,
    ));

    $text = collect($context->messages)->map(fn ($m) => $m->content)->implode("\n");

    expect($hydrated)->toBeLessThanOrEqual($limit)
        ->and(count($context->messages))->toBeLessThanOrEqual($limit + 5)
        ->and($context->estimatedTokens)->toBeLessThanOrEqual($budget)
        ->and($text)->toContain('message-10000')
        ->and($text)->not->toContain('message-00001');
});
