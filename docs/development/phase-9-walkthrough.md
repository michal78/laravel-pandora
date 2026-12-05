# Phase 9 — Host Walkthrough

> Status: **not yet driven.** Criterion 34 of
> [`phase-9-acceptance.md`](phase-9-acceptance.md) is a person driving this
> document, and it stays unticked until someone has.
>
> This file currently holds one section: live updates in a real browser against
> a real Reverb server. That is the part of Phase 9 the suite cannot reach. The
> tests assert the seams: what the layout emits, the listener names, the view
> attributes that switch polling for the fallback timer, and the redaction of
> streamed text across chunk boundaries
> (`tests/UI/LiveUpdatesTest.php`, `tests/Security/StreamedSecretRedactionTest.php`).
> Nothing in the suite opens a websocket or runs the inline scripts: the delta
> append, the gap refresh, the fallback timer and the refresh on reconnect. A
> jsdom smoke run with a fake Echo exercised those once while the feature was
> written. It is evidence, not a guard, and it is not in the repository.

Every walkthrough so far has found something the suite could not. Expect this
one to as well, and write down what it was.

Run against a fresh Laravel 13 application, or any host application with
Livewire installed. You need Node for the Vite build.

## Before you start

- [ ] **Restart the queue worker after every change to package source.**
      `queue:work` loaded its classes at boot. A symlinked path repository
      updates the files instantly and the worker keeps serving the old code, so
      a correct fix looks like it did nothing.
- [ ] **A published `config/pandora.php` from before this release has no
      `ui.vite`, `ui.vite_build_directory` or `ui.head_view` keys.** That is
      fine: Pandora merges its defaults underneath, and `PANDORA_UI_VITE` is
      read from the package default. Add the keys to your copy only if you want
      them env-driven there.
- [ ] **Do not load a second Alpine.** Livewire bundles Alpine. An entry point
      that also starts Alpine (some `resources/js/app.js` files do) will clash.
      Point `PANDORA_UI_VITE` at `resources/js/echo.js`, not at an entry that
      imports Alpine.
- [ ] **Use a provider that streams.** The `fake` provider does, and
      `PANDORA_FAKE_CHUNK_DELAY_MS=60` paces it enough to watch. Without a
      paced or real streaming provider the answer arrives in one delta and
      step 3 proves nothing.

## 1. Live updates against real Reverb — ⚠ verified by hand only

- [ ] In a fresh Laravel 13 app with Livewire, run `php artisan install:broadcasting`
      and pick Reverb. Add `resources/js/echo.js` to the `input` list in
      `vite.config.js`, set `PANDORA_UI_VITE=resources/js/echo.js`, and run
      `npm run build`, `php artisan reverb:start` and `php artisan queue:work`.
      `php artisan pandora:status` says
      `Control center updates  live via broadcasting (polling fallback every 2500 ms)`.
- [ ] Open `/pandora/chat` with DevTools → Network → WS. Once a conversation
      exists there is a subscription to `private-pandora.conversation.<id>`, and
      `/broadcasting/auth` returns 200.
- [ ] Send a message with a streaming provider. The text appears progressively
      in **one** bubble, with **no** `/livewire/update` request per delta (Network
      panel). Expect one request on `message.created`, one on
      `assistant.completed`, and one per run status change. The final text
      matches what a reload shows.
- [ ] Start a new conversation from an existing one, then switch between
      conversations. The WS frames show the new channel subscribed, and live
      updates continue on it. *This was broken before this release: the chat
      stayed subscribed to the conversation the page loaded with.*
- [ ] Reload mid-stream. The partial text from the database shows, then catches
      up through a throttled refresh until completion (the gap path). No text is
      duplicated.
- [ ] Stop Reverb mid-run. Livewire polls (`/livewire/update` about every
      2.5 s) and the run finishes on screen. Restart Reverb: there is one
      immediate refresh on reconnect, and polling stops.
- [ ] Change `realtime.channel_prefix` in the published config (it has no env
      variable) and repeat the second step. Subscriptions and broadcasts both
      use the new prefix.
- [ ] Have the model echo `sk-` followed by 20 or more characters, or a
      `Bearer …` token. The WS frames show `[redacted]`, never the token and
      never a fragment of it. **Expected caveat:** after completion the bubble
      re-renders the raw persisted text for the same user, because the saved
      assistant message is not redacted. Only the broadcast path is.
- [ ] Unset `PANDORA_UI_VITE` and delete `public/build/manifest.json`. Every
      page renders (no `ViteManifestNotFoundException`), and `wire:poll` is on
      the chat root while a run is in flight.
- [ ] Open the run detail page for a running run. It updates on each status
      change over the websocket, with no periodic polling while connected
      beyond the 4x safety net (every 10 s at the default interval).
- [ ] The browser console shows no duplicate-Alpine warning.

*Known and not a finding:* the runs list polls in both modes, because there is
no per-list channel short of the tenant channel. The fallback timer recognises
the pusher-protocol connector (Reverb, Pusher, Ably's compatibility mode) and
socket.io. Under any other connector it counts as "not connected" and polls at
the normal interval, which is correct but not live-optimised.

## What to write down

For each finding: what you expected, what happened, and whether the suite could
have caught it. That last column is the one that improves the next phase. A
defect a test could have caught is a missing test, and a defect no test could
have caught is why this document exists.
