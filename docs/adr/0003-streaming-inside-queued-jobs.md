# ADR-0003: Stream inside the continuation job; persist and broadcast together

- **Status:** accepted
- **Date:** 2026-08-05

## Context
The provider stream is consumed by a queue worker. The browser is somewhere else entirely. Users
expect sub-second feedback, and a page reload mid-stream must not lose the partial answer.

## Decision
Consume the provider HTTP stream inside a single `ContinueAgentRun` job (one model turn, not the whole
run). Buffer deltas and flush on 80 ms / 256 characters / boundary, writing the same buffer to both
the message row and a coalesced Reverb broadcast. The browser therefore has two independent paths to
correct state, and depends on neither alone.

## Alternatives considered
- **Broadcast per token, persist at the end.** Rejected: floods Reverb, and a reload mid-stream loses
  everything.
- **Persist per token.** Rejected: one row-update per token is a pathological write pattern.
- **A separate streaming process outside the queue.** Rejected: reintroduces the daemon of ADR-0001.

## Consequences
- ~80 ms perceived latency; message volume roughly two orders of magnitude below per-token.
- Persisted state and broadcast state always advance together.
- Reverb becomes genuinely optional — polling degrades gracefully because the database is already
  correct.

## Amendment — 2026-12-05 (v1 readiness): the packaged UI subscribes only when the host supplies Echo

The server half shipped as decided: the continuation job buffers deltas, and each flush writes the
message row and hands the same buffer to `RunBroadcaster` (`pandora.realtime.stream.*`). The browser
half ships opt-in. The package has no JavaScript build of its own, so out of the box the control
center loads no Echo client and its chat, runs and run-detail pages poll the database every
`pandora.realtime.poll_interval_ms` (2.5 s by default). When broadcasting is on and the host names
its Echo client (`pandora.ui.vite` or `pandora.ui.head_view`, see ADR-0011's amendment), the chat
appends each broadcast delta to the open bubble in the browser and polling becomes a fallback for
when Echo is disconnected. The "~80 ms perceived latency" consequence holds in that configuration
only. Polling is correct either way because the persisted state is, which is the property this ADR
was protecting.

Two consequences are now qualified:

- **Persisted and broadcast state advance together, to within one word.** `RunBroadcaster` holds
  back the trailing word of the streamed text (and a preceding `Bearer`) until later text shows it
  ended, so a credential split across two chunks is redacted whole before it is broadcast. The held
  tail is capped at 2048 characters and released, redacted, before the completed event, so the
  broadcast deltas still add up to the whole (redacted) message. Before this, delta text was never
  put through the text redactor at all, and the last sub-threshold chunk of a stream was persisted
  but never broadcast.
- **The broadcast is redacted; the row is not.** The persisted assistant message keeps the raw
  text. After `assistant.completed` the chat re-renders it from the database for whoever may read the conversation.
