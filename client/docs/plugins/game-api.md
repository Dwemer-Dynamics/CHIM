# Game API (Skyrim)

`CHIM_API`: what a plugin's game half calls in `chim.dll`, CHIM's game client for Skyrim. Game API
level 1. The Skyrim overview is [skyrim.md](skyrim.md). A game half never
opens its own HTTP connection to the server; `chim.dll` does that.

- **Papyrus:** compile against [CHIM_API.psc](CHIM_API.psc). Never ship `CHIM_API.pex`; the CHIM
  mod ships it.
- **C++:** include [CHIM_API.h](CHIM_API.h) ([C++ API](#c-api)). The CHIM mod ships it in
  `Source\CHIM`, next to `plugin.schema.json`.

Both files are byte copies of the ones `chim.dll` is built from (`papyrus/Source/CHIM_API.psc` and
`src/features/plugins/CHIM_API.h`).

## Check for CHIM first

```papyrus
If SKSE.GetPluginVersion("CHIM") <= 0 || CHIM_API.GetApiVersion() < 1
    Return  ; no CHIM
EndIf
```

The SKSE check comes first, so `CHIM_API` is never called when CHIM is missing.

| Function | Returns |
|---|---|
| `GetApiVersion()` | 1, or 0 when `chim.dll` is not loaded. It is the interface number, as in the C++ `ChimApiV1`, and changes only when the API breaks. |
| `GetApiLevel()` | 1 now. Level 1 is the first release and has every function on this page. Each release that adds functions adds 1. |

A later level only adds. When a plugin uses something added after level 1, it sets
`"requires": {"game_api_level": <level>}` in `plugin.json`, or checks `GetApiLevel()` first. A plugin
made for level 1 needs neither.

## Value rules

| Value | Rule |
|---|---|
| Event type | `plugin.<id>.<name>`, one of your manifest `event_types`. `chim.dll` lowercases it. |
| JSON arguments | A JSON object, or `""` for none. Papyrus may change the case of strings, so `chim.dll` lowercases keys and the words `true`, `false`, `null`. String values keep their case. Use snake_case keys. |
| Threads | Every function may be called from any Papyrus thread. `chim.dll` copies the arguments and does the work on its own queues. |
| No game loaded | Functions that act return `False`. Getters still answer. |

## Events and turns

```papyrus
Bool Function SendContextEvent(String eventType, Actor[] actors, String[] roles, String payloadJson) Global Native
Bool Function RequestTurn(Actor speaker, String eventType, String detailsJson, Bool inCombat) Global Native
```

**`SendContextEvent`** records one event NPCs may see in their prompts.

- `actors` and `roles` have the same length, at most 16. Each role should be one your event type
  declares. NPCs near the player are added as witnesses with role `present`.
- Every role your event type declares needs at least one actor in each event. A missing role refuses
  the event on the server (`plugin_event_refused`, reason `A plugin.<id>.<name> event needs a character
  with the role <role>.`). A `None` actor, or one no longer loaded when `chim.dll` sends the event, is
  left out, so its role can go missing too.
- `payloadJson` is a JSON object of at most 16 KiB with a `text` (the line the prompt shows) and the
  fields your event type declares. The server refuses anything else. `text` may be left out when the
  event type has a `text_template`.
- `True` means sent, not stored. The server half hears it in `game.event.received` and `game.event.recorded`.
  The server checks the payload later; when it refuses one (a missing `text`, a field the type does not
  declare, a declared role no actor has), its log has a warning `plugin_event_refused plugin=<id>` with
  the reason.

**`RequestTurn`** asks `speaker` to take one turn about one of your event types. Your server half
answers in `plugin.turn.requested` with a short line, a full turn or a skip
([server-api.md](server-api.md#turns-the-game-asks-for)).

- `detailsJson` is a JSON object of at most 2 KiB, or `""`.
- The game skips it while the player talks, another line plays or a narrator reply is coming. Without
  `inCombat` it is also skipped during a fight; with `inCombat` it may be asked for and played while
  the player or the speaker fights.
- Every `True` return ends with exactly one mod event `CHIM_PluginTurnResult`:

| `numArg` | Status | When |
|---|---|---|
| 1 | `spoken` | The line played |
| 0 | `skipped` | No line: the game's own check (such as `busy`, `push_to_talk`, `no_speaker`), no free moment to speak in time (`no_floor`), a load (`load`), or the server's skip and its reason |
| -1 | `failed` | Accepted but never played: `interrupted`, `not_played`, `retired`, `cancelled`, `refused`, `busy` (too many plugin turns waiting), `not_pushed` (the server never sent it), `no_reply` (its reply never came) |

`sender` is the speaker. `strArg` is
`{"plugin_id", "event", "turn_id", "speaker_character_id", "status", "reason", "in_combat"}`. When your
server half answers with a full turn, the result reports that full turn.

## Busy mouth and overrides

```papyrus
Function SetMouthBusy(Actor npc, Bool busy) Global Native
Bool Function IsMouthBusy(Actor npc) Global Native
Bool Function BeginOverride(Actor npc, String key, String value, String scopeId) Global Native
Bool Function EndOverride(String scopeId) Global Native
```

- **Busy mouth:** mark an NPC whose mouth an animation uses. Its AI lines wait until the mark is
  cleared, up to `[Audio] MouthBusyWaitSeconds` (default 20), then are skipped. The server is told, so
  it does not pick the NPC for an unprompted line. Marks end on a load.
- **Overrides:** keys `mute`, `busy`, `listen_distance`, `comment_cooldown`
  ([server-api.md](server-api.md#overrides)). `scopeId` is 1 to 64 characters of `[A-Za-z0-9_.:-]`,
  not starting with `mouth:` or `locked:`. `BeginOverride` refuses the player. Overrides end on `EndOverride`, a load,
  or when the player enters another interior cell or worldspace; walking between exterior cells of one
  worldspace keeps them.

## Scene locks

```papyrus
Function SetAnimationBusy(Actor npc, Bool busy) Global Native
Bool Function IsAnimationBusy(Actor npc) Global Native
Function SetLocked(Actor npc, Bool locked) Global Native
Bool Function IsLocked(Actor npc) Global Native
```

For a mod whose own scene owns an NPC. Both locks stay until the mod releases them or a save is
loaded; unlike overrides, a change of cell keeps them.

- **Animation busy:** CHIM sends the NPC no animation: no talking gesture, lute or toast idle, idle of
  an action (searching a body, taking or picking up an item, vampire feeding) or stumble. An action
  still runs without its idle, except vampire feeding, which is not offered. Lip sync, facial
  expression, head turning and walking are unchanged.
- **Locked:** the NPC does not talk: no replies, comments or barks. A line already playing finishes.
  The server is told, so it does not pick the NPC. `SetLocked` refuses the player.

## Release an NPC from CHIM

```papyrus
Bool Function ReleaseActor(Actor npc, String scopeId) Global Native
Bool Function ResumeActor(String scopeId) Global Native
```

`ReleaseActor` stops CHIM's companion orders, Background Life driving and schedule tasks for the NPC,
so your scene can move it. `ResumeActor` gives it back. A release also ends on a load.

## Player confirmation

```papyrus
Bool Function Confirm(Actor npc, String text, String token) Global Native
```

Shows CHIM's Allow and Cancel prompt with `text` (1 to 200 characters). `token` is at most 128 bytes.
The answer arrives as mod
event `CHIM_Confirmed`: `strArg` = `token`, `numArg` 1 allowed, 0 cancelled, -1 no answer in 30
seconds, `sender` = `npc`. `False` means the prompt cannot be shown; treat it as cancelled.

## Plugin status and settings

```papyrus
Int Function GetPluginStatus(String id) Global Native
String Function GetPluginVersion(String id) Global Native
Bool Function IsPluginEnabled(String id, String minVersion) Global Native
String Function GetPluginSetting(String id, String key) Global Native
Int Function GetPluginSettingInt(String id, String key, Int default) Global Native
Float Function GetPluginSettingFloat(String id, String key, Float default) Global Native
Bool Function GetPluginSettingBool(String id, String key, Bool default) Global Native
```

| Code | State |
|---|---|
| 0 | disabled: off and not by the player (new and waiting to be turned on, its mod not in the last sync, unlinked, or its bundled folder missing), or unknown here |
| 1 | pending: sync not finished |
| 2 | enabled |
| 3 | user_disabled: the player turned it off |
| 4 | incompatible ([sync.md](sync.md#states-and-reasons)) |
| 5 | failed |
| 6 | missing_game_file: a game file or SKSE plugin in `requires` is not loaded |

- `IsPluginEnabled`: `True` when enabled at `minVersion` or newer; `""` means any version.
- `GetPluginSetting`: the setting as text (`"true"`, numbers as JSON, strings as they are), or `""`.
  Values come from the last sync and status pushes. A `secret` setting always reads `""`.
- `GetPluginSettingInt`, `GetPluginSettingFloat` and `GetPluginSettingBool`: the setting as that
  type, or `default` when it is unknown or of another type, with the rules of `GetSetting*`
  ([below](#reading-argsjson)). Int takes a whole number, Float any number, Bool only `true` or
  `false`. A `secret` setting reads `default`.

### Read a setting

Settings are declared once in `plugin.json` ([layout.md](layout.md#settings)). Each half reads the
same value:

| Where | Read | Hear a change |
|---|---|---|
| PHP (server half) | `$context->setting('remember_hours')`: the saved value or the default, secrets included ([server-api.md](server-api.md#context-services)) | Hook `plugin.settings.changed` ([server-api.md](server-api.md#hooks)) |
| Papyrus | `CHIM_API.GetPluginSetting(id, key)` as text, or `GetPluginSettingInt`, `GetPluginSettingFloat` and `GetPluginSettingBool(id, key, default)` | Mod event `CHIM_Plugin_<snake id>_SettingsChanged` |
| C++ (SKSE) | `pluginSetting(id, key, buffer, bufferSize)` as text, or `pluginSettingInt`, `pluginSettingFloat` and `pluginSettingBool(id, key, default)`; check `size` before the typed ones ([C++ API](#c-api)) | Push `MOD_EVENT` with name `SettingsChanged` to your `addPushListener` |

The game reads from its cache, which the sync and each status push fill. Secrets never reach the
game: only PHP reads them.

### Hear a settings change

After a save changes some of an enabled plugin's settings, on Server Plugins or in the in-game Plugins
window, CHIM sends mod event `CHIM_Plugin_<snake id>_SettingsChanged`: the id with `-` as `_`, such
as `CHIM_Plugin_shrine_blessings_SettingsChanged`. The new values are already readable.

- `strArg`: the changed setting names, comma-joined, in manifest order. A long list is cut at a name
  to stay within 4 KiB.
- `numArg`: how many changed, so you can tell a cut list.

Only CHIM sends it: the game refuses a `game()->sendModEvent()` of that name. Register for it in
your [load hook](#load-hook), as
[ShrineBlessingsChim.psc](examples/shrine-blessings/Scripts/Source/ShrineBlessingsChim.psc) does:

```papyrus
Function OnChimGameLoaded() Global
    ShrineBlessingsChim handler = (Game.GetFormFromFile(0x00000D62, "ShrineBlessings.esp") as Quest).GetAliasById(0) as ShrineBlessingsChim
    handler.RegisterForModEvent("CHIM_Plugin_shrine_blessings_SettingsChanged", "OnChimSettingsChanged")
EndFunction

Event OnChimSettingsChanged(String eventName, String strArg, Float numArg, Form sender)
    Debug.Trace("[ShrineBlessings] settings changed: " + strArg + "; comment_on_prayer = " + CHIM_API.GetPluginSettingBool("shrine-blessings", "comment_on_prayer", True))
EndEvent
```

## Live actor state

```papyrus
Bool Function SetActorState(Actor npc, String key, String text, Int ttlSeconds) Global Native
Bool Function ClearActorState(Actor npc, String key) Global Native
Bool Function ClearActorStateForAll(String key) Global Native
```

Puts a short fact about an actor into nearby NPCs' prompts for `ttlSeconds` (1 to 3,600). `key` is
`<plugin id>.<name>`; `text` is 1 to 160 characters. `npc` may be the player.

- **Kept until cleared:** `ttlSeconds` 0 keeps the fact until `ClearActorState`. The server
  stores it for the whole playthrough, so it survives saving and loading. Use it for lasting facts,
  such as "is a vampire"; use a timed fact for anything that should fade.
- **`ClearActorState`** always sends the removal, also for a fact set in an earlier load. It returns
  `True` when the removal was queued, `False` only for a bad `npc` or `key`.
- **`ClearActorStateForAll`** removes `key` from every actor of the playthrough: kept facts
  and this load's timed ones. Call it in your load script before you publish the loaded save's states
  again, so a kept fact from a later point of the playthrough does not survive loading an older save.
  Clear only your own plugin's keys. It returns `True` when the removal was queued, `False` only for a
  bad `key`. Removals and new facts reach the server in the order you call them.
- The C++ `setActorState` and `clearActorState` follow the same rules.

## Actions run in game

The action path for plugins: declare the action in `plugin.json` with `game.script`, run its server
handler, then do the game part in Papyrus.

```papyrus
Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
Bool Function CompleteRequest(String requestId, String status, String detail) Global Native
```

- `chim.dll` calls the global `OnChimAction` on the script the manifest names.
- Do not name parameters `action` or `actor`: Papyrus is case-insensitive, so they clash with the
  types `Action` and `Actor`.
- `asAction` is the wire name. For an action an NPC chose in dialogue, `akTarget` is the loaded actor
  nearest the player whose name the model gave as `target` (as `FindNearbyActor` finds it within 4,096
  units), or `None` when no such actor is near. `argsJson` holds the checked arguments and your `ActionOutcome` data.
- With `"confirmation": "ask"` the player sees Allow and Cancel first. Cancel or no answer
  ends the request as `skipped`, and `OnChimAction` is not called.
- Answer once with `CompleteRequest(requestId, status, detail)`: `succeeded`, `failed`, `skipped` or
  `unknown`; `detail` at most 200 bytes. No answer within 15 seconds gives `expired`.
- The result reaches the server's `plugin.action.completed`.

### Reading argsJson

```papyrus
String Function GetArgString(String argsJson, String name) Global Native
Int Function GetArgInt(String argsJson, String name, Int default) Global Native
Float Function GetArgFloat(String argsJson, String name, Float default) Global Native
Bool Function GetArgBool(String argsJson, String name, Bool default) Global Native
String Function GetSettingString(String argsJson, String name, String default) Global Native
Int Function GetSettingInt(String argsJson, String name, Int default) Global Native
Float Function GetSettingFloat(String argsJson, String name, Float default) Global Native
Bool Function GetSettingBool(String argsJson, String name, Bool default) Global Native
```

Papyrus has no JSON reader, so these read `argsJson` for you. They only parse text: any Papyrus
thread may call them, and no game needs to be loaded.

- `GetArgString` returns the top-level string `name`, such as `"target"`, `"item"` or a typed `string`
  or `enum` argument, or `""` when it is missing or not a string.
- `GetArgInt`, `GetArgFloat` and `GetArgBool` read a top-level typed argument the model filled in
  ([actions.md](actions.md#arguments-the-model-fills-in), [server-api.md](server-api.md#actions)) and
  return `default` when it is missing or of another type, with the same rules as `GetSetting*`.
- `GetSetting*` read `name` from the top-level `"settings"` object and return `default` when it is
  missing or of another type. `GetSettingInt` takes a JSON integer or a whole-number float,
  `GetSettingFloat` any number, `GetSettingBool` only `true` or `false`.
- Bad JSON, or `argsJson` longer than 4,096 bytes, gives `""` or `default`.

```papyrus
String itemName = CHIM_API.GetArgString(argsJson, "item")
Int amount = CHIM_API.GetSettingInt(argsJson, "amount", 1)
Int spins = CHIM_API.GetArgInt(argsJson, "spins", 1)
```

## Load hook

```papyrus
Function OnChimGameLoaded() Global
```

Name a Papyrus script in the manifest's top-level `"load_script"` (`^[A-Za-z_][A-Za-z0-9_]{0,63}$`,
see [layout.md](layout.md#load_script)). Once per game load or new game, `chim.dll` calls that
script's global `OnChimGameLoaded()`, with no arguments, on the game thread.

- It is called only while the plugin is enabled (`GetPluginStatus` 2). When the sync status arrives
  after the load is ready, the call comes when the status does.
- At most once per plugin and load. A load that ends first cancels it.
- This is where a plugin registers for most mod events: registrations do not survive a load, and this
  runs after every load and new game. It is a global function, so reach your quest or alias first and
  register on it (sample under [Plugin routes and asks](#plugin-routes-and-asks)).
- `CHIM_Ready`, `CHIM_PluginRemoved` and the `CHIM_PluginsReady` of a sync are sent before
  `OnChimGameLoaded` runs, so a registration made there never hears them for that load. To hear them,
  register in a quest's `OnInit` and a player alias's `OnPlayerLoadGame`, as for
  [Interact chooser actions](#interact-chooser-actions). In the load hook itself, read
  `GetPluginStatus` instead of waiting for `CHIM_PluginsReady`.
- The log shows `plugin_load_hook_called plugin=<id> script=<script>`, or
  `plugin_load_hook_refused` with a reason such as `script_unavailable` when the script is missing.

## Interact chooser actions

For a mod with **no server half** that wants an entry in CHIM's Interact chooser (CHIM Master Menu,
aiming at a reference). The player picks the entry; no AI or server code is involved. A plugin with a
server half uses [actions run in game](#actions-run-in-game) instead.

```papyrus
Int Function RegisterInteractAction(Form handler, String actionId, String description, Int targetFlags, Int itemRequirement, Float minValue, Float maxValue, Bool wholeNumber) Global Native
Bool Function UnregisterInteractAction(Form handler, String actionId) Global Native
Bool Function IsInteractActionPending(Form handler, String requestId, Int step) Global Native
Bool Function CompleteInteractAction(Form handler, String requestId, Int step, String status, String detail) Global Native
; On the handler form:
Event OnChimInteractAction(String requestId, Int step, String actionId, ObjectReference target, Form itemBase, Float value)
```

- Registrations last for one game load. A mod with no CHIM plugin has no load hook, so it registers in
  `OnInit` and in a player alias's `OnPlayerLoadGame`, and again whenever mod event
  `CHIM_InteractActionsReady` arrives.
- `actionId` is `namespace:action` in lowercase; the namespace `chim` is reserved. At most 32
  actions, 16 per handler.
- Answer with `CompleteInteractAction` within 15 seconds. `IsInteractActionPending` tells whether the
  step is still open.
- [CHIM_API.psc](CHIM_API.psc) lists every argument and return code. Working sample:
  [examples/interact-actions](../../examples/interact-actions/README.md).

## Player surroundings and input

```papyrus
Int Function GetHostilesNearPlayer(Float radius) Global Native
Actor Function FindNearbyActor(String name, Float radius) Global Native
Bool Function IsInputCaptured() Global Native
```

- `GetHostilesNearPlayer`: living, loaded actors within `radius` (1 to 8,192) of the player that are
  hostile or in combat; -1 for a bad radius or no game.
- `FindNearbyActor`: the loaded actor nearest the player whose display name is `name`, ignoring case
  and outer spaces: in the player's interior cell, or outdoors within `radius` (1 to 8,192). `"player"`
  or the player's own name returns the player; a living actor wins over a dead one. `None` when none
  matches.
- `IsInputCaptured`: `True` while a CHIM window has the keyboard. A hotkey mod should not act then.

## Plugin routes and asks

A Papyrus-only mod can reach its server half, or a model, without its own PHP.

```papyrus
Bool Function CallRoute(String pluginId, String method, String path, String queryJson, String bodyJson, String token) Global Native
Bool Function Ask(String pluginId, String askName, String argsJson, String token) Global Native
```

Neither waits. `token` is at most 128 bytes. `True` means the call was sent, and exactly one answer
event follows with your `token`. `False` means it was refused (bad arguments, no game loaded, or 16 calls and asks already
waiting); the reason is in the log.

- **`CallRoute`** calls a route your server half registered (`path` is what follows
  `/api/v1/plugin/<id>/`), like the C++ `callRoute`. The path is lowercased, because Papyrus may change
  a string's case; send case-sensitive values in `bodyJson`. `queryJson` is a JSON object of strings or
  `""`; `bodyJson` is any JSON value or `""`. JSON written in Papyrus has its literals and keys lowered,
  as for `SendContextEvent`.
  The answer is **`CHIM_RouteAnswered`**: `strArg` is `{"token", "plugin_id", "http_status",
  "route_status", "body"}` and `numArg` the route's status. `body` is the route's answer as JSON text;
  read it with `GetArgString(strArg, "body")`, then read its fields with `GetArgString` again. A body
  that would make `strArg` larger than 4 KiB is cut and `"truncated": true` is added.
  `http_status` 200 means the route ran; 404 the plugin is not enabled or has no such route; 0 no
  answer came (no connection, or a new load began).
- **`Ask`** asks one question your plugin declares in [`content.asks`](layout.md#content). `argsJson`
  is a JSON object of at most 2 KiB whose values fill the prompt's `{{name}}` placeholders. A `talk`
  ask answers a model's text; a `decide` ask answers one of its options, chosen by CHIM's decision
  model, or its fallback when no decision model answers (`source` then says `fallback`).
  The answer is **`CHIM_AskAnswered`**: `strArg` is `{"token", "plugin_id", "ask", "http_status",
  "status", "kind", "choice", "source", "error", "text"}`, every field but the two statuses a string,
  and `numArg` the status: 200 answered, 400 bad or missing args, 404 unknown ask or plugin not enabled,
  429 over the plugin's 12 asks a minute, 503 the model failed (talk only), 0 no answer came. A long
  `text` is cut to keep `strArg` within 4 KiB, with `"truncated": true`.

```papyrus
Scriptname ShrineAskSample extends Quest

; plugin.json has "load_script": "ShrineAskSample". Runs after every load and new game.
Function OnChimGameLoaded() Global
    ShrineAskSample handler = Quest.GetQuest("ShrineAskSampleQuest") as ShrineAskSample
    handler.RegisterForModEvent("CHIM_AskAnswered", "OnAskAnswered")
EndFunction

Function BlessPlayer(Actor priest)
    String args = "{\"priest\": \"" + priest.GetDisplayName() + "\"}"
    CHIM_API.Ask("shrine-blessings", "worthy", args, "bless-1")
EndFunction

Event OnAskAnswered(String eventName, String strArg, Float numArg, Form sender)
    If CHIM_API.GetArgString(strArg, "token") != "bless-1"
        Return
    EndIf
    If numArg == 200 && CHIM_API.GetArgString(strArg, "choice") == "yes"
        Debug.Notification("The shrine accepts you.")
    EndIf
EndEvent
```

## Mod events

Register with `RegisterForModEvent` in your [load hook](#load-hook), `OnChimGameLoaded`:
registrations do not survive a load, and the hook runs after every load and new game. `CHIM_Ready`,
`CHIM_PluginRemoved` and a sync's `CHIM_PluginsReady` come before the hook, so register for those in
`OnInit` and `OnPlayerLoadGame` ([load hook](#load-hook)). The signature is `Event OnX(String eventName, String strArg, Float numArg, Form sender)`
unless stated.

| Event | When | Arguments |
|---|---|---|
| `CHIM_Ready` | Once per load or new game, when `CHIM_API` accepts calls | `strArg` = the game client id, `chim` for CHIM; `numArg` = 1 |
| `CHIM_PluginsReady` | After each sync that did not fail, and after status changes the server pushes | `numArg` = enabled plugins |
| `CHIM_PluginRemoved` | A plugin's mod folder is gone (once per removal), after `CHIM_Ready` | `strArg` = plugin id. A mod uninstalled whole takes its scripts with it, so a plugin does not hear its own removal; another plugin can react, such as one that used the removed plugin's features. |
| `CHIM_PluginTurnResult` | A `RequestTurn` ended | [Above](#events-and-turns) |
| `CHIM_RouteAnswered`, `CHIM_AskAnswered` | A `CallRoute` or `Ask` was answered | [Above](#plugin-routes-and-asks) |
| `CHIM_Plugin_<snake id>_<name>` | Your server half called `game()->sendModEvent()` | `strArg` = JSON object, `numArg` = number |
| `CHIM_Plugin_<snake id>_SettingsChanged` | A save changed your enabled plugin's settings | `strArg` = changed names, comma-joined; `numArg` = how many ([above](#hear-a-settings-change)) |
| `CHIM_Confirmed` | The player answered `Confirm` | [Above](#player-confirmation) |
| `CHIM_InteractActionsReady` | Once per load, when Interact actions may register | `numArg` = 1 |
| `CHIM_ServerConnected`, `CHIM_ServerLost` | The server connection comes up or goes away | none |
| `CHIM_LineSpoken` | An AI line starts (NPC, the player's voiced line, or narration) | `strArg` = the line; `sender` = the speaker, `None` for the narrator; `numArg` = flags: 1 always, plus 2 when CHIM sent the line's subtitle to the game (set even when the player turned the game's subtitles off), plus 4 when an NPC, object NPCs included, said it to another NPC. A background conversation line is 5 without a subtitle, or 7 when Background Subtitles dispatched one. Older builds send 0. Test a flag with `Math.LogicalAnd(numArg as Int, 2)`. A background line with no audio is never sent. |
| `CHIM_LineEmotion` | Only with `[LipSync] DCMFEmotions=1`, DCMF loaded and not VR: an NPC AI line starts with an emotion other than the one already sent for that NPC, and `neutral` `[LipSync] ExpressionHoldSeconds` after the NPC's last line ends, unless a next line comes first | `strArg` = the emotion in lower case: the server's canonical one (`happy`, `sad`, `angry`, `fearful`, `surprised`, `puzzled`, `disgusted`, `neutral`) when it resolved the mood, otherwise the model's own word; `neutral` at the end; `numArg` = strength from 0 to 1 (0.33 weak, 0.66 medium, 1 strong, or the server's resolved `speech.expression.intensity`), 0 at the end; `sender` = the NPC. The lines of one reply with the same emotion send it once, with no `neutral` in between |
| `CHIM_MenuOpened`, `CHIM_MenuClosed` | A game or SKSE menu opens or closes | `strArg` = menu name |
| `CHIM_MemoryAdded` | NPC memories were stored (`game_events` `memory`) | `strArg` = `{"source", "gamets", "memories": [{"id", "character_id", "type", "text"}]}`, at most 5 memories; `numArg` = how many were stored; `sender` = the first memory's NPC |
| `CHIM_DiaryWritten` | A diary entry was written (`diary`) | `strArg` = `{"source", "entry_id", "character_id", "gamets", "text"}`; `source` is `requested`, `wait` or `player`; `sender` = the writing NPC, `None` for the player |
| `CHIM_PlanFinished` | An NPC plan or NPC script ended (`plan`) | `strArg` = `{"plan_id", "kind", "status", "reason", "origin"}`; `kind` is `plan` or `script`; `numArg` = 1 completed, 0 otherwise; `sender` = the plan's NPC, `None` for a script |
| `CHIM_SpeechStarted`, `CHIM_SpeechStopped` | An NPC AI line starts or stops playing | `Event OnX(Form npc)` |

The `game_events` events are sent once per happening, only while an enabled plugin lists them in
[`game_events`](layout.md#game_events), at most 8 every 10 seconds. `strArg` is a JSON object of at most
4 KiB; long texts are cut to fit. `sender` is `None` when the NPC is not loaded.

### Pass another mod's events to CHIM

CHIM hears only `CHIM_API` calls, not other mods' SKSE mod events. To use one, register for it in your
own script and send it on as one of your event types. An `event` trigger then turns it into an
automation ([automations.md](automations.md#triggers)).

```papyrus
Scriptname MyModBridge extends Quest

; plugin.json: "load_script": "MyModBridge", and an event type "object_placed" with the role "placer".
Function OnChimGameLoaded() Global
    MyModBridge bridge = Quest.GetQuest("MyModBridgeQuest") as MyModBridge
    bridge.RegisterForModEvent("OtherMod_OnObjectPlaced", "OnObjectPlaced")
EndFunction

; The arguments must match what the other mod sends; this is the plain mod event form.
Event OnObjectPlaced(String eventName, String strArg, Float numArg, Form sender)
    If !sender
        Return
    EndIf
    Actor[] actors = new Actor[1]
    actors[0] = Game.GetPlayer()
    String[] roles = new String[1]
    roles[0] = "placer"
    CHIM_API.SendContextEvent("plugin.my-mod.object_placed", actors, roles, "{\"text\": \"The player set up a " + sender.GetName() + ".\"}")
EndEvent
```

- Register in the load hook: registrations do not survive a load.
- Without the other mod nothing is sent, so the bridge needs no hard dependency.

## Testing

For automated testing only. Off by default; never ship a `chim.ini` with it set.

```ini
[Dev]
TestInputFolder=C:\ChimTestInput
```

While a game is loaded, `chim.dll` checks the folder once a second. It takes the oldest `.txt` file
(by write time), at most 1,000 bytes of UTF-8, deletes it and sends its trimmed text as if the player
typed it in CHIM's chat and pressed Send: to the NPCs, the narrator or the assistant, whoever the
chat would talk to now. One file is sent per check. An empty file is just deleted; a larger file is
deleted and dropped. Files wait while no game is loaded.

The log shows `dev_test_input_sent bytes=<n>`, or `dev_test_input_dropped reason=<reason>`
(such as `no_target` when nobody could hear the line). The key is read at startup.

## C++ API

For SKSE plugins. Header: [CHIM_API.h](CHIM_API.h).

1. At `kPostLoad`, register a listener for sender `"CHIM"`.
2. At `kPostPostLoad`, `chim.dll` sends one message: type `ChimApi::MESSAGE_INTERFACE`
   (`0x43484931`, "CHI1"), data `const ChimApi::ChimApiV1*`.
3. Keep the pointer; it stays valid until the game exits. No message means no CHIM.

```cpp
#include "CHIM_API.h"

// The table chim.dll sends once at kPostPostLoad.
static const ChimApi::ChimApiV1* g_chim = nullptr;

// Hears pushes for "my-mod" on the game thread.
void onPush(ChimApi::PushKind argKind, const char* argName, const char* argJson, void*) {
    if (argKind == ChimApi::PushKind::ACTION) {
        // Read request_id from argJson, run the action, then g_chim->completeRequest(requestId, "succeeded", "");
    }
}

// Takes the table and adds the listener.
void onChimMessage(SKSE::MessagingInterface::Message* argMessage) {
    if (argMessage->type == ChimApi::MESSAGE_INTERFACE && argMessage->data && argMessage->dataLen >= sizeof(ChimApi::ChimApiV1)) {
        g_chim = static_cast<const ChimApi::ChimApiV1*>(argMessage->data);
        g_chim->addPushListener("my-mod", onPush, nullptr);
    }
}

// At kPostLoad: SKSE::GetMessagingInterface()->RegisterListener(ChimApi::SENDER_CHIM, onChimMessage);
```

- Each table entry follows the rules of the matching Papyrus function (the names differ, such as
  `findNearbyActor` for `FindNearbyActor`); the header says which.
  `requestTurn` takes a `TurnResultCallback` for the result. `argString`, `argInt`, `argFloat` and
  `argBool` read an action's `args_json` like `GetArgString`, `GetArgInt`, `GetArgFloat` and `GetArgBool`.
- `addPushListener(pluginId, …)` receives your plugin's mod events and actions, and the
  `game_events` it lists, as `MOD_EVENT` with the full name (such as `CHIM_MemoryAdded`). While you have a
  listener, your game-script actions come to it instead of `OnChimAction`; answer with
  `completeRequest`. The manifest still needs `game.script`. After a settings save it also gets
  `MOD_EVENT` named `SettingsChanged`, with json `{"str_arg": "<names>", "num_arg": <count>}`
  ([above](#hear-a-settings-change)).
- `pluginSettingInt`, `pluginSettingFloat` and `pluginSettingBool(id, key, defaultValue)` read a
  plugin setting like `GetPluginSettingInt`, `GetPluginSettingFloat` and `GetPluginSettingBool`, from
  any thread. They were added after level 1's first fields: check `size` before you read them.
- `callRoute(pluginId, method, path, queryJson, bodyJson, callback, context)` calls your server
  half's route (`path` is what follows `/api/v1/plugin/<id>/`), at most 64 KiB and 16 calls waiting.
  The callback gets the HTTP status, the route's status and its JSON body.
- `ask(pluginId, askName, argsJson, callback, context)` answers through the same `RouteCallback` as
  `callRoute`.
- Threads: functions may be called from any thread unless the header says "game thread only".
  Callbacks run on the game thread; keep them short and do not throw. Strings passed to callbacks are
  valid only during the call.
- The table starts with `size` (the `sizeof` the struct `chim.dll` built) and `level` (the same value as
  `GetApiLevel()`). It only gains fields at the end: check `size` before you read a field added after
  level 1.

### Ask for a turn or call a route from C++

```cpp
// Hears how the turn ended: 1 spoken, 0 skipped, -1 failed.
void onTurnResult(int argResult, const char* argReason, void*) {
    SKSE::log::info("wound turn: {} {}", argResult, argReason);
}

// Hears the route's answer; bodyJson is valid only during the call.
void onRouteAnswer(int argHttpStatus, int argRouteStatus, const char* argBodyJson, void*) {
    SKSE::log::info("say route: {} {} {}", argHttpStatus, argRouteStatus, argBodyJson);
}

// An AI line about plugin.my-mod.wound, also during a fight.
void cryOut(RE::Actor* argNpc) {
    if (g_chim && !g_chim->requestTurn(argNpc, "plugin.my-mod.wound", R"({"part":"arm"})", true, onTurnResult, nullptr)) {
        SKSE::log::info("wound turn refused; chim.log says why");
    }
}

// A fixed line through the server half's POST route "say".
void sayFixedLine(const char* argNpcName) {
    const auto body = std::string(R"({"npc":")") + argNpcName + R"("})";
    if (g_chim) {
        g_chim->callRoute("my-mod", "POST", "say", "", body.c_str(), onRouteAnswer, nullptr);
    }
}
```

The server half for both, in `plugin.json` and the entry class:

```json
"event_types": {"wound": {"description": "An NPC was wounded.", "fields": {"part": {"type": "string", "description": "Where."}}}},
"hooks": ["plugin.turn.requested"]
```

```php
$registrar->filter(Hooks::PLUGIN_TURN_REQUESTED, static fn (TurnRequestedPayload $turn): TurnRequestedPayload =>
    $turn->name() === 'wound' ? $turn->speak('Cry out in pain.', ['max_words' => 8]) : $turn->skip('not_mine'));
$registrar->route('POST', 'say', $sayHandler);  // as in server-api.md, "Make an NPC speak from the game"
```

`requestTurn` needs that filter: without it the turn is skipped as `unsupported`. The route is in
[server-api.md](server-api.md#make-an-npc-speak-from-the-game).

### Form-id entries

Each entry that takes an `RE::Actor*` or `RE::TESForm*` has a twin that takes the form's runtime id
(load order included), for a DLL that does not use CommonLibSSE. An id that is 0 or not a loaded
actor (or form, for a handler) counts as a null pointer.

| Entry | Twin of |
|---|---|
| `formIdOf(plugin, localId)` | Gives the runtime id of `localId` in a game file, such as `("Skyrim.esm", 0x14)`; 0 when the file is not loaded. |
| `sendContextEventById` | `sendContextEvent`, with `actorFormIds` |
| `requestTurnById`, `setMouthBusyById`, `isMouthBusyById` | `requestTurn`, `setMouthBusy`, `isMouthBusy` |
| `setAnimationBusyById`, `isAnimationBusyById`, `setLockedById`, `isLockedById` | `setAnimationBusy`, `isAnimationBusy`, `setLocked`, `isLocked` |
| `beginOverrideById`, `releaseActorById`, `confirmById` | `beginOverride`, `releaseActor`, `confirm` |
| `setActorStateById`, `clearActorStateById` | `setActorState`, `clearActorState` |
| `findNearbyActorId` | `findNearbyActor`; answers the actor's id, 0 for none |
| `registerInteractActionById`, `unregisterInteractActionById`, `isInteractActionPendingById`, `completeInteractActionById` | The Interact chooser entries, by the handler form's id |

They are part of level 1, so `size` always covers them in this release.

## Wire messages

What `chim.dll` and chim send each other for plugins. Authors never send these; they are here for
CHIM client and server developers. Actors are `{"plugin": "<game file>", "refid": "<local id>"}` with the
`character_id` next to them.

**Server to game:** RPC calls on the game socket, each with `playthrough_id`, `session_id`,
`plugin_id` and `request_id`. A call for another load answers `not_in_game`; others answer
`{"accepted": true}` and the work runs on the game thread.

| Method | Game does |
|---|---|
| `plugin.notify` | HUD line, optionally a chat line |
| `plugin.turn` | Waits for the floor, then asks for the turn: `length` `short` (`dialogue.plugin_turn`) or `full` (a `dialogue.request` with `plugin_turn: {turn_id, character_id}`); narrator turns use trigger kind `plugin` |
| `plugin.action` | Runs an action in game ([above](#actions-run-in-game)) |
| `plugin.mod_event` | Sends `CHIM_Plugin_<snake>_<name>` |
| `plugin.override` | Begins or ends a scoped override |
| `plugin.say`, `plugin.interrupt` | Queues a fixed line; stops speech |
| `plugin.letter`, `plugin.director` | Gives a letter; plays a Director scene |
| `plugin.core_event` | Sends one `game_events` event: `event`, `str_arg`, `num_arg`, `sender` (an actor, optional) and `plugin_ids` (whose C++ listeners also get it). `plugin_id` is `chim-core`. |

**Game to server:**

| Path or type | Sent when |
|---|---|
| `POST /api/v1/plugins/sync`, `PUT /api/v1/plugins/upload/…`, `POST …/install`, `POST /api/v1/plugins/sync/problem` | Sync ([sync.md](sync.md)) |
| `dialogue.plugin_turn_request` on `POST /api/v1/dialogue/request` | `RequestTurn`. Answers 202 accepted (a short line follows), 200 `skipped`, or 200 `started` with `length: full` (a `plugin.turn` with the same `turn_id` follows). |
| `POST /api/v1/plugins/turn-result` | A turn the game ended itself: `skipped` or `failed` with a reason |
| `POST /api/v1/plugins/action-result` | `CompleteRequest`, a cancelled confirmation or an expired action, once per request |
| `POST /api/v1/plugins/override`, `POST /api/v1/plugins/actor-state` | `BeginOverride`/`EndOverride`/`SetMouthBusy`/`SetLocked`; `SetActorState`/`ClearActorState` (`ttl_seconds` 0 with a `text` keeps the fact for the playthrough; an empty `text` removes it) |
| `POST /api/v1/plugins/route` | `callRoute`, `CallRoute` |
| `POST /api/v1/plugins/ask` | `ask`, `Ask`: `{plugin_id, ask, args}`, answered `{status, body}` like a route. Sent outside the ordered queue, since the server waits for the model. |

**Status push:** a `plugins.status` notification on the game socket, with each changed plugin's
`{state, code, version, source, reason, message}` and, when they changed, its settings without
secrets, plus `changed`: `{"<id>": [changed setting names]}` after a settings save. The game updates its
cache, sends `CHIM_PluginsReady` and, for `changed`, `CHIM_Plugin_<snake id>_SettingsChanged`.
