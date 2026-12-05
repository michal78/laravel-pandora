<?php

declare(strict_types=1);

namespace Pandora\UI\Livewire;

use Livewire\Attributes\Locked;
use Livewire\Component;
use Pandora\UI\LiveUpdates;
use Pandora\UI\PandoraGate;

/**
 * Subscribes the chat to one conversation's broadcasts.
 *
 * A separate component because Livewire registers Echo listeners only when a
 * component MOUNTS. Chat switches conversation (and creates one on first send)
 * without remounting, so listeners on Chat itself stayed on whichever
 * conversation the page was loaded with. The chat view keys this child by
 * conversation id: a new conversation mounts a new listener -- subscribed to
 * the right channel -- and Livewire's cleanup stops listening on the old one.
 *
 * It holds no state and grants nothing: the channel itself is authorized
 * server-side on subscribe (routes/channels.php), and all it does with an
 * event is ask Chat to re-read the database.
 */
final class ConversationListener extends Component
{
    /**
     * The broadcasts that change what the thread shows. Deltas are absent on
     * purpose: the browser appends those itself, and a server round trip per
     * delta is what this split exists to avoid.
     */
    public const EVENTS = [
        '.pandora.message.created',
        '.pandora.assistant.completed',
        '.pandora.run.status_changed',
    ];

    #[Locked]
    public string $conversationId = '';

    public function mount(string $conversationId = ''): void
    {
        // The same gates as the chat that embeds it. Nothing here is
        // sensitive, but a component reachable without the page's abilities
        // is the pattern ControlCenterGatingTest exists to forbid.
        PandoraGate::authorize('access');
        PandoraGate::authorize('chat');

        $this->conversationId = $conversationId;
    }

    /**
     * @return array<string, string>
     */
    protected function getListeners(): array
    {
        if ($this->conversationId === '' || ! LiveUpdates::enabled()) {
            return [];
        }

        $channel = LiveUpdates::channel('conversation', $this->conversationId);

        $listeners = [];

        foreach (self::EVENTS as $event) {
            $listeners['echo-private:'.$channel.','.$event] = 'relay';
        }

        return $listeners;
    }

    public function relay(): void
    {
        $this->skipRender();

        $this->dispatch('pandora-conversation-updated')->to(Chat::class);
    }

    public function render(): string
    {
        return '<span hidden data-pd-conversation-listener></span>';
    }
}
