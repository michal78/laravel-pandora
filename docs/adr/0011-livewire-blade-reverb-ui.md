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

## Amendment — 2026-12-05 (v1 readiness): the packaged UI polls unless the host supplies Echo

Blade, Livewire and no SPA shipped exactly as decided: there is no React, Vue, Inertia or JS build,
and assets publish as compiled CSS. The realtime half ships, but only when the host opts in, and
several consequences describe intent rather than code.

- **Polling is the default mode of the packaged control center** — the option this ADR rejected
  as the default. The package still ships no JavaScript build, so it cannot bring its own Echo
  client. Out of the box the layout loads Livewire's scripts and nothing else. The chat, runs and
  run-detail pages poll (`wire:poll`, every `pandora.realtime.poll_interval_ms`, 2.5 s by default),
  and no Echo listener is registered.
- **Live updates reuse the host's own Echo bundle.** When broadcasting is on
  (`pandora.realtime.enabled`) *and* the host names its Echo client, either as a Vite entry point
  (`pandora.ui.vite`, env `PANDORA_UI_VITE`, e.g. `resources/js/echo.js` from
  `php artisan install:broadcasting`) or as a view rendered in the layout's `<head>`
  (`pandora.ui.head_view`), the layout includes that client. `Pandora\UI\LiveUpdates::enabled()` is
  the single check. The chat and run-detail pages then subscribe, and their polling becomes a
  fallback: a layout timer polls only while Echo is not connected, as a safety net at 4x the
  interval while it is, and once on every (re)connect. The runs list still polls in both modes.
  This is a note on how the original decision is met, not a superseding decision: "no JS build
  step for host applications" still holds, because the bundle is one the host already builds.
- **The package's only JavaScript is inline and non-authoritative.** Besides the theme and sidebar
  toggles, with live updates on there is a fallback-poll timer in the layout and a chat script that
  appends streamed deltas to the open bubble with `textContent`, never as HTML. Neither is a source
  of truth: the completed event re-renders the final message from the database, and a gap in a
  delta sequence re-reads the database instead of repairing.
- **Listeners follow `pandora.realtime.channel_prefix`.** They are built in `getListeners()` from
  the configured prefix (on `RunDetail`, and on `ConversationListener`, a child of `Chat` keyed by
  conversation, because Livewire registers Echo listeners only at mount and the chat changes
  conversation without remounting). Before this release they were hardcoded `#[On]` attributes.
- **No Markdown is rendered.** Message content is rendered as escaped plain text
  (`{{ $message->content }}`); model output is never injected as HTML. Server-side Markdown with
  sanitisation was not built, which is the safe side of that trade.
- **No Alpine.** The package ships no Alpine components; Livewire's bundled Alpine is the only one
  on the page, which is why a host Echo entry must not start a second. The inline scripts above keep
  their state in `localStorage` or in memory and are never a source of truth — so the rule stated in
  the last consequence holds.
- **A poll re-renders the whole component, not one subtree.** Each poll, or each broadcast other
  than a delta, re-reads the database and re-renders the Livewire component. What keeps that
  affordable is bounded queries, not scoped rendering: the run trace is paginated at 50 steps and
  the chat hydrates at most the newest 50 messages per page (`tests/Performance/LongTraceTest.php`,
  `tests/Performance/LargeConversationTest.php`), so query count does not grow with history.
  Streamed deltas cause no request at all; only `message.created`, `assistant.completed` and
  `run.status_changed` re-render.
- **The browser half is verified by hand, not by the suite.** The tests assert the seams (layout
  output, listener names, view attributes, redaction) but nothing opens a websocket or runs the
  inline scripts. See `docs/product/support-statement.md` and the manual Reverb checklist in
  `docs/development/phase-9-walkthrough.md`.
