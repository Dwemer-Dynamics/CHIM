# Context event wire contract

What the DLL sends to `POST /api/v1/context/event` and what it gets back.
The field-by-field rules of each event type are in [`README.md`](./README.md).
This is the only wire
the endpoint has: the captured "protocol 2" carriers described in older
commits are not supported (see the last section).

Status (2026-11-06): matches `api/v1/context/event.php` and
`ContextEventInput`. Checked by the existing tests in `tests/ContextManager`,
not in the game.

## Body

One JSON object per request, at most 64 KiB and nested at most 16 levels.

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "event_type": "npc.action",
  "gamets": 123456,
  "gametm": 987654,
  "characters_present": [
    { "rid": "0001A694", "role": "actor" },
    { "rid": "00000014", "role": "target" }
  ],
  "party": [{ "rid": "000A2C94" }],
  "payload": { "action": "draw_weapon", "description": "Faendal draws his bow at the player." },
  "chain_id": "optional",
  "request_id": "optional"
}
```

| Field | Rule |
|---|---|
| `type` | Exactly `context.event`. |
| `playthrough_id` | UUID of the active playthrough (lowercased by the server). |
| `event_type` | `ambient_dialogue`, `menu_dialogue`, `npc.action`, `player.action`, `location`, `time.skip`, `quest.objective_displayed` or `quest.journal` (the quest types have stricter rules, see "Quest events"). `dialogue` and `book.read` are recorded by the server and refused here; `memory.recall` is never accepted. `plugin.<plugin id>.<name>` is a type an enabled plugin declared (see the README, "Plugin event types"); without that plugin it is a `400`. |
| `lifetime_hours` | Optional number above 0 and at most 744: game hours after which the event is no longer offered to prompts. An older server does not read it. |
| `gamets`, `gametm` | Non-negative integers set by the game; the server never replaces them. `gamets` is game time (days passed × 10,000,000). `gametm` is the PC's monotonic clock in nanoseconds since boot, taken when the event happened; it only orders events within one `gamets` and resets on reboot. |
| `characters_present` | Optional list; each entry has a `rid` (hex, stored as 8 uppercase digits) or a positive `character_id`, and a `role` (lowercase word such as `actor`, `target`, `speaker`, `listener`). |
| `party` | Optional list of `{rid}` or `{character_id}`, no role. |
| `payload` | Optional object. Each type's required fields are in the README (for example `npc.action` needs `payload.action` and one `actor`). |
| `chain_id`, `request_id` | Optional text, at most 128 characters. |
| `utterance_id` | Retired. Still accepted from older clients, but not checked or stored. |
| `location_id` | Never sent by the DLL: it is refused. |

Unknown top-level keys are not read and not stored.

## The player

The player is rid `00000014`. It is not an NPC: it is stored as
`{"player": true, "role": ...}`, never resolved and never reported as
unresolved. Narrative texts call it `Player` (`NarrativeText::PLAYER_NAME`),
and the server stores `player_name` from `config/config.inc.php` instead when it is set.

The player doing something:

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "event_type": "player.action",
  "gamets": 123500,
  "gametm": 1000,
  "characters_present": [
    { "rid": "00000014", "role": "actor" },
    { "rid": "000A2C94", "role": "witness" }
  ],
  "payload": { "action": "sheathe_weapon" }
}
```

Stored with the text `Player: sheathe weapon.`. Lydia (`000A2C94`) gets it
in her history because she is in `characters_present`; a follower listed in
`party` gets it too. `context.include.player_action` (global, profile or NPC)
can leave it out.

An NPC acting on the player is the `npc.action` in the first example, with
the player as `target`.

## Answer

The event is stored before the answer, with its references resolved through
`core_npc_actor`:

```json
{
  "type": "context.event.recorded",
  "event_id": 42,
  "event_type": "npc.action",
  "dialogue_status": null,
  "unresolved_references": [
    { "rid": "FF000D21", "field": "characters_present", "role": "actor", "reason": "unknown_reference" }
  ]
}
```

An actor not registered yet does not stop the event. The DLL can send
`npc.add` for it; when that registration succeeds (`status: managed`), the
event gets the NPC's `character_id`.

| Status | When |
|---|---|
| `200 context.event.recorded` | Stored. |
| `200 context.event.ignored` | A plugin's `game.event.received` filter dropped it, or it is a `cast_spell` the spell settings leave out (`context.record.npc_spell_casts`, `context.record.ignored_spells`); nothing is stored. |
| `400` | Malformed body, unsupported event type, missing required field, or a refused field (`dialogue`, `book.read`, `location_id`). |
| `409` with `reason: inactive_playthrough` | `playthrough_id` is not the active playthrough; send `save/loaded` or `save/created` first. |
| `409` with `reason: stale_session` | Quest objectives only: `session_id` is not the load the server follows. |
| `409` with `reason: request_id_conflict` | Quest objectives only: the `request_id` is already stored for a different event. |
| `503` | Storage or server failure. |

## Quest events (`quest.objective_displayed` and `quest.journal`)

The game tells the server which quest objective the player was shown as new,
completed or failed, and which quests the player's journal shows. The followers
who were with the player learn them; nobody else does.

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "session_id": "0a1b2c3d-1111-4222-8333-444455556666",
  "request_id": "6c1f9d3e-2b4a-4c8d-9e0f-1a2b3c4d5e6f",
  "event_type": "quest.objective_displayed",
  "gamets": 123456,
  "gametm": 987654,
  "characters_present": [],
  "party": [{ "rid": "000A2C94" }],
  "payload": { "plugin": "Skyrim.esm", "baseid": "0003372B", "objective_index": 10, "instance_id": 0,
    "state": "completed", "quest_name": "Bleak Falls Barrow", "objective_text": "Retrieve the Dragonstone" }
}
```

| Field | Rule |
|---|---|
| `session_id` | Required lowercase UUID of the load, the one the DLL sent with the last `save/loaded` or `save/created`. Any other one is `409 stale_session`, so quest text from before a load, a reload of the same save included, is never stored. |
| `request_id` | Required lowercase UUID, the same on every retry of one delivery. A retry gets the first receipt back unchanged; the same ID with another game time, payload or load is `409 request_id_conflict`. |
| `party` | The followers with the player, at most 32. The server lists them and the player as the event's witnesses (role `present`). |
| `characters_present` | Absent or empty: the sender cannot name witnesses. |
| `payload.plugin` | The quest's plugin file (`.esm`, `.esp` or `.esl`), stored in lower case. |
| `payload.baseid` | The quest's FormID local to that plugin: eight hexadecimal digits starting `00`, not `00000000`; an `.esl` allows `00000001` to `00000FFF`. Stored in upper case. |
| `payload.objective_index` | Integer 0 to 65535 (`BGSQuestObjective::index` is 16 bits). |
| `payload.instance_id` | Integer 0 to 4294967295 (the instance ID of an instanced objective is 32 bits). |
| `payload.state` | `displayed`, `completed` or `failed`. |
| `payload.quest_name` | The journal name, at most 256 bytes of plain text, or empty. |
| `payload.objective_text` | The journal's wording, 1 to 512 bytes of plain text (no control characters, line breaks or angle brackets). |

The last three payload fields come together or not at all. Without them the
event is the record identity only and takes no `party`.

`quest.journal` has the same top-level fields and rules, and the payload
`{"complete": bool, "quests": [{"name": text, "objectives": [text], "active": bool}]}`:
at most 10 objectives and 2500 bytes of objective text in all, each quest with a
name and at least one objective. `active` is the journal's tracked flag; the
game sends the tracked quests first, then the other journal quests, and the
tracked ones fill the bounds first. `active` is optional: a quest without it
(an older plugin, which sent tracked quests only) counts as active, and is
stored with `active: true`. `quests: []` with no `party` says that nobody
holds the journal any more. Any other key is a `400`.

What the server does:

- Checks everything above, then, in one short transaction that locks the
  active playthrough row (`Playthrough::withActivePlaythrough`, `FOR NO KEY
  UPDATE`), compares `session_id` with `core_playthrough.companion_comment_session`,
  looks the `request_id` up (`core_context_event_request_idx`) and stores one
  `core_context_event` row with the session in its metadata. Saves and loads
  lock the control row and then the same playthrough row, so they wait for
  it; two deliveries of one request are checked one after the other.
- A load to an earlier save deletes it like any later event.
- No `api.request`, `api.response` or `game.event.received` filter sees the
  body or the answer, and `game.event.recorded` is never queued for it. A
  body the endpoint cannot read or decode (over 64 KiB, not JSON, nested
  deeper than 16) is kept from those filters as well and gets its ordinary
  `400`. A plugin that turns another event into one gets a `400`.
  These are hook guarantees only: a plugin that reads the database, the
  admin pages or a follower's prompt is not kept from the text.
- A worded objective is in the history of the followers in `party` while
  their `context.include.quest_progress` is on, never in a scene without an
  NPC. The memory worker keeps it from the LLM and stores its lines as a
  memory only those followers remember.
- The newest `quest.journal` is the `quest_journal` prompt section of the
  followers listed with it, under the same switch: active quests first,
  marked `(active)`, then the others.
- A server before this change refuses the worded form and `quest.journal`
  with a `400`; update the server before the plugin.

## Not supported: protocol 2 (retired 2026-11-06)

The B3 batch added a second carrier on this
endpoint: `context.event` bodies with `origin` and `references`, and
`type: context.physical_fact` bodies for item transfers and equipment
changes, stored in `core_physical_observation`. Those bodies were refused
unless the server had negotiated registration protocol 2, which it never
did, and the DLL never sent them. The code is removed. Now:

- `type: context.physical_fact` is a `400`;
- in a `context.event`, `origin` and `references` are not read; the body is
  checked as the ordinary event above, so only `characters_present` and
  `party` name its actors.

## Physical facts: item transfers and equipment changes

A physical fact is an ordinary `context.event` with `event_type: npc.action`
and `payload.action` `items_transferred` or `equipment_changed`; there is no
other carrier. The server records it like any `npc.action`
(`core_context_event` is canonical) and adds one detail row in
`core_physical_observation`, written in the same transaction. **Status:**
the server accepts and stores it; the DLL sends it for follower exchanges,
gifts and trades with merchants; none of it has been tried in the game.

Roles in `characters_present`:

| Role | Rule |
|---|---|
| `actor` | Exactly one: who did it. The player is `{"rid": "00000014"}`. |
| `target` | Transfers: exactly one, the other side, never the same character as the actor: a `rid` and a `character_id` that resolve to the same NPC at ingest are refused too. A side unknown at ingest that later resolves to the same NPC is kept; it is not refused or remapped afterwards. Equipment changes: refused; characters who see it use `witness`. |
| any other, such as `witness` | Optional. Characters present who saw it; with `party`, they decide which NPCs have the event in their history, as for any event. |

Payload fields (other fields are kept in the event payload unchanged, but
the narrative text and the detail row use only these):

| Field | Rule |
|---|---|
| `action` | `items_transferred` or `equipment_changed`. |
| `direction` | Transfers only: `give` (items went from the actor to the target) or `take` (from the target to the actor). |
| `items` | List of 1 to 32 objects. `name`: text, 1 to 128 characters, no control characters. Transfers: `count`, an integer from 1 to 1000000. Equipment changes: `equipped`, `true` or `false`. Optional `form_id`: the item's hexadecimal FormID, stored as eight uppercase digits. |
| `trade` | Transfers only, optional: `true` when the transfer was a trade with a merchant (BarterMenu or a confirmed purchase). The player is the actor and the merchant the target. The text then says "sold" (`give`) or "bought" (`take`), or, for a fact whose items are all gold (`form_id` `0000000F`), "paid" (`give`) or "received" (`take`). Any value other than `true` or `false` is refused. |
| `text` | Optional. When given it is kept as the narrative text; otherwise the server writes it from the fields above. `description` is not used for these actions. |

Anything else in these rules (wrong type, count out of range, missing or
repeated role, a target on an equipment change) is a `400` and nothing is stored, so the text written from a
fact never claims items or counts the game did not send.

Player gives Lydia a sword (stored text "Player gave Steel Sword x1 to Lydia."):

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "event_type": "npc.action",
  "gamets": 1234567,
  "gametm": 12,
  "characters_present": [
    {"rid": "00000014", "role": "actor"},
    {"rid": "000A2C94", "role": "target"}
  ],
  "payload": {
    "action": "items_transferred",
    "direction": "give",
    "items": [{"name": "Steel Sword", "count": 1, "form_id": "00013989"}]
  }
}
```

The player taking gold from Lydia is the same body with `"direction":
"take"` ("Player took Gold x50 from Lydia."); Lydia giving the player gold
has Lydia as `actor`, the player as `target` and `"direction": "give"`
("Lydia gave Gold x50 to Player."). Two NPCs give one fact, not one per
side.

A trade sends the items and the gold as separate facts, all with `"trade":
true`. The player selling Belethor a sword for 40 gold is two facts:
`"direction": "give"` with the sword ("Player sold Steel Sword x1 to
Belethor.") and `"direction": "take"` with the gold ("Player received 40
gold from Belethor."). Buying is `take` for the items ("Player bought ...
from Belethor.") and `give` for the gold ("Player paid 40 gold to
Belethor.").

The player equips a sword in front of Lydia ("Player equipped Steel Sword
and unequipped Iron Dagger."):

```json
{
  "type": "context.event",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "event_type": "npc.action",
  "gamets": 1234570,
  "gametm": 0,
  "characters_present": [
    {"rid": "00000014", "role": "actor"},
    {"rid": "000A2C94", "role": "witness"}
  ],
  "payload": {
    "action": "equipment_changed",
    "items": [{"name": "Steel Sword", "equipped": true}, {"name": "Iron Dagger", "equipped": false}]
  }
}
```

The detail row (`core_physical_observation`): `kind` is `item_transfer` or
`equip_change`; `gamets` and `gametm` are the event's; `context_event_id`
is the event (unique, `ON DELETE CASCADE`, so a load that discards the event
discards the row). `character_id` and `other_character_id` follow the roles,
resolved by the runtime actor map at ingest:

- player and an NPC: `character_id` is the NPC, `other_character_id` NULL;
- two NPCs: `character_id` is the actor, `other_character_id` the target;
- an NPC's own equipment change: `character_id` is the NPC;
- the player's own equipment change: both NULL; witnesses and the party
  still have the event in their history.

An NPC side whose rid is unknown is NULL until the pending reference
resolves through the usual context resolution; then only that side's
column is filled, and an ID already stored is never replaced. The
resolution locks the event row and works from its stored state, then fills
the detail row in the same transaction, so two resolutions of the same
event never leave the event and its detail row naming different NPCs, and
a reference already resolved is never resolved again. Display names
are never used to find a character; an unknown side is named "Someone" in
the text, which is not rewritten later. The row's `payload` holds `action`,
`direction` (transfers), the validated `items` and `player_role`
(`actor`, `target` or null). It is not an inventory: the current inventory
stays in `core_npc.extended_data.inventory`, which nothing writes yet.
