# NPC actions without PHP

A plugin can give NPCs new actions with only a JSON file and a Papyrus script. The model picks the
action in dialogue, CHIM calls your script, and your script reports what happened. No `entry` class,
`autoload` or PHP is needed.

## The plugin folder

```text
Data/
  Scripts/MyModChim.pex
  CHIM/Plugins/my-mod/
    plugin.json
    assets/actions.json
```

`plugin.json` has no `entry`. It only points `content.actions` at the file:

```json
{
  "id": "my-mod",
  "name": "My Mod",
  "version": "1.0.0",
  "api": "^1.0",
  "content": {"actions": "assets/actions.json"}
}
```

A plugin that also has `hooks`, `actions` (PHP actions) or `workers` still needs `entry` and
`autoload` ([layout.md](layout.md#pluginjson)).

## actions.json

```json
{
  "actions": [
    {
      "id": "heal",
      "label": "Heal",
      "description": "Heal the player with a potion when they are hurt.",
      "script": "MyModChim",
      "params": {"target": ""},
      "confirmation": "ask",
      "rules": {"forbid_state": ["in_combat"]},
      "settings": {
        "amount": {"type": "integer", "default": 50, "min": 1, "max": 500, "label": "Health restored"}
      }
    }
  ]
}
```

At most 64 actions. The model and the game see the wire name `<plugin id with - as _>_<id>`, here
`my_mod_heal`.

| Key | Required | Rule |
| --- | --- | --- |
| `id` | yes | 1 to 41 lowercase letters, digits or `_`, starting with a letter. |
| `description` | yes | What the model is told the action does and when to use it. At most 500 characters. |
| `script` | yes | The Papyrus script whose `OnChimAction` runs the action. |
| `label` | no | Shown in the Actions tab. At most 80 characters. |
| `summary` | no | The one line the model sees in its action list (also shown in the Actions tab), so write what the NPC does and when, such as "Agree to join the player as a follower when they ask". At most 240 characters. The default is taken from `description`. |
| `return_message` | no | Told to the NPC when the action succeeded. Tokens: `{{npc}}` `{{player}}` `{{target}}` `{{item}}` `{{result}}`. At most 240 characters. |
| `category` | no | `movement`, `companion`, `combat`, `trade`, `items`, `social`, `services`, `crime`, `books_music`, `narrator` or `custom` (default). |
| `available_to` | no | `["npc"]`, `["follower"]` or both (default). The same as `rules.available_to`; when both are set, the rule wins. A content action is picked on an NPC's line and its script gets that NPC as `akActor`, so it has no `narrator`; a narrator's action is a [PHP action](layout.md#actions) with `available_to` `narrator`. |
| `params` | no | `{"target": "instruction"}`, `{"item": "instruction"}` or both. An empty instruction uses the standard one. The decision model fills `target` with the name of a living NPC nearby. Any other name is a typed argument the model fills in ([below](#arguments-the-model-fills-in)). |
| `item_options` | no | Up to 24 different one-line texts of at most 60 characters the decision model may choose for `item`, such as `["Archer", "Mercenary"]`. Without it the model can only choose the action without an item. |
| `confirmation` | no | `ask` shows Allow and Cancel in game first; `none` (default) does not. PHP actions in `plugin.json` take the same two values ([skyrim.md](skyrim.md#player-confirmation)). |
| `rules` | no | When the action is offered (below). |
| `enabled` | no | `false` ships the action switched off. Default `true`. |
| `settings` | no | Values the player can change (below). |
| `replaces` | no | Up to 8 built-in action names this action stands in for, such as `["make_follower"]` (below). |
| `on_rechat` | no | `true` also offers the action on Rechat follow-ups (below). Default `false`. |

Any other key refuses the file. A refused file shows on Server Plugins with every problem listed.

### Rules

Rules only hide an action. All fields are optional:

| Field | Values |
| --- | --- |
| `available_to` | `["npc"]` or `["follower"]`. Wins over the action's own `available_to` key. |
| `require_state` / `forbid_state` | Any of `in_combat`, `weapon_drawn`, `sitting`, `sleeping`, `sneaking` (the answering NPC) |
| `require_actor_state` / `forbid_actor_state` | Up to 8 plugin state keys `<plugin id>.<name>` set on the answering NPC with `CHIM_API.SetActorState` |
| `require_game_faction` / `forbid_game_faction` | Up to 16 game factions the answering NPC is in right now, as `<game file>:<local form id>` ([form ids](layout.md#form-ids)), such as `Skyrim.esm:0005C84E` (CurrentFollowerFaction) |
| `require_player_state` / `forbid_player_state` | Up to 8 of `in_combat`, `weapon_drawn`, `sneaking` (read from the game on every line) or plugin state keys set on the player |
| `location_type` | `interior` or `exterior` |
| `allow_locations` / `deny_locations` | Part of a location name, any case. Up to 32 names of at most 64 characters. |
| `hours_from` / `hours_to` | In-game hours 0 to 23, set together. May wrap past midnight. |
| `allow_npcs` / `deny_npcs` | NPC names. Up to 32 names of at most 64 characters. |
| `allow_knowledge_tags` / `deny_knowledge_tags` | The NPC's Oghma knowledge tags (its NPC page), not game factions. Up to 32 tags of at most 64 characters. |
| `cooldown_seconds` | Real seconds before the same NPC is offered it again, 0 to 86,400 |

No rule tests the type of place (`Inn`, `City`, `Farm`): `location_type` is only `interior` or
`exterior`, and `allow_locations` matches names. To run something when the player arrives at any place
of a type, use an `enter` trigger with `place_type` ([automations.md](automations.md#triggers)).

An unreported NPC state hides a `require_state` action and keeps a `forbid_state` one. Plugin states,
factions and player states work the same way: anything not set or not reported right now hides a
"require" action and keeps a "forbid" one. Actions are offered on the player's own lines. On Rechat
follow-ups (NPCs talking on without the player) only actions with `on_rechat: true` are offered, to the
NPC who speaks that line, with the same switch, rules and cooldown. The chosen action runs through your
script's `OnChimAction` exactly as on a player's line.

- `available_to: ["follower"]` is the player-teammate rule: it offers the action only to NPCs the game
  reports as the player's teammates on that line.
- The faction rules read the factions the game reports for the answering NPC on that very line (rank 0
  or higher), so they follow the game without your script publishing anything. The form id is the
  local one, without the load order digits and without `0x`; a light plugin keeps its low 3 digits
  ([form ids](layout.md#form-ids)).

### Rules that follow your mod's state

Publish what your mod knows about an NPC with `CHIM_API.SetActorState`, then gate actions on it:

```papyrus
; After your mod recruits npc:
CHIM_API.SetActorState(npc, "my-mod.follower", "Follows the player with My Mod.", 3600)
; After it dismisses npc:
CHIM_API.ClearActorState(npc, "my-mod.follower")
```

```json
{"id": "recruit", "rules": {"forbid_actor_state": ["my-mod.follower"]}}
{"id": "dismiss", "rules": {"require_actor_state": ["my-mod.follower"]}}
```

The text also appears in nearby NPCs' prompts. With a lifetime of 1 to 3600 seconds a state ends then,
or on a game load. With a lifetime of `0` it stays until you clear it, for the whole playthrough, also
across game loads:

```papyrus
CHIM_API.SetActorState(npc, "my-mod.follower", "Follows the player with My Mod.", 0)
```

A kept state does not know about save files: after loading an older save it may describe something that
is no longer true. Clear it and publish it again on every load with a load script (below);
`CHIM_API.ClearActorStateForAll(key)` removes a key from every actor at once.

### Player state

Set facts on the player the same way (`CHIM_API.SetActorState(Game.GetPlayer(), ...)`) and gate actions on
them with `require_player_state` / `forbid_player_state`:

```json
{"id": "share_food", "rules": {"require_player_state": ["my-mod.hungry"], "forbid_player_state": ["in_combat"]}}
```

### A script that runs on every game load

Name a Papyrus script in `plugin.json` and CHIM calls its global `OnChimGameLoaded()` once after each
game load (and a new game), when your plugin is enabled:

```json
{"id": "my-mod", "load_script": "MyModChim", "content": {"actions": "assets/actions.json"}}
```

```papyrus
Function OnChimGameLoaded() Global
    ; Start from nothing, then publish the states your rules read for the save that was just loaded.
    CHIM_API.ClearActorStateForAll("my-mod.follower")
    ; ... CHIM_API.SetActorState(npc, "my-mod.follower", "Follows the player with My Mod.", 0) for each follower
EndFunction
```

### Replacing built-in actions

List built-in action names in `replaces` when your action does the same job with your mod. While your
action is offered to an NPC (switched on and passing its rules), the listed built-ins are not offered to
that NPC on that line, so the model cannot pick the built-in instead:

```json
{"id": "recruit", "replaces": ["make_follower"], "rules": {"forbid_actor_state": ["my-mod.follower"]}}
```

The Actions tab shows "Replaced by plugin" on the built-in, and the player can turn the replacement off
with **Replace built-in actions** on your action's Behaviour tab. Offer Preview shows a replaced built-in
as "Replaced". Names must be built-in action names; any other name refuses the file.

### Settings

Up to 8 per action. Names are 1 to 32 lowercase letters, digits or `_`, starting with a letter.

| Type | Keys |
| --- | --- |
| `integer` | `default`, `min`, `max` (whole numbers, at most 1,000,000 apart) |
| `number` | `default`, `min`, `max` (each within ±1,000,000) |
| `boolean` | `default` |
| `string` | `default`, optional `min` and `max` length (max 200) |
| `enum` | `default`, `options` (1 to 16 different texts of at most 40 characters) |

Each may have a `label` (60 characters) and a `description` (200 characters), the same two fields as
[plugin settings](layout.md#settings). The player sees them on the action's **Behaviour** tab and can
change or reset them.

### Arguments the model fills in

Besides `target` and `item`, `params` may declare up to 8 typed arguments, such as a position, an
amount or a mode:

```json
"params": {
  "target": "",
  "position": {"type": "enum", "options": ["front", "side", "back"], "default": "front", "description": "Where to stand."},
  "spins": {"type": "integer", "min": 1, "max": 5, "required": true, "description": "How many spins."}
}
```

Names are 1 to 32 lowercase letters, digits or `_`, starting with a letter, and not `settings`.

| Key | Rule |
| --- | --- |
| `type` | `integer`, `number`, `boolean`, `string` or `enum` |
| `description` | What the model is told to write, at most 300 bytes |
| `required` | `true` refuses the action when the model leaves it out. Default `false`. |
| `default` | The value an optional argument takes when the model leaves it out. Without one it is left out of `argsJson`. A required argument has no default, and a default must fit the argument's own rules. |
| `min`, `max` | For `integer` (whole numbers) and `number`, each within ±2,147,483,647 |
| `max_length` | For `string`: 1 to 200 characters, default 200. A value is also never over 200 bytes. |
| `options` | For `enum`: 1 to 16 different one-line texts of at most 200 bytes, without `;` |

The model sees each one on the action's line and writes the chosen action's values in the reply field
`action_args`, such as `spins=3; position=side`. CHIM checks every value before the script runs: the
type, `min` and `max`, the `enum` options (any case) and the length. A value that does not fit, or a
missing required argument, refuses the action: the NPC still speaks its line, nothing runs, and CHIM's
log says why. Names the action does not declare are ignored.

## Your script

```papyrus
Scriptname MyModChim Hidden

Function OnChimAction(String requestId, String asAction, Actor akActor, ObjectReference akTarget, Float value, String argsJson) Global
    ; argsJson is {"target": "Lydia", "spins": 3, "settings": {"amount": 50}}
    ; akTarget is the loaded actor named "Lydia" nearest the player, or None when none is near.
    Actor patient = akTarget as Actor
    If !patient
        patient = CHIM_API.FindNearbyActor(CHIM_API.GetArgString(argsJson, "target"), 2048.0)
    EndIf
    Int amount = CHIM_API.GetSettingInt(argsJson, "amount", 50)
    Int spins = CHIM_API.GetArgInt(argsJson, "spins", 1)
    ; ...do the work...
    CHIM_API.CompleteRequest(requestId, "succeeded", "healed " + amount + " health")
EndFunction
```

- `argsJson` holds the `params` the model filled in, typed arguments as JSON numbers, `true`/`false`
  or text, and the current `settings`, at most 4 KiB. Read it with
  `CHIM_API.GetArgString(argsJson, "target")`, `GetArgInt`, `GetArgFloat` and
  `GetArgBool(argsJson, name, default)`, and `GetSettingInt`, `GetSettingFloat`, `GetSettingBool` and
  `GetSettingString(argsJson, name, default)`.
- `akTarget` is the loaded actor nearest the player whose name the model gave as `target`, within 4,096
  units, or `None`. The name stays in `argsJson` either way. `CHIM_API.FindNearbyActor(name, radius)`
  finds any other actor by name.
- Answer within 15 seconds with `CHIM_API.CompleteRequest(requestId, status, detail)`: `succeeded`,
  `failed`, `skipped` or `unknown`; `detail` at most 200 bytes.
- When the player cancels the Allow/Cancel question, the script is not called and the NPC is told so.
- The result goes into the NPC's next prompt.

## What the player can change

In the Actions tab the player can edit the text, switch the action on or off, turn Ask on or off,
change its category, cooldown, rules and settings, and reset each to your values. Their edits are kept
when you ship a new version; your new values become the defaults. There is no Delete: the player
disables or uninstalls the plugin instead.
