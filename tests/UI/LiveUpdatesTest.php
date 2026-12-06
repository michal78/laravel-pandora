<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Vite;
use Livewire\Livewire;
use Pandora\Agents\AgentRegistry;
use Pandora\Messages\Enums\StreamingState;
use Pandora\Messages\Message;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Run;
use Pandora\Tests\Fixtures\EchoAgent;
use Pandora\Tests\Support\MakesRuns;
use Pandora\UI\LiveUpdates;
use Pandora\UI\Livewire\Chat;
use Pandora\UI\Livewire\ConversationListener;
use Pandora\UI\Livewire\RunDetail;

uses(MakesRuns::class);

/**
 * The control center updates live only when broadcasting is on AND the host
 * names an Echo client (`ui.vite` / `ui.head_view`). A websocket cannot be
 * opened from here, so these assert the seams the browser depends on: what the
 * layout loads, which channels Livewire is told to subscribe to, what the chat
 * view gives its delta script to work with, and when wire:poll is rendered.
 * What happens in a real browser against Reverb is a manual check.
 */
beforeEach(function (): void {
    app(AgentRegistry::class)->define(EchoAgent::class)->syncAll(force: true);
    $this->user = $this->actingAsUser();

    config()->set('pandora.realtime.enabled', true);
    config()->set('pandora.ui.vite', null);
    config()->set('pandora.ui.head_view', null);

    $this->hotFile = tempnam(sys_get_temp_dir(), 'pandora-vite-hot-');
    file_put_contents($this->hotFile, 'http://vite.test:5173');

    $this->goLive = function (string $entry = 'resources/js/echo.js'): void {
        config()->set('pandora.ui.vite', $entry);
        Vite::useHotFile($this->hotFile);
    };

    $this->conversationWithRun = function (RunState $state = RunState::Running): array {
        $echo = app(AgentRegistry::class)->get('echo');
        $conversation = $this->makeConversation($echo, [
            'created_by_type' => $this->user::class,
            'created_by_id' => (string) $this->user->getKey(),
        ]);
        $session = $this->makeSession($echo);
        $run = $this->makeRun([
            'agent_id' => $echo->getKey(),
            'conversation_id' => $conversation->getKey(),
            'session_id' => $session->getKey(),
            'state' => $state->value,
            'created_by_type' => $this->user::class,
            'created_by_id' => (string) $this->user->getKey(),
        ]);

        return [$conversation, $session, $run];
    };
});

afterEach(function (): void {
    @unlink($this->hotFile);
});

// ------------------------------------------------------------------ layout

it('loads no Echo client and needs no Vite manifest when nothing is configured', function (): void {
    $this->get('/pandora')
        ->assertOk()
        ->assertDontSee('type="module"', false)
        ->assertDontSee('@vite/client', false)
        ->assertDontSee('data-pd-live-fallback', false);
});

it('includes the configured Vite entry point and the polling fallback', function (): void {
    ($this->goLive)();

    $this->get('/pandora')
        ->assertOk()
        ->assertSee('http://vite.test:5173/@vite/client', false)
        ->assertSee('http://vite.test:5173/resources/js/echo.js', false)
        ->assertSee('data-pd-live-fallback', false);
});

it('accepts several comma-separated entry points', function (): void {
    ($this->goLive)('resources/js/echo.js, resources/js/extra.js');

    expect(LiveUpdates::viteEntryPoints())->toBe(['resources/js/echo.js', 'resources/js/extra.js']);

    $this->get('/pandora')
        ->assertSee('http://vite.test:5173/resources/js/extra.js', false);
});

it('loads nothing when broadcasting is off, even with an entry point configured', function (): void {
    ($this->goLive)();
    config()->set('pandora.realtime.enabled', 'off');

    expect(LiveUpdates::enabled())->toBeFalse();

    $this->get('/pandora')
        ->assertOk()
        ->assertDontSee('@vite/client', false)
        ->assertDontSee('data-pd-live-fallback', false);
});

it('renders a configured head view for hosts not on Vite', function (): void {
    app('view')->addNamespace('pandora-fixtures', dirname(__DIR__).'/Fixtures/views');
    config()->set('pandora.ui.head_view', 'pandora-fixtures::echo-head');

    $this->get('/pandora')
        ->assertOk()
        ->assertSee('data-fixture-echo-head', false)
        ->assertSee('data-pd-live-fallback', false)
        ->assertDontSee('@vite/client', false);
});

// --------------------------------------------------------------- listeners

it('subscribes the run page on the configured channel prefix', function (): void {
    ($this->goLive)();
    config()->set('pandora.realtime.channel_prefix', 'acme-agents');

    [, , $run] = ($this->conversationWithRun)();

    $listeners = Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->effects['listeners'] ?? [];

    expect($listeners)->toBe([
        'echo-private:acme-agents.run.'.$run->getKey().',.pandora.run.status_changed',
    ]);
});

it('subscribes the chat on the configured prefix, for every event but deltas', function (): void {
    ($this->goLive)();
    config()->set('pandora.realtime.channel_prefix', 'acme-agents');

    $listeners = Livewire::test(ConversationListener::class, ['conversationId' => '01CONV'])->effects['listeners'] ?? [];

    expect($listeners)->toBe([
        'echo-private:acme-agents.conversation.01CONV,.pandora.message.created',
        'echo-private:acme-agents.conversation.01CONV,.pandora.assistant.completed',
        'echo-private:acme-agents.conversation.01CONV,.pandora.run.status_changed',
    ]);
});

it('never routes a streamed delta to a server round trip', function (): void {
    ($this->goLive)();

    [$conversation] = ($this->conversationWithRun)();

    // Chat itself registers no Echo listeners at all, and the child that
    // does subscribes to everything except the delta.
    $chat = Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()]);
    $child = Livewire::test(ConversationListener::class, ['conversationId' => (string) $conversation->getKey()]);

    $all = array_merge($chat->effects['listeners'] ?? [], $child->effects['listeners'] ?? []);

    expect($all)->not->toBeEmpty()
        ->and(collect($all)->filter(fn (string $l): bool => str_contains($l, 'assistant.delta'))->all())->toBe([]);
});

it('asks Livewire for no Echo subscriptions when live updates are off', function (): void {
    [, , $run] = ($this->conversationWithRun)();

    expect(Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])->effects['listeners'] ?? [])->toBe([])
        ->and(Livewire::test(ConversationListener::class, ['conversationId' => '01CONV'])->effects['listeners'] ?? [])->toBe([]);
});

it('relays a conversation broadcast to the chat, which re-reads the database', function (): void {
    Livewire::test(ConversationListener::class, ['conversationId' => '01CONV'])
        ->call('relay')
        ->assertDispatchedTo(Chat::class, 'pandora-conversation-updated');

    [$conversation, , $run] = ($this->conversationWithRun)();

    $chat = Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertSet('awaitingRun', true);

    // The run finishes behind the component's back, as a worker would.
    Run::query()->whereKey($run->getKey())->update(['state' => RunState::Completed->value]);

    $chat->dispatch('pandora-conversation-updated')
        ->assertSet('awaitingRun', false);
});

it('refuses the conversation listener to someone who may not chat', function (): void {
    Gate::define('pandora.chat', static fn (): bool => false);

    Livewire::test(ConversationListener::class, ['conversationId' => '01CONV'])->assertForbidden();
});

// ---------------------------------------------------------------- chat view

it('renders the listener, the channel and the delta script on a live chat page', function (): void {
    ($this->goLive)();
    config()->set('pandora.realtime.channel_prefix', 'acme-agents');

    [$conversation] = ($this->conversationWithRun)();
    $id = (string) $conversation->getKey();

    $this->get('/pandora/chat?c='.$id)
        ->assertOk()
        ->assertSee('data-pd-conversation-channel="acme-agents.conversation.'.$id.'"', false)
        ->assertSee('data-pd-conversation-listener', false)
        ->assertSee('data-pd-chat-stream', false)
        ->assertSee('textContent', false)
        ->assertDontSee('innerHTML', false);
});

it('renders a hidden, addressable bubble for a streaming answer that is still empty', function (): void {
    ($this->goLive)();

    [$conversation, $session, $run] = ($this->conversationWithRun)();

    $message = Message::query()->create([
        'conversation_id' => $conversation->getKey(),
        'session_id' => $session->getKey(),
        'run_id' => $run->getKey(),
        'role' => 'assistant',
        'type' => 'text',
        'content' => '',
        'sequence' => 1,
        'streaming_state' => StreamingState::Streaming->value,
    ]);
    $id = (string) $message->getKey();

    $html = Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])->html();

    expect($html)->toMatch('/<div[^>]*data-pd-stream-message="'.$id.'"[^>]*\\shidden[^>]*>/')
        ->and($html)->toContain('data-pd-stream-text="'.$id.'"');
});

it('escapes a streaming answer rendered from the database', function (): void {
    ($this->goLive)();

    [$conversation, $session, $run] = ($this->conversationWithRun)();

    Message::query()->create([
        'conversation_id' => $conversation->getKey(),
        'session_id' => $session->getKey(),
        'run_id' => $run->getKey(),
        'role' => 'assistant',
        'type' => 'text',
        'content' => '<img src=x onerror=alert(1)>',
        'sequence' => 1,
        'streaming_state' => StreamingState::Streaming->value,
    ]);

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertDontSeeHtml('<img src=x')
        ->assertSeeHtml('&lt;img src=x');
});

// ------------------------------------------------------------------ polling

it('polls with wire:poll while a run is in flight when live updates are off', function (): void {
    [$conversation, , $run] = ($this->conversationWithRun)();

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertSeeHtml('wire:poll')
        ->assertDontSeeHtml('data-pd-live-poll')
        ->assertDontSeeHtml('data-pd-chat-stream');

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertSeeHtml('wire:poll')
        ->assertDontSeeHtml('data-pd-live-poll');
});

it('hands polling to the connection-aware fallback when live updates are on', function (): void {
    ($this->goLive)();

    [$conversation, , $run] = ($this->conversationWithRun)();

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('data-pd-live-poll="2500"');

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertDontSeeHtml('wire:poll')
        ->assertSeeHtml('data-pd-live-poll="2500"');
});

it('stops polling either way once the run is terminal', function (bool $live): void {
    if ($live) {
        ($this->goLive)();
    }

    [$conversation, , $run] = ($this->conversationWithRun)(RunState::Completed);

    Livewire::test(Chat::class, ['conversation' => (string) $conversation->getKey()])
        ->assertDontSeeHtml('wire:poll')
        ->assertDontSeeHtml('data-pd-live-poll');

    Livewire::test(RunDetail::class, ['run' => (string) $run->getKey()])
        ->assertDontSeeHtml('wire:poll')
        ->assertDontSeeHtml('data-pd-live-poll');
})->with(['polling' => false, 'live' => true]);
