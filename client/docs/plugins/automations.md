# Automations

An **automation** is a saved NPC script and the triggers that start it. A plugin can ship them in
files (`content.scripts` and `content.triggers`, [layout.md](layout.md#content)) or make them from PHP
while it runs (`core()->automations()`, [server-api.md](server-api.md#automations)). They are the same
automations the player and the CHIM assistant make, and they show on the Automations page.

## A script

```json
{"name": "welcome", "description": "An NPC walks up to the player and welcomes them.",
 "params": [{"name": "who", "type": "actor", "default": {"role": "innkeeper"}}],
 "program": [
   {"type": "approach", "actor": {"param": "who"}, "target": "player", "on_fail": "skip"},
   {"type": "say", "actor": {"param": "who"}, "mode": "improvise", "text": "Welcome the player in."}
 ]}
```

| Field | Rule |
|---|---|
| `name` | 1 to 40 letters, digits, spaces, `_`, `'` or `-`, no dot. CHIM stores it as `<plugin id>.<name>`. |
| `description` | Up to 300 characters. |
| `params` | Up to 10 `{name, type, default, description?}`. `type` is `string`, `int`, `float`, `bool`, `actor`, `form` or `place`. Every parameter needs a `default`. |
| `program` | A list of nodes, run in order. At most 200 nodes. |

`{"param": "who"}` stands for an argument wherever a value goes. An `actor` or `place` parameter goes
in as its text under the keys `actor`, `target`, `actor_name`, `form` and `place`, and an `actor` one as
`{"actor": ...}` anywhere else. A `form` parameter goes in as its text under `form` and as
`{"form": ...}` anywhere else, so `"furniture": {"param": "seat"}` works. A `form` argument may also be
a whole form id number, as Papyrus `GetFormID()` gives it; it needs no plugin, since the game looks it
up as loaded. Text is replaced whole.

## Values

| Value | Means |
|---|---|
| A number, text, `true`, `false`, a list | Itself |
| `{"actor": "Hulda"}` | An NPC CHIM knows, by name. `"player"` is the player. |
| `{"role": "innkeeper"}` | The nearest NPC with that role around the player when the script starts: `innkeeper`, `merchant`, `guard`, `trainer` or `follower` (below) |
| `{"ref": "player"}` | The player |
| `{"form": "Skyrim.esm:0x0001A66E"}` | Any form by game file and [local form id](layout.md#form-ids) (`0x` optional; load order digits are ignored); `"0xFF000ABC"` for one made in game |
| `{"var": "name"}` | A variable's value |
| `{"none": true}` or `null` | Papyrus None |

**Roles.** A role works as the NPC who acts (`actor` of a step), in a power node's NPC, and anywhere a
value goes, and as the argument or default of an `actor` parameter. When the script starts, CHIM asks
the game who is near the player (the same interior cell, or about 60 metres outdoors) and takes the
nearest one whose class or name gives the role; for `guard` and `merchant` the game's own flag counts
too. `follower` is the player's current follower, by the game's own follower check. With several
followers, the one nearest the player acts; with none near, the run is refused. Someone CHIM does not
know yet is registered first. With no one of that role near, the run is refused, and a trigger records
it as skipped. A role cannot be a step's `target`.

## Nodes

| Node | Key fields | Default `on_fail` |
|---|---|---|
| `papyrus` | `script`, `function`, `self?`, `args?` (every parameter, in order), `into?`, `timeout_s?` (default 30, up to 600) | `abort` |
| `console` | `command`, `self?` | `abort` |
| `set` | `var`, and `value` or `add` | `abort` |
| `log` | `text` | `abort` |
| `wait` | `seconds` (1 to 3,600 real seconds) or `minutes` (game minutes) | `skip` |
| `wait_until` | `cond`, `timeout_s`, `poll_ms?` (250 or more, default 500) | `skip`: a timeout goes on |
| `travel` | `actor`, `place` | `retry`, twice |
| `stay` | `actor`, `place`, `minutes` | `retry`, twice |
| `say` | `actor`, `text`, `mode` (`line` or `improvise`) | `skip` |
| `approach` | `actor`, `target` (an NPC name, `"player"`, `{"form": ...}` or `{"var": ...}`) | `retry`, twice |
| `give` | `actor`, `target`, and `item` with `count`, or `note {title, body}` | `retry`, twice |
| `follow_player` | `actor` | `retry`, twice |
| `sit` | `actor`, `furniture` | `retry`, twice |
| `stand` | `actor` | `abort` |
| `decide` | `question`, `options` (2 to 8), `about?`, `into` | `abort`, but it always answers: its first option when no model does |
| `ask` | `prompt`, `into`, `max_words?` (1 to 200, default 40) | `abort` |
| `remember` | `npc`, `text` | `abort` |
| `event` | `event_type`, `text?`, `fields?`, `actors?` (`[{npc, role?}]`) | `abort` |
| `narrate` | `text`, `mode?` (`line` or `improvise`) | `abort` |
| `state` | `npc`, `key`, `value?`, `minutes?` (1 to 60) | `abort` |
| `if` | `cond`, `then`, `else?` | `abort` |
| `repeat` | `times` (1 to 100) or `until` (at most 500 rounds), `body` | `abort` |
| `parallel` | `branches` (2 to 6 lists), `join?` (`all` or `any`) | `abort` |

`decide`, `ask`, `remember`, `event`, `narrate` and `state` are the CHIM powers: they use CHIM itself,
as a plugin can.

`approach` walks to an actor by name, or to a placed object: `"target": {"form": ...}` or
`{"var": ...}` (a reference a `papyrus` node returned, such as one it placed). `sit` makes the NPC use
one piece of furniture (`{"form": ...}` or `{"var": ...}` with a free sitting marker, such as a chair,
bench or camp stool) and is done once it sits. The NPC stays seated, also while it speaks, until a
`stand` for it or the end of the script, however it ends: then it gets up. A follower can `sit`,
`approach` an object (it waits there and follows again after) and `approach` the player; `give`,
`follow_player` and `approach` to another actor refuse a follower. A bedroll is not a seat.

Every node takes `on_fail`: `abort` (the script ends failed), `skip` (go on with the next node) or
`retry`. NPC steps (`travel`, `stay`, `wait`, `say`, `approach`, `give`, `follow_player`, `sit`) also
take `retries` (0 to 3) and `timeout_minutes`; on any other node `retry` acts as `abort`. Without
`on_fail`, `travel`, `stay`, `approach`, `give`, `follow_player` and `sit` retry twice, `wait`, `say`
and `wait_until` skip, and every other node aborts. Conditions are `{"left", "op", "right"}` with `==`, `!=`, `<`,
`<=`, `>` or `>=`, `{"left"}` alone, or `{"all": [...]}`, `{"any": [...]}` and `{"not": {...}}`, up to 3
deep; an operand may be `{"call": {script, function, self?, args?}}`.

The table above is a summary. Every field, the powers and worked examples are in the assistant's
script reference, [script-help.md](../../../server/managers/NpcPlanManager/script-help.md) (topics
`language`, `powers`, `examples`), in the CHIM repository outside these docs. Its JSON shapes are
the ones above; ignore the `npc_script` tool names.

## Triggers

```json
{"script": "welcome", "event": "enter", "filter": {"place_type": "Inn"}, "cooldown_minutes": 720}
```

| Field | Rule |
|---|---|
| `script` | One of your plugin's scripts, by its own name |
| `event` | What starts it (below) |
| `filter` | The event's filter |
| `args` | Arguments for the script's parameters; a value of the event can go in (below) |
| `once` | `true` runs it one time, then it is spent. Default `false`. |
| `cooldown_minutes` | Game minutes between runs, 0 to 10,080. Default 0. |

| `event` | `filter` | Fires when |
|---|---|---|
| `enter` | `{"place"}` or `{"place_type"}` | The player arrives at that place, or at any place of that type. A type is one the Locations page shows, such as `Inn`, `City`, `Farm` or `Dungeon`: the game's location keywords, or the types the user set. |
| `time` | `{"hour", "minute"?}` | The game clock passes that time of day |
| `combat_start`, `combat_end` | `{}` | The player's fight starts or ends |
| `sees` | `{"npc"}` | That NPC gets a line of sight to the player |
| `dialogue` | `{"text"}` | The player says a line containing the text |
| `event` | `{"type", "where"?, "actor"?}` | A context event of that type is recorded, such as `location` or `plugin.<id>.<name>`; each `where` field equals its value |
| `memory` | `{"npc"?}` | An NPC stores a new memory |
| `diary` | `{"npc"?, "source"?}` | A diary entry is written; `npc` may be `"player"` |
| `script_finished` | `{"script"?, "status"?}` | A run of that script ends; a plugin names its own scripts by their own name |

An argument may take a value of the event: `"{{npc}}"` passes it with its type, and text around a
placeholder is kept (`"Welcome back, {{npc}}"`). The values per event:

| `event` | Values |
|---|---|
| `enter` | `place`, and `place_type` with a type filter |
| `dialogue` | `text` |
| `event` | `type`, the payload's fields, and `actor.<role>` for each role your event type declares and `actor.present` for a witness |
| `memory` | `npc`, `type`, `text`, `source` |
| `diary` | `npc`, `source`, `text` |
| `script_finished` | `script`, `status`, `reason` |

`{{actor.<role>}}` is the event's character with that role, as `SendContextEvent` sent it (`"camper"`
gives `{{actor.camper}}`); witnesses, the NPCs the game added nearby, are `{{actor.present}}`. It is the
first NPC with that role, or `"player"` when only the player has it. Alone in an `actor` argument it is
that exact NPC, found by its character id, so two NPCs with one name are not mixed up; as a step's
`target` the game still finds it by its name. Anywhere else it is the NPC's name.

### Core event types

An `event` trigger takes a plugin type (`plugin.<id>.<name>`, with its declared fields and roles) or
one of these core types. `where` takes the fields listed, except list fields; the same fields are the
trigger's `{{...}}` values.

| `type` | Recorded when | Fields | Roles |
|---|---|---|---|
| `dialogue` | A line of a conversation: the player's, or part of an NPC reply | `text`, `speaker_name`, `listener_name`, `mood`, `emotion_intensity`, `gesture`, `lang` | `speaker` |
| `ambient_dialogue` | A line the game played on its own, such as a bark | `text`, `topic` | `speaker` |
| `menu_dialogue` | A line in the game's own dialogue menu | `text` | `speaker` |
| `location` | The player changed location | `name`, `location_rid`, `cell_rid`, `interior`, `hold`, `weather`, `description`, `text` | none |
| `npc.action` | An NPC did something | `action` (a short word, such as `draw_weapon`), `description`, `target_name`, `weapon`, `spell`, `unarmed`, `finisher`, `foe`, `duration_game_hours`, `direction`, `text`; `items` is a list | `actor` |
| `player.action` | The player did something | `action`, `description`, `target_name`, `weapon`, `spell`, `unarmed`, `finisher`, `foe`, `duration_game_hours`, `text` | none |
| `book.read` | The player read a book, note or letter | `title`, `book_id`, `kind`, `book_rid`, `read_from` (`world` or `inventory`), `description`, `text` | `actor` |
| `time.skip` | The player waited or slept | `cause`, `hours`, `interrupted`, `text` | none |
| `quest.objective_displayed` | The game showed a quest objective as new, completed or failed (below) | `plugin`, `baseid`, `objective_index`, `instance_id`, `state` (`displayed`, `completed` or `failed`), `quest_name`, `objective_text`, `text` | none |

Witnesses of any type are `{{actor.present}}`. For arriving somewhere, an `enter` trigger is simpler
than `location`. CHIM itself also records `memory.recall`, `bgl.thought`, `bgl.conversation`,
`editor.event` and `quest.journal`; for memories and diaries use the `memory` and `diary` triggers.

**There is no quest-completed event.** `quest.objective_displayed` with
`"where": {"state": "completed"}` fires when one objective is completed, and only while a follower is
near the player: the game sends it only then. To react when a quest ends, watch it in your own Papyrus
and send an event type of your own. When the quest is yours, send it from the stage fragment that
completes it. For another mod's quest, check it now and then:

```papyrus
; On your own quest. WatchedQuest is set in the Creation Kit. plugin.json declares "quest_done"
; with the role "hero"; an event trigger with "type": "plugin.my-mod.quest_done" reacts to it.
Event OnUpdate()
    If !WatchedQuest.IsCompleted()
        RegisterForSingleUpdate(30.0)
        Return
    EndIf
    Actor[] actors = new Actor[1]
    actors[0] = Game.GetPlayer()
    String[] roles = new String[1]
    roles[0] = "hero"
    CHIM_API.SendContextEvent("plugin.my-mod.quest_done", actors, roles, "{\"text\": \"The player finished " + WatchedQuest.GetName() + ".\"}")
EndEvent
```

### Several NPCs on one event

`{{actor.<role>}}` is one NPC: the first with that role. `{"role": "follower"}` is one NPC too: the
follower nearest the player. A script cannot loop over a list of NPCs: `say` and the other steps act
for one NPC each, named or from a parameter (a variable holds an NPC only for `approach`,
`follow_player`, `sit` and `stand`). To have several companions act:

- **A fixed number:** declare one role per companion in your event type (`companion`, `companion_2`)
  and give the script one `actor` parameter for each. Every declared role is required, so every event
  must send all of them.
- **Any number:** send one event per companion, with a declared integer field such as `slot` (1, 2,
  3, ...), and ship one trigger per slot:

  ```json
  {"triggers": [
    {"script": "rest", "event": "event", "filter": {"type": "plugin.my-mod.camp_made", "where": {"slot": 1}}, "args": {"who": "{{actor.companion}}"}},
    {"script": "rest", "event": "event", "filter": {"type": "plugin.my-mod.camp_made", "where": {"slot": 2}}, "args": {"who": "{{actor.companion}}"}}
  ]}
  ```

  Each trigger has its own cooldown and its own run, so the companions act side by side. With one
  trigger for every event, the second firing is skipped while the first run still runs. Each event is
  also a line NPCs may see; `"visible_to_npcs": false` keeps them out of prompts.

At most 5 scripts run at once, everyone's.

A trigger fires only while the game is loaded, and only for what happens after it was added. A firing
is skipped, never queued, when 5 scripts already run, its own last run still runs, it is in its
cooldown, or its arguments no longer fit. Each firing is listed under the trigger's **Recent runs**.

## Limits

There is no limit on how many scripts and triggers you ship, save from PHP or have active. The player and
the assistant have no limit either.

| What | Limit |
|---|---|
| Scripts running at once, everyone's | 5 |
| One script | 200 nodes, blocks 6 deep, 6 parallel branches, 5,000 instructions, 2 hours, 20 placed references, 4 model calls |

The full per-script list, with the calls a script may not make, is under Limits in
[script-help.md](../../../server/managers/NpcPlanManager/script-help.md#limits).

`combat_start`, `combat_end` and `sees` triggers are checked by the game's condition watches, at most 6
at once for all triggers. Triggers that wait for the same thing share one watch, so all `combat_*`
triggers use at most two. When more are wanted, the others queue and a watch that ran 60 seconds gives
way, so many `sees` triggers on different NPCs take turns and a very short moment can be missed.

A trigger that fails its checks (an NPC or place the playthrough does not know) is not added; a shipped
one is tried again at the next load.

## What the player sees

The **Automations** page (Settings) lists your scripts and triggers with your plugin's id; the
**From plugins** filter shows only plugins'. The player can:

- switch a trigger on or off, and run a script now (**Run now**);
- see **Recent runs** of each trigger, and your runs under **Running now**, named after your plugin;
- **Change a copy with assistant**: the assistant makes the player an own copy to change; yours stays
  as it is.

The player cannot edit or delete what your plugin ships. Removing one of your triggers switches it off
in that playthrough for good. Disabling the plugin hides your scripts and triggers; enabling it brings
them back. Uninstalling with **Delete data** deletes them, also the ones you saved from PHP.

## Hearing how runs end

Register `npc.plan.finished` ([server-api.md](server-api.md#hooks)). `kind` is `script` for an
automation, `status` is `completed`, `failed`, `cancelled` or `rewound`, and `origin` says who started
it: `plugin:<id>` for a run your plugin started with `run()`, `trigger:<first 8 characters of the
trigger id>` for a trigger's.
