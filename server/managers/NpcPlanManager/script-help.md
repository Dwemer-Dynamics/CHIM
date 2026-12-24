# language

An NPC script is a list of nodes the game runs while the player plays. Send it as `program` to `npc_script run`.
`npc_script run {...}` here means the `npc_script` tool with `action: "run"` and those arguments; `npc_trigger` and
`npc_plan` work the same way.
Every node is an object with a `type`. Nodes run in order; blocks hold lists of nodes.

## Values

Wherever a value goes (arguments, `self`, `set`, conditions):

- a number, text, `true` or `false`, or a list of values;
- `{"actor": "Ysolda"}`: an NPC CHIM knows, by name (one placed NPC); `{"actor": "player"}` is the player;
- `{"role": "innkeeper"}`: the nearest NPC with that role around the player when the script starts (`innkeeper`,
  `merchant`, `guard`, `trainer` or `follower`), as a step's `actor`, a power's NPC, a value, or an `actor` parameter's
  argument or default. `follower` is the player's current follower; with several, the one nearest the player. With no
  one of that role near, the run is refused. Not as a step's `target`;
- `{"ref": "player"}`: the player;
- `{"form": "Skyrim.esm:0x0001A66E"}`: any form by plugin and form id (look ids up with `sql_read`: `core_npc_actor`
  has `plugin, refid, base_plugin, base_formid` of known NPCs, `core_item_description` has `plugin, baseid, name`);
  `{"form": "0xFF000ABC"}` for a reference made in game;
- `{"var": "guard"}`: the current value of a variable (none before it is set);
- `{"none": true}` or `null`: Papyrus None.

A Papyrus call that returns a form gives `{"plugin", "id", "name"}`; keep it in a variable with `into` and pass
`{"var": ...}` later.

## Leaves

- `papyrus {script, function, self?, args?, into?, timeout_s?}`: calls any Papyrus function. Leave `self` out for a
  global function (`Debug`, `Game`, `Utility`); give the form for a method (`Actor`, `ObjectReference`, a quest's own
  script). `args` lists every parameter in order, defaults included: Papyrus does not fill them in.
  `into` stores the return value. `timeout_s` (default 30, up to 600) is for latent calls such as `PathToReference`.
  A wrong name, count or type is refused with the function's signature; use `papyrus_describe` to look one up.
- `console {command, self?}`: one console line, as typed with `self` selected (`placeatme` only without `self`).
- `set {var, value}` or `set {var, add}`: stores a value, or adds a number.
- `log {text}`: a line in the script's status log and the server log; `{{variable}}` placeholders are filled.
- `wait {seconds}` (1-3600, real time) or `wait {minutes}` (game minutes).
- NPC plan steps, each with `actor` (the NPC who does it): `travel {actor, place}`, `stay {actor, place, minutes}`,
  `say {actor, text, mode}` (mode `line` or `improvise`), `approach {actor, target}` (an actor near the NPC, or
  "player"), `give {actor, target, item, count}` or `give {actor, target, note {title, body}}`, `follow_player {actor}`.
  They take `on_fail` (`skip`, `abort` or `retry`), `retries` and `timeout_minutes` as in `npc_plan create`.
  `approach` and `follow_player` also take `{"actor": {"var": "guard"}}` for an NPC the script placed. Give it a few
  seconds (`wait {seconds: 5}`) first, so CHIM has picked it up. For a named NPC, use its name, so the script
  claims it and its daily schedule waits.
- `approach {actor, target: {"form": ...}}` or `target: {"var": ...}` walks the NPC to a placed object (a fire pit, a
  marker a `papyrus` node placed) instead of an actor; done within about 4 metres.
- `sit {actor, furniture}`: the NPC sits on that furniture (`{"form": ...}` or `{"var": ...}`, loaded, with a free
  sitting marker: a chair, bench, stool or camp seat; not a bedroll). Done once it sits; it stays seated, also while it
  speaks, until `stand {actor}` or the script's end (also when it fails or is stopped), then it gets up. Takes
  `on_fail`, `retries`, `timeout_minutes` like a plan step, and `{"actor": {"var": ...}}`. A seat the NPC could not
  reach or sit on fails the step (`not_seated`); a seat someone else sits on or has reserved is refused (`seat_taken`);
  furniture without a sitting marker is refused (`not_a_seat`). No other seat is tried. A retried step logs each
  failed attempt's reason.
- A follower (`{"role": "follower"}`) can `sit` and `approach` an object (it walks there by a CHIM order and follows
  again after; a "wait here" the player gave stays; a follower that does not get nearer fails the step with
  `no_progress`), and
  `approach` the player (its own follow package brings it; done once near). `approach` to another actor, `give` and
  `follow_player` refuse a follower (`player_teammate`), which ends the script.
- CHIM powers: `decide`, `ask`, `remember`, `event`, `narrate` and `state` (topic `powers`).

## Blocks

- `if {cond, then, else?}`.
- `repeat {times, body}` (1-100 rounds) or `repeat {until, body}`: `until` is checked before every round (at most 500).
- `wait_until {cond, timeout_s, poll_ms?}`: waits until `cond` holds. The game checks it every `poll_ms` (250 or more,
  default 500), so a short moment is not missed. A timeout goes on to the next node; give `on_fail: "abort"` to end the
  script instead.
- `parallel {branches, join?}`: 2-6 lists of nodes run at once. `join` `all` (default) waits for every branch, `any`
  for the first and stops the others. Variables are shared; the last write wins.

## Conditions

`{"left": A, "op": "<", "right": B}` with `op` one of `== != < <= > >=`, or `{"left": A}` alone (true when A is true,
non-zero, non-empty or a form). Join with `{"all": [...]}`, `{"any": [...]}`, `{"not": {...}}`, up to 3 deep. An
operand is a value or `{"call": {script, function, self?, args?}}` (at most 8 calls per condition). Text compares
ignoring case; forms compare by plugin and id.

## Failures

Every node takes `on_fail`: `abort` (the script ends failed and names the node, as in
`program[2].then[0]: bad_args: ...`), `skip` (go on) or `retry`. NPC steps (`travel`, `stay`, `wait`, `say`,
`approach`, `give`, `follow_player`, `sit`) also take `retries` (0-3) and `timeout_minutes`; on any other node `retry`
acts as `abort`. Defaults: `travel`, `stay`, `approach`, `give`, `follow_player` and `sit` retry twice; `wait`, `say`
and `wait_until` skip; every other node aborts. The per-script limits are under [Limits](#limits). `npc_script status` shows each thread, where it is, what it
waits on, the variables and the log.

An `approach` or `give` fails at once with `target_other_cell` when the NPC and the target are on two sides of a
load door (one inside a house or inn, the other outside or elsewhere, or not loaded at all). No walk crosses a door: put a `travel` step to
the target's place before it, for example `travel {actor: "Olava the Feeble", place: "The Bannered Mare"}`.

## Limits

200 nodes, blocks 6 deep, 6 parallel branches, 64 instructions per worker run, 5000 instructions in all, 8 Papyrus
calls running at once, 20 placed references, 2 hours, 5 running scripts. Not allowed: `Delete`, `Disable`,
`DisableNoWait`, `SetRace` or `Kill` on the player; `Debug.QuitGame`, `Game.QuitToMainMenu`; console `qqq`,
`quitgame`, `save`, `load`, and `disable` or `markfordelete` on the player. Everything else is allowed, quest stages
and deletes included.

## When it ends

Player controls the script took (`Game.DisablePlayerControls`, `Game.SetPlayerAIDriven`) are given back. With
`cleanup: true`, references it placed with `PlaceAtMe` or `PlaceActorAtMe` are disabled and deleted. NPCs named in
the script (and in `actors`) skip their daily schedule while it runs.

After the player loads a save, the script goes back to its last top-level node at or before the loaded time, with
the variables it had then. A placed reference the game no longer has is stale: a node that uses it fails with
`stale_ref`. A load from before the script started ends it (`rewound`).

# powers

Nodes that use CHIM itself, as a plugin can. Texts take `{{name}}` for a variable's value. Each script may make 4
model calls (`decide`, `ask`, improvised `narrate`; at most 2 start per worker run), 8 memories, 8 events, 20 narrator
lines and 20 state changes; past that a node fails with `model_limit`, `memory_limit` and so on (a `decide` takes its
first option). NPCs named here are not claimed: their daily schedule goes on.

## decide

`decide {question, options, about?, into}`: CHIM's decision model picks one of 2-8 options (one line each, up to 60
characters) into a variable, for `if` to branch on. `about` names the NPC it is about. It always answers: the first
option when the model is off, unsure, fails or takes over 20 seconds. The script waits for it without holding others.

```json
{"type": "decide", "question": "Is the player rude to Hulda?", "options": ["no", "yes"], "about": "Hulda", "into": "rude"}
```

## ask

`ask {prompt, into, max_words?}`: a short free-text answer from the Global dialogue model (`max_words` 1-200, default
40), for a line or a later prompt. Fails with `model_failed` or `model_timeout` (60 seconds); give `on_fail: "skip"` to
go on without it.

```json
{"type": "ask", "prompt": "Name a dish a Whiterun innkeeper would boast about.", "max_words": 8, "into": "dish"}
```

## remember

`remember {npc, text}`: a memory the NPC recalls in later dialogue, like its own. It belongs to the game time it was
made, so loading an earlier save removes it.

```json
{"type": "remember", "npc": "Hulda", "text": "The player helped me chase a thief out of the Bannered Mare."}
```

## event

`event {event_type, text?, fields?, actors?}`: records a context event, so NPCs nearby hear of it and triggers can
react. `event_type` is `npc.action` (needs `fields.action` and an actor), `player.action` (needs `fields.action`) or
a plugin's `plugin.<id>.<name>` (its declared fields and roles). `actors` lists `{npc, role?}` (role `actor` by
default; `npc` may be `"player"`). `text` is what NPCs read.

```json
{"type": "event", "event_type": "npc.action", "fields": {"action": "toast"}, "actors": [{"npc": "Hulda"}],
 "text": "Hulda raised a toast to the player."}
```

## narrate

`narrate {text, mode?}`: the narrator says `text` (mode `line`, the default, up to 500 characters), or one short line
in its own words about it (`improvise`, a model call). The script goes on once it was spoken.

```json
{"type": "narrate", "text": "A hush falls over the tavern.", "mode": "line"}
```

## state

`state {npc, key, value?, minutes?}`: a short public fact about an NPC or `"player"` (up to 160 characters) that
prompts and content action rules see. A bare `key` is stored as `script.<key>`; `<plugin id>.<name>` sets a plugin's
own. `minutes` (1-60, real time) lets it expire; without it, it stays until cleared. No `value` clears it.

```json
{"type": "state", "npc": "Hulda", "key": "mood", "value": "beaming after the toast", "minutes": 30}
```

A full example, deciding, branching, remembering, recording and narrating:

```json
[
  {"type": "decide", "question": "Would Hulda forgive the player for the broken mug?", "options": ["forgive", "grudge"], "about": "Hulda", "into": "verdict"},
  {"type": "if", "cond": {"left": {"var": "verdict"}, "op": "==", "right": "forgive"},
   "then": [{"type": "say", "actor": "Hulda", "text": "Accidents happen. Next round is on you."},
            {"type": "remember", "npc": "Hulda", "text": "The player broke a mug and I forgave them."}],
   "else": [{"type": "state", "npc": "Hulda", "key": "grudge", "value": "still cross about the broken mug"}]},
  {"type": "event", "event_type": "npc.action", "fields": {"action": "mug_verdict"}, "actors": [{"npc": "Hulda"}],
   "text": "Hulda made up her mind about the broken mug: {{verdict}}."},
  {"type": "narrate", "text": "The tavern returns to its noise."}
]
```

# papyrus

Common Papyrus functions. `papyrus_describe` gives the live signature of any function, mods' scripts included.
Methods take `self`; global functions do not. Every argument is required.

- `Debug.Notification(String asNotificationText)` global: a corner message.
- `Debug.MessageBox(String asMessageBoxText)` global.
- `Debug.SendAnimationEvent(ObjectReference arRef, String asEventName)` global: plays an animation event on an actor.
- `Game.GetPlayer()` global, returns Actor.
- `Game.GetFormFromFile(Int aiFormID, String asFilename)` global, returns Form.
- `Utility.Wait(Float afSeconds)` global (latent).
- `Utility.RandomInt(Int aiMin, Int aiMax)` global, returns Int; `Utility.RandomFloat(Float afMin, Float afMax)`.
- `Utility.GetCurrentGameTime()` global, returns Float (days passed).
- `GlobalVariable.GetValue()` on a global; the hour of the day is `GameHour`, `{"form": "Skyrim.esm:0x00000038"}`.
- `ObjectReference.PlaceAtMe(Form akFormToPlace, Int aiCount, Bool abForcePersist, Bool abInitiallyDisabled)` returns
  ObjectReference.
- `ObjectReference.PlaceActorAtMe(ActorBase akActorToPlace, Int aiLevelMod, EncounterZone akZone)` returns Actor
  (`aiLevelMod` 0-4, 4 is boss; `akZone` None). Place NPCs from a fixed actor base of a plugin (`core_npc_actor`
  `base_plugin, base_formid`). A leveled base, or a base the console made (an `FF...` id from `help`), gives an NPC
  the game removes again after about 25 seconds.
- `ObjectReference.MoveTo(ObjectReference akTarget, Float afXOffset, Float afYOffset, Float afZOffset, Bool abMatchRotation)`.
- `ObjectReference.GetDistance(ObjectReference akOther)` returns Float (game units; 70 is about a metre).
- `ObjectReference.Enable(Bool abFadeIn)`, `ObjectReference.Disable(Bool abFadeOut)`, `ObjectReference.Delete()`.
- `ObjectReference.AddItem(Form akItemToAdd, Int aiCount, Bool abSilent)`.
- `ObjectReference.RemoveItem(Form akItemToRemove, Int aiCount, Bool abSilent, ObjectReference akOtherContainer)`.
- `ObjectReference.GetItemCount(Form akItem)` returns Int.
- `Actor.StartCombat(Actor akTarget)`, `Actor.StopCombat()`, `Actor.IsInCombat()` returns Bool.
- `Actor.GetActorValuePercentage(String asValueName)` returns Float 0-1 (`"Health"`, `"Magicka"`, `"Stamina"`).
- `Actor.GetActorValue(String asValueName)`, `Actor.DamageActorValue(String asValueName, Float afDamage)`,
  `Actor.RestoreActorValue(String asValueName, Float afAmount)`.
- `Actor.IsBleedingOut()`, `Actor.IsDead()` return Bool.
- `Actor.Resurrect()`.
- `Actor.PlayIdle(Idle akIdle)` returns Bool.
- `Actor.EvaluatePackage()`.
- `Actor.PathToReference(ObjectReference aTarget, Float afWalkRunPercent)` returns Bool (latent: give `timeout_s`).
- `Actor.SetRelationshipRank(Actor akOther, Int aiRank)`.
- `Actor.EquipItem(Form akItem, Bool abPreventRemoval, Bool abSilent)`.
- `Actor.SetAlert(Bool abAlerted)`, `Actor.SetDontMove(Bool abDontMove)`, `Actor.SetRestrained(Bool abRestrained)`.

Two NPCs of the same faction may refuse to fight. `StartCombat` both ways is usually enough; `SetRelationshipRank`
to -4 makes them real enemies who fight to the death (seen in game), so only use it for a real fight. For a brawl,
make both fighters essential first (`ActorBase.SetEssential`) and set it back afterwards, and check `IsBleedingOut`
or `IsDead`. Skyrim restores health when combat ends, so read health before `StopCombat`. Heal both and wait until
neither is bleeding out before setting essential back, or the loser dies (seen in game). Guards may join a brawl.

# examples

A brawl that nobody dies in, stopped when one fighter is nearly beaten, and won by whoever has more health left:

```json
[
  {"type": "papyrus", "script": "Actor", "function": "GetActorBase", "self": {"actor": "Sinmir"}, "into": "sinmir_base"},
  {"type": "papyrus", "script": "Actor", "function": "GetActorBase", "self": {"actor": "Hulda"}, "into": "hulda_base"},
  {"type": "papyrus", "script": "ActorBase", "function": "SetEssential", "self": {"var": "sinmir_base"}, "args": [true]},
  {"type": "papyrus", "script": "ActorBase", "function": "SetEssential", "self": {"var": "hulda_base"}, "args": [true]},
  {"type": "parallel", "branches": [
    [{"type": "approach", "actor": "Sinmir", "target": "Hulda"}],
    [{"type": "approach", "actor": "Hulda", "target": "Sinmir"}]]},
  {"type": "papyrus", "script": "Actor", "function": "StartCombat", "self": {"actor": "Sinmir"}, "args": [{"actor": "Hulda"}]},
  {"type": "papyrus", "script": "Actor", "function": "StartCombat", "self": {"actor": "Hulda"}, "args": [{"actor": "Sinmir"}]},
  {"type": "wait_until", "timeout_s": 120, "cond": {"any": [
    {"left": {"call": {"script": "Actor", "function": "GetActorValuePercentage", "self": {"actor": "Sinmir"}, "args": ["Health"]}}, "op": "<", "right": 0.3},
    {"left": {"call": {"script": "Actor", "function": "GetActorValuePercentage", "self": {"actor": "Hulda"}, "args": ["Health"]}}, "op": "<", "right": 0.3},
    {"left": {"call": {"script": "Actor", "function": "IsBleedingOut", "self": {"actor": "Sinmir"}}}},
    {"left": {"call": {"script": "Actor", "function": "IsBleedingOut", "self": {"actor": "Hulda"}}}}]}},
  {"type": "papyrus", "script": "Actor", "function": "GetActorValuePercentage", "self": {"actor": "Sinmir"}, "args": ["Health"], "into": "sinmir_hp"},
  {"type": "papyrus", "script": "Actor", "function": "GetActorValuePercentage", "self": {"actor": "Hulda"}, "args": ["Health"], "into": "hulda_hp"},
  {"type": "papyrus", "script": "Actor", "function": "StopCombat", "self": {"actor": "Sinmir"}},
  {"type": "papyrus", "script": "Actor", "function": "StopCombat", "self": {"actor": "Hulda"}},
  {"type": "papyrus", "script": "Actor", "function": "RestoreActorValue", "self": {"actor": "Sinmir"}, "args": ["Health", 1000.0]},
  {"type": "papyrus", "script": "Actor", "function": "RestoreActorValue", "self": {"actor": "Hulda"}, "args": ["Health", 1000.0]},
  {"type": "wait_until", "timeout_s": 30, "cond": {"all": [
    {"not": {"left": {"call": {"script": "Actor", "function": "IsBleedingOut", "self": {"actor": "Sinmir"}}}}},
    {"not": {"left": {"call": {"script": "Actor", "function": "IsBleedingOut", "self": {"actor": "Hulda"}}}}}]}},
  {"type": "papyrus", "script": "ActorBase", "function": "SetEssential", "self": {"var": "sinmir_base"}, "args": [false]},
  {"type": "papyrus", "script": "ActorBase", "function": "SetEssential", "self": {"var": "hulda_base"}, "args": [false]},
  {"type": "if", "cond": {"left": {"var": "hulda_hp"}, "op": ">", "right": {"var": "sinmir_hp"}},
   "then": [{"type": "say", "actor": "Hulda", "text": "Enough! Drinks are on the loser."}],
   "else": [{"type": "say", "actor": "Sinmir", "text": "Ha! Pour me another, Hulda."}]}
]
```

A summoned NPC that walks to the player, speaks and vanishes (run with `cleanup: true`):

```json
[
  {"type": "papyrus", "script": "ObjectReference", "function": "PlaceActorAtMe", "self": {"ref": "player"},
   "args": [{"form": "Skyrim.esm:0x000XXXXX"}, 1, null], "into": "guard"},
  {"type": "wait", "seconds": 5},
  {"type": "approach", "actor": {"var": "guard"}, "target": "player"},
  {"type": "papyrus", "script": "Debug", "function": "Notification", "args": ["The guard salutes you."]},
  {"type": "wait", "seconds": 60},
  {"type": "papyrus", "script": "ObjectReference", "function": "Disable", "self": {"var": "guard"}, "args": [true]},
  {"type": "papyrus", "script": "ObjectReference", "function": "Delete", "self": {"var": "guard"}}
]
```

Dance until the player walks up:

```json
[
  {"type": "repeat", "until": {"left": {"call": {"script": "ObjectReference", "function": "GetDistance", "self": {"actor": "Ysolda"}, "args": [{"ref": "player"}]}}, "op": "<", "right": 200},
   "body": [
    {"type": "papyrus", "script": "Debug", "function": "SendAnimationEvent", "args": [{"actor": "Ysolda"}, "IdleCiceroDance1"]},
    {"type": "wait", "seconds": 5}]},
  {"type": "papyrus", "script": "Debug", "function": "SendAnimationEvent", "args": [{"actor": "Ysolda"}, "IdleForceDefaultState"]}
]
```

By the hour of the day:

```json
[
  {"type": "if", "cond": {"left": {"call": {"script": "GlobalVariable", "function": "GetValue", "self": {"form": "Skyrim.esm:0x00000038"}}}, "op": ">=", "right": 20},
   "then": [{"type": "travel", "actor": "Carlotta Valentia", "place": "The Bannered Mare"}],
   "else": [{"type": "travel", "actor": "Carlotta Valentia", "place": "Whiterun Marketplace"}]}
]
```

# saved

A saved script is a program with a name and parameters that runs again, with other arguments, in any save.

- `npc_script save {name, description, params, program, replace?}`. `params` is a list of
  `{name, type, default, description?}`; `type` is `string`, `int`, `float`, `bool`, `actor` (an NPC's name), `form`
  (`"Plugin.esp:0xID"`) or `place` (a place name). Every parameter needs a `default`: saving checks the whole program
  with the defaults, and a run that leaves a parameter out uses it. Up to 10 parameters.
- In the program, `{"param": "name"}` stands for the argument anywhere a value goes. An `actor` parameter is the name
  under the keys `actor`, `target`, `actor_name`, `form` and `place`, and `{actor: name}` everywhere else, so the same
  parameter works as a step's actor and as a Papyrus argument. A `form` parameter is the form text under `form` and
  `{form: text}` everywhere else (`"furniture": {"param": "seat"}`); its argument may also be a whole form id number (as an event gives it), which needs no plugin: the game looks it up as loaded.
  Text is replaced whole; there is no `{x}` inside a sentence.
- `npc_script run {use: name, args: {param: value}}` runs it (with `name`, `actors`, `cleanup`, `replace` as usual; the
  script is named after the saved one unless `name` is given). Each run checks the program again with its arguments.
- `npc_script list`, `npc_script show {name}`, `npc_script delete {name}` (also removes the triggers that run it, in
  every save).

```json
{"name": "greeter", "description": "An NPC walks up to the player and says a line.",
 "params": [{"name": "who", "type": "actor", "default": "Hulda"}, {"name": "text", "type": "string", "default": "Welcome, traveller."}],
 "program": [
  {"type": "approach", "actor": {"param": "who"}, "target": "player"},
  {"type": "say", "actor": {"param": "who"}, "text": {"param": "text"}}
 ]}
```

Run it: `npc_script run {"use": "greeter", "args": {"who": "Ysolda", "text": "Fresh bread today!"}}`.

# triggers

A trigger runs a saved script, with its arguments, when something happens in this save.
`npc_trigger add {event, filter, script, args?, once?, cooldown_minutes?}`; `npc_trigger list {offset?, plugin?}` (50 a page;
`more` true means list again with the offset it names; `plugin` is a plugin id, or `none` for triggers no plugin owns);
`npc_trigger edit {trigger_id, args?, once?, cooldown_minutes?, filter?}`; `npc_trigger remove {trigger_id}`.

| event | filter | fires when |
|---|---|---|
| `enter` | `{place}` (a catalogue place) or `{place_type}` (a type such as `Inn`, `City` or `Farm`) | the player arrives at the place, or at any place of that type |
| `time` | `{hour: 0-23, minute?: 0-59}` | the game clock passes that time of day (once a day; waiting or sleeping past it counts) |
| `combat_start` | `{}` | the player gets into a fight |
| `combat_end` | `{}` | the player's fight ends |
| `sees` | `{npc}` | that NPC gets a line of sight to the player |
| `dialogue` | `{text}` | the player says or types a line containing the text (any case) |
| `event` | `{type, where?, actor?}` | a context event of that type is recorded (a core type such as `location`, or a plugin's `plugin.<id>.<name>`); each `where` field of its payload equals the value (text in any case); `actor` must be among its characters |
| `memory` | `{npc?}` | an NPC stores a new memory, also from a script's `remember` (never from this trigger's own script) |
| `diary` | `{npc?, source?}` | a diary entry is written; `npc: "player"` is the player's diary; `source` is `player`, `requested` or `wait` |
| `script_finished` | `{script?, status?}` | a run of that saved script ends; `status` `completed`, `failed`, `cancelled` or `rewound` |

- An argument can take a value of the event: `"{{field}}"` puts it in with its type, text around it is kept
  (`"Hello {{npc}}"`). Values: `enter` place (and place_type); `dialogue` text; `event` type, the payload's fields and
  `actor.<role>` (below); `memory` npc,
  type, text, source; `diary` npc, source, text;
  `script_finished` script, status, reason. An unknown field or `where` field is refused and the valid ones listed.
- An `event` trigger gives the event's characters as `{{actor.<role>}}` by the role the event names (a plugin's
  `"camper"` is `{{actor.camper}}`) and its witnesses as `{{actor.present}}`: the first NPC with that role, or
  `"player"` when only the player has it. Alone in an `actor` argument it is that exact NPC by character id (two NPCs of
  one name stay apart), though as a step's `target` the game finds it by name; in text it is the name.
- A `script_finished` trigger cannot watch its own script; without `script` it ignores its own script's end. Two
  triggers that start each other still loop until a cooldown or the 5-script cap stops them, so give such a chain a
  cooldown.
- `once: true` fires one time; `cooldown_minutes` (game minutes) spaces firings out.
- To change a trigger, `npc_trigger edit` it: give only what changes. It keeps its id, fired count, recent runs and
  on/off or spent state, and checks new values as `add` does. The event cannot change; for another event, add a new
  trigger and remove the old one. A plugin's trigger cannot be edited, only switched off.
- Each firing starts a normal script named `<saved name> t<trigger id start>`; follow it with `npc_script status`.
- A firing is skipped, never queued, when 5 scripts already run, when this trigger's last script still runs, in its
  cooldown, or when the arguments no longer fit the program. `npc_trigger list` shows each trigger's last result.
- The player can also change a trigger's NPCs, places, text, run once and rest time on the Automations page, run a
  saved script there, and add a template from New automation. Those are the player's own; `npc_trigger list` shows them
  as usual.
- Triggers fire only while the game is loaded. Events from while the game was closed or in the main menu are not
  replayed when it comes back. A script the game closed on ends `cancelled` (`game_closed`) at the next load.
- `combat_*` and `sees` are checked in the game every second; they first wait for the opposite state, so a fight
  already going when the trigger is added is not a start. After a load they arm again.
- `enter`, `dialogue`, `event` and the happenings only see what happens after the trigger was added. There is no limit on how many triggers or saved scripts you make. Many combat or sees triggers on different NPCs take turns watching, so a very short moment can be missed. A time trigger counts only time that passes while the game runs, not a load.

```json
{"event": "enter", "filter": {"place": "The Bannered Mare"}, "script": "greeter", "args": {"who": "Hulda", "text": "Back again?"}, "once": true}
{"event": "enter", "filter": {"place_type": "Inn"}, "script": "greeter", "args": {"who": {"role": "innkeeper"}, "text": "Welcome in!"}, "cooldown_minutes": 720}
{"event": "event", "filter": {"type": "plugin.shrines.prayed", "where": {"shrine": "Mara"}}, "script": "blessing", "cooldown_minutes": 60}
{"event": "script_finished", "filter": {"script": "patrol", "status": "completed"}, "script": "report back"}
```

# share

Saved scripts and triggers can become a plugin draft that anyone can install.

1. Build and test first: `npc_script save` each script, `npc_trigger add` its triggers, and watch them run in the game.
2. Make a draft with chim_api: `POST plugins/drafts {"id": "tavern-brawl", "name": "Tavern Brawl", "description": "..."}`.
3. Copy them in: `POST plugins/drafts/<id>/from-library {"scripts": ["tavern brawl"], "triggers": ["<trigger id>"]}`
   (ids from `npc_trigger list`). The scripts go to `assets/scripts.json`, the triggers to `assets/triggers.json`, and
   plugin.json names both. A trigger's script, and the script a `script_finished` trigger watches, come along by
   themselves; send `"include_dependencies": false` to be told instead. Only your own scripts and triggers can go in.
   Copying again replaces a script of the same name and skips a trigger the draft already holds.
4. The answer lists `problems`; fix them (`PUT plugins/drafts/<id>/files`) until there are none.
5. `POST plugins/drafts/<id>/enable`, then give the user the download link: the CHIM web address with
   `/api/v1/plugins/drafts/<id>/export` after the install folder.

Inside the plugin a script keeps its name; once enabled it runs as `<plugin id>.<name>` (`npc_script run {"use":
"tavern-brawl.tavern brawl"}`) and its triggers are added to each save. Your own copies stay too: remove your triggers
with `npc_trigger remove` if both would fire. To change a draft's scripts, `POST plugins/drafts/<id>/to-library
{"scripts"?: [names], "replace"?: false}` saves them as your own, then edit and copy them back with from-library.
