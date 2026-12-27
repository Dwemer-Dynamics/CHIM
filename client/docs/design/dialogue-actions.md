# Dialogue actions (two-step resolution)

The server can choose an NPC's action in two LLM calls (chim setting `dialogue.action_resolution:
two_step`). The reply's lines stream as usual and carry no action; the resolved action follows in
its own queue message, `dialogue.action`. The server only does this for a line that says the plugin
reads those messages.

## Request

The player line that opens a Rechat (`rechat_mode`) carries every action offer a plain direct line
would: the NPC who answers it first may act. Only Rechat continuations carry none, unless a section
says so. A continuation's responder can be offered `end_conversation`, `take_seat`, `equip_gear`, `remove_gear`,
`consume`, `give_item_to` and `pick_up_item`, each with `action_receipts`; the message names
`result.rechat_parent_request_id`. `end_conversation` closes that NPC's part on the chain the player's line opened.
`take_seat` takes a Rechat order slot like `go_to_sleep`. The inventory, give and pick-up actions capture the
responder's offer in their own class on the same chain (with `listener_inventory`, the recipients and stacks, or the
targets on the body), so a direct offer on that chain that was not used yet is replaced by the continuation's. When the published action ends the talk, opens a menu, moves the player, settles a payment
or arrest, or waits for its own follow-up, the server opens no Rechat after that reply.

Every typed or spoken player line (`input_mode` `standard` or `voice`) carries
`"dialogue_actions": 1`. Without it the server keeps the single-call path, where an order or a sale
rides on the reply's first line. A line that also carries `confirmed_trading` carries
`confirmed_trading_two_step` beside it, so the sale may arrive on `dialogue.action` instead.

A direct line also carries `"inspect_surroundings": 1` only when the current connection's health
answer has `server.capabilities.inspect_surroundings` as the JSON boolean `true` and that answer is
still the live generation. The flag is an integer `1`, not `true`. It is removed before the POST if
the generation changed (`inspect_surroundings_dropped reason=server_capability_changed`). No other
request carries it. See [Server version handshake](server-version-handshake.md).

The same original direct line carries `"use_soulgaze": 1` only when local `chim.ini` has
`[Vision] UseSoulGaze=1`, the health answer has `server.capabilities.use_soulgaze` as the JSON
boolean `true`, and that answer is still the live generation. The listener must be the managed
actor for this load, with a live handle, and both that actor's cell and the player's cell must be
loaded. The line that opens a Rechat keeps the flag. It is an integer `1`, not `true`. It is removed before the POST
if the generation changed (`use_soulgaze_dropped reason=server_capability_changed`). No other
request carries it. The Soulgaze key and `[Vision] Background` are separate and are not changed by
this flag.

The same direct line carries `"check_inventory": 1` only when that health answer has
`server.capabilities.check_inventory` as the JSON boolean `true` and that answer is still the live
generation. The flag is an integer `1`. It is removed before the POST if the generation changed
(`check_inventory_dropped reason=server_capability_changed`). No other request carries it. It is
independent of `inspect_surroundings`. `check_inventory_detail` is not a flag on this line. It is
read only when the later action result is built.

The same direct line carries `"end_conversation": 1` only when that health answer has
`server.capabilities.end_conversation` as the JSON boolean `true` and that answer is still the live
generation. The flag is an integer `1`. It is removed before the POST if the generation changed
(`end_conversation_dropped reason=server_capability_changed`). No other request carries it. It is
independent of the inspect flags.

The same direct line carries `"sheathe_weapon": 1` only when that health answer has
`server.capabilities.sheathe_weapon` as the JSON boolean `true`, that answer is still the live
generation, and the listener is a drawn active follower who is awake, conscious, loaded and managed
in this session. The line that opens a Rechat keeps the flag. It is an integer `1`. It is removed before the POST if
the generation changed (`sheathe_weapon_dropped reason=server_capability_changed`). No other request
carries it. It is independent of the inspect flags and of `end_conversation`.

The same direct line carries `"open_inventory": 1` only when that health answer has
`server.capabilities.open_inventory` as the JSON boolean `true`, that answer is still the live
generation, and the listener is the managed, loaded, living actor within 1000 units. The line that opens a Rechat keeps
the flag. It is an integer `1`. It is removed before the POST if the generation changed
(`open_inventory_dropped reason=server_capability_changed`). No other request carries it.

The same direct line carries `"accept_gift": 1` only when that health answer has
`server.capabilities.accept_gift` as the JSON boolean `true`, on the same listener and with the
same lifetime as `open_inventory`. The two health booleans are independent. The line that opens a Rechat keeps the
flag. It is an integer `1`. It is removed before the POST if the generation changed
(`accept_gift_dropped reason=server_capability_changed`).

The same direct line carries `"training": 1` only when that health answer has
`server.capabilities.training` as the JSON boolean `true`, that answer is still the live
generation, and the listener's class has `maximumTrainingLevel` greater than 0 and a `teaches`
value that is one of the eighteen class skills. The flag is an integer `1`. It is removed before
the POST if the generation changed (`training_dropped reason=server_capability_changed`). The line
that opens a Rechat keeps the flag. No other request carries it. Single-step and two-step resolution use this same
flag. It does not depend on distance, on the inventory throttle, or on `open_inventory` or
`accept_gift`.

The same direct line carries `"come_closer": 1` only when that health answer has
`server.capabilities.come_closer` as the JSON boolean `true`, that answer is still the live
generation, and the listener is a managed NPC who is awake, loaded and not in combat. The line that opens a Rechat keeps
the flag. It is an integer `1`. It is removed before the POST if the generation changed
(`come_closer_dropped reason=server_capability_changed`). No other request carries it.
A direct line may also carry `"remove_gear": 1` when the live health answer has JSON `true` for
`server.capabilities.remove_gear` and the listener is out of combat with worn armor or clothing
in `listener_inventory`. The plugin checks the connection again before sending.

The same direct line carries `"equip_gear": 1` only when that health answer has
`server.capabilities.equip_gear` as the JSON boolean `true`, that answer is still the live
generation, and the line already carries `listener_inventory`. The listener has to be the managed,
loaded, living answering actor. It is an integer `1`. It is removed before the POST if the
generation changed (`equip_gear_dropped reason=server_capability_changed`). No other request carries
it. Rechat does not remove it. It is independent of the inspect flags, `end_conversation` and
`sheathe_weapon`.

The same direct line carries `"consume": 1` only when that health answer has
`server.capabilities.consume` as the JSON boolean `true`, that answer is still the live
generation, and the line already carries `listener_inventory`. The listener is the same managed,
loaded, living answering actor. It is an integer `1`. It is removed before the POST if the
generation changed (`consume_dropped reason=server_capability_changed`). Director, Rechat continuations,
books and action results do not carry it. A server that omits the capability, or sends it as anything
other than JSON `true`, leaves the flag off. It is independent of `equip_gear`.

The same direct line carries `"toast": 1` only when that health answer has `server.capabilities.toast`
as the JSON boolean `true`, that answer is still the live generation, and the listener is a managed
NPC who is loaded and not seated. The line that opens a Rechat keeps the flag. It is an integer `1`. It is removed before
the POST if the generation changed (`toast_dropped reason=server_capability_changed`). No other
request carries it. Single-step and two-step resolution use this same flag. The plugin does not read
a toast field off the spoken line.

The same direct line carries `"forgive_crime": 1` only when that health answer has
`server.capabilities.forgive_crime` as the JSON boolean `true`, that answer is still the live
generation, and the line's own `guard_bounty` read has a faction id, an owning plugin, and a known
total above zero. The flag is that integer `1`. It is removed before the POST if the generation
changed (`forgive_crime_dropped reason=server_capability_changed`). A Rechat continuation does not carry it. No
other request carries it. It is independent of the inspect flags, of `end_conversation`, and of
`sheathe_weapon`. A zero or unknown bounty sends `guard_bounty` as before and does not send the flag.

The same direct line carries `"add_bounty": 1` only when that health answer has
`server.capabilities.add_bounty` as the JSON boolean `true`, that answer is still the live
generation, and the line's own `guard_bounty` read has a faction id, an owning plugin, and a known
total of zero or more. The flag is that integer `1`. It is removed before the POST if the generation
changed (`add_bounty_dropped reason=server_capability_changed`). A Rechat continuation does not carry it. No other
request carries it. It is independent of `forgive_crime`: a positive total may send both flags, and
a known zero sends only `add_bounty`. An unknown bounty sends neither flag.

The same direct line carries `"pay_bounty": 1` only when that health answer has
`server.capabilities.pay_bounty` as the JSON boolean `true`, that answer is still the live
generation, the line's own `guard_bounty` read has a faction id, an owning plugin, and a known
total above zero, and the player's Gold001 count is at least that total. The flag is that integer
`1`. It is removed before the POST if the generation changed
(`pay_bounty_dropped reason=server_capability_changed`). A Rechat continuation does not carry it. Director does
not carry it. No other request carries it. It is independent of `forgive_crime` and `add_bounty`.

The same direct line carries `"arrest_player": 1` only when that health answer has
`server.capabilities.arrest_player` as the JSON boolean `true`, that answer is still the live
generation, and the line's own `guard_bounty` read has a faction id, an owning plugin, and a known
total of zero or more. The flag is that integer `1`. It is removed before the POST if the generation
changed (`arrest_player_dropped reason=server_capability_changed`). A Rechat continuation does not carry it.
Director does not carry it. No other request carries it. It is independent of `forgive_crime`,
`add_bounty` and `pay_bounty`. A known zero sends the flag. An unknown bounty does not. Single-step
and two-step resolution use this same flag. The plugin does not read an arrest field off the spoken
line, and the model does not choose a faction, an amount, or submit versus resist.

The same direct line carries `"give_gold_to": 1` only when that health answer has
`server.capabilities.give_gold_to` as the JSON boolean `true`, that answer is still the live
generation, `dialogue_actions` is on the line, and `listener_inventory.gold` is a positive integer.
The flag is that integer `1`. The same line then carries `give_gold_recipients`: the player, when
within 2048 units of the giver, and up to 32 loaded NPCs inside that same range. A name shared by
two NPCs, or shared with the player, is left out. Each row is `rid`, `name`, `player` and
`distance`. The line that opens a Rechat keeps the flag and the list. It is removed before the POST if the generation
changed (`give_gold_to_dropped reason=server_capability_changed`). No other request carries it.
Zero gold and unknown gold send neither the flag nor the list.

The same direct line carries `"give_item_to": 1` only when that health answer has
`server.capabilities.give_item_to` as the JSON boolean `true`, that answer is still the live
generation, `dialogue_actions` is on the line, and the giver has at least one plain non-gold stack
and at least one exposed recipient. The flag is that integer `1`. The same line then carries
`give_item_recipients` in the same shape as `give_gold_recipients`: `rid`, `name`, `player` and
`distance`. It also carries `give_item_stacks`: at most 64 rows, each exactly `base_rid`, `name`
and `count`, taken from stacks the purchase stack read will give. Gold is not a row. The line that opens a Rechat keeps
the flag and both lists. They are removed before the POST if the generation changed
(`give_item_to_dropped reason=server_capability_changed`). No other request carries them.

The same direct line carries `"npc_tasks": 1` only when the health answer has
`server.capabilities.npc_tasks` as the JSON boolean `true`, that answer's generation is the same
live generation as `action_receipts`, the line carries `action_receipts`, and the listener is the
registered managed NPC of this load. There is no list: the server reads the NPC's own open
reminders. The flag is removed before the POST if either generation changed
(`npc_tasks_dropped reason=server_capability_changed`). No other request carries it.

The same direct line carries `"follow_actor": 1` only when that health answer has
`server.capabilities.follow_actor` as the JSON boolean `true`, that answer is still the live
generation, and the line already carries `companion_orders`. The flag is that integer `1`. The
same line then carries `follow_actor_targets`: the player and up to 32 loaded high-process actors in the same attached interior cell or exterior worldspace, within 1024 units of the giver. Each row is
`rid`, `name`, `player` and `distance`. The line that opens a Rechat keeps the flag and the list. They are removed
before the POST if the generation changed (`follow_actor_dropped reason=server_capability_changed`).
No other request carries them. A plugin without the follow-actor package lists only the player.

The same direct line carries `"move_to": 1` with `move_to_targets`, `"set_pace": 1` with
`set_pace_options`, and `"travel_to": 1` with `travel_to_destinations` under the same rule, each
only while its own health capability (`move_to`, `set_pace`, `travel_to`) is the JSON boolean
`true` on the live generation. Each pair is removed before the POST if the generation changed
(`move_to_dropped`, `set_pace_dropped`, `travel_to_dropped`, reason `server_capability_changed`).
`"go_through": 1` with `go_through_targets` follows the same rule (`go_through_dropped`).
See Move to, Set pace, Travel to and Go through below.

## dialogue.action

Its `message_available` frame has `message_type: "dialogue.action"`. The plugin fetches it like a
`dialogue.result` (`GET /api/v1/messages/<id>`); `DialogueResults`
hands any payload of type `dialogue.action` to `DialogueActions::onMessage()`:

```json
{
  "type": "dialogue.action", "origin_request_id": "…", "chain_id": "…", "session_id": "…",
  "result": {
    "kind": "npc_action", "action": "follow_player", "owner_rid": "0001A694", "character_id": 42,
    "companion_order": {"verb": "follow", "chain_id": "…", "owner_rid": "0001A694", "character_id": 42}
  }
}
```

- The message must belong to the session it was fetched for.
- `companion_order`: `CompanionOrders::takeActionOrder()` checks it against the open offer exactly
  as `takeReplyOrder()` does for a reply line (chain, NPC, character, session, lifetime), without
  the first-segment rule, and queues it. The offer is closed either way.
- `trade_offer`: `ConfirmedTrading::takeActionOffer()` checks it against the open sale exactly as
  `takeReplyOffer()` does (chain, NPC, character, session, lifetime, count, name and price), using
  the message's owner and character in place of a speech line. The purchase is queued only once the
  original reply's first NPC segment was accepted for playback. The action may arrive while that
  reply is still in the ordered fetch queue; a missed, cancelled or stale reply is rejected. See
  [Confirmed trading](confirmed-trading.md).
- `inspect`: see below.
- `inspect_surroundings`: see below. It does not read a target.
- `check_inventory`: see below. It reads the answering NPC's own inventory and ignores any target.
- `end_conversation`: see below. It names no target. The game applies it after the closing line.
- `sheathe_weapon`: see below. It names no target and no closing line. The game sheathes the named actor.
- `open_inventory`: see below. It names no target. The game opens the donor inventory or barter menu.
- `accept_gift`: see below. It names no target. The game opens the donor gift menu.
- `training`: see below. It names no skill and no fee. The game opens the stock training menu.
- `come_closer`: see below. It names no target. The NPC walks toward the player.
- `remove_gear` takes off a worn piece of armor or clothing and leaves it in the NPC inventory.
- `equip_gear`: see below. It names one base from that line's `listener_inventory`. The game equips that stack.
- `consume`: see below. It names one base from that line's `listener_inventory`. The game drinks that stack.
- `toast`: see below. It names no target. The NPC is asked to play the toast idle, then the release idle.
- `forgive_crime`: see below. It names the captured crime faction. The game clears that faction's bounty.
- `add_bounty`: see below. It names the captured crime faction and one crime. The game adds that crime's gold.
- `pay_bounty`: see below. It names the captured crime faction, the captured amount, and the last NPC reply. The game pays that bounty.
- `arrest_player`: see below. It names the captured crime faction and the last NPC reply. The player then submits or resists.
- `give_gold_to`: see below. It names one exposed recipient and the captured amount. The game gives that gold.
- `give_item_to`: see below. It names one exposed recipient, one exposed base and the captured count. The game gives that stack. Gold is not a choice.
- `create_task`, `resolve_task`: see below. Nothing runs in the game. The plugin confirms the message so the server can write the task.
- `follow_actor`: see below. It names one exposed target. The NPC follows the selected actor. Selecting the player uses the existing Follow Player route.
- `move_to`: see below. It names one exposed target, never the player. The NPC walks over to that actor and stops.
- `set_pace`: see below. It names one offered pace. The NPC's own follow order package walks, jogs or runs.

## Inspect

```json
"result": {"kind": "npc_action", "action": "inspect", "owner_rid": "0001A694", "character_id": 42,
           "inspect": {"target_rid": "FF000123", "target_name": "Wolf"}}
```

1. On the game thread `DialogueActions::startInspect()` checks that the NPC is still the managed
   agent with that `character_id` in this session, that NPC and target are loaded and different,
   and that the NPC is alive and not fighting. A direct inspect whose chain is no longer the latest
   direct player line, or that arrives after a player cancel or push-to-talk, is refused as
   `cancelled/superseded`. A direct inspect may name only an actor its own line sent (the player and the
   `rid`s of `actors.present`, `actors.companions` and `actors.nearby`, frozen by
   `DialogueActions::freezeInspectCandidates()` when the line is noted); any other target is
   `refused/target_unavailable`. The target must also share the NPC's cell or worldspace, be at most
   8192 units from the NPC (`MAX_INSPECT_DISTANCE`) and, unless it is the player, within the larger of
   `[Context]` listen and nearby distance plus 512 of the player; otherwise `refused/out_of_reach`.
   A Director scene inspect keeps its own frozen-actor check. It records the action under its message ID (one per
   NPC; a newer one replaces it; 90 s at most; cleared on load or new game) and queues
   `CHIM_Helpers.InspectTarget(npc, target, actionId, helperToken)`. `helperToken` is a random id
   for that call. The helper echoes it only if it stops before looking.
2. `InspectTarget` (Papyrus) looks at the target. Within 384 units (about 5 m) it does not walk;
   farther, it walks there with `KeepOffsetFromActor`, checking the distance every 0.5 s for at
   most 15 s (`PathToReference` could block forever on an NPC held by a follow package or a
   conversation), and gives up when it is still beyond 512. The offset is one engine slot per actor.
   Inspect and Come Closer share it through `ActorApproach`: the helper calls `beginApproachIssue`
   before `KeepOffsetFromActor` and `ReleaseOwnedApproach` before any clear. The clear runs only when
   that call's token still owns the actor on the current load and chain. A token that lost the slot
   does not clear. Giving up, or finding the NPC dead or in combat, calls
   `CHIM_Functions.notifyInspectFailed` with that call's token. By a dead target it plays `IdleSearchingChest` for
   2.5 s; by a living one it waits 1 s. Every step is traced to Papyrus.0.log
   (`[CHIM] InspectTarget <id>: ...`), and the natives log `dialogue_action_observed` and
   `dialogue_action_follow_up` to chim.log.
3. It calls `CHIM_Functions.sendActionObservation(npc, target, actionId)`. The plugin reads the
   target in C++ (`ActorInventory::read`): a living target shows what it has equipped, a dead one
   every item and its gold. The text is at most 4000 bytes.
4. It calls `CHIM_Functions.requestActionDialogue(npc, actionId)`. The plugin ends the action and
   sends a `dialogue/observe` request like a Soulgaze scene, with `input_mode: "action_result"`,
   the text as `dialogue.observation` and `"action_message_id": <the dialogue.action message ID>`.
   The server checks that this ID names its own recent inspect action for the same NPC and session,
   and the NPC makes one short comment.

## Look around

```json
"result": {"kind": "npc_action", "action": "inspect_surroundings", "owner_rid": "0001A694",
           "character_id": 42, "inspect_surroundings": true}
```

The result field `inspect_surroundings` must be the JSON boolean `true`. An integer `1`, a string,
`false` or a missing field is `binding_mismatch` when the message asked for a receipt. Any other
field on `result`, including a target, is ignored. The action is bound by the message's
`origin_request_id`, `chain_id` and `session_id`, and by `result.owner_rid` and `result.character_id`.
A top-level `action_receipt` of the integer `1` is optional and uses the existing receipt post.

On the game thread `DialogueActions::startSurroundings()` checks the same NPC gate as inspect, without
a target: this load, a managed agent with that character and session, 3D loaded, alive and not in
combat. It then replaces any pending inspect for that NPC (`cancelled` / `replaced`). The scan does
not wait, so there is no 90-second pending row for the look itself. A Papyrus helper already inside
`Utility.Wait` is not stopped; its later native call finds no row.

`NpcSurroundings::read()` walks the live high-actor list once from that NPC:

- Include range is 5000 units, the donor `HERIKA_MAX_VISION_RANGE` passed for both arguments of
  LookAround at CHIM `3764eea9`. Anyone at or past that distance is omitted, so the donor
  `(far away)` label does not occur.
- At most 256 handles are visited. A longer list sets the text to say the list is incomplete.
- Same interior cell, or the same exterior worldspace. A detached cell makes the scan not ready.
- The actor must be 3D loaded, have a current process and a display name. The looking NPC is skipped.
- The player is added when that pass did not already visit them, under the same place and range rules.
- Nearest first. One state label, in donor order: `(dead)`, `(hostile)`, `(busy)`, `(in combat)`,
  `(restrained)`, `(unconscious)`, `(sleeping)`. `(creature)` is added when the actor has no
  `ActorTypeNPC` keyword, the same test as a dialogue request's `is_creature`. Hostile means hostile
  to the looking NPC.
- No line-of-sight test and no cache. Nothing is registered per frame.

The observation is at most 4000 bytes. It is posted with the existing `dialogue/observe` request:
`input_mode` `action_result`, `dialogue.observation`, `action_message_id`, and that request's own
`session_id`, the action's `chain_id` and `routing.listener_rid`. The receipt keeps the same chain and owner. `applied` / `observation_captured` means the scan text was stored. It does not mean the
observe request was queued, accepted or spoken. A follow-up can still be dropped by the existing
listener checks (`dialogue_action_follow_up sent=false`).

`failed` / `scan_unavailable` means the NPC passed the actor gate but the cell or process list could
not be read. `failed` / `helper_unavailable` means the game task interface was missing. A load or a
dropped link discards an unsent receipt, as for inspect.

The donor played `IdleLookFar` through `AIAgentAIMind.SendInternalEvent` after
`isAvailableforAnimation` (not sneaking, furnished, mounted, running, command-busy, in combat or
animation-busy) and only when global animations were on. This plugin has no such call, so it does
not play the idle. `NotifyAnimationGraph` is not used in its place.

Differences from the donor function, on purpose: distance is from the NPC, not the player; the list
is nearest-first rather than shuffled; there is no trailing comma; the player can be included; place
and 3D checks are stricter. The high-actor list is still who the game is processing near the player,
so an actor the game is not processing is absent even when they stand near the NPC.

Not verified in game. The target inspect path is unchanged.

## Check own inventory

```json
"result": {"kind": "npc_action", "action": "check_inventory", "owner_rid": "0001A694",
           "character_id": 42, "check_inventory": true}
```

The result field `check_inventory` must be the JSON boolean `true`. An integer `1`, a string,
`false` or a missing field is `binding_mismatch` when the message asked for a receipt. Any target
field is ignored. The action is bound by the message's `origin_request_id`, `chain_id` and
`session_id`, and by `result.owner_rid` and `result.character_id`.

This follows the donor command `CheckInventory` at CHIM `3764eea9` `Plugin/Commands.cpp` line 2718,
which is also the server alias `ListInventory`. That handler reads `agentPtr->getActor()` and never
uses the command parameter. The tool text describes an optional item name, but the native handler
does not filter by it and lists every stack it walks. This plugin does the same: one read of the
named NPC, not of another actor, a container, or a trade.

On the game thread `DialogueActions::startCheckInventory()` uses the same NPC gate as look-around:
this load, a managed agent with that character and session, 3D loaded, alive and not in combat.
It replaces any pending inspect for that NPC (`cancelled` / `replaced`). The read does not wait, so
there is no 90-second pending row. Nothing is registered per frame, and nothing is added, removed
or equipped.

The inventory is read once. While the current connection's compatible health answer has
`server.capabilities.check_inventory_detail` as the JSON boolean `true`, that read is
`ActorInventory::readNamedStacks()`. It walks the whole container, counts every gold stack, and
keeps at most 500 stacks that have a name: equipped first, then by name and form. Empty names do
not take a slot. Any other connection, including a server that only has `check_inventory`, still
uses `ActorInventory::read()`, which stops at 500 stacks in container order.

The legacy sentence is unchanged in shape. It is at most 4000 bytes. Equipped stacks are listed
first, then by name and form. Each named stack keeps its count, and an equipped stack is marked
`(equipped)`. Gold is written in the sentence only when the retained list is complete. A cut list
says the list is incomplete. Empty names are left out. That sentence is what an older server
receives, and it is what is sent if `check_inventory_detail` is gone before the POST
(`inventory_observation_dropped reason=server_capability_changed`). The sentence is not rebuilt
from a second read.

When the detail capability is still the same generation at send, the same request also carries
`dialogue.inventory_observation`. No other request carries it. The object is:

```json
{"items": [{"name": "Iron Sword", "count": 1, "equipped": true}], "gold": 42, "truncated": false}
```

`items` has at most 500 objects. Each `name` is trimmed UTF-8 of 1 to 160 bytes with no control
characters. `count` is a positive 32-bit integer. `equipped` is a boolean. `gold` is a non-negative
32-bit integer, or `null` when the gold sum does not fit. `null` is sent only with `truncated`
true. `truncated` is true when named stacks were left out, a name could not be represented, the
compact object would pass 96 KiB (98304 bytes of the same compact JSON the plugin writes), or gold
is unknown. Known gold is still sent when the stack list was cut. `truncated` true is not a full
inventory. The object has no owner, form id, value or weight.

The observation is posted with the existing `dialogue/observe` request: `input_mode` `action_result`,
`dialogue.observation`, `action_message_id`, and that request's own `session_id`, the action's
`chain_id` and `routing.listener_rid`. The receipt keeps the same chain and owner. `applied` /
`observation_captured` means the inventory text was stored. It does not mean the observe request was
queued, accepted or spoken, and it does not mean the structured object was accepted.

Differences from the donor function, on purpose: `ActorInventory` skips deleted forms, unresolved
leveled lists and non-playable weapons, armor and ammo, and it reports gold apart from the stacks.
Equipped state is `InventoryEntryData::IsWorn`, which is the worn extra, rather than a hand-written
walk of every extra list. Names prefer the entry's display name. The NPC must be the registered
managed agent and is refused when dead or in combat; the donor did not make those checks. The text
is a bounded sentence rather than `count name(currently equipped),` with a trailing comma.

Not verified in game. Inspect, look-around, orders and sales keep their previous handlers. A
check for an NPC does replace that NPC's pending inspect, as a look-around already does.

The two inspect natives are generic: another action that finishes in the game can call the same pair
from its own Papyrus helper with its own observation, once `DialogueActions` records it.
`notifyInspectFailed` is not generic. Only `InspectTarget` calls it, and only with the token
chim.dll passed into that call (`actors_unavailable`, `out_of_reach` or `interrupted`). A call
that does not match the pending inspect, or that arrives after an observation was stored, is ignored.

Inspect does not release a Background Life drive and does not take the NPC's package. The helper
walks with `KeepOffsetFromActor` while that drive package can still be running. `EvaluatePackage`
runs only after a clear this token still owns, so the current package runs again and is not removed.
The drive can pull the NPC back. That ends as `out_of_reach` when the helper's distance is still
above 512. The receipt does not say the NPC arrived, and it does not say the drive was released.
If Come Closer already holds that actor's offset, the inspect that needs to walk is
`refused` / `movement_held` and does not clear the other offset. Companion orders still release
the drive before they bind, as before.

Target inspect, verified in game so far: the action reaches the DLL and Papyrus starts. The walk,
the idle name and the follow-up still need an in-game check. Action receipts have not been tested
in game. Look-around has not been run in game.

## End conversation

```json
"result": {"kind": "npc_action", "action": "end_conversation", "owner_rid": "0001A694",
           "character_id": 42, "end_conversation": true, "closing_message_id": 88}
```

The result field `end_conversation` must be the JSON boolean `true`. An integer `1`, a string,
`false` or a missing field is `binding_mismatch` when the message asked for a receipt. The action
is bound by the message's `origin_request_id`, `chain_id` and `session_id`, and by `result.owner_rid`,
`result.character_id` and `result.closing_message_id`. `closing_message_id` is the reply message
whose speech has to finish first. A missing or non-positive ID is invalid. A spoken closing
line from a different actor is reported as `binding_mismatch`. A skipped or interrupted
line reports `cancelled/unspoken`. A new turn or connection cancels a pending action as
`cancelled/superseded`. A replay of the same action message is ignored. A different second
action for that turn is refused as `binding_mismatch`.

After the closing line completes, on the game thread, the named NPC ends its part of the
conversation, as CHIM 3's `AIAgentAIMind.EndConversation` did:

1. It stays out of listener selection for 60 seconds. The hold is keyed to the actor, character
   and load. It clears when the player loads a save.
2. Its lines still queued, being prepared or playing stop (`SpeakerManager::stopSpeaker`). Other
   speakers keep theirs.
3. It gets no Rechat turn while the hold lasts.
4. Its reply wait and listener hold end (`ConversationManners`), so it gets its vanilla voice back
   and walks again. Its head turn is released (`PlayerAttention`, `HeadTracking`).
5. Its VR listener preference ends.
6. In a group conversation it leaves the group with the chat line `<NPC> left the group
   conversation.`, and the other members go on talking. Otherwise the Rechat exchange of that
   chain ends, on the server too, so no follow-up is asked for.
7. Its own AI chooses its package again (`EvaluatePackage`), so it may walk away. No walk is
   ordered.

A scene, combat or a quest package keeps the NPC's AI as it is: steps 1 to 6 still apply, the
package is not re-evaluated and `end_conversation_ai_untouched` is logged. With Scene Safety on, an
NPC in a scene or vanilla dialogue first waits for it to end, as every action does (see speech.md).

The receipt is `applied` with one of these reasons:

- `conversation_ended`: the AI was re-evaluated.
- `ended_scene`, `ended_combat` or `ended_quest_package`: the AI was left to that scene, fight or
  quest package.

Nothing is spoken for the action and no follow-up reply is asked for. Companion orders and
Background Life keep ownership of their own packages; no package is added, removed or restarted.
The server offers this action in either resolution mode on an eligible direct line. A Rechat
continuation is excluded; the line that opens a Rechat is not.

Not verified in game.

## Sheathe weapon

```json
"result": {"kind": "npc_action", "action": "sheathe_weapon", "owner_rid": "0001A694",
           "character_id": 42, "sheathe_weapon": true}
```

The result field `sheathe_weapon` must be the JSON boolean `true`. An integer `1`, a string,
`false` or a missing field is `binding_mismatch` when the message asked for a receipt. There is
no `closing_message_id`. A closing id on the result is ignored. The action is bound by the
message's `origin_request_id`, `chain_id` and `session_id`, and by `result.owner_rid` and
`result.character_id`, and those have to be the actor and chain captured when the direct line
sent `sheathe_weapon: 1`. A replay of the same action message is ignored. A second action message
for that captured line is `binding_mismatch`. A line or capability generation that has moved on is
`cancelled/superseded`.

The donor command is AIAgentScriptProxy command 75 at CHIM `3764eea`: `Actor.SheatheWeapon()`,
which sheathes without unequipping. The plugin calls `DrawWeaponMagicHands(false)`, that same
engine entry. The generic Papyrus utility `SheatheWeapon` unequips the right-hand weapon first;
this action does not. Equipped stacks stay equipped. Companion orders and Background Life keep
their packages. Nothing is evaluated, cleared or overridden.

The flag is offered only for the current listener when, on the game thread, that actor is not the
player, is enabled, 3D loaded, has a cell and an AI process, is the managed agent for this session
and character, is an active follower (`CurrentFollowerFaction` or a player teammate), is alive
(not unconscious, dead, restrained or bleeding out), is not sleeping or waking, and the weapon
state is `kDrawn`. `kWantToSheathe` and `kSheathing` are not offered. The same checks run again
immediately before the engine call, with the captured chain and the current
`sheathe_weapon` capability generation.

`applied` / `weapon_sheathed` is posted only when the existing SKSE action event `kEndSheathe`
arrives for that exact actor within 4 seconds and the weapon state is then `kSheathed`. The wait
uses the existing event, with expiry checked by later dialogue or actor events. There is no
per-frame poll. An interrupted or unobserved change reports `unknown` when a receipt is
negotiated and the load remains current. Without the event source, the plugin requests the
sheath and reports `unknown/unobservable`. A discarded load does not send a late receipt.
A player cancellation drops the pending offer before the engine call. The context event
`npc.action` with `sheathe_weapon` remains separate from this action's correlated receipt.

Not verified in game. Orders, sales, inspect, look-around, inventory and end conversation keep
their previous handlers.

## Open inventory and accept gift

```json
"result": {"kind": "npc_action", "action": "open_inventory", "owner_rid": "0001A694",
           "character_id": 42, "open_inventory": true}
```

`accept_gift` uses the same shape with `"action": "accept_gift"` and `"accept_gift": true`.
Each result field must be the JSON boolean `true`. An integer `1`, a string, `false` or a missing
field is `binding_mismatch` when the message asked for a receipt. There is no closing line.

The action is bound by `origin_request_id`, `chain_id`, `session_id`, `result.owner_rid` and
`result.character_id`, and those have to be the actor and chain captured when that direct line
sent the matching integer flag. A replay of the same action message is ignored. A second message
for that captured flag is `binding_mismatch`. A line or capability generation that has moved on is
`cancelled/superseded`.

The donor entry is `OpenInventory` / `OpenInventory2` at CHIM `161c267`: straight distance, then one
real-time stamp per actor, `CHIM_LastInventoryMenuOpenRealTime`, shared by both commands. This
plugin keeps that stamp in memory for the load (`steady_clock`, 2.5 seconds). Greater than 1000
units is `refused/out_of_reach` and does not move the stamp. Exactly 1000 is still in reach. A
refusal inside 2.5 seconds is `refused/throttled` and does not move the stamp.

Before the helper, the plugin also refuses when an item menu, the console or a load is open
(`refused/menu_busy`), and when any menu watch is already unconfirmed (`refused/pending`). That
watch is not replaced and a second menu is not opened. The vanilla dialogue menu does not block
the call.

`CHIM_Helpers.OpenInventoryMenu` calls `beginOpenInventory` and only then one donor call. The claim
is the last check. Its false result does not open a menu. The kind is chosen on the game thread:

| Action | Actor | Menu | Call |
| --- | --- | --- | --- |
| `accept_gift` | the bound listener | `GiftMenu` | `ShowGiftMenu(true, None, false, false)` |
| `open_inventory` | player teammate and `CurrentFollowerFaction` `0005C84E` rank at least 0 | `ContainerMenu` | `OpenInventory(true)` |
| `open_inventory` | anyone else | `BarterMenu` | `ShowBarterMenu()` |

A teammate without that faction, or a faction member who is not a teammate, gets barter. The
plugin does not call `PlayerFollowers::standingOf`. Gift never selects the container.

`applied` / `menu_opened` is one later open of that menu name. The menu callback may be a UI
thread, so the target is read on the game thread: the menu's target handle resolves to the captured
handle and FormID, on the same load. `GiftMenu` is checked by its receiver, because the CommonLib
`GetTargetRefHandle()` of that menu is the giver, here the player. `BarterMenu` uses its own address
ID, because the one in the pinned CommonLib is wrong for AE. `ContainerMenu` must also be in NPC mode. A second open does
not report again. Closing the menu does not cancel `applied`. Another actor, menu, mode or load
does not apply. If 15 seconds pass with no matching open, the receipt is `expired` /
`menu_not_observed`, including when no later menu event arrives. The wait is checked from the menu
callback, the existing player update and the next direct line. A death or bleedout before that
witness is `unknown` / `actor_lost`. A load discards the receipt.

Follower `ContainerMenu` exchanges stay with `ItemEvents`, which also reports what the player gives in
`GiftMenu`, so the NPC's next reply knows it. Barter is not taught to that path. Nothing is moved by this
action.

Not verified in game.

## Training

```json
"result": {"kind": "npc_action", "action": "training", "owner_rid": "0001A694",
           "character_id": 42, "training": true}
```

The result field `training` must be the JSON boolean `true`. The result object has no other field:
`kind`, `action`, `owner_rid`, `character_id` and `training` are the whole object. An integer `1`,
a string, `false`, a missing field, a skill, a fee, a target, a rechat object or any extension flag
is `binding_mismatch` when the message asked for a receipt. There is no closing line.

The action is bound by `origin_request_id`, `chain_id`, `session_id`, `result.owner_rid` and
`result.character_id`, and those have to be the actor and chain captured when that direct line
sent `training: 1`. A replay of the same action message is ignored. A second message for that
captured flag is `binding_mismatch`. A line or capability generation that has moved on is
`cancelled/superseded`.

The original class rule is CHIM `3764eea9`: the actor trains only when `maximumTrainingLevel` is
greater than 0 and `teaches` is one of the eighteen class skills. Any other `teaches` value does
not train, even when the level is positive. The original command `ShowTrainingMenu` binds that
actor and calls `Game.ShowTrainingMenu`. It does not apply a 1000-unit distance gate or a 2.5
second stamp. This action does not add either.

Before the helper, the plugin refuses when an item menu, the console, a load or the training menu
is already open (`refused/menu_busy`), and when any stock-menu witness is already unconfirmed
(`refused/pending`). That witness is not replaced and a second menu is not opened. Inventory and
gift use the same slot. Their own reach and throttle checks are unchanged when the slot is free.
The vanilla dialogue menu does not block the call.

`CHIM_Helpers.ShowTrainingMenu` calls `beginTraining` and only then `Game.ShowTrainingMenu(actor)`.
`OpenInventoryMenu` is not used. The claim is the last check. Its false result does not open a menu.
The class, the handle, the load and the current connection are read again there.

`applied` / `menu_opened` is one later open of `Training Menu`. The menu callback may be a UI
thread, so the trainer is read on the game thread from that live menu's `GetRuntimeData().trainer`.
The trainer's FormID and handle have to be the captured actor, on the same load. A second open does
not report again. Closing the menu does not cancel `applied`. Another actor, menu or load does not
apply. No skill level and no fee are reported; the game owns those. If 15 seconds pass with no
matching open, the receipt is `expired` / `menu_not_observed`, including when no later menu event
arrives. The wait is checked from the menu callback, the existing player update and the next direct
line. A death or bleedout before that witness is `unknown` / `actor_lost`. A load discards the receipt.

Not verified in game. Open inventory, accept gift and the other actions keep their previous handlers.

## Come closer

```json
"result": {"kind": "npc_action", "action": "come_closer", "owner_rid": "0001A694",
           "character_id": 42, "come_closer": true}
```

The result field `come_closer` must be the JSON boolean `true`. An integer `1`, a string,
`false` or a missing field is `binding_mismatch` when the message asked for a receipt. There is
no target and no `closing_message_id`. The player is the approach target. The action is bound by
the message's `origin_request_id`, `chain_id` and `session_id`, and by `result.owner_rid` and
`result.character_id`, and those have to be the actor and chain captured when the direct line
sent `come_closer: 1`. A replay of the same action message is ignored. A second action message
for that captured line is `binding_mismatch`. A line or capability generation that has moved on is
`cancelled/superseded`.

The donor command `ComeCloser` uses `FollowSoft` to replace package overrides. CHIM walks the NPC
with the shared Papyrus `KeepOffsetFromActor` slot and then leaves it waiting. Beyond 250 units
(`ComeCloser::WALK_DISTANCE`) the helper calls `KeepOffsetFromActor` on the player with no offset, a
catch-up radius of 100000 so the NPC always walks and never runs, and a follow radius of 150 so it
stops short of the player instead of walking into them. It waits at most 20 seconds and stops
waiting within 200 units. `KeepOffsetFromActor` alone does not stand a seated NPC up, and a sandbox
or home package can hold the NPC in place (seen in game: a housecarl stayed on her home package
after `approach_issued`), and on a seated NPC it slides the NPC out of the furniture without the
stand-up animation and leaves it stuck there (seen in game). `PathToReference` did not get a seated
NPC up either: the call never returned. A standing follower also stayed where it was through both (seen
in game). So beyond 250 units chim.dll does not start the Papyrus walk at all. It queues the CHIM
Follow order (`CompanionOrders::queueApproach`), for an active follower too, whose alias package makes
the NPC stand up with its animation if it was seated and walk over, and
`ComeCloser::onPlayerUpdate` switches it to the Wait order once it stands within 220 units
(`come_closer_observed`, then `come_closer_wait`). After 30 seconds without getting there it gets
the Wait order where it is and the receipt is `out_of_reach`. A new line does not stop this route;
another order to that NPC does (`replaced`), and no Wait follows then. A save does not keep this Follow.
When the order slots refuse the NPC (`come_closer_follow_refused`), the Papyrus walk below runs as
before. In that walk a seated NPC first goes through
`CHIM_Helpers.ComeCloserPath`, which places an XMarker 150 units from the player on the NPC's side and
walks the NPC there with `PathToReference(marker, 0.5)` (this plays the stand-up), then deletes the
marker. Only an NPC that stands gets the offset. A standing NPC that has not closed 64 units after 3
seconds gets the same path. An NPC still seated at the end is reported `out_of_reach` and gets no
Wait order. A
teammate that is actively following (`WaitingForPlayer` 0) is left to its follow package, which
`PathToReference` could wait on forever.

When chim.dll measures arrival, it queues the CHIM Wait order (the same one as the CHIM window's
Wait button, `CompanionOrders::queuePlayerOrder`) for the NPC, so the NPC holds position where it
stopped instead of going back to a package that could take it elsewhere. The log line is
`come_closer_wait message_id=... npc=... queued=true|false`. The order ends like any Wait order:
Follow, Release, the reset key or Halt AI Actions. When the order cannot be queued (no free slot,
the NPC is not eligible for orders), the NPC returns to its own package as before. The owner token
coordinates the CHIM actions that share this offset.

On the game thread the actor must still be the managed agent for this load, character and chain,
3D loaded, alive, awake and not in combat. A gap above 250 takes the shared slot only when Inspect
does not hold it (`refused` / `movement_held` otherwise). A gap of 250 or less does not issue
movement. `applied` / `arrived` requires a measured distance within 512 units while the actor is
eligible and in the same worldspace or interior cell. A new line, disconnect, combat, death or
bleedout stops the walk. Its token can release only its own offset on the current load. Loading
clears the ownership record.

Not verified in game.

## Remove gear

"Take off your helmet" selects a worn row with `wear_slots`. The server returns
`result.remove_gear` with `base_rid` and `base_plugin`. For "take off your armour", `also` can
carry nine more pieces. As with equip, the first piece owns the receipt. Later pieces run in order.
No weapon, ammo, spell or shout qualifies. Nothing is dropped, given away or removed in bulk.

The separate removal watch rechecks the actor and stack. Quest items, ambiguous stacks and absent
items are refused. A piece no longer worn is refused with `not_equipped`. A player cancel before
the call invalidates the token. Loading discards the pending receipt.
`CHIM_Helpers.UnequipOwnedItem` calls `beginRemoveGear`, then `npc.UnequipItem(item, false, true)`,
then `noteRemoveGear`. An unequip event only prompts another read. Without proof in four seconds
the outcome is `unknown`, with no retry. The NPC can put the piece back on after an `applied`
receipt. Removal does not persist across outfit changes or reloads by design.

## Equip gear

```json
"result": {"kind": "npc_action", "action": "equip_gear", "owner_rid": "0001A694",
           "character_id": 42,
           "equip_gear": {"base_rid": "0001397A", "base_plugin": "skyrim.esm"}}
```

`result.equip_gear` must be an object with `base_rid` and `base_plugin`, and may add `also`: a list of
one to nine more objects of that shape, the other pieces of one outfit. The server sends `also` only to a
plugin that puts `wear_slots` on the clothing and armor rows of `listener_inventory`: the piece's 32-bit
body slot mask, added after the Consume hints with the bytes left. The pieces go on one after another, each
through the checks and the single `EquipItem` call described below. A piece that is refused or not seen worn
does not stop the next one; a new direct line or a load does. The receipt is the first piece's. A piece the
line did not offer is left out (`equip_gear_piece_skipped`).

`base_rid` is eight
uppercase hex digits, the same text `listener_inventory` attached. `base_plugin` is that item's
plugin name in canonical lowercase. Any other shape is `binding_mismatch` when the message asked for a receipt.
The action is bound by the message's `origin_request_id`, `chain_id` and `session_id`, and by
`result.owner_rid` and `result.character_id`, and those have to be the actor and chain captured when
the direct line sent `equip_gear: 1`. The base has to be one identity that line's `listener_inventory`
attached. A replay of the same action message is ignored. A second action for that captured line is
`binding_mismatch`. A line or capability generation that has moved on is `cancelled/superseded`.

The donor is HerikaServer `015c076e` `functions/functions.php` EquipGear, which sends
`Actor.EquipItem(actor, item, true)`. The PHP builder's silent argument defaults to true, so the
helper calls Papyrus `Actor.EquipItem(item, true, true)`: prevent removal, silent. The native SDK's
`ActorEquipManager::EquipObject` has no prevent-removal parameter, so that engine call is
not used. The plugin queues `CHIM_Helpers.EquipOwnedItem(npc, item, token)` once. `token` is a random
id for that call. The helper calls `CHIM_Functions.beginEquipGear` and, only when that returns true,
calls `npc.EquipItem(item, true, true)` as the next call, then `CHIM_Functions.noteEquipGear`.
Nothing is added or removed, and no second call is made when the result is unknown.

`beginEquipGear` runs on the game thread immediately before that `EquipItem`. It accepts the token
once, and only when the actor is still that handle and character, on that chain, connection and load,
and the live inventory still has one eligible unworn stack of that same item. More than one stack is
`ambiguous_stack`. Copies of one item with different extra lists are one stack: `EquipItem` wears one of them. A missing stack is `item_absent`. A
quest item according to the live inventory entry is `quest_item`. A non-playable weapon, armor or ammo, or
armor with no biped slot, is `item_unequippable`. Any other form, including potions, scrolls, books
and ingredients, is `item_unverified` because EquipItem would use or change it in a way this action
does not check. A stack that is already worn is `already_equipped`. Those results do not call EquipItem.

`applied` / `gear_equipped` is posted only when `noteEquipGear` reads `InventoryEntryData::IsWorn`,
either hand's equipped object, or the current ammo, or when an equip event after that return wakes
the same read. An equip event before `EquipItem` returns does not apply. The wait is 4 seconds from
the return, expired by the existing player update. If the stack is no longer the one requested, or
the window ends without proof, the outcome is `unknown` and EquipItem is not called again. A load
discards the receipt. A player cancel before the call does not equip.

Not verified in game. Orders, sales, inspect, look-around, inventory, end conversation and sheathe
keep their previous handlers. Acquisition and trading are not changed.

## Consume

```json
"result": {"kind": "npc_action", "action": "consume", "owner_rid": "0001A694",
           "character_id": 42,
           "consume": {"base_rid": "00034C5E", "base_plugin": "skyrim.esm"}}
```

`result.consume` must be an object with exactly `base_rid` and `base_plugin`. `base_rid` is eight
uppercase hex digits, the same text `listener_inventory` attached. `base_plugin` is that item's
plugin name in canonical lowercase. A count, a display name, a `target`, an engine command or a
stack pointer is `binding_mismatch` when the message asked for a receipt. Single-step and two-step
resolution both publish `dialogue.action`. The plugin does not read consume off the spoken line.
Both modes use the same selection check.

The action is bound by the message's `origin_request_id`, `chain_id` and `session_id`, and by
`result.owner_rid` and `result.character_id`, and those have to be the actor and chain captured when
the direct line sent `consume: 1`. The base has to be one identity that line's `listener_inventory`
attached with an eligible `consume_kind` marker. The optional marker is a food, drink, or potion hint for the server. The game rechecks the actual item and stack before execution. A duplicated base ID is ambiguous. Distinct exact IDs can identify items that share a name. A replay of the same action message is ignored. A second action
for that captured line is `binding_mismatch`. A line, a player cancel, or a capability generation
that has moved on is `cancelled/superseded`. A load discards a receipt that has not been posted.

Every `listener_inventory` row whose base is a book or note also carries `item_kind` (`book` or `note`), added last
with the bytes left after identities and `consume_kind`, so the server can write `- The Dreamstride (book)` in the
prompt. A server that does not know the field drops it.

The donor is CHIM `3764eea9` `Plugin/Commands.cpp` Consume, which calls `Actor::DrinkPotion` once
and rejects poison and anything that is not food or medicine. Drinks in that check are food items.
The plugin resolves the live stack on the game thread, keeps the one extra-data list when the stack
has exactly one, and calls `DrinkPotion` once for the bound actor. More than one extra list, a decorated list with a plain remainder, a quest item, a deleted or leveled record, or a count that is no longer the captured count does not
call it. A missing stack is `item_absent`.

`applied` / `item_consumed` is posted only when `DrinkPotion` returns true and a fresh read shows
that same stack has dropped by exactly one, including the last item leaving the inventory. A false
return with the count unchanged is `refused` / `engine_refused`. Any other pair is `unknown` /
`not_observed`. Nothing is retried and nothing is put back. Health, magicka, stamina, actor values,
magic effects, duration and addiction are not read; the log names them as unobserved. The donor
notification `[CHIM] <name> consumes <item>.` is shown only for `applied`. The donor `IdlePickup`
is not requested, because that feedback skips it while a scene is open. The donor inventory push
is not added: the next direct line's `listener_inventory` read is the fresh inventory.

Not verified in game. Equip gear and the other actions keep their previous handlers.


A drink is food whose consumption sound is `ITMPotionUse` (`0x000B6435`, used by every vanilla and DLC
drink), or food with a keyword whose EditorID contains `drink` or `alcohol`. Its inventory row carries
`consume_kind: "drink"`. One base split over several extra lists (an owned bottle beside plain ones)
is one drink: the plugin drinks a plain copy first, then the first extra list. It is no longer refused
as `ambiguous_stack`. Nor is a stack with copies the NPC got from a leveled list of its base container
(`ExtraLeveledItem`, `InventoryEntryData::IsLeveled()`): before 2026-12-26 that refused a plain carried Ale as
`ambiguous_stack` ("More than one item matches", server log 16558). Only a base that is itself a leveled list
(LVLI) is refused. A toast's carried drink follows the same rule. The notice "[CHIM] <NPC> consumes <item>." goes
to the HUD and, while the CHIM chat window is open, also to its log as a system line (`ConsumeItem::showNotice()`,
`consume_hud ... chat_open=`): the window covers the HUD notices, and a follow-up drink on 2026-12-26 was applied while
the player typed and its notice was not seen. After an applied drink the NPC plays the stock drink idle: `ChairDrinkingStart`
(`0x00065D07`) when seated, `IdleDrinkPotion` (`0x000D33B0`) when standing. An NPC on the ground seat marker
(`0x000C4EFD`, "Sit Down", the one the Sit order places) plays none (`drink_idle_skipped reason=ground_seat`): the chair
loop was accepted there and showed nothing. `IdleStop_Loose` follows
after ten seconds seated or six standing, while that idle is still the actor's own. Food and potions
play no idle. Not verified in game.
## Toast

```json
"result": {"kind": "npc_action", "action": "toast", "owner_rid": "0001A694",
           "character_id": 42, "toast": true}
```

The result field `toast` must be the JSON boolean `true`. An integer `1`, a string, `false` or a
missing field is rejected in the log as `binding_mismatch`. The message must have a server request
ID. Its chain, load, connection, owner and character must match the direct line that sent
`toast: 1`. A replay of the same action message is ignored. A second action message for that
captured line is `binding_mismatch`. A line or capability generation that has moved on is
`superseded`.

This is the same path for both resolution modes. The server publishes `dialogue.action`. The plugin
does not take the action from the spoken line.

The donor is HerikaServer `015c076e`. Its ScriptProxy program requests `PlayIdle` `0x0010528A`, then
`PlayIdle` `0x00103656`. The second command is what keeps the actor from staying in the first pose.
The plugin makes those two requests itself, with `AIProcess::PlayIdle` on the game thread. No Papyrus
script takes part, because Papyrus can run CHIM natives on a VM thread where the actor cannot be read.
The player update checks a started toast every half second until the second request. The actor's
native handle, the load and the chain are checked again before the first request and before the
second. A seat, sleep, combat, death, bleedout, load, new line or a lost capability cancels the gap.
Toast skips the start if the actor already has a current idle or a game scene. During the gap,
the current idle takes priority. When that slot clears, the last played idle can still identify
`0x0010528A` on the same actor. Only a game scene ends tracking without a release. Skyrim.esm names
the pair `IdleMQ201ToastStart` and `IdleMQ201Drink`: the second one is the drink that ends the toast.
The talk idles of the spoken line take the idle slot while the glass stays raised, so a replaced or
unknown idle no longer ends the toast early; that early end left the actor stuck with the glass up.
Cancellation can still request `0x00103656` for an eligible actor in the toast pose. If that request
is refused, the plugin stops only a still-current `0x0010528A` and requests the stock standing drink
`IdleDrinkPotion` (`0x000D33B0`) instead. Six seconds after the drink, `IdleStop_Loose`
(`0x0010D9EE`) is requested while the actor's current or last idle is still one of those, so the
pose always ends. After the drink idle the NPC drinks one carried drink (wine, ale, mead) when it has
one, and that drink is posted as its `consume_item`. An NPC with no drink only plays the animation.
Cleanup is logged as cancellation.

`PlayIdle`'s return value is logged as `accepted` with `completion=false`. `toast_requests_issued`
means both requests were recorded. Neither line means the idle started on screen or finished.
When the server marked the message (`action_receipt: 1`, on a direct line that sent
`action_receipts: 1`), the plugin posts one receipt: `unknown` / `idles_dispatched` once both
requests were made. `PlayIdle` is not completion, so it is never `applied`. A refused offer is
`refused/binding_mismatch`, a line that moved on is `cancelled/superseded`, and a cancelled gap is
`cancelled` with the stop reason. A load discards it. With the receipt the catalog's Ask first
works for Toast, and a question the player cancels gives the hold back. A Director scene toast
posts no receipt.

The gap before the second request stays open while that actor's line is being prepared or spoken,
including the download before sound starts. Two quiet reads after that line leaves are required so
a short pause between sentences is not treated as the end. The wait is capped at 45 seconds, the
same ceiling used for a text line. The cap only allows the second request.

The flag is offered only for the current listener when, on the game thread, that actor is not the
player, is enabled, 3D loaded, has a cell and an AI process, is the managed agent for this session
and character, is alive, awake, outside combat and out of a seat. The corresponding transitions
also refuse the offer. Eligibility is checked again before issuing or releasing the idle. Toast is
offered in VR too; its idle calls have VR addresses (see vr.md).

Not verified in game.

## Forgive crime

```json
"result": {"kind": "npc_action", "action": "forgive_crime", "owner_rid": "0001A694",
           "character_id": 42, "forgive_crime": {"faction_rid": "00028170", "faction_plugin": "Skyrim.esm"}}
```

The result field `forgive_crime` must be a JSON object whose only fields are `faction_rid` and
`faction_plugin`, both strings. A boolean, an integer `1`, a missing object, or any extra field is
`binding_mismatch` when the message asked for a receipt. There is no model argument and no
`closing_message_id`. The action is bound by the message's `origin_request_id`, `chain_id` and
`session_id`, and by `result.owner_rid`, `result.character_id`, and the faction pair captured when
the direct line sent `forgive_crime: 1`. That pair is the faction on the same line's `guard_bounty`
read. A replay of the same action message is ignored. A second action message for that captured
line is `binding_mismatch`. A line, a player cancel, or a capability generation that has moved on
is `cancelled/superseded`.

The donor command at CHIM `3764eea` sets the guard's crime faction violent and non-violent gold to
0. It does not take the player's gold, remove stolen items, or send the player to jail. The plugin
calls `TESFaction::SetCrimeGold(0)` and `TESFaction::SetCrimeGoldViolent(0)` on the game thread.
Those are the synchronous faction setters. `PlayerPayCrimeGold`, `SendPlayerToJail`, and
`ClearAllCrimeGold` are not called. No other faction is changed. Nothing is saved.

Before the setters, the game thread reads the captured guard, player, faction, plugin, and total
again. The guard must still be the managed actor for this load, the player handle must still be
the captured player, and the live crime faction must still be the captured one with the same
positive total. `applied` / `bounty_cleared` is posted only when a fresh read then shows violent
gold 0, non-violent gold 0, and a total of 0 for that same faction. A load or a new game before
that read drops the offer and discards a receipt that has not been posted. A bounty that is no
longer the captured total is `refused` / `actor_not_eligible` and is not cleared. An uncertain
read after the setters is `unknown` and is not tried again.

Not verified in game. Orders, sales, inspect, look-around, inventory, end conversation, sheathe, come closer, equip gear and toast
keep their previous handlers.

## Add bounty

```json
"result": {"kind": "npc_action", "action": "add_bounty", "owner_rid": "0001A694",
           "character_id": 42, "add_bounty": {"faction_rid": "00028170", "faction_plugin": "Skyrim.esm",
           "crime_type": "assault", "amount": 40, "violent": true}}
```

The result field `add_bounty` must be a JSON object whose only fields are `faction_rid`,
`faction_plugin`, `crime_type`, `amount` and `violent`. The first two are strings. `crime_type` is
one of `assault`, `murder`, `theft`, `pickpocketing`, `trespassing`, `jailbreak` and `custom`.
`amount` is a JSON integer. `violent` is a JSON boolean. A string amount, a fractional amount, an
integer `1` used as the object, a missing object, or any extra field is `binding_mismatch` when the
message asked for a receipt.

The fixed rows are `assault` 40 violent, `murder` 1000 violent, `theft` 100 non-violent,
`pickpocketing` 25 non-violent, `trespassing` 5 non-violent and `jailbreak` 100 non-violent.
`custom` is non-violent. Its amount is a canonical integer from 1 through 2147483647. Zero, a
negative, a missing amount, a non-integer and a partial numeric string are `binding_mismatch`.
Any other `crime_type`, including a different capitalisation, is `binding_mismatch` and is not
turned into a bounty. The amount and `violent` have to match that row exactly.

The action is bound by the message's `origin_request_id`, `chain_id` and `session_id`, and by
`result.owner_rid`, `result.character_id`, and the faction pair captured when the direct line sent
`add_bounty: 1`. That pair is the faction on the same line's `guard_bounty` read. The model does
not choose a different faction. A replay of the same action message is ignored. That remains true
after a fresh offer replaces the capture on the same chain and session, after that offer is
withdrawn, and after a later message on that chain and session has been accepted. A different chain
or a new load forgets those ids. The game thread still requires the current offer, the same session
and the current load before it adds gold. A second action message for that captured line is
`binding_mismatch`. A line, a player cancel, a reconnect, or a capability generation that has moved
on is `cancelled/superseded`. A new load discards a receipt that has not been posted.

The donor command at CHIM `3764eea9` parses the crime, then asks Papyrus `AIAgentAIMind.AddBounty`
to call `ModCrimeGold`. The plugin calls `TESFaction::ModCrimeGold` on the game thread for the
faction `GetCrimeFaction()` still returns. It does not call the actor-base crime faction, Papyrus,
`PlayerPayCrimeGold`, or `SendPlayerToJail`. No other faction is changed. Nothing is saved.

Before the call, the game thread reads the captured guard, player, faction, plugin and total again.
A known zero still matches. An unknown total, a guard who is no longer in that jurisdiction, or a
total that is no longer the captured total is refused and is not changed. Both pools are read. Their
signed sum has to equal that total, and the selected pool and the sum have to be able to take the
amount as int32 values. If either would overflow, the outcome is `refused` / `bounty_overflow` and
`ModCrimeGold` is not called.

`applied` / `bounty_added` is posted only when a fresh read of that same faction shows the violent
pool changed by the amount and the non-violent pool unchanged, or the reverse for a non-violent
crime, and the total changed by the same amount. A mismatch is `unknown` / `not_observed`. The
plugin does not write a compensating value and does not retry. A faction that cannot be read again
is `unknown` / `unobservable`. The offer records the speech-stop generation. That generation does
not decide whether the gold is added. It decides whether the optional comment in
[Bounty follow-up](#bounty-follow-up) may be sent.

Not verified in game.

## Pay bounty

```json
"result": {"kind": "npc_action", "action": "pay_bounty", "owner_rid": "0001A694",
           "character_id": 42, "closing_message_id": 88,
           "pay_bounty": {"faction_rid": "00028170", "faction_plugin": "Skyrim.esm", "amount": 40}}
```

The result field `pay_bounty` must be a JSON object whose only fields are `faction_rid`,
`faction_plugin` and `amount`. The first two are strings. `amount` is a JSON integer and must be
the positive total captured on the direct line. `closing_message_id` is a JSON integer beside that
object, not inside it. It must be the last NPC reply this plugin accepted for playback on that
same guard, chain and load. No bound reply, a different reply, or a reply that was not queued is
`binding_mismatch`. Rechat and Director do not carry the flag.

The offer records `SpeakerManager::currentStopGeneration()` on the game thread. `stopAll()` and
`holdForMicrophone()` increment that value before they stop a line. `releaseMicrophone()` and
`setReadingChain()` do not. Player cancel and push-to-talk drop the offer through `noteDirectLine`
before they stop speech. A load or new game calls `clear()` before `stopAll()`.

The payment waits for that reply's existing playback result. A delivered line pays as soon as the
result arrives. A skipped or failed line whose stop generation is unchanged waits out the donor's
12 seconds and may then pay. A changed stop generation is `cancelled` and does not pay. The same
generation is read again immediately before `TESFaction::PlayerPayCrimeGold(true, false)`.

Before that call the game thread requires the same guard, live faction, load, connection and player
handle, the same positive debt, and current Gold001 at least equal to the quoted amount with the
subtraction still inside a signed 32-bit count. `applied` / `bounty_paid` requires both debt pools
to read zero and the player's gold to have fallen by exactly the quoted amount. Stolen-item removal
is requested by the call and is not read back, and the optional comment in
[Bounty follow-up](#bounty-follow-up) does not claim that it happened. A partial or unreadable
result is `unknown` and is not retried or compensated. A speech stop after the payment suppresses
that comment.

Not verified in game.

## Bounty follow-up

Add Bounty and Pay Bounty can each ask for one later guard comment. The plugin posts the receipt
as before. It reads the answer only when that post returns HTTP 2xx and the JSON body has
`status` `"recorded"` and `follow_up` as the JSON integer `1`. A missing field, a boolean, a
string, or any other integer does not start a comment. An older server that never sends
`follow_up` gets no comment and no error. The plugin does not retry the receipt, and it schedules
the comment task once.

The comment is one existing `POST /api/v1/dialogue/observe`. It is queued only after that recorded
answer, from the game thread, and only while all of these still match the applied action:

- the receipt's message id and chain
- the guard's form and native handle
- that action's connection generation (`add_bounty` or `pay_bounty`)
- the load epoch and the receipt drop generation
- `SpeakerManager`'s stop generation from the offer that accepted the action

`stopAll()` and a microphone hold change that generation. A line that finishes, is skipped, or
fails without one of those stops does not. The observe does not call `setReadingChain`, so it does
not cut a guard line already queued on this chain. The action message is fetched after that line,
and a later reply is appended behind it. If this chain is no longer the chain being read, the
comment is not sent. That check happens before the observe invalidates a stored observation,
retires a companion comment, or records an offer. A rejected comment leaves those as they were.

The observation text is the receipt reason and nothing else: `bounty_added` or `bounty_paid`.
It is not a sentence. Pay does not send a claim that stolen items were removed. The body is the
ordinary action-result observe: `type` `dialogue.request`, `input_mode` `action_result`,
`dialogue.observation`, `action_message_id`, the receipt's `chain_id`, `session_id` and
`playthrough_id`, and `routing.listener_rid` for that guard. `routing.reason` is `action`.
No inventory snapshot is attached.

Add's observe may also carry a fresh `guard_bounty` read of that guard, `dialogue_actions` as the
integer `1`, `action_receipts` as the integer `1` while that capability is still current, and
`forgive_crime`, `add_bounty`, `pay_bounty` and `arrest_player` as the integer `1` only when each
existing offer accepts the new read. Rechat fields are not sent. Pay's observe sends none of those
fields, so it stays a single comment.

The server has to accept that observe and bind it to the stored receipt for the same message, chain,
session, playthrough, owner and character. It should send `follow_up` integer `1` only on the first
`recorded` receipt whose outcome and reason are `applied` / `bounty_added` or `applied` /
`bounty_paid`, and only when that action came from an original direct line rather than from
`action_result`. Duplicate, late, mismatch and every other outcome stay without the field. The
spoken line is the server's, built from the stored action result. Pay's line is one short
confirmation and does not mention stolen items or confiscation. Pay offers no actions and no
Rechat. Add may offer only forgive, add, pay and arrest from the fresh `guard_bounty` and those
capability integers. A second observe for the same `action_message_id` is a replay. An action
created by Add's comment does not receive `follow_up`. No handshake field is added.

Not verified in game. The comment can still be dropped after the receipt is recorded
(`bounty_follow_up_dropped`).

## Arrest player

```json
"result": {"kind": "npc_action", "action": "arrest_player", "owner_rid": "0001A694",
           "character_id": 42, "closing_message_id": 88,
           "arrest_player": {"faction_rid": "00028170", "faction_plugin": "Skyrim.esm"}}
```

The result field `arrest_player` must be a JSON object whose only fields are `faction_rid` and
`faction_plugin`. Both are strings. There is no amount and no submit or resist field.
`closing_message_id` is a JSON integer beside that object, not inside it. It must be the last NPC
reply this plugin accepted for playback on that same guard, chain, actor, character and load. No
bound reply, a different reply, or a reply that was not queued is `binding_mismatch`. Rechat and
Director do not carry the flag. Single-step and two-step resolution use the same `dialogue.action`.

The offer records `SpeakerManager::currentStopGeneration()` on the game thread. The wait is the pay
bounty wait: a delivered line opens the dialog when playback ends, a skipped or failed line whose
stop generation is unchanged waits 12 seconds, and a changed stop generation is `cancelled`. Player
cancel and push-to-talk drop the offer before they stop speech. A load calls `clear()` before
`stopAll()`.

After that wait the game thread checks the managed guard, the load, the connection and the exact
faction again, including a known zero total. It then calls
`ConfirmationView::openArrest(token, epoch, message, ArrestAnswerHandler)`. The view is authored
separately. A false return is `failed` / `helper_unavailable` and does not jail or start combat.
Dismiss, a dialog the view no longer owns, a cancellation, or a stale callback does neither.
`ArrestAnswer` is `SUBMIT`, `RESIST` or `DISMISS`.

Submit calls `TESFaction::SendPlayerToJail(true, true)` once. That native call is
`PlayerCharacter::GoToPrison`. The Papyrus `SendPlayerToJail` delay functor is not used. `applied` /
`jailed` requires the player to move into the captured faction's jail-marker cell. A queued request alone cannot prove entry. A readable result without that transition is
`unknown` / `not_observed`. An unreadable cell or faction is `unknown` / `unobservable`. The attempt
is not repeated and is not compensated. Removing inventory is requested by the call and is not read
back, so a receipt never proves confiscation.

Resist queues `CHIM_Helpers.ResistOwnedArrest`. That helper calls `beginResistArrest` and, only when
the one-shot token still matches the guard, load, connection and faction, calls
`SetPlayerEnemy(true)` and `Actor.StartCombat`. `applied` / `resisted` requires `IsPlayerEnemy()`
and that guard's `currentCombatTarget` to be the player, and at least one of those to be new.
A dispatch that does not show both is `unknown` / `not_observed`. It is not repeated.

Not verified in game.

## Give gold

```json
"result": {"kind": "npc_action", "action": "give_gold_to", "owner_rid": "0001A694",
           "character_id": 42,
           "give_gold_to": {"recipient_rid": "00000014", "amount": 50}}
```

`give_gold_to` must be a JSON object whose only fields are `recipient_rid` and `amount`.
`recipient_rid` is one rid from that line's `give_gold_recipients`. `amount` is a JSON integer
greater than zero and no greater than that line's `listener_inventory.gold`. A larger amount, a
zero, a second field, the giver's own rid, or a rid that was not exposed is `binding_mismatch`.
The plugin does not choose a smaller amount. A Rechat continuation does not carry the flag. Single-step and
two-step resolution use the same `dialogue.action`.

On the game thread the giver and the recipient must still be the captured handles, on the captured
load, chain and capability generation. The giver must still be the managed actor, loaded, alive,
awake and out of combat. Gold001 (`0xF`) is read from inventory. `GetGoldAmount` is not used. The
giver's gold and the recipient's gold must both be a plain unowned stack, and the giver must still
hold at least the captured amount.

An NPC already below 512 units receives that amount once, with no prompt and without taking the
approach slot. A farther NPC uses the shared KeepOffset slot only when Inspect and Come Closer do
not already hold it. `CHIM_Helpers.GiveGoldApproach` waits at most 15 seconds. If another action
holds the slot, the result is `movement_held` and no offset is replaced. After the helper reports
arrival, the distance is read again and must be within 512. A distant NPC gift then requires player confirmation.

The player confirms either a gift to the player or a distant NPC gift with the game's Yes/No message box, not the gift menu and not a Prisma view.
The box waits until chat, the other CHIM windows, a pause and the blocking game menus are clear,
for at most 60 seconds, then waits up to 60 seconds for Yes or Cancel. Yes checks the actors, the
load and the gold again. The amount on the box is the captured amount.

The transfer is one `RemoveItem` of that amount into the recipient. It is `applied` /
`gold_transferred` only when the giver's gold then reads lower by that amount and the recipient's
gold reads higher by that amount. A partial change, or a total that cannot be read, is `unknown`
and is not retried or compensated. The notice is shown only after that proof. Cancel is
`cancelled`. A box that never gets the screen, or is not answered in time, is `expired`.

Not verified in game. `GiveGoldApproach` has to be compiled into `CHIM_Helpers` before a distant
NPC walk can be queued. Until then that walk is `helper_unavailable` and no gold is moved. A close
NPC and the player's box do not need that helper.

## Give item

```json
"result": {"kind": "npc_action", "action": "give_item_to", "owner_rid": "0001A694",
           "character_id": 42,
           "give_item_to": {"recipient_rid": "00000014", "base_rid": "00012EB7", "amount": 1}}
```

`give_item_to` must be a JSON object whose only fields are `recipient_rid`, `base_rid` and `amount`.
`recipient_rid` is one rid from that line's `give_item_recipients`. `base_rid` is one `base_rid`
from that line's `give_item_stacks`. `amount` is a JSON integer greater than zero and no greater
than that row's `count`. A larger amount, a zero, an extra field, gold (`0000000F`), the giver's
own rid, or a rid that was not exposed is `binding_mismatch`. The plugin does not choose a smaller
amount and does not ask for confirmation. A Rechat continuation does not carry the flag. Single-step and two-step
resolution use the same `dialogue.action`.

On the game thread the giver and the recipient must still be the captured handles, on the captured
load, chain and capability generation. The giver must still be the managed actor, loaded, alive,
awake and out of combat. The base is looked up again and refused when it is missing, deleted, a
leveled list, or gold. Both stacks are read with the purchase stack read. The giver must still be
able to give that many plain units, and the recipient must still be able to receive them.

The player, anywhere inside the 2048 unit exposure, receives that amount once and does not walk.
An NPC already below 512 units receives it once and does not walk. A farther NPC uses the shared
KeepOffset slot only when another purpose does not already hold it. The walk is
`CHIM_Helpers.GiveGoldApproach`. The token decides whether the helper's report belongs to gold or
to this gift. After the helper reports arrival, the distance is read again and must be within 512,
and the same transfer runs. There is no message box.

The transfer is one `RemoveItem` of that amount into the recipient, with no extra-data list. It is
`applied` / `item_transferred` only when the giver's stack then reads lower by that amount and the
recipient's stack reads higher by that amount, with lists, flags and owner unchanged. A partial
change, or a stack that cannot be read, is `unknown` and is not retried or compensated.

Not verified in game. The distant walk needs the same compiled `GiveGoldApproach` helper as give
gold. Until that helper can be queued, the walk is `helper_unavailable` and nothing is moved. A
close NPC and the player do not need that helper.

## NPC tasks

```json
"result": {"kind": "npc_action", "action": "create_task", "owner_rid": "0001A694", "character_id": 42,
           "create_task": {"task_id": "<uuid>", "text": "Meet the player at the Bannered Mare tonight."}}
"result": {"kind": "npc_action", "action": "resolve_task", "owner_rid": "0001A694", "character_id": 42,
           "resolve_task": {"task_id": "<uuid>", "revision": 1, "outcome": "done", "text": "…"}}
```

`create_task` must be exactly `task_id` and `text`. `resolve_task` must be exactly `task_id`,
`revision`, `outcome` and `text`. `task_id` is a lower-case UUID. `text` is 1 to 200 characters
(UTF-8 code points) and not only spaces. `revision` is a JSON integer above zero. `outcome` is
`done` or `dropped`. Any other shape is `refused` / `binding_mismatch`.

The server always marks these messages with `action_receipt: 1`. A message without it is logged
(`npc_task_ignored reason=no_receipt`) and ignored: nothing can confirm it, so the server writes
nothing. Nothing runs in the game. When the message's chain is still the plugin's active direct
line, on the same connection and load, and the owner and character are the ones recorded for that
line, the game thread checks the line once more, shows one short notice (`Lydia will remember: …`,
`Lydia: done - …` or `Lydia drops: …`, with the text cut to 120 bytes) and reports
`applied` / `task_confirmed`. Otherwise it is `cancelled` / `superseded`. A load discards the report.
The server writes the task only after that first `task_confirmed` receipt.

Not tested in game.

## Take held item

While the player holds a loose world object with the grab key (Z), a direct line to a managed NPC
within 2048 units sends `"take_held_item": 1` and `"held_item": {"rid": "FF000ABC", "name": "Iron
Sword"}`, once health reports `take_held_item`. The object must be a weapon, armor, ammo, misc item,
book, potion, ingredient, key, soul gem or scroll with a playable base, enabled, loaded, not blocked
for activation. A quest object (a reference filling a quest alias) is offered too, with a warning in
the log (`take_held_item_quest_object`), because handing it over can stall or break that quest. A held
object that is not offered logs `take_held_item_declined` with `item_not_takeable`, `item_out_of_place` or
`npc_out_of_range`. The player line that opens a Rechat keeps both fields, so the NPC who answers it
first may take the item; Rechat turns after it do not carry them.

Apart from the offer, every direct line says what the player holds in `"player_held_object": {"name":
"Alva's Journal", "owner": "Alva"}` (`PlayerGrab::describeHeld`), takeable or not, and the server ends
the turn with it. `owner` is the owning NPC, left out when there is none, it is a faction or the player.

The server may answer:

```json
"result": {"kind": "npc_action", "action": "take_held_item", "owner_rid": "0001A694",
           "character_id": 42, "take_held_item": {"item_rid": "FF000ABC"}}
```

`take_held_item` must be a JSON object whose only field is `item_rid`, the rid that line exposed.
Anything else, another NPC or character, or a second message for the same offer is refused and
logged. On a line that sent `action_receipts: 1` the server marks it for a receipt, and the plugin
posts one outcome:

- `applied` / `item_transferred` once the NPC's count of that base reads higher.
- `refused` with `binding_mismatch`, `actors_unavailable`, `item_absent`, `out_of_reach`,
  `movement_held` or `still_held`.
- `cancelled` with `superseded`, `replaced` or `interrupted`.
- `unknown` with `not_observed` or `unobservable`.
- `failed` with `helper_unavailable` or `not_game_thread`.

A load discards it. The receipt lets the catalog's saved cooldown (real seconds since that NPC's last
applied take) and Ask first apply to this action.

On the game thread the NPC must still be the captured, managed handle, alive, awake and out of
combat, on the captured load, chain and capability generation. The object must still be the same
reference and base, in the player's interior or worldspace and within 512 units of the player: still held, or just
dropped. `CHIM_Helpers.TakeHeldItemFromPlayer` then runs. Farther than 200 units the NPC walks to
the player on the shared KeepOffset slot (refused with `movement_held` while another purpose holds
it), for at most 15 s, stopping at 160. Close enough, it faces the player and plays `IdleTake`
(Skyrim.esm `000B5E1F`) and reports `arrived` one second later.

After `arrived` everything is read again and the NPC must be within 300 units of the player. If the
player is still grabbing that reference the grab ends (`PlayerCharacter::DestroyMouseSprings`, as `EndGrabObject` does), then
`Actor::PickUpObject` moves the whole reference into the NPC's inventory. It counts as done only
when the NPC's count of that base then reads higher, and a notice `<NPC> takes <item>.` is shown. The
transfer is also sent as an `items_transferred` context event (`ItemEvents::reportGiven`), so the next reply
knows the NPC already has it ("Varek gave Alva's Journal x1 to Alva."). Models still answered the
player's next words ("it's yours") with `accept_gift` now and then, so the first direct line to that NPC
within two minutes of the take does not offer it (`accept_gift_withheld` in the log).

On VR the held object is the one in a hand, read through HIGGS (see vr.md); without HIGGS nothing is
held and the flag is not sent. An object still in the hand when the NPC arrives is not pulled out of it:
the player sees `Let go of <item> for <NPC>.` and the NPC waits up to 8 seconds for the hand to let go.
Still held after that, the take ends as `still_held`.
Not verified in game. The helper needs the compiled `CHIM_Helpers` and `CHIM_Functions` scripts.

## Pick up item

Once health reports `pick_up_item`, a direct line to a managed NPC within 2048 units of the player
lists the loose objects that NPC can see near it and sends `"pick_up_item": 1` with
`"pick_up_item_targets": [{"rid": "FF000ABC", "name": "Dreamstride", "distance": 143.6}, ...]`
(distance from the NPC, in game units). The list comes from the same bounded `NearbyLooseItems`
scan the nearby-item observation uses (same cell, at most 600 units, line of sight, at most 12
objects), and keeps only weapons, armor, ammo, misc items, books, potions, ingredients, keys, soul
gems and scrolls with a playable base that are enabled, loaded and not blocked for activation. An
object the player would steal (`stealing`) or one that fills a quest alias is left out, so an NPC
never empties a shop shelf or takes a quest object. A line whose NPC sees nothing takeable sends
neither field; it logs `pick_up_item_declined reason=no_items_seen visited=N partial=...` when the
scan found nothing, `reason=no_takeable_item` when it saw objects but none qualified, and
`reason=unobservable` when the scan could not run. Each offer logs `pick_up_item_offered` with the
count.

The scan walks the whole cell (about 4 ms) and keeps only loose-type references within 600 units,
at most 256 of them, so static clutter in a large interior cannot crowd out the items. It then
casts at most 24 sight rays, nearest first, within a 6 ms total. Each ray aims slightly above the
object's bound centre and also succeeds when it stops within 16-32 units of that point, so a flat
book lying on a table is not hidden by the table. The object the player most recently dropped is
listed first without a sight check while it is still in the NPC's cell, loaded and within range.
Every scan logs `nearby_loose_items_scan` with `visited`, `candidates`, `sight_checks`, `accepted`,
`dropped_included`, `partial` and `elapsed_us`. The server offers the action as a closed choice of
those names and may answer:

```json
"result": {"kind": "npc_action", "action": "pick_up_item", "owner_rid": "0001A694",
           "character_id": 42, "pick_up_item": {"item_rid": "FF000ABC"}}
```

`pick_up_item` must be a JSON object whose only field is `item_rid`, one rid that line listed.
Another NPC or character, a rid the line did not list, a stale chain, connection or load, or a
second message for the same offer is refused (`pick_up_item_rejected`) and, when the message is
marked, reported as `refused` / `binding_mismatch` or `cancelled` / `superseded`.

On the game thread the NPC must still be the captured, managed handle, alive, awake and out of
combat, and the object must still be the same reference and base, loose, in the NPC's cell and
within 1024 units of it (`item_absent` otherwise). While another action holds the NPC's
KeepOffset slot the pick-up is refused with `movement_held`. `CHIM_Helpers.PickUpLooseItem` then
runs: farther than 128 units the NPC walks to the object with `PathToReference` (a seated NPC
leaves its furniture to walk), then faces it, plays `IdleTake` and reports `arrived`. After
`arrived` everything is read again, the NPC must be within 300 units of the object and the player
must not be grabbing it, then `Actor::PickUpObject` moves the whole reference into the NPC's
inventory. It is `applied` / `item_picked_up` only when the NPC's count of that base then reads
higher, with the notice `<NPC> picks up <item>.`; a count that does not grow is `unknown` /
`not_observed`. Other reasons: `out_of_reach`, `interrupted` (death, bleedout, combat),
`actors_unavailable`, `helper_unavailable`, `replaced`. A load discards the receipt. The log lines
are `pick_up_item_accepted`, `pick_up_item_started`, `pick_up_item_applied` and
`pick_up_item_result`.

VR is covered: the nearby-item scan leaves out what is in either hand (see vr.md). Not verified in game; in particular that
`PathToReference` stands a seated NPC up before it walks. The helper needs the compiled
`CHIM_Helpers` and `CHIM_Functions` scripts.

## Go through

Once health reports `go_through`, a direct line to a managed NPC within 2048 units of the player lists
the load doors within 4096 units of that NPC and sends `"go_through": 1` with
`"go_through_targets": [{"rid": "000165AB", "name": "Breezehome (Wooden Door)", "distance": 812.4}, ...]`,
nearest first, at most 12. A load door is any reference that leads to another cell: a house door, a
trapdoor, a cave mouth, a city gate, or the exit of the interior the NPC is in. The NPC need not see
or face it. The name says where it leads, then what it is; a way out of an interior starts with
`Outside`. A locked one is left out unless the NPC or a faction of its owns it. A cave entrance that a
mod builds as an activator with a script, with no linked door, is not found. Each scan logs
`go_through_scan` with `doors`, `listed` and `locked`. The server offers the names as a closed choice
and may answer:

```json
"result": {"kind": "npc_action", "action": "go_through", "owner_rid": "0001A694",
           "character_id": 42, "go_through": {"entrance_rid": "000165AB"}}
```

The same binding rules as Pick up item apply. `GoThrough` then ends whatever CHIM order or schedule
task the NPC held and takes a Background Life slot of its own (`BglDrive::startLocal`): the Travel
package walks the NPC to the door on the other side, so it stands up, opens the entrance and crosses as
the game does, also when it unloads on the way. The NPC does not need Background Life. The slot is local
to the plugin: `bgl.drive.list` leaves it out, and an ordinary `bgl.drive` for that NPC is refused with
`has_order` meanwhile. A later line does not stop the walk.

On the other side the receipt is `applied` / `went_through` and the NPC stays around the door. A player
follower stays until another order (Follow brings it back); its `WaitingForPlayer` is set meanwhile so it
is not pulled along when the player leaves. Any other NPC is let go after 4 game hours. Other reasons:
`out_of_reach` (not across after 90 seconds), `entrance_unavailable`, `no_free_slot`, `interrupted`
(death, bleedout, combat before crossing), `replaced` (another order took the NPC), `actors_unavailable`,
`helper_unavailable`, `binding_mismatch`, `superseded`. The walk and the stay are not saved: after a load
the server frees the slot, and a follower stays waiting until told to follow. The log lines are
`go_through_started`, `bgl_drive_local` and `go_through_result`. Not verified in game.

## Use Soul Gaze

`use_soulgaze` must be the JSON boolean `true`. `1` and `"true"` are `binding_mismatch`. The action
names the owner and character frozen when the original direct line offered the flag, on that line's
chain and load. A companion order in the same result is `binding_mismatch`.

The plugin checks that frozen listener handle, the listener's cell, the player's cell, the load,
the chain and the permission four times: when the flag is offered, on the game thread before the
frame is taken, on the game thread immediately before the upload starts, and on the game thread
again before the receipt is applied. A push-to-talk press, a loading screen or new game, a menu
opening, or a newer direct chain stops a capture in flight. A manual Soulgaze press stops it too,
so the key still takes the window. Background vision does not start a frame while this capture is
busy, and this capture cancels a background frame already in flight, which is the same order the
Soulgaze key uses.

The frame is the existing one-shot Skyrim window capture (`captureSkyrimWindow`). It is not written
to disk and it is not a desktop or monitor capture. The upload is one
`POST /api/v1/vision/describe` with `X-Chim-Vision-Mode: soulgaze_action`,
`X-Chim-Action-Message-Id`, `X-Chim-Session-Id`, `X-Chim-Chain-Id`, `X-Chim-Playthrough-Id` and
`X-Chim-Listener-Rid`. A `vision.description` answer with text is offered to the same NPC as a bound scene. The client reports `applied` / `scene_described` after queueing that observation.

VR stays off. The donor command `UseSoulGaze` (`HerikaAI-NG/Commands.cpp`) calls Papyrus
`AIAgentSoulGazeEffect.Soulgaze(sgmode)`. That script (`AIAgentSoulGazeEffect.psc`) takes the HD
path only when the game is not VR and Soulgaze HD mode is on. HD mode queues
`ProcessorScreenShot::DXGIPresentHook`, and `Plugin.cpp` installs that hook only when
`REL::Module::GetRuntime()` is not VR. The hook's `REL::VariantID(75461, 77246, 0xDBBDD0)` contains
a VR address, but the install is skipped, and the MCM text tells VR players to disable Soulgaze HD.
The VR and non-HD path sets `screenshotHandler->screenshotQueued` and relies on the game's own
screenshot plus `ProcessorNativeScreenShot`, whose `RELOCATION_ID(75522, 77316)` has no VR id.
`TakeShotToMemory` (`HerikaEyes.cpp`) reads `BSRenderManager` runtime-data `swapChain` buffer 0.
Those runtime-data offsets are not reused here, and this plugin does not capture the desktop or a
monitor to stand in for a headset image. `captureSkyrimWindow` accepts only this process's
foreground window titled `Skyrim Special Edition`. Skyrim VR does not provide that capture, so the
flag is not offered and a result is `helper_unavailable` while `REL::Module::IsVR()` is true.

Not verified in game or against a live vision provider.

## Follow an actor

```json
{ "action": "follow_actor", "follow_actor": { "target_rid": "0001A694" } }
```

`follow_actor` has exactly `target_rid`. That rid must be one row from the line's
`follow_actor_targets`, and the live handle captured with that row must still be the same actor.
On the player update the plugin checks the turn, the load, the cell and the 1024-unit range again,
then uses a companion-order slot. Background Life on that NPC is released first, and the usual
cleanup, reload scrub and alias checks apply.

Another actor is filled into alias 1 and the mode is set to 4, so `CHIM_OrderFollowActor` runs.
Choosing the player uses the existing Follow Player package and keeps the Targeted Follow receipt.

An older plugin with no follow-actor package refuses another actor (`follow_actor_unsupported`)
and can still follow the player. `order_bound` means the slot took the order.
`already_following` means the NPC was already following that actor. A load or disconnect drops a report that has not been sent.

## Combat: attack, brawl, surrender

`CombatActions` (`src/features/dialogue/CombatActions.*`). Offered only while this connection's health
answer has `server.capabilities.combat_actions` as JSON true, on a direct typed or spoken line that also
carries `dialogue_actions: 1` and `action_receipts: 1` from the same generation, to a managed NPC that is
not a child. The game decides what is on offer:

- `attack: 1` with `combat_targets`: the player and nearby actors from `FollowActor::sceneRows()` (1024
  units, no children, not the NPC), then `FollowActor::hostileRows()`: adults hostile to the NPC or to the
  player, past 1024 and within `CombatActions::HOSTILE_RANGE` (4096) units, nearest first, while the list
  stays at 32 rows. All are exact `{rid, name, player, distance}` rows. The server accepts a combat row up to
  `CombatAction::HOSTILE_RANGE` (4096); follow_actor and move_to rows stay at 1024.
- `brawl: 1` while the player is in range and neither side is in combat.
- `surrender: 1` while the NPC is in combat.

A `dialogue.action` names one action with `result.<action>` exactly `{target_rid}`. Only a receipt-marked
message is used. It must match the captured chain, connection, load, owner, character id and an offered
action; attack's target must be one captured row, and brawl and surrender must name the player. A second
action while one is pending is refused with `busy`.

The game thread rechecks the actors, then asks `ConfirmationView::openAction` (Confirm/Cancel). No dialog
means `failed / confirmation_unavailable` and nothing happens. Cancel is `cancelled / player_declined`; a
dialog that lost the screen is `cancelled / dismissed`; 60 seconds without an answer is `expired`.
`DialogueActions::noteDirectLine` (a new line, a reply cancel or push-to-talk) hard-cancels a question or a
confirmed action that has not started with that reason. No cancel creates a reply. A load or disconnect
discards the report.

Confirm runs one `CHIM_Helpers` function, which reports once through `CHIM_Functions.notifyCombatAction`:

| Action | Helper | Applied when | Restored afterwards |
|---|---|---|---|
| attack | `CombatAttack` | the NPC is in combat 1 s after `StartCombat` (`combat_started`) | nothing |
| brawl | `CombatBrawl` | vanilla `DGIntimidateQuest` (0x47AE6) is running within 10 s of `DialogueFavorGeneric.Brawl` (`brawl_started`) | nothing; the vanilla quest equips fists and cleans up at stage 200 |
| surrender | `CombatSurrender` | the NPC is out of combat after `StopCombat` (`surrendered`) | Aggression |

A brawl is Skyrim's own: `CombatBrawl` calls `FavorDialogueScript.Brawl` on `DialogueFavorGeneric` (0x5A6DC),
which sends the FavorBrawlEvent story event that starts `DGIntimidateQuest`, as in Dwemer-Dynamics/CHIM-Legacy PR 172.
The quest keeps it unarmed and without bounty, turns it into a real fight when the player uses a weapon or magic
(stage 150), and ends it when either side bleeds out (stage 15: the NPC, 180: the player). The helper then logs
`brawl_player_won`, `brawl_npc_won`, `brawl_escalated`, `brawl_ended` or `brawl_timeout` (10 minutes) after the
receipt. When the story manager refuses the event (its conditions rule out the NPC) or the quest is already
running, the outcome is `unknown / not_observed`. A surrender holds the NPC out of combat for 60 seconds and
restores Aggression inside the same Papyrus call. Other outcomes are `unknown / not_observed`.

Before an attack or brawl helper runs, `CombatActions` ends the conversation hold on that NPC
(`ConversationManners::releaseHoldOn`), whose `KeepOffsetFromActor` on the player would otherwise keep it standing.

## Vampire feed

`VampireFeed` (`src/features/dialogue/VampireFeed.*`). Offered only while this connection's health
answer has `server.capabilities.vampire_feed` as JSON true, on a direct typed or spoken line that also
carries `dialogue_actions: 1` and `action_receipts: 1` from the same generation, to a managed NPC that:

- was reported as a vampire by its last `npc.add` (`is_vampire: true`; the game checks the `Vampire` keyword on the actor or its race, or `VampireFaction`, and sends the flag on every registration). The server stores the flag and offers the action only when it is set, so the client does not decide it. Not a Vampire Lord (its voice form);
- is not dead, a child, mounted, in combat, bleeding out, in a kill move or sitting/sleeping.

There is no wait between feeds: a vampire that just fed is offered the action again on its next line.

The game then sends `vampire_feed: 1` with `vampire_feed_targets`: at most 16 rows of exactly
`{rid, name, state, distance}` from `FollowActor::sceneRows()` (1024 units). A victim is an adult
`ActorTypeNPC` that is not the player, not dead, not a vampire, and is either bleeding out
(`state: "bleeding_out"`) or asleep (`state: "sleeping"`). No victim means no flag.

A `dialogue.action` names `vampire_feed` with `result.vampire_feed` exactly `{target_rid}`. Only a
receipt-marked message is used; it must match the captured chain, connection, load, owner, character id
and one captured row. A second feed while one is pending is refused with `busy`. There is no player
confirmation.

The game thread rechecks both actors and picks the paired idle:

| Victim | Idle |
|---|---|
| bleeding out | `IdleVampireStandingFeedFront_Loose` (Dawnguard.esm `0x00E6A8`) |
| asleep in a bed | `VampireFeedingBedLeft_Loose` / `BedRight_Loose` (Skyrim.esm `0x2361F` / `0x23621`) |
| asleep in a bedroll (`FurnitureBedRoll`) | `VampireFeedingBedRollLeft_Loose` / `BedRollRight_Loose` (`0x23622` / `0x23623`) |

The side comes from where the feeder stands relative to the bed's heading. `CHIM_Helpers.VampireFeed`
sheathes, walks to the victim, plays the idle with `PlayIdleWithTarget`, waits for `bIsSynced` (3 s to
start, 20 s at most), restores the feeder's Health and reports once through
`CHIM_Functions.notifyVampireFeed`:

| Helper reason | Receipt |
|---|---|
| `fed` | `applied / fed` |
| `actors_unavailable`, `interrupted` | `refused / actors_unavailable` |
| `out_of_reach` (more than 256 units after walking) | `failed / out_of_reach` |
| `engine_refused` (the engine would not start the idle) | `failed / engine_refused` |
| anything else, never synced | `unknown / not_observed` |

The victim survives and is otherwise unchanged; the engine adds no bounty because the feeder is not the
player. On `fed`, `ActionEvents::onVampireFeed` sends an `npc.action` context event (`vampire_feed`,
"X kneels over Y and drinks their blood.") so witnesses can react in later turns. A load or disconnect
discards the report. Not tested in game.

## Console commands

No NPC action runs a console command, Cheat Mode included: Cheat Mode stays inside the roleplay and acts only
through the actions the line already offers. Console commands, for things outside the roleplay, run only for the
in-game assistant (`AssistantDialogue`, `ConsoleCommand`; see the server's `managers/AssistantManager/README.md`).
The plugin no longer sends `cheat_console`, so no server publishes `run_console_command` for it, and the plugin has
no handler for that action.

## Move to

```json
{ "action": "move_to", "move_to": { "target_rid": "0001A695" } }
```

Offered with `move_to: 1` and `move_to_targets` on a direct line while this connection's health has
`server.capabilities.move_to: true`. The targets come from the same nearby scan as `follow_actor`
(loaded actors within 1024 units of the listener), without the player: walking to the player is
Come closer. Each row is exactly `{rid, name, player, distance}` with `player: false`.

`move_to` has exactly `target_rid`, and it must be one row the line exposed. The walk is Come
closer's walk with that actor as the target: the same listener gate, the same shared
`ActorApproach` slot (Inspect, Give Gold, Give Item and Take Held Item use it too), the same
`CHIM_Helpers.ComeCloser` helper and the same distances. `applied` / `arrived` requires a fresh
read within 512 units of the target. A target that is no longer the same loaded, living actor, or
is beyond 1024 units when the walk starts, is `refused` / `target_unavailable`. Other reasons are
Come closer's: `out_of_reach`, `interrupted`, `actors_unavailable`, `movement_held`,
`actor_not_eligible`, `binding_mismatch`, `helper_unavailable`, and `cancelled` / `superseded` or
`replaced`. On arrival the NPC gets a CHIM Wait order where it stopped, as Come closer does. Come closer's seated-NPC Follow route goes to the player, so move_to does not use it: a seated NPC uses the Papyrus walk.

A new line, Reply cancelled and push-to-talk end the walk through `ComeCloser::noteDirectLine`, which
releases the offset it owns and reports `cancelled` / `superseded`. Nothing follows it: no observe
and no new reply. Not verified in game.

## Set pace

```json
{ "action": "set_pace", "set_pace": { "pace": "run" } }
```

Offered with `set_pace: 1` and `set_pace_options` only while the listener holds an applied CHIM
Follow or Follow Actor order with nothing pending on its slot. The options are the paces other than
the current one, from `walk`, `jog`, `run` and `default` (the package as generated). An active
follower on its own follower package holds no CHIM order, so it is never offered.

`set_pace` has exactly `pace`, one of the offered options. On the game thread `FollowPace` checks
the line, the connection and the load again, then `CompanionOrders::setFollowPace` changes the
preferred speed (`kPreferredSpeed` and `maxSpeed`) of that order slot's own Follow and Follow Actor
packages only. Each slot has its own copies, so no other NPC and no shared or vanilla package is
touched, and no alias or alias flag is changed (actor alias FNAM `0x00040002` stays as it is).
`OrderQuest::resetPace` restores the generated flags and speed on every release, on a new order
and on a world change, so a pace never outlives its order. The record check at data load requires
those flags to be generated as zero, which is what makes the reset exact.

Receipts: `applied` / `pace_set`; `refused` / `unchanged`, `no_follow_order` (the order ended or
changed), `actors_unavailable`, `binding_mismatch`, `records_missing`; `cancelled` / `superseded`
when a newer line, a cancel or a lost connection came first. `noteDirectLine` drops the offer on
every new line and on Reply cancelled or push-to-talk. Not verified in game.

## Travel to

```json
"travel_to": 1,
"travel_to_destinations": [{"rid": "0001A26F", "name": "Riverwood", "distance": 9120}]
```

Sent while health has `server.capabilities.travel_to: true`. `TravelDestinations` lists at most 25
locations whose world map marker the player has discovered (it can be fast travelled to) and whose
marker is on the same map as the listener, nearest first, leaving out one within 4096 units. A walled
city counts as its parent worldspace. Indoors the distances count from where the listener comes out,
through the fewest doors, or from its location's marker when no way out is found
(`travel_to_declined reason=no_way_out` when neither is known). `rid` is the location's runtime FormID.

No `dialogue.action` follows. The server keeps the places its location catalog knows, lets the model
choose one of them, and drives the NPC there through Background Life with
`bgl.drive.for_dialogue`, as Return home does (see bgl-drive.md). The NPC needs no Background Life
setting. The trip replaces what the NPC was doing: a companion order (sit, wait, sleep, follow), a
schedule task, or following the player, which a follower resumes after arriving. The server claims
the drive only after the reply's closing line has played, so a cancelled reply never starts it.
The outcome is the drive's history row on the server, not an action receipt. Not verified in game.

## Action receipts

A direct typed or spoken line (`input_mode` `standard` or `voice`) carries `"action_receipts": 1`
next to `"dialogue_actions": 1`. A Director instruction carries `"action_receipts": 1` only together
with `"sleep_orders": 1`, for the one eligible listener passed to the companion offer, while both
capabilities are the same live handshake generation. Those Director flags are removed before the
POST if that generation is no longer current. A Rechat continuation carries both integers only for
its pinned responder, and only while that actor can be sent to bed and both capabilities are that
same live generation. Both are removed before the continuation is written if the generation changed
or that parent is no longer the current offer. The continuation does not advertise other companion
verbs. A multi-actor Director roster carries both integers on an actor who already has `companion_orders` and can be sent to bed, while `director_scene_sleep`, `sleep_orders` and `action_receipts` are that same live generation. A connection without `director_scene_sleep` still sends the rest of the scene and omits those two integers. No other request carries `action_receipts`. An older
server that does not know the field is unchanged: it never sends `action_receipt`, so nothing is reported.

A `dialogue.action` payload is reported only when its own top-level `action_receipt` is the JSON
integer `1`. `true`, `"1"` and any other number are ignored. The plugin posts once to
`POST /api/v1/dialogue/action-receipt`:

```json
{"action_message_id": 100, "origin_request_id": "…", "chain_id": "…", "session_id": "…",
 "playthrough_id": "…", "owner_rid": "0001A694", "character_id": 42, "action": "inspect",
 "outcome": "applied", "reason": "observation_captured"}
```

A typed narrator action (`narrator.action`, see [narrator-actions.md](narrator-actions.md)) reports
through the same route with `owner_rid` `00000014` and `character_id` `null`.

`reason` is omitted when there is nothing to add. It is one of the codes below, never a sentence.
The post is not retried. If the HTTP queue is full, or the answer is not a 2xx, the plugin logs
that and stops. `action_receipt_sent` means the post was queued. `action_receipt_answered` means
the HTTP answer was 2xx. Neither line means the NPC arrived, started walking, or spoke.

For `add_bounty` / `bounty_added` and `pay_bounty` / `bounty_paid` only, a 2xx body can also carry
`follow_up`. The plugin continues only when `status` is the string `recorded` and `follow_up` is
the JSON integer `1`. That continuation is the one comment in
[Bounty follow-up](#bounty-follow-up). It is not part of `applied`.

`outcome` is one of `applied`, `refused`, `cancelled`, `expired`, `failed` or
`unknown`. An unobserved sheathe or equip can report `unknown` while its load is current. A
load, a new game or a dropped server link discards any report that has yet to be
written. The server can still show a missing receipt as unknown.

The message's `action` decides which result is reported. Inspect and a companion order in the
same message both still run; only `action` is reported. A sale, `director_no_action`, toast, or an
action this plugin does not settle is not reported, even with the flag. Toast still requests its
idles; it does not post a receipt in this slice. The server settles sales itself. Reply-line orders
(the order on the spoken line, not on `dialogue.action`) are not reported. Those lines still queue
an order only after the line is accepted for playback. A `dialogue.action` order is still queued
when the message is taken, as it was before receipts.

### applied

Reported only for something the plugin actually observed:

| Reason | What was observed | What it does not mean |
| --- | --- | --- |
| `observation_captured` | `sendActionObservation` read the target and stored the text, a look-around scan stored its text, or a check of the answering NPC's own inventory stored its text | The NPC arrived, the walk finished, the idle played, the inventory changed, or the follow-up comment was sent or spoken. The comment is still the existing `dialogue/observe` request, and that request can still fail after this report. |
| `scene_described` | The vision endpoint returned text for the frozen listener and the client queued one bound observation | The server admitted the observation or the NPC line was spoken. |
| `order_bound` | The order slot bound the NPC and set the mode (Follow, Wait, Sit, or follow-actor, including a player target using Follow) | The actor's current package has switched, or the NPC has started walking or reached a seat. The same limit as `companion_order_applied` in the log. |
| `already_following`, `already_sitting` | The slot was already in that mode, so nothing was changed | A new package was installed. |
| `own_follower_package` | An active follower's own follow package was resumed, after any CHIM order on that NPC was released | CHIM installed a package, or the NPC is walking. |
| `recruit_follower` | Make Follower verified the actor in the stock Follower alias, teammate flag, current follower faction and count after the stock call | The NPC has started walking. |
| `released` | An explicit Release finished with `OrderQuest::release()` returning DONE, either on that update or when the cleanup it left pending later finished cleanly | The NPC's ordinary AI has resumed, or a later reset, combat, scene, or disconnect released it. Those later ends are not a second report. |
| `weapon_sheathed` | SKSE `kEndSheathe` was observed for the actor this action had just asked to sheathe, and the weapon state was sheathed | The equipped stack changed, a package was replaced, or a later draw did not happen. The call does not unequip. |
| `arrived` | After come closer, a fresh distance read put the NPC within 512 of the player, alive and not in combat | That `KeepOffsetFromActor` was called, or that the follow-up Wait order applied. A gap of 250 or less can arrive without issuing movement. |
| `gear_removed` | After the call, the same stack was present and unworn | The NPC will leave it off or every additional piece came off. |
| `gear_equipped` | After `EquipItem` returned, `noteEquipGear` or a later equip event read the requested stack as `IsWorn`, in either equipped hand, or as the current ammo | Prevent removal was observed as a separate flag, another stack changed, the item was added, or an equip event from before that return was this request. |
| `bounty_cleared` | After `SetCrimeGold(0)` and `SetCrimeGoldViolent(0)`, a fresh read of that same faction showed violent gold 0, non-violent gold 0, and a total of 0 | Gold was paid, stolen items were removed, the player was arrested, or any other faction changed. |
| `bounty_added` | After `ModCrimeGold`, a fresh read of that same faction showed the selected pool and the total higher by the amount, and the other pool unchanged | Gold was paid, the player was arrested, another faction changed, a mismatched pool was corrected, or the optional comment was sent or spoken. |
| `bounty_paid` | After `PlayerPayCrimeGold(true, false)`, both pools and the total read 0 and the player's Gold001 count fell by the quoted amount | Stolen items were removed, the player was arrested, a mismatched gold change was corrected, or the optional comment was sent or spoken. |
| `gold_transferred` | After one Gold001 move, the giver's inventory gold fell by the captured amount and the recipient's rose by that same amount | A message box, a walk, or a partial stack that was repaired |
| `task_confirmed` | A `create_task` or `resolve_task` message still belonged to the active direct line, connection and load, and its notice was shown | Anything in the game changed. The server writes the task from this receipt. |
| `item_transferred` | After one plain-item move, the giver's stack fell by the captured amount and the recipient's rose by that same amount, with lists, flags and owner unchanged | A walk, a gold move, a second move, or a partial stack that was repaired |
| `jailed` | After `SendPlayerToJail(true, true)`, the player moved into the cell of the captured faction's exact jail marker | Inventory was confiscated, the bounty was cleared, or a queued jail flag by itself. |
| `resisted` | After `SetPlayerEnemy(true)` and `StartCombat`, the faction's player-enemy flag is set and that guard's combat target is the player, and at least one of those was new | A Papyrus dispatch, hostility without that combat pair, or combat that was already running. |
| `menu_opened` | After the one-shot claim, the requested `GiftMenu`, `BarterMenu` or NPC-mode `ContainerMenu` was open on the game thread for the captured handle and FormID | The player moved an item, a later close, or a menu that was already open before the claim. |
| `menu_opened` | After the training claim, `Training Menu` was open on the game thread and `GetRuntimeData().trainer` resolved to the captured FormID and handle | A skill change, a fee, or a menu that was already open before the claim. |

A release that is still pending is not `applied` yet. A Sit order's later seat retry or stand-up is not another report.

### refused

The action did not change the game. Codes: `actors_unavailable` (the inspect actors were not usable before the helper started, a follow-up named another NPC, the look-around or inventory NPC was not the managed agent, loaded, alive and out of combat, the sheathe actor was not that managed loaded actor, the come-closer actor was not that managed loaded actor, or the forgive guard or player was not usable, or the add-bounty guard or player was not usable, or the pay-bounty guard, player or Gold001 form was not usable), `binding_mismatch` (the order did not match the open offer, an inspect message had no inspect object, `inspect_surroundings`, `check_inventory`, `end_conversation`, `sheathe_weapon` or `come_closer` was not the JSON boolean `true`, `forgive_crime` was not exactly `faction_rid` and `faction_plugin`, `add_bounty` was not exactly the five transported fields with a matching crime row, `pay_bounty` was not exactly `faction_rid`, `faction_plugin` and `amount` for the captured total with the bound last reply as `closing_message_id`, or the sheathe, come-closer, forgive, add-bounty, or pay-bounty actor or faction was not the captured offer), `movement_held` (Inspect or Come Closer already holds that actor's offset), `sit_unsupported`, `no_matching_offer`, `no_order` (Release while that NPC held no order), `cleanup_pending`, `actor_unavailable`, `actor_not_eligible` (a sheathe actor was loaded but was not a drawn, awake, conscious active follower, or a sheathe was already waiting on its event, or a come-closer actor was loaded but asleep, dead or in combat, or the forgive guard's live faction or positive total was no longer the captured one, or the add-bounty guard's live faction, known total, or pool sum was no longer the captured one, or the pay-bounty guard's live faction, positive debt, or Gold001 count was no longer the captured quote), `no_free_order_slot`, `in_other_order_slot`. Add bounty can also return `bounty_overflow` (the selected pool or the sum of both pools would not fit in a signed 32-bit value, so no gold was added). Equip Gear can also return `ambiguous_stack`, `item_absent`, `item_unequippable`, `quest_item`, `item_unverified`, or `already_equipped`. Give item uses `binding_mismatch` when `give_item_to` is not exactly `recipient_rid`, `base_rid` and `amount` for one exposed row, and `item_absent` when that base or its plain stack is no longer safe. It does not add a confirmation. NPC tasks use `binding_mismatch` for a wrong `create_task` or `resolve_task` shape. Open inventory and accept gift can also return `out_of_reach` (straight distance above 1000; 1000 remains allowed), `throttled` (the shared 2.5 second stamp was not moved), `pending` (a menu watch is already unconfirmed), and `menu_busy` (an item menu, the console or a load is open). `open_inventory` or `accept_gift` not being the JSON boolean `true` is `binding_mismatch`. Training uses `actors_unavailable` when the managed trainer is not usable, `binding_mismatch` when `training` is not the JSON boolean `true` or the result carries any other field, and `pending` or `menu_busy` from the shared menu open. It does not use `out_of_reach` or `throttled`.

### cancelled

The action was dropped before it was applied. Codes: `cancelled`, `stale` (the cancellation fence moved), `new_line`, `player_cancel`, `push_to_talk`, `player_reset`, `replaced` (a newer inspect, a look-around, or a check of that NPC's own inventory took the pending one), `superseded` (the direct line, its capability generation, a reconnect, or a player cancel moved on before forgive, add bounty, pay bounty, sheathe, open inventory, accept gift or training changed the game, before an NPC task notice was shown, or before a direct inspect, look-around or inventory read started). A direct inspect already walking when a new direct line, a player cancel or push-to-talk arrives is dropped (`DialogueActions::noteDirectLine`): its walk is released, it posts no follow-up observation, and its unsent receipt is `cancelled` with `superseded`, `player_cancel` or `push_to_talk`. Director scene inspects are not affected. `cancelled` is also the pay-bounty result when `SpeakerManager`'s stop generation changed after the offer, which is `stopAll()` or a microphone hold. A disconnect or a load uses the drop above instead of `cancelled`.

### expired

`lifetime`: the inspect was still pending when its 90 seconds ran out. `transition_timeout`: a change of order was still waiting for the old release after 5 seconds, so the new order was not bound. `menu_not_observed`: open inventory, accept gift or training did not witness its menu within 15 seconds.

### failed

The action was attempted and did not reach the observed state above. Codes: `helper_unavailable` (the inspect helper could not be queued, the equip helper could not be queued, the look-around or inventory task interface was missing, or the forgive clear, the add-bounty call, or the pay-bounty call could not be queued onto the game thread), `actors_unavailable` (the helper itself saw the NPC dead, missing, or in combat before the walk), `out_of_reach` (after the helper's bounded walk the distance was still above 512; this is that distance check, not a pathing result), `interrupted` (the NPC died or entered combat during the helper), `not_observed` (the helper ended the inspect without a stored observation), `scan_unavailable` (the look-around NPC was usable but the cell or process list was not), `apply_failed`, `recruit_failed`, `release_refused`.

After the forgive setters, `unknown` / `not_observed` means the faction was still readable and the fresh gold was not all zero. `unknown` / `unobservable` means that faction could not be read again. That attempt is not repeated.

After `ModCrimeGold`, `unknown` / `not_observed` means the faction was still readable and the violent and non-violent deltas were not the requested amount and zero. `unknown` / `unobservable` means that faction could not be read again. That attempt is not repeated and no compensating write is made.

After `PlayerPayCrimeGold`, `unknown` / `not_observed` means the faction or the player's gold was still readable and the pools were not both zero or the gold delta was not the quoted amount. `unknown` / `unobservable` means that faction or gold count could not be read again. That attempt is not repeated and no compensating payment is made.

After one item `RemoveItem`, `unknown` / `not_observed` means both stacks were still readable and the plain deltas were not the requested amount. `unknown` / `unobservable` means an actor or a stack could not be read again. That attempt is not repeated and nothing is moved back.

After `SendPlayerToJail`, `unknown` / `jail_queued` means `goToJailQueued` was set and jail entry was not witnessed. `unknown` / `not_observed` means the faction was still readable and the player was not newly in that jail cell. `unknown` / `unobservable` means the jail cell or faction could not be read again. After resist, `unknown` / `not_observed` means hostility and combat with that guard were not both witnessed as a new result. Neither attempt is repeated, and inventory removal is not reported.

`out_of_reach` is the usual result when a Background Life package keeps the NPC from finishing the helper's walk. The drive is not released to make the walk succeed. `movement_held` means the other of Inspect and Come Closer already owns that actor's offset, so this action did not take it and did not clear it.

See [Director Mode](director-mode.md) for direct companion instructions.

## Papyrus plugin actions

A direct line can also carry `plugin_actions` when health has `dialogue_plugin_actions` as JSON
`true`. The resolved message uses the fixed action name `plugin_action` and an object
`result.plugin_action` of exactly `{id, rev, target_rid, value}`. The receipt uses the existing
`POST /api/v1/dialogue/action-receipt` body. A handler report of success is `unknown` /
`plugin_succeeded`, not `applied`. The registration, the event and the sample are described in
[Papyrus plugin actions](plugin-actions.md#dialogue-plugin-actions).
