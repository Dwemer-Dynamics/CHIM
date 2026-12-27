# AssistantManager: the distro assistant

One assistant brain for two front ends: the bubble and chat panel at the bottom right of every chim page, and an
in-game target in CHIM (typed in Prisma or spoken with push-to-talk, answered with TTS). It answers questions about
the user's DwemerDistro install, CHIM settings and database, and makes changes itself: no approval, no undo copy.
The audit log records each change.

## One unified assistant

Core supplies the same base instructions to the Launcher and CHIM. The Launcher can look up
[CHIM's installed guide](../../ASSISTANT_GUIDE.md) through `ddistro_read` with operation `guide` and id `chim`.
CHIM includes the guide automatically for web and game turns, then adds its interface rules. Keep the guide
and the interface rules together below the 16 KiB limit. The guide describes CHIM features, not the user's
current settings. Keep private information and personal preferences out of it.

Each interface keeps its tools and conversations. Only the Launcher can use Launcher memory.
CHIM follows the engine chosen in the Launcher. For engines hosted only in the Launcher,
CHIM directs users there instead of starting a model turn.
CHIM has no model loop of its own and the assistant has no settings: it is always on, on the web pages and in game,
is named `Assistant` and in game speaks with the NPC voice connector in the male Nord voice (`malenord`). CHIM supplies only its tools
and the two front ends:

1. A route stores the turn as queued with its surface flags (`AssistantRelay::queue`) and wakes the `assistant`
   worker. No web request waits for Core.
2. The worker (`workers/Assistant/AssistantWorker.php`, one pass per run) registers CHIM's tools and
   instructions with Core (`POST /v1/client/tools`), submits the question to the conversation's Core
   conversation, and finishes the turn when Core's request ends. In game it completes the `assistant` message
   with the spoken form, audio, game action and console commands; with `progress`, a request queued in Core
   for a few seconds first sends a `waiting` message.
3. While the model works, Core calls each CHIM tool back through `POST /api/v1/assistant/tool`
   (`api/v1/assistant/tool.php`), with CHIM's Core token in `X-DwemerDistro-Token`. The tool runs at once
   through `AssistantTools::step`; the turn's game action and console commands are kept in the turn's `data`.

`server_logs` stays a CHIM tool: Core's `ddistro_read` reads CHIM's log files (`product chim`), but
not its request traces or LLM request logs. A DwemerDistro install of the `chim` product registers the
`chim` client and its tool callback. A manual install needs `ddistro_api callback chim --port 8100 --path
/chim/api/v1/assistant/tool` once (root). A DwemerDistro whose Core cannot take CHIM's tools shows the
Update DwemerDistro state in the widget.

Core takes at most 32 tools per web client (`AssistantTools::MAX_CORE_TOOLS`, ddistro_agent `CLIENT_TOOLS`), 4,096
characters per description, 16 KB per argument schema and 16 KB of instructions; it refuses a bigger manifest with
`invalid_manifest`. CHIM declares 26 tools. Related tools share one tool with an `action` argument (`npc_plan`,
`npc_script`, `npc_trigger`; `AssistantTools::ACTIONS`), each action taking the arguments the old single tool took;
add an action before adding a tool. The worker checks the manifest before registering
(`AssistantTools::manifestProblem`): one that is too big logs `tool_manifest_refused (<reason>)`, fails the turn with
the reason, and the status route answers `no_distro` with that `reason`, shown on the widget's chip. Each worker run is
a new process and registers on its first turn, so a deploy's new tools reach Core with the next turn; Core raises the
manifest revision only when they changed, and a new revision starts new Core threads.

## Prompt editing and failed calls

For a legacy prompt, the assistant separates shared and character guidance, inline narration, conditional Oghma knowledge
and reply formatting. Its `chim_api` tool searches `GET prompt-templates` with an optional `query` argument. Follow
`next_offset` with `offset` and the same query. Read `GET prompt-templates/<id>` for the current text and version tags.
Long details return consecutive `detail_json` chunks. A save or reset passes the slot's quoted `etag` as `if_match`
and the usual `prompt-templates` marker. The editor checks the revision and returns 412 on conflict.

Within a turn, a second identical failed tool call with the same error stops further CHIM calls and requests cancellation
from Core. The worker reports the failure to the user. Earlier successful edits remain saved. The turn stores hashes of
failed calls so an intervening lookup cannot restart a loop. Successful reads can repeat.

## Pieces

| File | Role |
|---|---|
| `AssistantRelay.php` | The DwemerDistro brain: queues turns, submits them to Core, finishes them with Core's answer and runs Core's tool callbacks. |
| `AssistantService.php` | Shapes Core's answer: the shown text (at most 6000 characters) and a short spoken form for the game (the first two sentences, at most 1024 bytes). Holds the 2000-character limit of a user's line. |
| `AssistantRunner.php` | Accepts a line (rate limits 20 web / 10 game turns per 10 min, one open turn per conversation) as a queued turn, and cancels turns. |
| `AssistantTools.php` | Reads: `ddistro status/health/inventory/service/logs --json`, Core operation targets, every CHIM setting with its value, connectors (url and API badge id), server log tools, the page map (built from `ui/nav.php`, with the steps for acting on any page), `chim_source` (search or read the server's own code, never config, logs, cache or data), `db_schema` (tables and columns from information_schema) and `sql_read` (one SELECT in a read-only transaction, 100 rows, 12 000 characters, 20 s). Changes, run at once and audited: `set_setting` (any ConfigManager setting), `chim_api` (calls any `/api/v1/` route on this server's loopback address with the page's Origin and `X-Chim-Request` marker, as a page would; a GET only reads and is not audited; assistant routes are refused), `sql_write` (one INSERT, UPDATE or DELETE, affected row count), `service_operation` (restart, start or stop through Core's typed operations; stopping or restarting apache, PostgreSQL or chim (chim4 on an older Core) is refused because it would kill the turn) and, in game only, `game_action` and `console`. NPC plans, on the web and in game: `npc_plan` with action `create` or `cancel` (changes) or `status` (see [NPC plans](../NpcPlanManager/README.md)). NPC scripts: `npc_script` with action `run`, `cancel`, `save` or `delete` (changes) or `status`, `list`, `show` or `help`; `npc_trigger` with action `add` or `remove` (changes) or `list`; and `papyrus_describe` (see [NPC scripts](../NpcPlanManager/README.md#npc-scripts)). Settings, connectors and rows are shown as stored, keys included; only logs are redacted. |
| `CoreOperations.php` | HTTP client for Core's `ddistro_api` web kind on `127.0.0.1:18423` with the token Core provisions at `/etc/dwemerdistro/assistant-clients/chim.token` (root:www-data 0640); while that file is absent it reads `chim4.token`, the name an older Core uses. Without it, service changes are unavailable and the widget says No service changes. |
| `DistroCli.php` | Runs only the any-user `ddistro` reads, without a shell, with a timeout and an output cap, and redacts the result. |
| `AssistantSettings.php` | The fixed name (`Assistant`), the in-game TTS connector (the NPC voice connector) and the fixed `{enabled, in_game, name}` for `/api/v1/health`. The former `assistant.*` settings are retired (`ConfigManager::RETIRED_SETTING_KEYS`): rows an older install stored stay and are ignored. |
| `AssistantAudio.php` | In-game speech, private like narrator audio (0700 directory, random tokens, 600 s, 4 MB). |
| `AssistantCsv.php` | Web chat CSV snapshots with a private temporary directory and conversation-specific download tokens. |

### CSV Reports

In the web Assistant, ask “Export NPC names and biographies for this playthrough as CSV.”
The `export_csv` tool runs one read-only query and attaches **Download CSV** to the tool
message for 15 minutes. The model receives the row count. The browser sends the token to
`POST assistant/conversations/{id}/csv` with the usual Assistant request marker. Downloads reuse the
snapshot. Expired files are removed on the next export, initial conversation read or expired download.
In game, the Assistant directs players to the web chat for downloads.

Reports include column headers even for zero rows. The writer uses UTF-8 with a byte order mark,
quotes multiline fields, leaves null cells empty and prefixes spreadsheet formulas with an apostrophe.
Queries have 20 seconds. Reports over 50,000 data rows or 16 MiB fail without a partial download.
Ask for a smaller range or fewer columns if a report exceeds either limit.

### Storage

Storage: `core_assistant_conversation`, `_turn`, `_message`, `_audit` (`AssistantStore` over `AssistantDAO`). The SQL tools run on the
same explicit connection (role `chim_controller`), prepared, so one statement runs as written. Conversations beyond 200
per surface are archived, never deleted. The audit log holds the tool, its target (setting key, SQL text, service or game
action) and the outcome, never prompts or answers. Game conversations belong to a playthrough and never reach NPC prompts, memory,
diaries, events or narrator checkpoints.

## Routes

Web (`api/v1/assistant/web.php`, before the plugin host): `LocalAccess` on every method, `SameOriginRequest` with
`X-Chim-Request: assistant` and a declared body of at most 16 KiB on every POST.
`GET status` (`{name, state}`, state `ready`, `read_only`, `limited` or `no_distro`), `GET|POST conversations`,
`GET conversations/{id}?after=N`, `POST conversations/{id}/messages|archive`, `POST turns/{id}/cancel`, `GET audit`.
A turn answers 202 and the assistant worker finishes it.

Game (`api/v1/assistant/game.php`, plugin contract): `POST assistant/game {playthrough_id, session_id, operation_id,
text, source, game_actions?, console?}` answers 202 and completes a message of type `assistant` with `{operation_id,
outcome, name, text, spoken, audio_token, action, console}`; `POST assistant/audio {token}`; `POST assistant/cancel`;
`POST assistant/transcribe` shares the narrator transcription (private, not open mic). `/api/v1/health` adds
`server.capabilities.distro_assistant`, `server.capabilities.assistant_game_actions`,
`server.capabilities.assistant_console` and `server.assistant {enabled, in_game, name}`, always `{true, true, "Assistant"}`.

Game actions reuse the narrator action set (`ActionsManager/NarratorActions.php`): give a catalog item, give gold or
teleport to a discovered place, built in the `NarratorActions::published` shape. The plugin sends `game_actions: true`
only when health reports `assistant_game_actions`, and runs `action` on the game thread as it presents the answer, with
no confirmation and no action receipt. It runs only while the turn is still current, so a cell change, a load, a target
switch or a new turn drops it, as it drops the answer.

Console commands give the in-game assistant full Skyrim console access, by owner decision (2026-12-11: a local mod).
The `console` tool takes a list of 1 to 20 commands; calls in one turn add up to 20. Any verb is allowed, with no
block list; each command only has to be one printable line of at most 200 characters
(`AssistantTools::consoleLine`). The plugin sends `console: true` only when health reports `assistant_console`, and
runs the `console` list in order, in the same game-thread task that presents the answer and after `action`, through
the console compiler (`ConsoleCommand::execute`), with no confirmation. The same cancel rules apply:
a cancelled or superseded turn runs nothing. Each command is written to the plugin log; console output is not captured.
The assistant is the only place console commands run: NPC dialogue, Cheat Mode included, is never offered one,
because Cheat Mode stays inside the roleplay and the console is for things outside it.

Form IDs for console commands come from data the server already stores, through `sql_read`: `core_item_description` and `core_item_description_custom`
(plugin, local `baseid`, item name) joined with `core_game_files` (`formid_prefix` of the current load order) gives
an item's console ID (`formid_prefix || right(baseid, 6)`, or `right(baseid, 3)` for a light plugin), and
`core_npc_actor` holds known NPCs in the same local form. Creatures, spells, perks and other base forms have no table;
the model uses well-known vanilla base IDs and editor IDs where the console accepts them.

## Model and keys

DwemerDistro Core holds the engine and its sign-in or key; CHIM never sees them. In-game speech uses the NPC voice
connector, whose key comes from its badge (the shared key store); the browser never sees or names a key.

## Never reachable

Shell commands on the computer, server files, DDL (CREATE, ALTER, DROP, TRUNCATE), distro updates, uninstall, repair or `--force`.
Everything else in the CHIM database is reachable through `sql_write`, by owner decision (2026-12-11: a local mod).
