<?php

declare(strict_types=1);

namespace Pandora\UI\Livewire;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Pandora\Agents\Agent;
use Pandora\Agents\AgentRegistry;
use Pandora\Agents\AgentRunner;
use Pandora\Approvals\Approval;
use Pandora\Approvals\ApprovalManager;
use Pandora\Conversations\Conversation;
use Pandora\Conversations\ConversationManager;
use Pandora\Core\Actor\ActorContext;
use Pandora\Core\Actor\ActorManager;
use Pandora\Exceptions\ApprovalNotPending;
use Pandora\Exceptions\AuthorizationDenied;
use Pandora\Messages\Message;
use Pandora\Pandora;
use Pandora\Runs\Enums\RunState;
use Pandora\Runs\Enums\TriggerType;
use Pandora\Runs\Run;
use Pandora\Runs\RunCanceller;
use Pandora\Tools\ToolExecution;
use Pandora\UI\LiveUpdates;
use Pandora\UI\PandoraGate;

/**
 * The chat surface.
 *
 * Renders entirely from the DATABASE on every request. Broadcasts only tell it
 * that something changed; they never carry state it could not otherwise
 * reconstruct. That is what makes a mid-stream reload -- or a completely
 * missed broadcast, or Reverb being switched off -- produce correct output.
 * See docs/architecture/realtime-model.md.
 */
final class Chat extends Component
{
    #[Url(as: 'c', except: '')]
    public string $conversationId = '';

    public string $agentSlug = '';

    /** Set when an approval could not be resolved, and shown in the thread. */
    public ?string $approvalError = null;

    public string $composer = '';

    /** Set when a run is in flight, so the view can poll as a safety net. */
    public bool $awaitingRun = false;

    /**
     * How many of the newest messages the thread renders.
     *
     * The page re-renders on every poll and every broadcast, so loading the
     * whole conversation each time made a long one slower with every message
     * (Phase 9, criterion 26). It loads the newest window and offers "Load
     * earlier"; locked, because a browser that could set it could ask for
     * the whole conversation in one request again.
     */
    #[Locked]
    public int $messageWindow = self::MESSAGE_WINDOW;

    public const MESSAGE_WINDOW = 50;

    /** The furthest "Load earlier" may widen the window. */
    public const MAX_MESSAGE_WINDOW = 1000;

    /** Memoised for one request: render reads the conversation many times. */
    private ?Conversation $memoConversation = null;

    private ?string $memoConversationId = null;

    /** @var Collection<int, Message>|null */
    private ?Collection $memoMessages = null;

    private bool $memoHasEarlier = false;

    public function mount(?string $conversation = null): void
    {
        PandoraGate::authorize('access');
        PandoraGate::authorize('chat');

        if ($conversation !== null) {
            $this->conversationId = $conversation;
        }

        // A conversation is bound to one agent when it is started, and the
        // picker must show THAT agent rather than whichever sorts first.
        // Seeding from `$agents->first()` here meant opening -- or merely
        // reloading -- an existing conversation silently repointed it at the
        // alphabetically first agent, and every later message ran with that
        // agent's instructions, tools, model, autonomy and budgets while
        // `conversations.agent_id` went on naming the original.
        $bound = $this->conversation()?->agent;

        if ($bound !== null) {
            $this->agentSlug = (string) $bound->slug;
        }

        $agents = $this->availableAgents();

        if ($this->agentSlug === '' && $agents->isNotEmpty()) {
            $this->agentSlug = (string) $agents->first()?->slug;
        }

        $this->refreshAwaiting();
    }

    // ------------------------------------------------------------------ data

    /**
     * @return Collection<int, Agent>
     */
    public function availableAgents(): Collection
    {
        if (! PandoraGate::allows('chat')) {
            return collect();
        }

        return app(AgentRegistry::class)
            ->enabled()
            ->filter(fn (Agent $agent): bool => $this->mayChatWith($agent))
            ->values();
    }

    /**
     * The per-agent ability, `pandora.chat.agent.{slug}`, enforced when the
     * host defines it.
     *
     * It is documented as a registered gate but was never registered: the
     * abilities config cannot list one key per agent, so an undefined gate is
     * the normal state. Enforcing it unconditionally would therefore refuse
     * every agent on every installation, which is why the check used to read
     * `allows(...) || true` -- an expression that consulted the gate and threw
     * the answer away, so a host that DID define it to narrow access was
     * silently ignored. Now: undefined means no per-agent restriction, as it
     * always effectively did; defined means it decides.
     */
    private function mayChatWith(Agent $agent): bool
    {
        $ability = PandoraGate::ability('chat.agent.'.$agent->slug);

        return ! Gate::has($ability) || Gate::allows($ability);
    }

    /**
     * @return Collection<int, Conversation>
     */
    public function conversations(): Collection
    {
        $actor = $this->actor();

        if ($actor === null) {
            return collect();
        }

        return Conversation::query()
            ->active()
            ->where('created_by_type', $actor->type)
            ->where('created_by_id', $actor->id)
            ->orderByDesc('pinned')
            ->orderByDesc('last_activity_at')
            ->limit(50)
            ->get();
    }

    public function conversation(): ?Conversation
    {
        if ($this->conversationId === '') {
            return null;
        }

        // Keyed by id, because an action in the same request can switch
        // conversations (select, start, send) and the memo must follow.
        if ($this->memoConversationId === $this->conversationId) {
            return $this->memoConversation;
        }

        /** @var Conversation|null $conversation */
        $conversation = Conversation::query()->find($this->conversationId);

        // The tenant global scope already prevents cross-tenant access; this
        // additionally prevents reading another user's conversation.
        $this->memoConversation = $conversation !== null && $this->canView($conversation) ? $conversation : null;
        $this->memoConversationId = $this->conversationId;
        $this->memoMessages = null;

        return $this->memoConversation;
    }

    /**
     * The newest `$messageWindow` visible messages, oldest first.
     *
     * One more than the window is fetched so the page knows whether there is
     * anything earlier without a separate count.
     *
     * @return Collection<int, Message>
     */
    public function messages(): Collection
    {
        $conversation = $this->conversation();

        if ($conversation === null) {
            return collect();
        }

        if ($this->memoMessages !== null) {
            return $this->memoMessages;
        }

        $window = max(1, min($this->messageWindow, self::MAX_MESSAGE_WINDOW));

        $newest = $conversation->messages()
            ->visible()
            ->reorder('sequence', 'desc')
            ->limit($window + 1)
            ->get();

        $this->memoHasEarlier = $newest->count() > $window;

        /** @var Collection<int, Message> $messages */
        $messages = $newest->take($window)->reverse()->values();

        return $this->memoMessages = $messages;
    }

    /**
     * Whether the conversation holds messages older than the loaded window.
     */
    public function hasEarlierMessages(): bool
    {
        $this->messages();

        return $this->memoHasEarlier;
    }

    public function loadEarlier(): void
    {
        $this->messageWindow = min($this->messageWindow + self::MESSAGE_WINDOW, self::MAX_MESSAGE_WINDOW);
        $this->memoMessages = null;
    }

    /**
     * The tool executions behind the LOADED tool messages, keyed by
     * `run_id|tool_call_id` so a card can find its own.
     *
     * Keyed by run as well as call id because a provider's call ids are only
     * unique within a response -- two runs can both have a `call_1` -- and
     * restricted to the loaded messages so a long conversation does not load
     * every execution it ever had. A retried call has several rows; the card
     * shows the latest attempt.
     *
     * @return Collection<string, ToolExecution>
     */
    public function toolExecutions(): Collection
    {
        $toolMessages = $this->messages()
            ->filter(static fn (Message $message): bool => $message->run_id !== null && $message->tool_call_id !== null);

        if ($toolMessages->isEmpty()) {
            return collect();
        }

        /** @var Collection<string, ToolExecution> $executions */
        $executions = ToolExecution::query()
            ->whereIn('run_id', $toolMessages->pluck('run_id')->unique()->values()->all())
            ->whereIn('tool_call_id', $toolMessages->pluck('tool_call_id')->unique()->values()->all())
            ->orderBy('attempt')
            ->get()
            // Later attempts overwrite earlier ones under the same key.
            ->keyBy(static fn (ToolExecution $execution): string => self::executionKey($execution->run_id, $execution->tool_call_id));

        return $executions;
    }

    public static function executionKey(?string $runId, ?string $toolCallId): string
    {
        return $runId.'|'.$toolCallId;
    }

    /**
     * Decisions this conversation is waiting on.
     *
     * @return Collection<int, Approval>
     */
    public function pendingApprovals(): Collection
    {
        $conversation = $this->conversation();

        if ($conversation === null) {
            return collect();
        }

        return Approval::query()
            ->whereIn('run_id', $conversation->runs()->select('id'))
            ->pending()
            ->orderBy('created_at')
            ->get();
    }

    public function activeRun(): ?Run
    {
        $conversation = $this->conversation();

        if ($conversation === null) {
            return null;
        }

        /** @var Run|null $run */
        $run = $conversation->runs()->active()->latest('created_at')->first();

        return $run;
    }

    // --------------------------------------------------------------- actions

    public function send(): void
    {
        PandoraGate::authorize('chat');

        $input = trim($this->composer);

        if ($input === '') {
            return;
        }

        $agent = $this->resolveAgent();

        if ($agent === null) {
            $this->addError('composer', 'No agent is available to respond.');

            return;
        }

        // Checked for the conversation's bound agent too: a host that narrows
        // who may talk to an agent means existing conversations as well.
        if (! $this->mayChatWith($agent)) {
            $this->addError('composer', 'You are not permitted to chat with this agent.');

            return;
        }

        // A run that asked something is owed an answer, not a competitor. Left
        // to start a fresh run, the parked one is never resumed and so never
        // reaches a terminal state -- it stays the conversation's active run,
        // and the header goes on reporting "Waiting for you" over the top of a
        // conversation that has since moved on.
        $waiting = $this->activeRun();

        if ($waiting !== null && $waiting->state === RunState::WaitingForUser) {
            $this->composer = '';

            app(Pandora::class)->reply($waiting, $input);

            $this->awaitingRun = true;

            return;
        }

        $conversation = $this->conversation();

        if ($conversation === null) {
            $conversation = app(ConversationManager::class)
                ->start($agent, $this->actor());

            $this->conversationId = (string) $conversation->getKey();
        }

        $this->composer = '';

        app(AgentRunner::class)
            ->agent($agent)
            ->forActor($this->actor())
            ->inConversation($conversation)
            ->triggeredBy(TriggerType::UserMessage)
            ->stream()
            ->dispatch($input);

        $this->awaitingRun = true;
    }

    public function startNewConversation(): void
    {
        $this->messageWindow = self::MESSAGE_WINDOW;
        $this->conversationId = '';
        $this->composer = '';
        $this->awaitingRun = false;
    }

    public function selectConversation(string $conversationId): void
    {
        $this->messageWindow = self::MESSAGE_WINDOW;
        $this->conversationId = $conversationId;
        $this->refreshAwaiting();
    }

    public function cancelRun(string $runId): void
    {
        /** @var Run|null $run */
        $run = Run::query()->find($runId);

        if ($run === null || ! $this->canCancel($run)) {
            return;
        }

        app(RunCanceller::class)->cancel($run, 'Cancelled from the control center.');

        $this->refreshAwaiting();
    }

    // ------------------------------------------------------------ realtime

    /**
     * A broadcast that changes what the thread shows -- a message created or
     * completed, a run changing state -- re-renders it from the database.
     *
     * Subscribed by ConversationListener, a child keyed by conversation, not
     * here: Livewire only registers Echo listeners when a component mounts,
     * and this one changes conversation without remounting. Streamed deltas
     * never come here at all -- the browser appends them to the bubble (see
     * the chat view), so a streaming answer costs no request per delta.
     */
    #[On('pandora-conversation-updated')]
    public function onRealtimeUpdate(): void
    {
        $this->refreshAwaiting();
    }

    /**
     * The polling safety net: also correct when Reverb is disabled entirely.
     */
    public function poll(): void
    {
        $this->refreshAwaiting();
    }

    private function refreshAwaiting(): void
    {
        $run = $this->activeRun();

        $this->awaitingRun = $run !== null
            && $run->state !== RunState::Pending
            && ! $run->state->isTerminal();
    }

    // ------------------------------------------------------------- internals

    private function resolveAgent(): ?Agent
    {
        // The conversation's own agent wins, and is not negotiable. The picker
        // is rendered as a fact once a conversation exists, but `agentSlug` is
        // a public Livewire property and therefore writable by whoever holds
        // the browser: a disabled attribute is a courtesy to the operator, not
        // a control. Deciding here rather than trusting the round trip is what
        // stops a crafted request swapping in an agent with different tools,
        // autonomy and budgets halfway through someone else's conversation.
        $bound = $this->conversation()?->agent;

        if ($bound !== null) {
            return $bound;
        }

        if ($this->agentSlug === '') {
            return $this->availableAgents()->first();
        }

        // Chosen from the agents this person may chat with, not from the
        // registry at large: `agentSlug` is writable from the browser, and a
        // forged slug must not reach a disabled agent or one the per-agent
        // gate refuses.
        $available = $this->availableAgents();

        return $available->first(fn (Agent $agent): bool => $agent->slug === $this->agentSlug)
            ?? $available->first();
    }

    private function actor(): ?ActorContext
    {
        $user = auth()->user();

        return $user instanceof Authorizable ? ActorContext::forUser($user) : null;
    }

    private function canView(Conversation $conversation): bool
    {
        $actor = $this->actor();

        if ($actor === null) {
            return false;
        }

        return ($conversation->created_by_type === $actor->type
                && $conversation->created_by_id === $actor->id)
            || $conversation->participants()
                ->where('participant_type', $actor->type)
                ->where('participant_id', $actor->id)
                ->exists();
    }

    private function canCancel(Run $run): bool
    {
        $actor = $this->actor();

        return $actor !== null
            && $run->actor_type === $actor->type
            && $run->actor_id === $actor->id;
    }

    /**
     * Approve or deny from the thread itself.
     *
     * The manager authorizes again and consumes the approval transactionally;
     * this component is a convenience, never the boundary.
     */
    public function approve(string $approvalId): void
    {
        $this->resolveApproval($approvalId, approved: true);
    }

    public function denyApproval(string $approvalId): void
    {
        $this->resolveApproval($approvalId, approved: false);
    }

    private function resolveApproval(string $approvalId, bool $approved): void
    {
        $manager = app(ApprovalManager::class);
        $actor = app(ActorManager::class)->current();

        try {
            $approved
                ? $manager->approve($approvalId, $actor)
                : $manager->deny($approvalId, $actor);
        } catch (ApprovalNotPending|AuthorizationDenied $e) {
            // Someone else decided first, or this person may not. Both are
            // ordinary outcomes in a shared inbox, not error pages.
            $this->approvalError = $e->userMessage();
        }
    }

    /**
     * What this person may do with each pending approval, keyed by id:
     * `resolve` (approve or deny, holding `approvals.resolve`), `confirm`
     * (confirm or decline their own confirmation), or null.
     *
     * Decided by ApprovalManager's own rule, so the card a requester sees
     * matches what the manager will accept -- this used to check only the
     * ability, and hid a requester's own confirmation from them. Which buttons
     * are drawn is not the boundary: `approve()` goes back through the
     * manager, under its lock, whatever the browser sent.
     *
     * @param Collection<int, Approval> $approvals
     * @return array<string, 'resolve'|'confirm'|null>
     */
    private function approvalActions(Collection $approvals): array
    {
        $manager = app(ApprovalManager::class);
        $actor = app(ActorManager::class)->current();
        $actions = [];

        foreach ($approvals as $approval) {
            $actions[(string) $approval->getKey()] = match (true) {
                $manager->mayResolveOnlyAsRequester($approval, $actor) => 'confirm',
                $manager->mayResolve($approval, $actor) => 'resolve',
                default => null,
            };
        }

        return $actions;
    }

    public function render(): View
    {
        $conversation = $this->conversation();
        $pending = $this->pendingApprovals();

        return view('pandora::livewire.chat', [
            'agents' => $this->availableAgents(),
            'conversationList' => $this->conversations(),
            'conversation' => $conversation,
            'messages' => $this->messages(),
            'hasEarlierMessages' => $this->hasEarlierMessages(),
            'toolExecutions' => $this->toolExecutions(),
            'pendingApprovals' => $pending,
            'approvalActions' => $this->approvalActions($pending),
            'canViewToolIo' => PandoraGate::allows('tools.io.view'),
            'run' => $this->activeRun(),
            'pollIntervalMs' => LiveUpdates::pollIntervalMs(),
            'realtimeEnabled' => LiveUpdates::broadcasting(),
            'liveUpdates' => LiveUpdates::enabled(),
            'conversationChannel' => $conversation === null
                ? ''
                : LiveUpdates::channel('conversation', (string) $conversation->getKey()),
        ])->layout('pandora::layouts.app', ['title' => $conversation?->title ?? 'Chat']);
    }
}
