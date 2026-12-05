# ADR-0011: Blade + Livewire + Reverb; no SPA

- **Status:** accepted
- **Date:** 2026-08-05

## Context
The control center is a genuinely realtime, stateful interface — streaming text, live tool cards,
approval prompts. Comparable products ship React SPAs. The project brief requires no SPA.

## Decision
Blade for layout and views, Livewire for interactive components, Reverb for realtime, Alpine sparingly
for local non-authoritative concerns (scroll pinning, composer state, collapse toggles). Server-side
Markdown rendering with sanitisation. No React, Vue, Inertia or separate JS build for package UI.

## Alternatives considered
- React/Inertia SPA. Rejected by the brief, and it would force a JS toolchain on every host app.
- Blade + htmx. Rejected: Livewire is the idiomatic Laravel answer and integrates with Echo directly.
- Server-rendered with polling only. Rejected as the *default*, but retained as the fallback when
  Reverb is disabled — which makes the package installable without broadcasting infrastructure.

## Consequences
- No JS build step for host applications; assets publish as compiled CSS.
- Streaming components must be carefully scoped so a delta re-renders one small subtree.
- Alpine state is never a source of truth, which is stated as a rule so it stays true.

## Amendment — 2026-12-05 (v1 readiness): the packaged UI polls

Blade, Livewire and no SPA shipped exactly as decided: there is no React, Vue, Inertia or JS build,
and assets publish as compiled CSS. The realtime half did not ship in the packaged UI, and several
consequences describe intent rather than code.

- **Polling is the only mode the packaged control center runs in** — the option this ADR rejected
  as the default. The layout loads Livewire's scripts and no Echo client, so the `#[On('echo-private:…')]`
  listeners on `Chat` and `RunDetail` never fire unless the host application adds Echo to the page
  itself. The chat, runs and run-detail pages poll (`wire:poll`, every
  `pandora.realtime.poll_interval_ms`, 2.5 s by default) whether or not `pandora.realtime.enabled`
  is on. Pandora still broadcasts every event server-side (ADR-0003), through
  `PandoraBroadcastEvent`, with redaction in its `broadcastWith()`, and the channel authorization
  in `routes/channels.php` is enforced — so a host that subscribes gets correct, authorized events.
- **Those listeners hardcode the `pandora.` channel prefix.** The server side honours
  `pandora.realtime.channel_prefix` (events and channel routes both read it), but the Livewire
  attributes do not, so a host that changes the prefix *and* wires Echo will find the packaged
  pages listening on the wrong channels. Leave the prefix at its default if you wire Echo.
- **No Markdown is rendered.** Message content is rendered as escaped plain text
  (`{{ $message->content }}`); model output is never injected as HTML. Server-side Markdown with
  sanitisation was not built, which is the safe side of that trade.
- **No Alpine.** The package ships no Alpine components. The only script beyond Livewire's is a
  small inline script for the theme and sidebar toggles, whose state lives in `localStorage` and is
  never a source of truth — so the rule stated in the last consequence holds.
- **A poll re-renders the whole component, not one subtree.** Each poll or broadcast re-reads the
  database and re-renders the Livewire component. What keeps that affordable is bounded queries,
  not scoped rendering: the run trace is paginated at 50 steps and the chat hydrates at most the
  newest 50 messages per page (`tests/Performance/LongTraceTest.php`,
  `tests/Performance/LargeConversationTest.php`), so query count does not grow with history.

Wiring Echo into the packaged layout — and reading the channel prefix in the listeners — is the
work that would make the original realtime decision true; until then, this amendment is what the UI
does.
