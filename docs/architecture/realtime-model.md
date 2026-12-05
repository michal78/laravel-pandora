# Realtime Model

> Status: written in Phase 0; revised 2026-12-05 against the shipped code. The server half
> (events, channels, redaction, coalescing) is built. **The packaged control center polls by
> default and subscribes only when the host supplies an Echo client**: the package ships no
> JavaScript build, so live updates need `pandora.ui.vite` or `pandora.ui.head_view` to name the
> host's own Echo bundle, with broadcasting on. Sections 6 and 7 say what each mode does;
> ADR-0011's amendment records it.

## 1. Rule

> **Broadcasts are notifications. The database is the state.**

A client that has missed every broadcast since it connected must, on reload, reconstruct exactly the
correct state from the database alone. Every Livewire component is therefore written to render from
persisted state first; broadcasts only *invalidate* or *append*, they never carry state the database
does not already have.

This rule is what makes the system survive a Reverb restart, a laptop lid closing, a flaky mobile
connection and a deploy — none of which are exotic.

## 2. Channels

| Channel | Authorization |
|---|---|
| `private-{prefix}.tenant.{tenantId}` | actor belongs to tenant **and** has `pandora.access` |
| `private-{prefix}.user.{userId}` | actor id matches |
| `private-{prefix}.conversation.{conversationId}` | `pandora.access`, same tenant, **and** the actor created the conversation or is a participant |
| `private-{prefix}.run.{runId}` | `pandora.access`, same tenant, and the actor is the run's actor, may access its conversation, or has `pandora.runs.trace.view` |
| `private-{prefix}.approvals.{userId}` | actor id matches **and** has `pandora.approvals.resolve` |
| `private-{prefix}.system` | `pandora.settings.manage` |

Every callback re-resolves the tenant server-side. A channel name is never trusted to imply
authorization — the ID in the channel name is an input, not a claim. `{prefix}` is
`pandora.realtime.channel_prefix` (`pandora` by default; config only, no env variable). The channel
routes, the events and the packaged Livewire listeners all read it (§7).

## 3. Event DTOs

Immutable, versioned, redacted. Payload shape:

```json
{
  "event": "pandora.run.status_changed",
  "version": 1,
  "occurred_at": "2026-08-05T09:14:22.418Z",
  "correlation_id": "01J...",
  "data": { "run_id": "01J...", "state": "waiting_for_approval", "previous_state": "running" }
}
```

Versioning is explicit so a cached browser asset from a previous deploy degrades predictably rather
than throwing.

Four events ship, all extending `PandoraBroadcastEvent`:

| Event | Name | Channels | Payload (redacted) |
|---|---|---|---|
| `RunStatusChanged` | `pandora.run.status_changed` | run, conversation (if any), tenant (if any) | run id, state, previous state |
| `AssistantDeltaReceived` | `pandora.assistant.delta` | conversation | message id, delta text, sequence |
| `AssistantMessageCompleted` | `pandora.assistant.completed` | conversation | message id |
| `MessageCreated` | `pandora.message.created` | conversation | message id and role — no content |

The Phase 0 design also listed per-tool-call, approval, plan, completion and worker-health events.
None was built: tool cards and approvals are seen by polling, and run completion is a
`RunStatusChanged`. No event carries tool arguments or results at all.

## 4. Never broadcast

- Provider API keys or any credential, in any form.
- System prompts, unless the actor holds `pandora.prompts.view`.
- Raw tool arguments or results for tools above `low` risk — the sanitized projection only.
- Exception traces or internal messages in production; a safe message and an error code.
- Memory contents outside the actor's scope.
- Any field the redaction filter has not passed.

Redaction happens in the base class's `final broadcastWith()`, so no event can serialise a payload
that has not passed through it, and an architecture test asserts every broadcast DTO extends the
redacting base class.

Streamed text needs one more step, because key-based redaction does not touch it and a credential
can straddle two chunks so that neither half matches a pattern. `RunBroadcaster::delta()` holds
back the trailing word of the text (and a preceding `Bearer`) until later text shows it ended,
text-redacts what it releases, and flushes the held tail, redacted, before
`pandora.assistant.completed`. The tail is capped at 2048 characters (`MAX_HELD_CHARS`), so one
unbroken word cannot stall the stream; a delta is late by at most one word.
`AssistantDeltaReceived` also text-redacts its own delta, as a second line of defence for an event
dispatched some other way. Verified by `tests/Security/StreamedSecretRedactionTest.php`.

Only the broadcast is redacted. The persisted assistant message keeps the raw text, and the chat
re-renders it from the database after completion for whoever may read the conversation.

## 5. Delta coalescing

Broadcasting per token would produce thousands of Reverb messages per run. Deltas are buffered in the
streaming job and flushed on whichever comes first:

- 80 ms elapsed, or
- 256 characters accumulated, or
- a tool-call boundary / stream end.

The same buffer is flushed to the message row and handed to `RunBroadcaster`, so persisted state and
broadcast state advance together, the broadcast trailing by at most the held word of §4. Both thresholds are configurable; both defaults are chosen so that typing feels continuous
while message volume stays roughly two orders of magnitude below per-token.

Each delta carries a monotonic `sequence`, starting at 1 per message. A client detecting a gap does
not attempt repair — it refetches the message from the database. Simple, and correct by
construction. The packaged chat does exactly this (§7).

## 6. What the packaged UI does

1. A Livewire component mounts and renders from the database. Always. This alone is a correct UI.
2. **Polling (the default).** Unless live updates are on, the chat, runs and run-detail pages poll
   (`wire:poll`, every `pandora.realtime.poll_interval_ms`, 2.5 s by default) while a run is
   active, re-reading the database each time. No Echo listener is registered.
3. **Live updates** are on when `Pandora\UI\LiveUpdates::enabled()` is: broadcasting is on
   (`pandora.realtime.enabled`) **and** the host names its Echo client, as a Vite entry point
   (`pandora.ui.vite`, env `PANDORA_UI_VITE`, comma-separated; `pandora.ui.vite_build_directory`
   for a non-default build directory) or as a view rendered in the layout's `<head>`
   (`pandora.ui.head_view`, env `PANDORA_UI_HEAD_VIEW`). The layout then includes that client with
   `@vite` or `@include`. Unset, it emits nothing new and needs no Vite manifest. Set but missing
   its manifest, `@vite` throws, as it would on the host's own pages.
4. With live updates on, the chat and run-detail pages subscribe (§7), and their roots carry
   `data-pd-live-poll` instead of `wire:poll`. A timer in the layout polls those pages at the normal
   interval only while Echo is **not** connected (no client, a failed connection, a dropped socket);
   while connected it polls only as a safety net at 4x the interval, for an event that raced the
   subscription; and on every (re)connect it refreshes them once, because broadcasts sent while
   disconnected are gone. The connection check knows the pusher-protocol connector (Reverb, Pusher,
   Ably's compatibility mode) and socket.io; any other connector counts as disconnected, so its
   pages poll at the normal interval. The 4x factor is a constant in the layout script, not config.
5. The runs list polls in both modes. It has no listener: there is no per-list channel short of the
   tenant channel.

A broadcast never carries state into a component: it causes a re-read, or (for a delta) a
non-authoritative append that the completed event replaces with the database's text. A missed or
out-of-order delta needs no repair.

**Reverb is optional.** With `pandora.realtime.enabled = false` events are not broadcast at all and
every page polls. With it on but no Echo client named, events reach whatever the host subscribes
and the packaged pages still poll. With both, the packaged pages update at the ~80 ms the coalescing
in §5 is tuned for. They are equally correct in all three.

## 7. Livewire integration

- Listeners are built in `getListeners()` from `pandora.realtime.channel_prefix`, and only while
  live updates are on, so a page with no Echo client never asks Livewire to subscribe with one.
- `RunDetail` listens on the run channel for `.pandora.run.status_changed`.
- `Chat` subscribes through a child component, `ConversationListener`
  (`pandora.conversation-listener`), keyed by conversation id. Livewire registers Echo listeners
  only when a component mounts, and the chat switches conversation (or creates one on first send)
  without remounting, so a new conversation mounts a new listener on the right channel. The child
  listens for `.pandora.message.created`, `.pandora.assistant.completed` and
  `.pandora.run.status_changed`, and dispatches the Livewire event `pandora-conversation-updated` to
  `Chat`, which re-reads the database. Only those three events cause a re-render.
- **Deltas never reach the server.** An inline script in the chat view listens for
  `.pandora.assistant.delta` on the same channel and appends the text with `textContent`, never as
  HTML, to the bubble marked `data-pd-stream-message` / `data-pd-stream-text` (the message id). A
  Livewire `morph.updating` hook keeps the streamed text across re-renders until
  `assistant.completed`, after which the database's text wins. A gap in a message's sequence (a
  reload mid-stream, a dropped frame) drops the local copy and calls the chat's poll, throttled to
  the poll interval.
- A poll or a non-delta broadcast re-renders the whole component, not a child subtree. What keeps
  that cheap is bounded queries: the trace is paginated at 50 steps and the chat hydrates at most
  the newest 50 messages (`tests/Performance/LongTraceTest.php`, `LargeConversationTest.php`).
- There is no Alpine in the package beyond the one Livewire bundles, which is why a host Echo entry
  point must not start a second. The inline scripts (theme and sidebar toggles; with live updates,
  the fallback timer and the delta append) keep their state in `localStorage` or memory, never as a
  source of truth.
- No Markdown is rendered. Message content is escaped plain text; model output is untrusted content
  and is never injected as HTML.

## 8. Testing

- `Event::fake()` assertions for every state transition.
- Channel authorization tests: a user from tenant A is refused every tenant-B channel.
- Redaction tests: a run with a `critical` tool and a secret-bearing argument broadcasts nothing
  sensitive — asserted against the full serialised payload, not a field list.
- Streamed-secret tests: a credential split across two deltas never appears in any broadcast
  payload, whole or in part (`tests/Security/StreamedSecretRedactionTest.php`).
- Live-update seams: what the layout emits with and without a client, the listener names and their
  prefix, the poll attributes in each mode (`tests/UI/LiveUpdatesTest.php`).
- Rule §1 is held by construction rather than by a reconnection test: no component reads state
  from a broadcast payload, so there is nothing a dropped broadcast could leave wrong.
- **Not tested by the suite:** a browser on a real Reverb connection, and the inline scripts (delta
  append, gap refresh, fallback timer, reconnect refresh). No CI leg runs Reverb and the suite has no
  JavaScript runner. The manual checklist is in `docs/development/phase-9-walkthrough.md`.
