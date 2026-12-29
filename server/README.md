# CHIM

## About

CHIM is a PHP backend for a Skyrim AI mod. It connects the game DLL
to game data, AI providers, and supporting services through HTTP and WebSocket
notifications.

See [Bard songs](managers/Bard/README.md) to configure a music service and request a sung verse in game.

Design principles:

- Keep the code simple, modular, and easy to test.
- Give each layer a clear role: API routes handle HTTP, managers coordinate
  application workflows, drivers integrate providers, and `core/dbmanager`
  centralizes database access.
- Use explicit typed contracts, validate inputs, and report failures clearly.
- Keep provider-specific behavior inside drivers and preserve important game
  state in the database.

## Documentation

Component documentation lives alongside its code:

- API: the generic edit API
  for the UI and MCP is in [`api/v1/editing/README.md`](./api/v1/editing/README.md).
- Managers: [`managers/README.md`](./managers/README.md), with local
  contracts in `managers/<Name>/README.md` (including
  ContextManager, MessageHandler, NpcRegistration, ReferenceResolver,
  SaveState, CharacterManager, PromptManager, WorldManager, and
  ConfigManager).
- Background workers: [`workers/README.md`](./workers/README.md).
- Server plugins: CHIM [`client/docs/plugins/`](../client/docs/plugins/README.md) for authors and
  [`managers/PluginManager`](./managers/PluginManager/) for the host.

## Recent changes

- **Follow-up turn after an action.** Every built-in action that reports a receipt (except the ones with a comment of their own: inspect, surroundings, inventory, Soul Gaze, bounties, and end conversation, arrest, attack, brawl, vampire feed and the narrator actions) has a **Follow-Up Turn** switch and a **Follow-Up Direction** text in Configuration > Actions. With the switch on, once the game reports the action `applied`, the NPC gets one more turn of its own with its actions offered, so it can go on from the result: take the item the player holds, then eat or equip it. The turn is a full core turn (`GameBridge::startTurn`, no Rechat), so no client change is needed. Off by default; at most one follow-up per player line. See [`managers/ActionsManager/README.md`](managers/ActionsManager/README.md#follow-up-turn).

- **Reply moods resolved for the face.** Each `npc_reply` `dialogue.result` now carries `speech.expression`: the game expression (`name`), canonical `emotion`, `intensity` (0 to 1), override `strength` and `clear_on_end`, resolved on the server from the model's mood and `emotion_intensity` with a wide synonym table (`sarcastic`, `smug`, `playful`, `worried`, `slightly annoyed`...). It is `null` for an unknown mood. `mood` and `emotion_intensity` are unchanged, so the current plugin works as before; a later plugin change can use the new fields. See [`api/v1/dialogue/PLAN.md`](api/v1/dialogue/PLAN.md#10-result-payload).

- **Dynamic profiles no longer evolve from nothing.** The `dynamic-biography` worker skips any update with fewer than `biography.dynamic.min_update_events` (5) new events: a newer version of the NPC’s Recollections (internally middle-term) alone no longer makes an NPC due, and "Update profile now" is refused (`too_few_events`). The NPC editor adds **Force update** (`POST .../biography/dynamic/refresh` with `{"force": true}`), which updates anyway; the prompt then says little happened, and the recent developments may answer `UNCHANGED` to keep the previous note. Each update now also shows how the NPC sees the player (the learned attitude dialogue uses). See [`workers/README.md`](workers/README.md#dynamic-biography).

- **The answering NPC looks at the player at once.** The `202` answer of `POST /api/v1/dialogue/request` now carries `responder_rid` for a typed or spoken player line to an NPC: the NPC that will answer, after plugins and admission. The DLL turns that NPC's head to the player right away, while the player's subtitle shows and the reply is generated. Older clients ignore it.

- **NPC profile versions.** Ordinary edits of an NPC's biography, profile text and structured goals keep the previous allowlisted values in `core_npc_profile_revision`, in the same transaction as the edit. A write that does not change those fields stores nothing. `core_npc_history` remains the game-save copy and is not used here. Identity, actor links, voice, profile assignment, settings, the legacy relationships text, playthrough relationships, plugin state and other metadata are left as they are.
  - `GET /api/v1/edit/npc/{character_id}/profile-revisions` returns `character_id`, `revision` (integer witness: `0` when no previous version is stored, otherwise the newest `revision_id`), `profile_hash` (64 lowercase hex, SHA-256 of the canonical current allowlisted values), `retention` (`30`), `count` and `versions`. Each version is `revision_id`, `created_at` and `profile` (the allowlisted fields only, never the legacy `relationships` text). The list is newest first, at most 30 versions, and does not include the current profile. No query parameters. The response is `no-store`.
  - `POST /api/v1/edit/npc/{character_id}/profile-revisions` with exactly `{"revision_id": <positive integer>, "expected_revision": <integer>, "expected_profile_hash": <64 lowercase hex>}` restores that previous profile when it belongs to this NPC, the profile is unlocked, `expected_revision` is still `revision`, and `expected_profile_hash` is still `profile_hash`. The current allowlisted profile is recorded first, then only those fields are replaced, in one transaction. Same-origin JSON is required: `Content-Type: application/json`, `X-Chim-Request: npc-profile-restore`, and `Origin` or `Referer` of this server (`403 {"error":"invalid_origin"}` otherwise). A locked profile, a stale witness, or a profile hash that no longer matches (including a change that stored no version) is `409` and writes nothing. A version for another NPC is `404`. At most 30 previous versions are kept per NPC; the smallest `revision_id` values are dropped. See [`api/v1/editing/README.md`](api/v1/editing/README.md).

- Local administrators control MCP access with [the MCP access command](managers/McpAdapter/README.md#set-local-access). Upgrades preserve the effective access mode.

- **Companion orders.** The player can ask the NPC they speak to directly to follow them,
  wait where it stands, or end the order. The game offers this per line
  (`"companion_orders": 1`); the model picks `follow_player`, `wait_here` or `end_order`,
  and the first reply line carries an allowlisted `companion_order` verb bound to that line
  and NPC, which the game checks again and applies. Published Follow and Wait orders start
  separate cooldowns of 60 and 300 in-game seconds. Needs the matching CHIM client.
  Gameplay and live model behavior remain unverified. See
  [`managers/ActionsManager`](./managers/ActionsManager/README.md).

- **Worker supervisor.** `php bin/worker-supervisor.php` keeps the background
  workers running (NPC memories, deferred plugin events), with a pause
  that grows while there is nothing to do. The status page gains a
  "Memories" group: memory LLM connectors, MiniMe and the supervisor. See
  [`workers/README.md`](./workers/README.md#supervisor).

- **Physical facts.**
  Item transfers and equipment changes are ordinary `npc.action` context
  events (`payload.action` `items_transferred` or `equipment_changed`) with
  one detail row each in a new `core_physical_observation` keyed by
  `character_id`; player facts reach NPC context like any other event. The
  server accepts them; the DLL does not send them yet and nothing has been
  tried in the game. See
  [`managers/ContextManager/WIRE-CONTRACT.md`](./managers/ContextManager/WIRE-CONTRACT.md).
- **Session ID instead of load fences (paired release).** The DLL creates a
  `session_id` for every load and new game. `dialogue.request`,
  `user.input` and `npc.add` require it (and `npc.add` a per-attempt
  `request_id`); the server stores nothing for them and echoes them at the
  top level of every `dialogue.result` and `npc.add.result`, and the DLL
  drops results of another session or attempt. A session is one load, not
  the playthrough's identity. Dialogue is admitted only while its
  `playthrough_id` is the active playthrough (`409 inactive_playthrough`).
  Removed: guarded saves and loads, `GET /api/v1/save/state`,
  `GET /api/v1/npc/receipt`, guarded registration with its assignments and
  bindings, and the dialogue load fence; their fields are refused with
  `400`. **Deploy with the paired DLL only:** an older DLL waits on the
  removed `save/state` and sends no `session_id`, and the new DLL drops
  every result of an older server. See
  [`managers/SaveState/README.md`](./managers/SaveState/README.md),
  "Session ID". Not done here: the player-confirmed playthrough archive
  manager; the player background stays keyed by
  playthrough until it exists.
- **Player background editor.** View a playthrough in the UI to write its
  player background: up to 10000 characters, preserving spaces and empty lines,
  saved
  with a revision check so two editors never overwrite each other silently.
  Inactive playthroughs can be edited too. The API is
  `GET`/`PUT /api/v1/edit/playthrough/{playthrough_id}/background`; see
  [`api/v1/editing`](./api/v1/editing/README.md).
- **Oghma knowledge.** An NPC's prompt gets the Skyrim knowledge articles
  that fit the place and the player's line, at the level its stored knowledge
  tags allow. The database runner imports the bundled catalog automatically.
  Missing catalog data blocks dialogue when Oghma is
  enabled for the NPC. The UI shows the supplied articles read-only
  (`oghma-article`) and lets you write your own additions and topics
  (`oghma-custom`). See [`managers/OghmaManager`](./managers/OghmaManager/README.md).
- **Voice samples for cloning TTS.** The DLL's Utilities window exports one
  sample of every game voice type to `POST /api/v1/tts/voice-sample`.
  `TTSWrapper` converts it to WAV with ffmpeg, keeps it in `cache/voices/`,
  and hands it to providers that speak from samples (PocketTTS/audio.cpp), so
  voices such as `femalenord` work without a provider-side voice file. See
  [`api/v1/tts`](./api/v1/tts/README.md).
- **NPC renames.** `npc.add` accepts `previous_name`. When the game renames
  an NPC already registered (RealNames Extended naming a generic bandit or
  guard), the DLL sends the new `name` with the old one in `previous_name`,
  and the server overwrites the stored name of the same NPC instead of only
  filling empty fields (`created: false`). See
  [`managers/NpcRegistration`](./managers/NpcRegistration/README.md).
- **Runtime (`FF`) actors.** Actors spawned while the game runs (random
  encounters, summons, many quest NPCs) can be registered with `npc.add`
  without `plugin`. They are stored in `core_npc_actor` with an empty plugin
  and the full rid (the database holds one playthrough), so dialogue and
  context events resolve them instead of leaving them in
  `unresolved_references`. Each `npc.add` also resolves the pending
  references to its rid. A rid the game reuses for another actor (other
  name) gets a new NPC; loading an older save keeps that link, and the next
  `npc.add` corrects it. See
  [`managers/NpcRegistration`](./managers/NpcRegistration/README.md).
- **Books.** `POST /api/v1/books/read` stores each book, note or letter the
  player reads (from the world or the inventory) in `core_book` with its full
  text, once per book, and records each read as a `book.read` context
  event. `context.include.book_read` (global, per profile and per NPC) decides
  whether reads reach the dialogue context (see `managers/ConfigManager`). Notes written outside the game will use the same table with
  `source = dynamic`. See [`managers/BookManager`](./managers/BookManager/README.md).
- **Time skips.** When the player stops waiting or wakes up, the DLL sends a
  `time.skip` context event with the game hours that passed (`cause` `wait`
  or `sleep`, `hours`, `interrupted`). The server writes it as a scene break,
  such as `About 6 hours later, in the evening.` or `About 8 hours later, in
  the morning, after Player slept.`, and every NPC's history may hold it, so an
  NPC knows why time jumped between two lines. The two newest skips are kept
  outside `context.max_events`. `context.include.time_skip` (global, per
  profile and per NPC) turns them off. See
  [`managers/ContextManager`](./managers/ContextManager/README.md#timeskip).
- **Server plugins (phases 1 to 5).** Plugins live in `plugins/<id>/` with an
  `plugin.json` and register handlers on named hooks; `bin/plugins.php`
  scans, enables and disables them. Every hook is connected. Plugins can
  add prompt sections, answer fields, routes under `/api/v1/plugin/<id>/`, NPC
  actions and workers (`bin/worker.php <id>:<name>`). Deferred events wait in
  `core_plugin_events` for the `plugin-events` worker, which must be run
  by the supervisor like the memory workers. `/api/v1/plugins` lists,
  configures, enables and uninstalls them; plugins keep data in a
  key/value store and their own `plugin_` tables (SQL migrations in their
  folder). The server ships no plugins; they come from the game mod or
  are installed by the user. NPC data of plugins goes in
  `core_npc.plugins_data` (renamed from `plugin_extended_data`).
- **NPC memory workers.** `bin/worker.php` runs background workers. Three exist:
  `memory-context` (context to long-term memory in `core_memory`),
  `memory-sources` (diaries, thoughts and letters, no sources yet), and
  `middle-term` (per-NPC summaries in `core_npc.extended_data`). Both LLM
  connectors default to 0, so the workers stay idle until one is set.
- **Edit API.** `/api/v1/editing` lists, reads, creates, updates and deletes
  the exposed entities for the UI and MCP.
- **Behavior settings and profile connectors.** The configuration UI shows
  effective values and their source for global, profile, and NPC settings.
  The NPC's selected primary model and voice are used for dialogue and
  companion reading. See [ConfigManager](./managers/ConfigManager/README.md).
- **Configuration UI.** The Slim/Twig UI is available under `/ui/` and uses
  only the metadata-driven `/api/v1/edit` endpoints for entity CRUD.
- **Several listeners.** A reply aimed at a group is split into lines that
  rotate among the listeners. Player nicknames come from
  `metadata.player_aliases` on the profile and the NPC.
- **TTS failures.** A failed voice no longer drops the line; the game shows
  the text instead.
- **Install and update.** Run `php bin/migrate.php` with writers stopped.
  See [installation](install.txt) and [release updates](SERVER-RELEASES.md#database-changes-after-release).

## License

Undefined. No project license has been selected yet.

## Soulgaze

Configure an image-capable chat-completions ITT connector on the NPC profile or in Global settings.
Supported drivers are `openrouter`, `openai` and `local`.
Set the full chat-completions URL, a compatible vision model and the API badge
for a provider that requires authentication. Run Composer autoload generation when
upgrading an existing installation so the new ITT driver namespace is available.

The server sends one bounded JPEG to that connector. It uses the description for
one NPC turn and omits the observation from the stored dialogue request and provider
replay log. Prompt plugins can still see the rendered observation. Ordinary
NPC dialogue delivery and history still apply. Cancelling the
turn discards the pending client result. A provider call already submitted may finish,
with a 12-second server-side transport limit.

Background vision (off by default, `vision.background.enabled`) uses the same route and
connector rule to describe NPCs and places from frames the game sends while the player is idle,
and stores the text for later prompts; see [`managers/VisionManager`](managers/VisionManager/README.md).
