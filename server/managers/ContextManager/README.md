# ContextManager

The ContextManager records meaningful events from the game and selects the
relevant events when a dialogue prompt is generated.

The implementation lives in
[`ContextManager/`](../ContextManager/). This directory contains
this contract/implementation document.

## Responsibilities

The ContextManager:

- stores events for a `playthrough_id`;
- preserves the `gamets` and `gametm` values the game sends;
- normalizes character references to stable `character_id` values;
- keeps unresolved runtime references for later resolution;
- tracks generated dialogue separately from its lifecycle;
- favorites each NPC the first time an event lists it in `party` (`core_npc.party_favorited`
  marks it, so an NPC the user un-stars later is never starred again);
- selects recent and pending events for a dialogue context;
- returns structured context data to `PromptManager`.

It does not own:

- long-term memories (`MemoryManager`);
- Skyrim knowledge (`OghmaManager`);
- rumors (`RumorManager`);
- general world state (`WorldManager`);
- NPC action capabilities (`ActionsManager`);
- LLM prompt formatting (`PromptManager`).

## Game-time ordering

Both `gamets` and `gametm` are required for every event and every dialogue
context request. Together they order events.

- `gamets` is the major game-time component: Skyrim's `GameDaysPassed` ×
  10,000,000 as an integer (the old CHIM scale), not seconds.
  `gamets` × 0.0000024 gives game hours.
- `gametm` is not game time. It is the PC's monotonic clock
  (`std::chrono::high_resolution_clock`) in nanoseconds since boot, taken when
  the event happened. It only orders events that share a `gamets`, and it
  resets on reboot.
- `recorded_at` is only the server audit timestamp.

Events must be ordered by both values:

```sql
ORDER BY gamets DESC, gametm DESC
```

Ordering by `gametm` alone is incorrect because `gametm` is a real-time clock,
not game time: it resets on reboot and does not follow save loads. Database fields use `BIGINT`; values are validated as non-negative
integers and are never replaced with server time.

## Event taxonomy

The initial allowlist is intentionally small:

| Type | Meaning | Initial dialogue status |
|---|---|---|
| `dialogue` | Server-generated or server-received NPC dialogue | `pending` |
| `ambient_dialogue` | Game-authored ambient lines, barks, or overheard speech | `spoken` |
| `menu_dialogue` | Vanilla dialogue-menu lines, one event per spoken line | `spoken` |
| `location` | A location change | not applicable |
| `npc.action` | An action performed by an NPC | not applicable |
| `player.action` | An action performed by the player | not applicable |
| `book.read` | The player read a book, note or letter; recorded by the server from `books/read` | not applicable |
| `time.skip` | Game time the player skipped by waiting or sleeping | not applicable |
| `bgl.thought` | A private inner thought Background Life gave an NPC while the player was away; recorded only by the `bgl-life` worker | not applicable |
| `bgl.travel` | A trip Background Life sent an NPC on: it set out, arrived, gave up or never set out; recorded by `BglDrive`, private to that NPC | not applicable |
| `bgl.diary` | The diary entry of a Background Life run; recorded only by the `bgl-life` worker, private to its author | not applicable |
| `bgl.conversation` | A conversation Background Life simulated between an NPC and someone near it, or a merchant it traded with; recorded only by the `bgl-life` worker | not applicable |
| `bgl.trade` | A purchase or sale a Background Life NPC made with a merchant, once simulated or carried out by the game; recorded only by `BglEconomy`, for the NPC and the merchant | not applicable |
| `quest.objective_displayed` | The game showed the player a quest objective as new, completed or failed; with the journal's wording, the followers with the player learn it (see [WIRE-CONTRACT](./WIRE-CONTRACT.md#quest-events-questobjective_displayed-and-questjournal)) | `context.include.quest_progress` |
| `quest.journal` | The player's journal quests, tracked ones marked active, held by the followers with the player; a prompt section, never history | `context.include.quest_progress` |

A generic `quest` type is not supported. Unknown event types must be
rejected rather than silently persisted.

The DLL event endpoint does not accept `dialogue` or `book.read`; the server
records those from the dialogue request flow and from `POST /api/v1/books/read`
(see [BookManager](../BookManager/README.md)). `ambient_dialogue` and
`menu_dialogue` are game-authored lines and are stored as already spoken.

## Rules for event types

- Every event type that can reach a prompt carries `payload.text`, a short
  narrative line written for the context, such as
  `Player read the book "The Book of the Dragonborn".`. The prompt shows it as
  it is; spoken lines (`dialogue`, `ambient_dialogue`, `menu_dialogue`) are
  still written as `Speaker: text`.
- When the game sends no `text`, the server writes it when it stores the
  event (`NarrativeText`): for `npc.action` and `player.action` the
  `description`, else `Name: action.` (such as `Player: sneak.`); for
  `location`, `Player arrived at {name}.`, else the `description`, else
  `Player left {last named location}.`, because an empty location means the
  player walked out of the one they were in. `book.read` gets its text from BookManager.
  `time.skip` gets a scene break from its rounded `hours`, the part of the day
  of its `gamets` and, for a sleep, `interrupted` (`About 6 hours later, in the
  evening.`, `About 8 hours later, in the morning, after Player slept.`,
  `A little later, at night.`). The gap leads, because NPCs that were not
  there read it too.
  The rest of the payload is stored as the game sent it, except the observed
  fields of a `location` event, which are stored in their canonical form.
- Before adding a new event type, or putting an existing one in the context,
  decide (with the project owner) whether users can switch it off, and at
  which levels. Such a switch is a ConfigManager setting,
  `context.include.<type>` (see `managers/ConfigManager/README.md`).

- When an event is stored, `ContextEvent::record()` writes the `player_name`
  of `config/config.inc.php` in place of `Player` and `The player` in `text`,
  `description`, `speaker_name` and `listener_name`, and replaces Skyrim's
  placeholder name `This should not be visible` with `resource`. The setting is
  set by hand until the DLL sends the name, and the root status page reports
  it as pending while it is empty. Events stored earlier are not changed.
- Every type is described once in `EventTypeRegistry` (description, who
  records it, payload fields, required roles, who sees it, its switch and
  lifetime). Required fields and roles come from the normalizers, visibility
  from the lists in `ContextManager`, so a new enum case only needs its
  description there; a test fails without it. `GET /api/v1/edit/event-types/registry`
  returns the reference, and the Events page shows it.

## Plugin event types

An enabled plugin adds types by listing names in
`provides.context_event_types` and declaring each in `event_types` of its
`plugin.json` (see CHIM [`client/docs/plugins/`](../../../client/docs/plugins/README.md)). The wire name is
`plugin.<plugin id>.<name>`. `ContextEventInput` checks the event against the
declaration before anything is stored: `payload.text` (1 to 2,000
characters) is required, every declared required field must be there with its
type, undeclared fields are refused, and the declared roles must be present.
The declarations come from the compiled `cache/plugins.php`, so no
plugin code runs to validate an event. A disabled plugin's type is
refused with `400`; its stored events stay in the log but are not offered to
prompts. Each type's switch is the boolean plugin setting
`include_<name>`, global only. A visible type reaches the NPCs present and
the party, like an action. The `memory-context` worker summarizes an
plugin event only while prompts are offered its type (enabled, visible,
switched on), so a hidden or switched-off event never returns through recall.

## Short-lived events

An event may carry `lifetime_hours`, or take its plugin type's
`lifetime_hours`. It is stored with `expires_gamets`, the game time it
expires at (416,667 gamets per game hour). `findHappened()` leaves it out of a
history from that game time on; loading an earlier save makes it live again,
because expiry is a game time. `findHappenedAfter()`, which the memory worker
reads, never returns an event with an expiry, so it does not come back as a
long-term memory. For the same reason the writers of lasting text, the
Background Life diaries and letters and the dynamic biography, call
`recentHistory($request, withoutExpiring: true)`, which leaves out every event
with an expiry, live or not. Dialogue prompts keep showing live short-lived
events.

Without a lifetime of its own, a core event gets one only when it is idle
(`ContextEventInput::IDLE_ACTION_HOURS`): `draw_weapon`, `sheathe_weapon`,
`use_furniture` and `leave_furniture` last 1 game hour, `consume_item` and
`harvest` 6. An `ambient_dialogue` bark (`topic_kind` hello, combat,
detection or misc) lasts 6 game hours; scene lines, and lines without a
kind, never expire.

## Folded history

`HistoryFold` folds the history lines when a prompt is built, after the reply
segments and quest updates; stored events are never merged. A start that the
same actor ends within 1 game hour and 8 lines drops out with its end
(sitting down and getting up from the same furniture, drawing and sheathing a
weapon). Back-to-back actions of one actor become one line: milestones of one
skill (`Reece's Lockpicking skill rises from 20 to 100.`), items eaten,
gathered or picked up (`Reece gathers Frost Mirriam x2, Nirnroot.`, at most 8
items a line) and the same action written the same way (`... (6 times).`).
Back-to-back spoken lines of one speaker to the same listener, within 10 game
minutes and in the same conversation, become one line. A background line one
speaker repeated word for word keeps only its newest copy. A folded line keeps
its first line's ids and game time. Selection counts a run of actions once
toward `max_events`, and each further event of it as 6 tokens.

Save rollback is unchanged: a load deletes every event after the loaded game
time, expired or not. Expired events are kept: a load may name a save the
server never recorded, earlier than every kept save point, where the event is
live again, so no kept save point is a safe deletion boundary.
`bin/message-maintenance.php` still reports `expired_events_deleted`, which
stays 0 until such a boundary exists.

## Event monitor

The Events page reads each listed event's status from `_display.status` of
the edit API: `stored` (offered, and to whom), `filtered` (cancelled or
pending line, switch off globally, bookkeeping type, or plugin not
enabled) or `expired` (with the game date it ended). `EventMonitor` works it
out from the stored row, the registry, the global switches and the newest
game time of the playthrough; nothing is written. Live mode re-reads the 50
most recently recorded events every 5 seconds and pauses while the tab is
hidden or a record is open. Refused or dropped events were never stored, so
they are not listed.

## Which events reach an NPC's history

With a target NPC, `buildContext()` keeps:

- the spoken lines where the NPC is in `characters_present`;
- `npc.action`, `player.action`, `location` and `book.read` events where the
  NPC is in `characters_present` (as actor, target...) or in `party`, so a
  follower sees what the player does.

- `time.skip` events whatever the NPC did, because time passes for everyone:
  an NPC that was far away still learns why time jumped between two lines.
- its own `bgl.thought` events: the NPC is their only character and they have
  no party, so no other NPC sees them. A scene's context (no target NPC)
  never has them, and `memory-context` never summarizes them (the diary
  reaches memory through `memory-sources`). `context.include.bgl_thought`
  takes them out.
- its own `bgl.travel` and `bgl.diary` events, private in the same way and not
  summarized either, so an NPC that travelled knows it when it next talks.
  `context.include.bgl_travel` and `context.include.bgl_diary` take them out.
- the `bgl.conversation` events it took part in: the NPCs who talked (those
  CHIM knows) are their characters and they have no party, so nobody else
  sees them, a follower of the player included. Unlike thoughts they are
  summarized into memories like spoken lines. `context.include.bgl_conversation`
  takes them out.
- the `bgl.trade` events it took part in: a purchase or sale between a
  Background Life NPC and a merchant CHIM knows, with the two of them as its
  characters (`buyer`, `seller`) and no party, so nobody else sees it. Like
  travel it is never summarized. `context.include.bgl_trade` takes them out.

The dialogue endpoint never builds the scene history for an NPC it was asked to
address but could not resolve, such as a line that arrives before that NPC's
`npc.add` is stored. That request sets `currentChainOnly`, so its history keeps
only the lines of the current `chain_id`: the player's line it certainly heard.
A deliberate scene request (no target NPC) is unchanged. Registration later
resolves only the references each event stored for its own actors, so it never
adds the NPC to a line it was not present for.

Each of the five types has a switch, `context.include.npc_action`,
`context.include.player_action`, `context.include.location`,
`context.include.book_read` and `context.include.time_skip`, default on,
that can be set globally, per profile and per NPC. A scene's context (no target NPC) has every type except
`memory.recall`, `bgl.thought`, `bgl.travel` and `bgl.diary`, minus the ones switched off globally.

`context.include.ambient_dialogue` is on by default and uses the same scopes.
It controls game-authored background speech. An NPC still needs to have been
present for the line. The switch filters history candidates before the query
limit, so ambient lines cannot crowd out direct dialogue when the switch is
off. The events are still recorded. Direct dialogue, menu dialogue and pending
lines in the current chain follow their existing rules. The oldest selected
history event still determines the memory recall cutoff when history is present.

### Selection limits

`context.max_events` counts the segments of one NPC reply (`dialogue` events
with the same `request_id` and speaker) as one event. The three newest
location changes and the two newest time skips the NPC may see are always
kept, outside `max_events` but inside the token budget, so the history says
where the party came from and why time jumped; they never move the memory
recall cutoff. The history lines join the segments of
one reply again (see [PromptManager, History](../PromptManager/README.md#history)).

`sections['locationBeforeHistory']` is the name of the newest named location
event before the first history line that is not itself in the history, or
`null` when the history is empty or there is none. It is found even when the
history holds no location change, so PromptManager writes "Before the events
below, <player> was at <name>." as the first history message.

### Excluded history event types

`context.history_excluded_event_types` (see
`managers/ConfigManager/README.md`) is read in `buildContext()` for the
answering NPC (its own value, its profile's, the global one), or globally for a
scene. The effective value is validated as a whole with the setting's
registered check; a malformed stored global list is treated as `[]`, never
applied in part. Happened events of a listed type are dropped from `sections['history']`
after the window was selected, so nothing older is pulled in to fill the
room. The pending lines of the chain, `recentEvents`, the token estimate, the
memory recall cutoff and the mood given to recall still use the whole window.
When `location` is listed, `locationBeforeHistory` is `null`; the current
location in the world section is unchanged. Recording, the event monitor,
`recentHistory()` (Background Life and the other workers), memories, Oghma,
saves and the dialogue lifecycle are not affected.

## First meeting

`buildContext()` sets `sections['newAcquaintance']` when the NPC the prompt
is for talks to the player and has only just met them: it is the number of
earlier exchanges they had, `0` for their first conversation. From
`context.first_meeting.exchanges` earlier exchanges on (default 5, so the
first reply and the next four), and always for a scene, it is `null`. The NPC
treats the player as a stranger at first and as a barely known acquaintance
for the next few exchanges, so it does not start using the player's name
right away.

- The request says whether the NPC talks to the player
  (`DialogueContextRequest::$talksToPlayer`): the dialogue route sets it for a
  player line, a comment to the silent player and an NPC greeting. A Rechat
  turn answers another NPC. Combat barks and the short greeting fallback use
  the same exchange count without building the whole dialogue context.
  Before the first exchange, barks and greetings refer to the player by role
  in the meeting note, recent history and recollections. Stored events keep
  the player's name. Neither a bark nor a greeting counts as an exchange.
- A conversation is a `dialogue` or `menu_dialogue` line where the NPC was the
  `speaker` or the `listener`, that is spoken (or game-authored) and at or
  before the request's `(gamets, gametm)`. Barks (`ambient_dialogue`), lines
  the NPC only overheard (role `present`), pending or cancelled replies and
  other playthroughs do not count.
- An exchange is one chain; a line without a chain counts as an exchange of
  its own. The DLL starts a new chain with every player line, so each player
  line and its reply is one exchange. The request's own chain is left out,
  because the player's line of this exchange is already stored.
- The whole stored timeline counts, not only the selected history, so a talk
  that fell out of `context.max_events` or the token budget still counts. A
  load deletes the events after the loaded point, so a talk the player loaded
  away no longer counts.
- Leaving `first_meeting` out of the NPC's `context.prompt_excluded_sections`
  turns the note off, such as for an NPC the player knew before anything was
  recorded (a spouse, a housecarl, a save from before CHIM was installed). The
  count is one query that stops after `context.first_meeting.exchanges`
  exchanges, and runs only while the list keeps the note.

[`PromptManager`](../PromptManager/README.md) writes the note.

## DLL event contract

Endpoint:

```text
POST /api/v1/context/event
```

Every request must have this envelope:

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "event_type": "npc.action",
  "gamets": 123456,
  "gametm": 987654,
  "characters_present": [
    { "rid": "0001A694", "role": "actor" }
  ],
  "party": [
    { "rid": "000A2C94" }
  ],
  "payload": {
    "action": "draw_weapon",
    "description": "Faendal draws his bow."
  }
}
```

Required common fields:

| Field | Type | Description |
|---|---|---|
| `type` | string | Must be `context.event`. |
| `playthrough_id` | UUID | The active playthrough. |
| `event_type` | string | One of the supported event types. |
| `gamets` | non-negative integer | `GameDaysPassed` × 10,000,000 (not seconds). |
| `gametm` | non-negative integer | PC monotonic clock, ns since boot; orders events within one `gamets`. |

Optional common fields:

| Field | Description |
|---|---|
| `characters_present` | Actors involved in the event, represented by `rid` or `character_id`; roles are required. |
| `party` | Party members represented by `rid` or `character_id`. |
| `chain_id` | Exchange chain identifier; the DLL starts a new one with every player line. |
| `request_id` | Related server request identifier, when available. |
| `payload` | Original event object, retained unchanged for traceability. |

The player may be represented by `00000014`. Stable character IDs are
preferred whenever the server already knows them. The DLL must not provide
`location_id`; location identity is assigned by the server's future location
manager.

## Wire contract and retired protocol 2

[`WIRE-CONTRACT.md`](./WIRE-CONTRACT.md) is the reference for this endpoint:
every body is the ordinary `context.event` above. The captured "protocol 2"
bodies (`origin`, `references`, `type: context.physical_fact`) and the old
`core_physical_observation` store were never reachable and were removed. Item transfers and
equipment changes are now ordinary `npc.action` events with a detail row
(`npc.action` below and the wire contract, "Physical facts"); the DLL does
not send them yet.

## Event-specific payloads

### `ambient_dialogue`

Required:

- one `speaker` in `characters_present`;
- `payload.text`.

Optional:

- `payload.topic`.

This is stored with `dialogue_status = spoken`.

### `menu_dialogue`

Required:

- one `speaker` in `characters_present`;
- `payload.text`.

Send one event for each spoken line and identify the other side as a
listener where possible. `chain_id` changes with every player line, so it
groups one exchange, not the whole conversation.

This is stored with `dialogue_status = spoken`.

### `npc.action`

Required:

- one `actor` in `characters_present`;
- `payload.action`.

Optional fields include `description`, target information, and item
information.

With `payload.action` `cast_spell` (also as `player.action`) the game puts
the spell's name in `spell` and its `spell_rid`. Before such an event is
stored, `SpellCastPolicy` applies `context.record.npc_spell_casts` (NPC casts
only) and `context.record.ignored_spells` (whole names, any case); a cast
they leave out is answered `context.event.ignored` and never stored (see
`managers/ConfigManager/README.md`). No other action or event type is looked at.

Fight and magic actions send fields that `ActionNarration` words, instead of
the game's `description`:

- `killed` (also as `player.action`): `target_name`, and optionally `weapon`,
  `spell` or `unarmed`, `finisher`, and `foe` (`dragon` or `stronger`).
- `cast_spell` with a `target_name`.
- `reanimate` (caster `actor`, raised `target`), `reanimated` (raised `actor`),
  both with optional `spell` and `duration_game_hours`, and `reanimation_end`
  (raised `actor`).
- `resurrected` (the NPC as `actor`): an NPC that was dead is alive again without
  reanimation magic, such as by a script, a mod or the console. No cause is
  sent, since the game does not tell who brought it back. Its text is "X has
  returned from the dead.", and the NPC and the NPCs near it see it like any
  other action.

`CharacterManager/ReanimationState` reads those last three from the history: an
NPC is a reanimated corpse while its newest reanimation has no later end or
death and its time has not run out. The answering NPC then gets a
`<reanimated>` block in its character section, and other NPCs see
`[reanimated corpse]` on its nearby row. No profile or biography is written.

An NPC's `consume_item` (the NPC as `actor`) is sent when it drinks or eats
through CHIM: the consume action, or an item the player hands over with
Interact. It carries `item_name`, `base_rid`, `base_plugin` and `kind`
(`food` or `potion`). `CharacterManager/DrunkState` reads these: an NPC that
takes `npc.drunk.drinks` alcoholic drinks within `npc.drunk.window_hours`
game hours is drunk for `npc.drunk.duration_hours` after its last drink, and a
drink taken while drunk extends it. A death or return from the dead after that
drink ends it. A drink is alcohol when its tags hold `alcohol`: its Items page
tags when it has any, else the `tags` the bundled item catalog gives it
(`core_item_description.tags`, which tags the vanilla and DLC drinks). A drink
the catalog does not know and nobody tagged counts when its name holds a word
such as mead or wine. The
answering NPC then gets a `<drunk>` block in its character section (the
`npc_drunk` wording, editable in the Prompts Manager; its default is
`DrunkState::DEFAULT_DESCRIPTION`), written twice: under its own identity row
and again right after its speech style, so it wins over the usual way of
speaking. Its dialogue turn also ends with a short reminder that it is
drunk (the `npc_drunk_turn` wording, default
`DrunkState::DEFAULT_TURN_REMINDER`). Its reply
audio is slowed and slurred in front of its own voice filter, and each reply
line carries `result.drunk_game_hours` so the game makes it stumble now and
then; a reply without it stops the stumbling at once. Nothing is stored, so a
save rollback undoes it.

A later `resurrected` event ends a reanimation the same way, and it undoes the
NPC's death: `ContextEventDAO::diedAfter` reads only the newest death or return
from the dead, so an NPC that came back is no longer reported as dead (for
example `isDead` of the plugin API's NPC reader).

With `payload.action` `items_transferred` or `equipment_changed` the event
is a physical fact: `items` (and `direction` for a transfer) are then
required and checked, an equipment change takes no `target`, the server
writes the text from them, and one `core_physical_observation`
row is stored with it. See [`WIRE-CONTRACT.md`](./WIRE-CONTRACT.md),
"Physical facts".

### `player.action`

Required:

- `payload.action`.

Optional:

- `payload.description`.

### `book.read`

Recorded only by the server, after the book is stored in `core_book`.

Required:

- the player as `actor` in `characters_present`;
- `payload.title`; the server always adds `payload.book_id`.

The payload also has `text` (the narrative line for the context, such as
`Player read the book "The Book of the Dragonborn".`), `description`, `kind`,
`book_rid` and `read_from` (`world` or `inventory`), never the book's text.
The player is the `actor`; the followers in `party` see the read through the
party. `context.include.book_read` decides whether it reaches a context,
globally, per profile and per NPC.

### `time.skip`

Sent by the DLL when the player stops waiting (`TESWaitStopEvent`) or wakes
up (`TESSleepStopEvent`); the start events only mark the game time, so the
DLL measures the skip itself.

Required:

- `payload.cause`: `wait` or `sleep`;
- `payload.hours`: game hours that passed, a number from 0 to 744.

Optional:

- `payload.interrupted`: `true` when the wait or the sleep was cut short;
- the player as `actor` in `characters_present`.

The event's `gamets` is the end of the skip. The server writes `text` from
these fields when the game sent none. Every NPC's history may hold it, and
the two newest are always kept (see "Selection limits");
`context.include.time_skip` takes them out.

```json
{ "cause": "sleep", "hours": 7.98, "interrupted": false }
```

### `quest.objective_displayed`

`plugin`, `baseid` (nonzero local FormID), `objective_index` (0 to 65535)
and `instance_id` (0 to 4294967295), either alone or with all of `state`
(`displayed`, `completed` or `failed`), `quest_name` (the journal name, may
be empty) and `objective_text` (the journal's wording). It also needs the
load's top-level `session_id` and a UUID `request_id`, and is checked by
`QuestObjectiveIngress`, not by the ordinary path; no plugin event hook
is handed it. The whole contract is in
[WIRE-CONTRACT](./WIRE-CONTRACT.md#quest-events-questobjective_displayed-and-questjournal).

```json
{ "plugin": "skyrim.esm", "baseid": "0003372B", "objective_index": 10, "instance_id": 0,
  "state": "completed", "quest_name": "Bleak Falls Barrow", "objective_text": "Retrieve the Dragonstone" }
```

Only the followers listed in `party` have a worded objective, in their
history, memories and diaries; other NPCs, the narrator and a scene without
an NPC never do, and an identity-only objective reaches nobody. The server
writes `text` as `Quest "Bleak Falls Barrow": completed "Retrieve the
Dragonstone".`, and updates of one quest that follow each other in a history
or a memory become one line (`QuestProgressText`).

### `quest.journal`

`complete` (false when the game's reading was cut) and `quests`, each
`{name, objectives, active}`, with at most 10 objectives in all. `active` is
the journal's tracked flag; it is optional and a quest without it (an older
plugin) is stored as active. The newest reading up to the dialogue's game
time is the `quest_journal` prompt section of the followers listed with it,
active quests first and marked `(active)`; an empty one with no `party` ends
it. It is never a history line or a memory.

### `location`

The payload describes the new location with the fields the game knows. The
server resolves `location_rid` to the event's stable `location_id` through the
LocationManager (`../LocationManager/README.md`); a location not exported yet
stays in `unresolved_references` (field `location`) and is filled in when the
location is stored.

```json
{
  "name": "The Bannered Mare",
  "location_rid": "00012345",
  "cell_rid": "00023456",
  "interior": true,
  "hold": "Whiterun Hold",
  "weather": "rain"
}
```

Every field is optional, so an unnamed location, a cell only or an empty
payload is still a location change. A field that is sent is checked by
`LocationObservation` (see `managers/WorldManager/README.md`): `null`, an
empty name or hold, an invalid rid, a non-boolean `interior` or another
weather word is refused with 400. Other keys, such as `text`, `description`
and `passages`, are kept. A `location_id` inside the payload is kept as data
and never used; the game may not send `location_id` at the top level.

Actions (`player.action`, `npc.action`) and dialogue lines the player speaks
carry no place of their own. They take the `location_id` of the newest
`location` event at or before them (by `gamets`, `gametm`, then ID), only when
that event's location is resolved; with none, or an unresolved one, they have
no `location_id`. So memories, the timeline and Dynamic Oghma rumors
know where an action happened.

When a plugin changes the event, the result must again fit 64 KiB and a
nesting depth of 16, and is checked like any event.

## Dialogue lifecycle

`dialogue` is the event type; lifecycle is stored independently in
`dialogue_status`:

```text
pending -> spoken
pending -> cancelled
```

- `pending`: generated or received, but not confirmed as spoken;
- `spoken`: confirmed by the game or deliberately assumed for rechat;
- `cancelled`: superseded and excluded from active context.

For anticipatory `rechat`, a pending line may be marked spoken with metadata:

```json
{
  "speech_confirmation": "assumed",
  "reason": "rechat_prefetch"
}
```

The event still retains its `request_id` and `chain_id`, so it can be
related to or cancelled with its exchange.

## Dialogue request lines

`POST /api/v1/dialogue/request` records both sides of the exchange as
`dialogue` events through
[`DialogueEventRecorder`](DialogueEventRecorder.php), in the playthrough the
request was spoken in: its validated `playthrough_id`, admitted only while
that playthrough was the active one. That route never falls back to the active playthrough. Only
admission checks it: these events, and the context read for the reply, are
written and read after the `202` without checking it again.

`DialogueContextRequest` carries only `playthroughId`, because that is all
`buildContext()` uses. The request's `session_id` stays in the request input
and its stored `requestPayload`, and is echoed on its results; the DLL uses
it to drop results of an earlier load. Other callers and endpoints are
unchanged.

| Line | When | Speaker / listener | Status | `request_id` | Metadata |
|---|---|---|---|---|---|
| Player line | after the `202` acknowledgement | `dialogue.speaker` / `routing.listener` | `spoken` | server request ID | `speech_confirmation: confirmed`, `reason: player_input` |
| NPC reply | before `MessageHandler::complete()` | `routing.listener` / `dialogue.speaker` | `pending` | `origin_request_id` | `message_id` |

When the stored request has a valid `conversation_id` (a lowercase UUID), both
lines also keep it in their metadata as `conversation_id`. A Rechat follow-up
gets the root request's value. No column, table or migration is added.

Both lines use the request's `gamets`, `gametm`, and `chain_id`; at equal
game time the player line is first by ID. `characters_present` lists the
speaker, the listener, and every other valid `actors.present` rid once, with
role `present`, except a row the game marks `hears: false` (out of earshot for
the chat's Speech mode, still listed as present for the prompt); `party` comes from `actors.companions`. The payload holds
`text` and, when given, `speaker_name`, `listener_name`, `input_mode` and
`nearby` (player; the creatures, enemies and bodies of `actors.nearby`, as
`NearbyCreatures` keeps them) or `mood`, `emotion_intensity`, `lang` and `gesture` (NPC).

The player's line is stored as spoken right away: the player typed or said
it, so it has happened and must be in the context of the reply and of later
requests. `DialogueEventNormalizer` still starts every `dialogue` event as
pending; the recorder then calls `markDialogueSpoken()` with
`SpeechConfirmation::Confirmed` and the reason `player_input`.

The NPC reply is recorded before `MessageHandler::complete()` notifies the
DLL, so the event already exists when the game reports playback. If
`complete()` fails (for example, the message was cancelled or superseded),
the event is cancelled with `cancelDialogue()` and the reason
`message_not_completed` is logged; the message and the request are cancelled
as before. Once `complete()` succeeds, the event is never cancelled by a
later failure, because the DLL already has the reply.

The NPC reply stays pending until the game reports playback. Its queue
message ID is kept in `context_metadata.message_id` (no schema change), and
`ContextManager::findDialogueEventByMessageId()` returns the event for it.

When a new request cancels older queue messages the DLL had not received yet,
`MessageHandler::cancelOlderRequests()` returns their IDs and the request
calls `cancelDialogueForMessages($ids, 'superseded')`, which cancels their
still-pending replies (metadata `reason: superseded`). Delivered replies are
left pending for the playback report.

`POST /api/v1/dialogue/cancel` does the same without a new line:
[`DialogueCancelHandler`](DialogueCancelHandler.php) cancels the undelivered
messages of the `player` and `user_input` scopes (all of them, one
`request_id`, or the requests of one `chain_id`) and calls
`cancelDialogueForMessages($ids, $reason, ['cancel_gamets' => ..., 'cancel_gametm' => ...])`
with the reason from the body (default `player_cancel`). A reply still being
generated cannot complete its cancelled message, so its own request cancels
its event too.

## Playback report (`dialogue/spoken`)

`POST /api/v1/dialogue/spoken` closes the NPC reply when the game reports
playback. [`DialogueSpokenHandler`](DialogueSpokenHandler.php) holds the
rules.

```json
{"type": "dialogue.spoken", "playthrough_id": "<uuid>", "message_id": 62,
 "request_id": "<origin_request_id>", "chain_id": "<chain>",
 "status": "spoken", "gamets": 123456789, "gametm": 987654321}
```

| `status` | Effect on the pending reply | Metadata added |
|---|---|---|
| `spoken` | `spoken` | `speech_confirmation: confirmed`, `reason: played` |
| `interrupted` | `spoken` (the player heard part of it) | `speech_confirmation: confirmed`, `reason: interrupted` |
| `skipped` | `cancelled` | `reason: skipped` |

All three add `playback_gamets` and `playback_gametm`. The reply is found by
`message_id`; a reply of another playthrough, or a `request_id` that is not
the reply's own, is answered `404`, and a playthrough that is not the active
one `409` (`inactive_playthrough`). A reply that is no longer pending is not
changed: the answer is `200` with `applied: false` and its current
`dialogue_status`.

Context recording never breaks the dialogue: any failure is logged under
`DialogueApi`.

## Stable references

Historical context uses stable identifiers:

- characters use `character_id`;
- locations use a future stable `location_id`.

Runtime IDs are accepted as input and resolved through
[`ReferenceResolver`](../ReferenceResolver/). An unresolved RID does
not cause the event to be discarded. It is recorded in
`context_metadata.unresolved_references` and can be resolved later: each
`npc.add` that registers an actor resolves the pending references to its rid
(`resolvePendingReferencesTo()`), because the DLL's events can reach the server
before the registration ends. Each event is resolved under its row lock,
from the characters and metadata stored at that moment, so two resolvers of
the same event never undo each other's references or metadata.

Example:

```json
{
  "unresolved_references": [
    {
      "reference_type": "actor",
      "rid": "0001A694",
      "field": "characters_present",
      "role": "actor",
      "reason": "unknown_reference"
    }
  ]
}
```

## Persistence model

Events are stored in:

```text
core_context_event
```

The record includes:

```text
id
playthrough_id
event_type
gamets
gametm
recorded_at
dialogue_status
characters_present
location_id
party
payload
context_metadata
request_id
chain_id
updated_at
```

Recommended indexes:

```text
(playthrough_id, gamets, gametm)
(playthrough_id, event_type, gamets, gametm)
(playthrough_id, dialogue_status, gamets, gametm)
(request_id)
(chain_id)
```

The compound game-time indexes are intentional. They support queries ordered
by `gamets, gametm` and prevent the clock component from being treated as
a standalone timestamp.

## In-game history and load-scoped delete

The game's Chat and History pages read and remove public conversation lines
of the load being played. Both routes name that load with `playthrough_id`
and `session_id`; any other load answers `409`.

`POST /api/v1/context/history` with `{"type": "history.read", ...}` returns up
to 100 public lines (`PrismaHistoryReadDAO`). Each item has `id`, `gamets`,
`kind`, `speaker`, `text` and `deletable`, which is true for a line recorded
during the current load.

`POST /api/v1/context/history/delete` (`PrismaHistoryDelete`) removes lines:

- `{"type": "history.delete", "playthrough_id", "session_id", "event_ids": [id, ...]}`
  removes 1 to 50 listed lines (History row delete);
- `{"type": "history.clear", "playthrough_id", "session_id"}` removes up to
  200 of the newest public lines of the current load (Chat Delete Events).

The answer is `200 {"type": "history.deleted", "playthrough_id",
"session_id", "deleted", "kept", "absent", "truncated"}`. Errors are the fixed
tokens `bad_request` (400), `method_not_allowed` (405),
`inactive_playthrough` or `inactive_session` (409) and `unavailable` (503).

A line is removed only when all of these hold:

- it belongs to the named playthrough (another id is `absent`, as is one
  already removed, so a repeated request answers cleanly);
- it is a public conversation line by the history read's rules: a spoken,
  confirmed `dialogue` row of a player input or a played reply, with only
  known fields, public visibility and a well-formed speaker and listener
  (otherwise kept as `not_public`);
- it was recorded during the current load, that is after the loaded save's
  `gamets` (`last_loaded_gamets`); a load discards every later event, so
  nothing older can pass (otherwise kept as `earlier_load`). A playthrough
  that was never loaded has only the session its first save started;
- no other saved row points at it: the same check as the NPC history editor
  (memories, diaries, private thoughts, physical
  observations); otherwise kept as `referenced`, so nothing derived is
  cascaded away.

Private events, other event types and every other table are not changed.
The work runs in one transaction under the active playthrough's shared lock,
so a save or load waits for it and the session cannot change midway.

The accepted lines are removed by `ContextEventRemoval::archiveAndDelete()`,
the same path as deleting from Events: they are kept as an undoable edit
branch (`EditArchiveDAO`, cause `edit`) and one `core_edit_audit` row with
channel `game` records the delete. Recently deleted on the Events page lists them
and can undo them for 30 days.

### Deleting events (`ContextEventRemoval`)

`ContextEventRemoval` is the one removal path for recorded events. Besides the
game's narrow rules above, it serves the web rules: any event of one
playthrough, at any game time. An event is kept when the game is still
answering it (`in_progress`, dialogue status `pending`), or when a diary entry was written from
it (`diary`) unless the caller asks to delete those entries too. Memories
summarized from a deleted event stay (the NPC already remembers); `preview()`
lists them. Private thoughts and physical observations go with their event.

Every delete opens a `core_timeline_branch` with cause `edit` and sets
`chim.timeline_branch`, so the archive trigger keeps every removed row,
cascades included. Undo (`EditArchiveDAO::restore()`) puts every archived row
back with its own id, parents first, or nothing; it is refused as `rewound`
when a later load went back before the deleted events, and as `conflict` when
a row with the same key exists or one it needs is gone. A foreign key the
delete set to null is not linked again. Edit branches are kept 30 days, at
most 200 per playthrough, and never appear among the rollback branches.

## PHP API

The main implementation is
[`ContextManager`](../ContextManager/ContextManager.php).

Important contracts:

| Class | Purpose |
|---|---|
| `ContextEventInput` | Validates common event fields and required game time. |
| `ContextEventType` | Defines the supported event allowlist and priorities. |
| `DialogueStatus` | Defines `pending`, `spoken`, and `cancelled`. |
| `DialogueContextRequest` | Describes the game moment and selection limits. |
| `DialogueContext` | Structured selected context for `PromptManager`. |
| `SpeechConfirmation` | Distinguishes confirmed and assumed playback. |
| `ContextEvent` | Doctrine entity and persistence operations. |
| `ContextEventNormalizer` | Per-event validation and normalization contract. |
| `UnresolvedContextReference` | Preserves references that need later resolution. |
| `DialogueEventRecorder` | Records the player line and NPC reply of a dialogue request. |
| `DialogueSpokenHandler` | Applies a `dialogue.spoken` playback report to the NPC reply. |
| `DialogueCancelHandler` | Cancels the player's undelivered dialogue (`dialogue.cancel`) and its pending replies. |
| `PlaybackStatus` | Defines `spoken`, `interrupted`, and `skipped` playback reports. |

The main operations are:

```php
$event = $contextManager->record($eventInput);
$event = $contextManager->record($eventInput, [ContextManager::MESSAGE_ID => $messageId]);
$event = $contextManager->findDialogueEventByMessageId($messageId);
$contextManager->markDialogueSpoken($eventId, $confirmation, $reason, $metadata);
$contextManager->cancelDialogue($eventId, $metadata);
$contextManager->cancelDialogueForMessages($messageIds, $reason, $metadata);
$contextManager->cancelPendingDialogueForChain($chainId);
$context = $contextManager->buildContext($contextRequest);
$lines = $contextManager->recentHistory($contextRequest);
```

`recentHistory()` returns the same history lines `buildContext()` would put
in `sections['history']` for the request, without pending lines and without
the other sections. Background Life uses it for a companion's prompt, so the
recent talk with the player lasts exactly as long as it would in a dialogue.

`buildContext()` returns structured values. It does not call the LLM and does
not build provider-specific prompt messages.

## Context selection

The selection process:

1. restricts all records to the requested `playthrough_id`;
2. includes pending dialogue from the current `chain_id`;
3. excludes cancelled dialogue;
4. keeps every event the NPC witnessed, newest first, until `max_events` or
   the token budget is reached, then stops, so the history has no gaps. There
   is no score: type, characters, location and conversation do not reorder
   it. The newest location changes and time skips are kept on top of
   `max_events`;
5. estimates an event's tokens from its type and payload plus a fixed 10
   tokens for the names the prompt shows, not its whole list of present
   characters, so lines of a crowded scene are not overcounted;
6. joins the segments of one reply, which count as one event;
7. returns selected events in chronological game-time order.

Chronological output uses:

```sql
ORDER BY gamets ASC, gametm ASC
```

Database retrieval for newest candidates uses the inverse:

```sql
ORDER BY gamets DESC, gametm DESC
```

Both components are required in every ordering expression.

Only candidates that passed the playthrough, presence, event-type, status
and age filters are considered, so a line never reaches an NPC that was
absent, and pending or cancelled lines of earlier chains are never
candidates. The candidate pool is `max_events` × 4.

## Prompt sections

`buildContext()` also fills `DialogueContext::$sections`. When
`DialogueContextRequest::$npcCharacterId` is set, only `dialogue`,
`ambient_dialogue` and `menu_dialogue` events where that NPC is in
`characters_present` are candidates. The NPC's profile, the world, knowledge,
memories, rumors and actions come from `CharacterManager`, `WorldManager`,
`OghmaManager`, `MemoryManager`, `RumorManager` and `ActionsManager`, passed
to the constructor as interfaces (the defaults are used when omitted).
`OghmaManager` gets the NPC's `character_id`, its stored knowledge tags (from
the profile), the location name and the player's line; only the tags decide
what it may know. It may send that line to its optional routing connector only
when `DialogueContextRequest::$knowledgeRouting` is true (set by the dialogue
route for an eligible line), the line is set and the history is not limited to
the current chain, and only when that line is also an explicit lore question
with a routing connector assigned; see
[Lore question routing](../OghmaManager/README.md#lore-question-routing). Without an imported Oghma catalog the context fails with
`oghma_catalog_not_imported` instead of having no knowledge.
[`PromptManager`](../PromptManager/README.md) writes the sections as messages.

`playerBackground` is the background the player wrote for the playthrough of
the request (`Playthrough::readBackground($request->playthroughId,
withAudience: true)`; see `managers/SaveState/README.md`), and only when this
recipient may know it. `DialogueContextRequest::$playerBiographyEligible`
(strict boolean, default `false`) says whether the recipient, scene and
selection permit a known biography. The dialogue route sets it only on a fresh
turn spoken by the player to a resolved NPC whose runtime ID is in that
request's own `actors.present`, while the prompt keeps `nearby_actors` and
`nearby_actors.basic_summary`; a Rechat follow-up is always `false`. The text
is read only when that flag is `true` and `npcCharacterId` is resolved, and it
is used only when the stored `bio_known_by_all` is exactly `true`. Otherwise
(private, never chosen, ineligible, unresolved, unknown or missing) the
section is `''`, so neither the plugin hooks that receive the sections nor
the prompt see private text. Shown text is kept exactly as stored; only
`PromptManager` escapes it, and it drops a blank one. Callers that do not set
the flag, such as Background Life and the dynamic biography worker, get no
player background.

On the dialogue route the playthrough ID is the request's validated origin,
fixed before the `202`; the active playthrough is never read. The text is read
with one primary-key `SELECT` while the context is built, after the `202`, so
it is the latest text saved for that playthrough at that moment; an edit made
after the read does not change this context or its prompt, and the next
request reads the new text. An unknown playthrough gives `''`; a database
error fails the context like any other read, when the text is read at all.
The text is kept exactly as stored (up to 4000 characters, whitespace
included). It is authored by the player, not observed by the game: it does
not choose Oghma topics, recall memories, change the NPC profile or offer
actions, and nothing is written for it.

`standingOrders` lists the texts of the answering NPC's open standing orders
(`core_bgl_task` rows of kind `order`, oldest first; see
`managers/BglManager/README.md`); without an NPC it is empty.

`letterCorrespondence` lists the letters between the player and the answering
NPC that were not talked through yet (`BglLetters::correspondenceForDialogue`,
at most 6, oldest first). Building it stores a `discussed` receipt for each
while a game load is active, and a letter stays one more game hour after that,
so the whole conversation keeps it. Without an NPC it is empty.

## Responses and errors

Successful event recording returns:

```json
{
  "type": "context.event.recorded",
  "event_id": 42,
  "event_type": "npc.action",
  "dialogue_status": null,
  "unresolved_references": []
}
```

Typical errors:

- `400`: malformed event or unsupported event type;
- `409`: event belongs to an inactive playthrough;
- `503`: storage or infrastructure failure.

An event with unresolved references is still stored. The unresolved references
are reported explicitly; they are never silently converted into a successful
stable reference.

## Implementation sequence

1. Validate the event contract and required `gamets`/`gametm`.
2. Normalize references through `ReferenceResolver`.
3. Persist `core_context_event`.
4. Add dialogue state transitions and rechat handling.
5. Add location resolution through `LocationManager`.
6. Implement context scoring and limits.
7. Integrate `MemoryManager`, `OghmaManager`, `RumorManager`,
   `WorldManager`, and `ActionsManager`.
8. Pass the structured result to `PromptManager`.

## Tests

The test suite must cover:

- required and non-negative `gamets` and `gametm`;
- ordering by the `(gamets, gametm)` pair;
- isolation by `playthrough_id`;
- stable `character_id` persistence;
- unresolved-reference retention;
- event-specific validation;
- dialogue state transitions;
- `ambient_dialogue` and `menu_dialogue` being spoken on creation;
- cancellation of speculative rechat lines;
- exclusion of cancelled lines;
- event and token limits;
- rejection of unsupported types such as `quest`.
