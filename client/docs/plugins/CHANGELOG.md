# Plugin API changelog

The plugin API version is chim's `PluginApi::VERSION`, which `plugin.json` `"api"` ranges match.
The version changes once per planned release, never per change. The game API level is
`CHIM_API.GetApiLevel()` and changes the same way.

## Unreleased

### Game API

- `CHIM_LineSpoken` carries flags in `numArg`: 1 always, 2 when CHIM sent the line's subtitle to the game, 4 when
  an NPC said it to another NPC. A mod can draw its own text for lines without a subtitle. Older builds send 0.

### Server half (PHP)

- Deferred hook `bgl.event.recorded` (`GameEventRecordedEvent`): Background Life stored a thought,
  diary entry, conversation, trip or trade.
- `SpeechTranscriptPayload` gains read-only `heardText`, `listenerName` and `knownNames`. chim now fixes
  misheard names of the listener, party, nearby NPCs and player before the filter runs.
- Background turn kind `bgl_thought`: a Background Life run's prompt, for `promptSection()`, prompt
  fragments, `dialogue.context.sections` and `dialogue.prompt.messages` that name it.

## 1.0.0

The first release: plugin API 1.0.0 with game API level 1. A plugin is one Skyrim mod with a server half
(a folder with `plugin.json`, plus PHP and/or content files under `assets/`) and an optional game half.
The core is shaped for other games later ([other-games.md](other-games.md)).

### Game API

- `SetAnimationBusy` and `SetLocked` let a mod stop CHIM's animations on an NPC, or stop it talking,
  while the mod's own scene runs.
- `GetPluginSettingInt`, `GetPluginSettingFloat` and `GetPluginSettingBool` (C++ `pluginSettingInt`,
  `pluginSettingFloat` and `pluginSettingBool`) read a plugin setting as its type, with a default.
- Mod event `CHIM_Plugin_<snake id>_SettingsChanged` (C++ push `SettingsChanged`) names the settings a
  save changed. Only CHIM sends it.

### Manifest

- `plugin.json` in `Data/CHIM/Plugins/<id>/`, checked against [plugin.schema.json](plugin.schema.json).
  Unknown fields are refused. Reserved ids: `skse`, `sync`, `upload`, `scan`, `catalog`, `releases`
  and `drafts`.
- `requires`, `suggests` and `conflicts` by plugin id and version range, plus `requires.game_files`,
  `requires.script_extender` and `requires.game_api_level`, which the game checks.
- `games`: the games a plugin is made for, default `["skyrim"]`. A plugin for another game is refused
  with reason `wrong_game`.
- Action `confirmation`: `none` or `ask`, the same for PHP actions and content actions.
- Settings: `label` and `description` for plugin and content action settings alike; `integer` and
  `number` plugin settings take `min` and `max`.
- `settings` (including `secret` and the connector types `llm_connector`, `decision_connector`,
  `tts_connector`, `stt_connector` and `vision_connector`), `event_types` with an optional
  `text_template`, PHP `actions`, `workers`, one `page`, `load_script`, `game_events` and `image`.
- `npc_tab`: a plugin's own tab in the core NPC editor, a `web/` page shown for the open NPC.
- `ingame_page`: an `.html` page in `ingame/` that the in-game Plugins window shows instead of the
  settings form. It reaches CHIM through `window.chimPlugin` from `plugin_bridge.js`: `getSettings`,
  `saveSettings`, `callRoute`, `back` and `close`, over the game's own server connection.
- Setting fields `group`, `option_labels`, `step`, `max_length`, `visible_if`, `ingame` and
  `renamed_from`. `label` is at most 60 characters, `description` at most 300, and `enum` options are
  at most 200 strings of at most 40 characters. `pack` and `link` warn when a label is not in Title
  Case.
- One settings form for the game and Server Plugins: `GET` and `PATCH /api/v1/plugins/<id>/settings`
  with sections, rules, connector choices, per-field errors and `null` to reset; secrets are
  write-only ([layout.md](layout.md#the-settings-form-api)). A plugin's `web/` page no longer
  needs a settings form; the skeleton's `web/index.php` has none. `PATCH` settings and `POST` scan,
  enable, disable and uninstall need `X-Chim-Request: plugins` and a same-origin `Origin`.

### Content without PHP

- `content.lore`, `content.bios` and `content.world_rules`: Oghma articles, NPC biographies and World
  Oghma rules.
- `content.prompt_fragments`: up to 8 Markdown prompt sections with optional `when` rules and `kinds`
  (the turn kinds they go into), each listed under Plugins in the Prompts Manager.
- `content.actions`: NPC actions run by your own Papyrus script, with rules, settings, `replaces` and
  `on_rechat` ([actions.md](actions.md)). The faction rules are `require_game_faction` /
  `forbid_game_faction` (game factions) and `allow_knowledge_tags` / `deny_knowledge_tags` (Oghma
  knowledge tags). A `return_message` uses `{{npc}}`, `{{player}}`, `{{target}}`, `{{item}}` and
  `{{result}}`, like every other text template.
- Typed action arguments: besides `target` and `item`, content action `params` and PHP `ActionArgument`s
  declare up to 8 `integer`, `number`, `boolean`, `string` or `enum` arguments the model fills in the
  reply field `action_args`. Core checks them and refuses the action when one does not fit; the script
  reads them with `GetArgInt`, `GetArgFloat`, `GetArgBool` and `GetArgString`.
- `content.asks`: questions a game script asks a model with `CHIM_API.Ask`, answered by a chat
  connector (`talk`) or CHIM's decision model (`decide`).
- `content.narrators`: up to 8 private narrators the player can choose in CHIM chat.
- `content.scripts` and `content.triggers`: automations, that is saved NPC scripts and the triggers that
  start them, in the assistant's formats ([automations.md](automations.md)). Players see them on
  Settings > Tools > Automations. A trigger of `enter` may wait for a type of place (`place_type`), and
  an actor may be a role near the player (`{"role": "innkeeper"}`), the player's follower included
  (`{"role": "follower"}`). An `event` trigger passes the event's characters into arguments as
  `{{actor.<role>}}` (witnesses `{{actor.present}}`), by character id. Scripts can walk an NPC to a
  placed object (`approach` with a `{"form"}` target) and seat it on one piece of furniture until
  `stand` or the script's end (`sit`). There is no limit on how many scripts and triggers a plugin
  ships or makes.

### Server half (PHP)

- One way per job ([server-api.md](server-api.md#one-way-per-job)): `promptSection()`, actions,
  routes, workers, a page, settings, stores, deferred events and filters.
- Hooks for dialogue, events, turns, actions, saves and chim's own happenings (`memory.recorded`,
  `diary.published`, `npc.plan.finished`, `npc.saved`), `plugin.settings.changed`
  for the plugin's own settings, and filters `speech.transcript`,
  `dialogue.reply.checked`, `tts.voice` and `dialogue.reply.text` (rewrite each NPC and narrator reply line once:
  subtitle, voice, history and memories all use the new text).
- Turn kinds ([server-api.md](server-api.md#turn-kinds)) on every AI turn, including the background
  kinds `bgl_conversation`, `memory_summary` and `profile_update`. `promptSection()`, prompt
  fragments and `filter()` on `dialogue.context.sections`, `dialogue.prompt.messages` and
  `dialogue.reply.text` name the kinds they run for; background kinds only when named.
- Services: `core()` readers and writers (NPCs with appearance, speech style, factions and last known
  inventory, party, the player with hold bounties, memories including `remove()`, world
  with Civil War holds, spoken lines, books, quests, diaries, NPC profile texts, event hides and notes, Oghma topics
  (`core()->oghma()`), your own automations (`core()->automations()`), every Global setting and NPC or profile setting
  overrides (`core()->config()`), NPC fields (`core()->npcEditor()`), NPC tasks, authored quests, event deletes, memory
  edits, NPC profiles, prompt additions and action settings; changes are tagged, logged and changed values put back on uninstall), `game()` pushes (notify, say, turns, Director scenes, letters, mod events, overrides),
  `llm()` (`chat()` and `decide()`), `tts()` (including `synthesizeWith()`), `stt()`, `vision()`, `saveStore()`,
  `npcData()` and `globalStore()`.
- Plugin drafts the CHIM assistant builds through `/api/v1/plugins/drafts`
  ([author-kit.md](author-kit.md#build-a-plugin-with-the-assistant)).
- Plugin `llm()`, `tts()`, `stt()` and `vision()` calls are logged with chim's own model calls.
- A filter, event or action over 500 ms counts as a failure, and the `llm()`, `tts()`, `stt()` and
  `vision()` calls refuse to run inside one. Dialogue hooks on background turn kinds run like
  worker code instead. `npc.saved` is not sent back to the plugin whose `profiles()->update()` caused it.
- Own tables live in the plugin's own schema, `plugin_<snake>`; plugin ids are at most 56 characters.
  Plugin SQL runs as the role `chim_plugins` when the server can set it up (read-only on chim's own
  tables, except its own key of `core_npc.plugins_data` and its own rows of `core_oghma_custom`), with
  statement timeouts that count as failures (in a hook the game waits on, what is left of its 500 ms).
  Migrations back up the schema first, and chim's database backups and restores include plugin schemas.
  Plugin SQL cannot change the Oghma rows of its own `content.lore`.
- `install()` and `upgrade()` run in the install transaction, so `llm()`, `tts()`, `stt()`, `vision()` and
  `game()` throw there. Failures while an enabled plugin migrates are not counted.
- Worker types under the API namespace: `Api\WorkerInterface`, `Api\WorkerLimits` and `Api\WorkerReport`.
- A [compatibility policy](server-api.md#compatibility-policy) says what stays stable in 1.x.

### Game half

- Papyrus `CHIM_API` ([game-api.md](game-api.md)): context events, turns the game asks for, actions run
  in game, player confirmation, actor state, the Interact chooser, the load hook, argument and setting
  readers, `CallRoute` and `Ask`, and mod events, including the `game_events` happenings. Register for
  most mod events in the load hook, `OnChimGameLoaded`, which runs after every load and new game;
  `CHIM_Ready`, `CHIM_PluginRemoved` and a sync's `CHIM_PluginsReady` come before it.
- C++ `ChimApiV1` table (message `CHI1`) with the same functions, by `RE::` pointer or by form id.
  `GetApiVersion()` returns 1.
- `CHIM_Ready` carries the game client id `chim` in `strArg`.

### Tooling

- `php bin/plugins.php new`, `link`, `unlink` and `pack`; `build.ps1`; `PluginTestCase`
  ([author-kit.md](author-kit.md)). `pack` fails on a hook the code registers but `hooks` leaves out.
  `new --with npc_tab` writes an NPC editor tab that saves per-NPC data through the plugin's own routes.
- Sync: the game hashes and uploads each plugin folder on connect, and CHIM installs, updates and
  removes plugins by itself ([sync.md](sync.md)). The sync names the game (`game`) and the game
  client (`host`).
