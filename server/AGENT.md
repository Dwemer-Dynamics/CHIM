# AGENT.md: documentation index

Where to find each document in this repository. Start with `README.md`
and the architecture, build and code rules below, then read the document of the
component you work on.

## Project-wide

- [`README.md`](./README.md): **Overview.** What CHIM is, its design principles, links to all docs and recent changes.
- [Architecture](#architecture), [Build, test and lint](#build-test-and-lint) and [Code conventions](#code-conventions) below: **Coding guidelines.** Architecture summary, how to test and lint, and the code conventions.

## Core, API and UI

- [Assistant guide](ASSISTANT_GUIDE.md) and [AssistantManager](managers/AssistantManager/README.md) cover the shared mod reference, web chat and in-game Assistant.

- [`api/v1/tts/README.md`](./api/v1/tts/README.md): **Voice samples and preview API.** `POST /api/v1/tts/voice-sample` from the DLL's voice export, conversion to WAV and how cloning TTS providers use the samples; `/api/v1/tts/voice-preview` for hearing an NPC's saved voice from the UI.
- [`core/entities/GESTURE_CATALOG.md`](./core/entities/GESTURE_CATALOG.md): **Gesture catalog.** Global `core_gesture_variant`: the 36 shipped Skyrim gesture variants and their Enabled switches.
- [`core/entities/NPC_TASKS.md`](./core/entities/NPC_TASKS.md): **NPC persistent tasks.** Reminder or destination tasks per NPC and playthrough: authored definitions kept across loads, explicit completions rewound to the loaded save, the published local `/api/v1/edit/npc-tasks` route, the NPC's own `create_task` / `resolve_task` dialogue actions and the same-time save limits.
- [`api/v1/editing/README.md`](./api/v1/editing/README.md): **Edit API.** Self-describing CRUD on `/api/v1/edit` for the UI and MCP: routes, entities and rules.
- [`api/v1/HEALTH.md`](./api/v1/HEALTH.md): **Health route and build identity.** The server version and protocol numbers `GET /api/v1/health` adds, the installation step that stamps the version, and how the plugin reads them.
- [`ui/README.md`](./ui/README.md): **Configuration UI.** Slim/Twig UI at `/ui/` that works through `/api/v1/edit` (and `/api/v1/tts/voice-preview` for the NPC voice preview); local dev steps.

## Drivers and workers

- [`workers/README.md`](./workers/README.md): **Background workers.** Worker rules, `bin/worker.php`, and the plugin-events and NPC memory workers.

## Plugins

- [CHIM `client/docs/plugins/`](../client/docs/plugins/README.md): **Plugins reference.** Layout, `plugin.json`, server and game API, sync, author kit and changelog. [`plugins/README.md`](./plugins/README.md) points there.
- [CHIM `client/docs/plugins/author-kit.md`](../client/docs/plugins/author-kit.md): **Plugin tutorial.** Scaffold, link, pack, test and publish.

## Managers

- [`managers/README.md`](./managers/README.md): **Managers overview.** Table of all managers, design rules, namespaces and how to add a new one.
- [`managers/ActionsManager/README.md`](./managers/ActionsManager/README.md): **ActionsManager.** Actions offered in the prompt, and the Follow, Wait, Sit, Sleep and Release companion orders: request flag, reply field and checks.
- [`managers/BglManager/README.md`](./managers/BglManager/README.md): **Background Life (BGL).** Phases 1 and 2 are built: roster from NPC settings, `bgl/roster` and `bgl/positions` APIs, `core_bgl_position` with place resolution, the `bgl-track` worker; the `bgl-life` worker with thoughts (`bgl.thought`), diaries and letters, their memory sources, and the `bgl/run` (Run now) and `bgl/journal` APIs, and the Roleplay → Background Life UI page.
- [`managers/BookManager/README.md`](./managers/BookManager/README.md): **BookManager.** Stores books the player reads in `core_book` and records `book.read` events; book summary, companion reading and the private narrator book reading (`generate` with `book`).
- [`managers/CharacterManager/README.md`](./managers/CharacterManager/README.md): **CharacterManager.** NPC profile and current state (`extended_data.state`) for the prompt, and the checks of the listener inventory and the condition snapshot a dialogue request carries.
- [`managers/ConfigManager/README.md`](./managers/ConfigManager/README.md): **ConfigManager.** Declared settings, dotted keys, global/profile/NPC scopes and their resolution.
- [`managers/ContextManager/README.md`](./managers/ContextManager/README.md): **ContextManager.** Game event taxonomy, DLL event contract, dialogue lifecycle and context selection.
- [`managers/ContextManager/WIRE-CONTRACT.md`](./managers/ContextManager/WIRE-CONTRACT.md): **Context event wire.** The `POST /api/v1/context/event` body, player examples, physical facts (item transfers, equipment changes), answers, and the retired protocol 2.
- [`managers/Diary/PLAYER.md`](./managers/Diary/PLAYER.md): **Player diary.** Switches, provider consent, manual entries and the completed time-skip consumer.
- [`managers/DecisionManager/README.md`](./managers/DecisionManager/README.md): **DecisionManager.** `TypedChoice`: one short LLM call that picks from a closed list of options, with probabilities, a time limit and the caller's fallback; rules for callers and the answer format.
- [`managers/PluginManager/README.md`](./managers/PluginManager/README.md): **Plugin host.** Host classes, how hooks run and fail safely, deferred events and plugin states.
- [`managers/FactionManager/README.md`](./managers/FactionManager/README.md): **FactionManager.** Faction memberships from npc.add, their names and visibility, prompt blocks, profile rule matching and the Factions page.
- [`managers/GameRpc/README.md`](./managers/GameRpc/README.md): **GameRpc.** Synchronous calls to the running game through notify-server `/rpc`, methods and errors.
- [`managers/ListenerManager/README.md`](./managers/ListenerManager/README.md): **ListenerManager.** Splits a reply among several listeners; rotation rules and player aliases.
- [`managers/LocationManager/README.md`](./managers/LocationManager/README.md): **LocationManager.** Location catalog by plugin + local FormID, markers, hierarchy, holds and global positions; the DLL's `locations/batch` and `locations/upsert` contract.
- [`managers/MemoryManager/README.md`](./managers/MemoryManager/README.md): **MemoryManager.** Builds the prompt's memories section; recall via MiniMe or full-text search; the per-request memory recall audit (`core_memory_recall_audit`).
- [`managers/McpAdapter/README.md`](./managers/McpAdapter/README.md): **McpAdapter.** The `/api/v1/mcp` endpoint for an AI agent, including administrator access, who may call it and the edit API route each tool uses.
- [`managers/AssistantManager/README.md`](./managers/AssistantManager/README.md): **AssistantManager.** The distro assistant: the chat bubble on every page and the in-game target, its tools (reads, direct changes, SQL and game actions), Core operations client and routes.
- [`managers/MessageHandler/README.md`](./managers/MessageHandler/README.md): **MessageHandler.** Durable outbound message queue for the DLL: lifecycle, public API and notifications.
- [`managers/NpcRegistration/README.md`](./managers/NpcRegistration/README.md): **NPC registration contract.** `POST /api/v1/npc/add`, the WebSocket result, voices and activation.
- [`managers/NpcPlanManager/README.md`](./managers/NpcPlanManager/README.md): **NPC plans.** The assistant's multi-step NPC errands: steps, tools, the `npc-plan` worker, the `npc_plan.step.*` game calls and save/load rewinds.
- [`managers/OghmaManager/README.md`](./managers/OghmaManager/README.md): **OghmaManager.** Skyrim knowledge articles for the prompt: catalog import, access tags, authored additions and retrieval limits.
- [`managers/PromptManager/README.md`](./managers/PromptManager/README.md): **PromptManager.** Renders a `DialogueContext` into LLM messages from editable templates.
- [`managers/SentimentManager/README.md`](./managers/SentimentManager/README.md): **Sentiments.** NPC → player feelings vector and labels learned by the `sentiments` worker with the decision model, snapshots in `core_npc_sentiment_snapshot`, the decision reply cache `tmp_sentiment_decision_cache`, the prompt block, the editor route, the NPC → NPC start rows from bio seeds and the Phase 2 (NPC → NPC learning) design.
- [`managers/ReferenceResolver/README.md`](./managers/ReferenceResolver/README.md): **ReferenceResolver contract.** Load order from the DLL and how runtime IDs are sent and resolved.
- [`managers/ReplyReview/README.md`](./managers/ReplyReview/README.md): **ReplyReview.** Player ratings of stored NPC replies, the rating summary per connector and model, and side-by-side replays on other connectors that never reach the game.
- [`managers/SaveState/README.md`](./managers/SaveState/README.md): **SaveState contract.** What the DLL sends so NPC data follows saves and loads on one timeline.
- [`managers/WorldManager/README.md`](./managers/WorldManager/README.md): **WorldManager.** Location, game date/time and crosshair item for the prompt; hold and weather pending.

## Architecture

- `index.php` is the web front controller; `/api/v1` requests are dispatched by `api/index.php`.
- `core/dbmanager/Database.php` is the only place that creates the shared Doctrine `EntityManager` and configures DAOs. Application code works through business entities in `core/entities/system/`; mapped base entities live in `core/entities/base/`, and repository bridges live in `core/dbmanager/dao/`. Register new DAOs in `Database::DAOS`. Use Doctrine Migrations under `core/dbmanager/migrations` for schema changes.
- `drivers/llm/` and `drivers/tts/` isolate provider implementations behind driver interfaces and wrappers. The wrappers select drivers from connector configuration and accept transport interfaces for tests. Preserve the streaming lifecycle (`open`, `process`, `close`) where applicable; do not add provider-specific logic to shared API or entity code.
- `bin/notify-server.php` is a separate long-running process providing the WebSocket listener and internal HTTP notification endpoint. The application may be served beneath a path such as `/chim/`; do not assume it is hosted at the web root. It must also work when the browser and the game are on another machine than the server (see below).

## Build, test and lint

- Install PHP dependencies with `composer install`.
- Run one suite with `vendor/bin/phpunit --testsuite llm` (suites are listed in `phpunit.xml`), or one
  file with `vendor/bin/phpunit tests/Llm/LLMWrapperTest.php`; narrow further with `--filter testMethodName`.
- `composer.json` defines no build or lint command. Check a changed PHP file with `php -l path/to/file.php`.
- Most suites use in-memory SQLite and fake HTTP transports, so they never call live AI providers. The
  tests that need PostgreSQL use their own test database; see [`tests/README.md`](./tests/README.md).

## Code conventions

- Follow `coding-standards.txt`: PSR-12 formatting, four spaces, explicit visibility, PascalCase classes,
  camelCase methods and variables, and UPPER_SNAKE_CASE constants.
- New PHP files use `declare(strict_types=1);`, a `Chim\...` namespace in its Composer PSR-4 location,
  and practical parameter and return types.
- Source files begin with a brief purpose comment, and every method has at least one intent-focused
  comment line.
- Keep persistence in `core/dbmanager/Database.php` and its configured DAOs (register new ones in
  `Database::DAOS`); do not open independent database connections or call DAOs from outside
  `core/entities` and `core/dbmanager`.
- Log through `Chim\Lib\Logger` with a stable classifier named after the class or API area that logs
  (`DialogueApi` only in `api/v1/dialogue`); do not borrow another area's name. Levels: ERROR (failed), WARN (degraded but handled), INFO
  (once per meaningful operation such as a save, load or registration), DEBUG (per message, call, tick
  or item). The level comes from `CHIM_LOG_LEVEL` or `log_level` in `config/config.inc.php`.
- Never swallow an exception silently. When a failure is deliberately survived, call
  `Chim\Lib\SoftFailure::log($classifier, '<what>', $exception)`: failed game calls go to DEBUG, anything
  else to WARN. Uncaught API exceptions are logged by `Chim\Lib\UncaughtErrors`.
- Keep provider-specific behaviour in its driver under `drivers/`. Treat configuration errors
  explicitly; wrappers do not silently fall back when a driver or connector is invalid.

## Multi-machine setups: never limit a feature to this machine

CHIM must work when the game PC and the CHIM server are different machines (a second PC, a VM, WSL
reached by its LAN address). Every UI page and every route behind it must answer a browser on any
machine that can reach the server.

- Do not gate a feature on a loopback peer address, a `localhost`/`127.0.0.1`/`[::1]` Host header,
  the absence of proxy headers, or "a browser on the computer running CHIM". Do not add UI text
  such as "Only on this machine" or "localhost only".
- `Chim\Lib\LocalAccess::allows()` always returns true on purpose. Do not restore an address check
  in it or in a new helper, and do not strip `REMOTE_USER`/`AUTH_TYPE` to make a route "strictly
  local". Such checks were removed on 2026-12-15 because they broke diaries, TTS Studio, previews,
  editors and maps in two-machine setups.
- Cross-site protection stays: keep `SameOriginRequest` and the `X-Chim-Request` markers. They work
  from any address.
- Whoever wants to keep a server off a network protects it in the web server (bind address,
  firewall, login), not in CHIM code.
- The only loopback-only hops allowed are server-internal ones between processes on the server
  itself (PHP to notify-server's internal listener), never one a browser or the game makes.

## Plugin answer limits and the Global profile

- The CHIM plugin (`client/`) refuses an answer whose list is longer than its limit, such as
  `ConfigManagerView::MAX_SETTINGS` in `client/src/ui/ConfigManagerView.h`. When a change adds
  settings or grows any list the plugin reads, check that limit in the same change and keep at least
  double the new count as headroom. Raise it in a paired plugin PR when it is short.
- Profile ID 1 is the hidden Global profile (role `npc_defaults`, `ConfigManager::GLOBAL_PROFILE_ID`):
  the fallback for every NPC without a profile. It is never listed, assigned or deleted.
  Cleanup and test scripts remove only rows they created.

## Testing budget and shared test resources

These rules keep one change from blocking every other change on the same machine.

- **Targeted checks while working.** Lint the changed files and run only the tests for the
  code you touched, plus the quick smoke checks. Do not run the full test suite for each
  change on a development machine; the full suite runs in CI on the pull request.
- **Time budget.** No test or build command runs longer than 10 minutes. Wrap long runs in
  `timeout` (for example `timeout 10m <command>`), run them in the background, and stop and
  report if they run over. Never wait on an overrun because someone said to let it finish.
- **No full base-versus-branch comparisons.** If a test fails, rerun only the failing tests
  on the base branch to see whether the failure is new.
- **Own test database.** Use a test database only your run uses, created for the run and
  dropped afterwards. Never test against the live database or the live PostgreSQL port.
- **Shared locks have a lease.** When a shared test lock cannot be avoided, take it only for
  the command that needs it, cap that command with `timeout` (at most 15 minutes), and never
  hold it while idle, reviewing or waiting for something else.
- **Clean up before handing off.** Stop every server, worker or watcher you started, drop
  your test databases, release locks, and say so in the report.
- **Keep the suite small.** Add a test only for a real regression or high-risk behaviour that
  cannot be checked another way. Prefer removing duplicate or implementation-detail tests to
  adding more. Mark slow tests and leave them out of the default run.
