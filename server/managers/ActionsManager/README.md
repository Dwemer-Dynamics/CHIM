# ActionsManager

The dialogue prompt lists the actions offered for one line as `{name, description}`. Most rows
come from `ActionRegistry` through `TurnActionSet`, each only when the game offered that action for
the line. The model writes one name in the reply's `action` field, and `ActionResolver` then picks
the complete action (see [Two-step actions](#two-step-actions)).

- `ActionsManager::actionsFor()` returns only the book controls, which are handled by
  `BookManager\CompanionReading` on the server: `read_book` on every line, and `resume_reading` and
  `stop_reading` only while this NPC has a paused reading (the dialogue route adds them back then).
- Companion orders (`follow_player`, `wait_here`, `end_order`, `take_seat` when the game
  offers it, and `go_to_sleep` when the game negotiates it) are not part of
  `actionsFor()`: `ContextManager` appends `CompanionOrders::actions()` only when the game
  offered them for the line, so other `ActionsManagerInterface` implementations are unchanged.
  The game carries them out. They are described below.
- Confirmed trading (`offer_sale`) follows the same rule: `ContextManager` appends
  `ConfirmedTrading::actions()` only when the game offered a sale for the line. The game asks
  the player to confirm and moves the item and gold. It is described at the end.
- [Perform song](../Bard/README.md) (`perform_song`) uses the resolved bard and the native role offer.
  The server queues the performance as a spatial audio segment after the spoken introduction.
  A separate dialogue action message is unnecessary. Automatic performances are opt-in.
- Narrator actions (`narrator_spawn_item`, `narrator_give_gold`, `narrator_teleport`,
  `narrator_teleport_npc`, `narrator_spawn_npc`) are never on a
  dialogue turn. They belong to private narrator replies; see [Narrator actions](#narrator-actions).

## Action definitions (F39)

Every built-in action family is declared once, in `ActionDefinitions` (one `ActionDefinition` each, in
prompt order). A definition never offers an action by itself: the game still gates each action per line,
and a row is listed only when the game's flag is bound to this exact line and still there after the
request filter. A definition holds:

- `family`, `label`, `owner`: the owner class keeps the words (`actions()` gives the prompt rows) and the logic.
- `scopes`: `npc`, `director` (`rechat`, `follower` and `narrator` are reserved).
- `requestFlag` and `binding`: `line` (integer 1 on the original direct line), `line_or_follow_up` (also a
  fenced bounty follow-up line), or `custom` (the dialogue route binds it by hand).
- `candidates`: request fields frozen and removed with the flag.
- `gate` and `optIn`: the key in the turn's offer map; opt-in families are appended only by their own gate.
- `resolution` and `direct`: the argument schema the resolver fills.
- `receipt` and `receiptField`: `flag`, `companion_order`, or a callable on `ActionReceiptShapes`
  or the owner class that takes the published fields and the wire name.
- `confirmation`, `cooldown`, `metadata`, `capability`: shown in the catalog and `/health`.

Each built-in row's `summary` is one clause of at most `ActionDefinitions::SUMMARY_MAX` (80) characters, because the
chat model reads it on every line that offers the action. `assertValid()` refuses a longer one.

Generated from it: `ActionRegistry` declarations and rows (`ActionRegistry::rows()` and
`TurnActionSet::offeredRows()` take an offer map; the positional `builtinRows()` signatures remain as
wrappers), the opt-in rows, `ActionReceipt::actions()` and `covers()`, the `line` and
`line_or_follow_up` bindings in `api/index.php` and their re-check in `request.php`, the catalog's
definition facts, and `/health` capabilities for actions added later.

The receipt action list is code, not a database CHECK: `core_action_receipt` keeps only a name-format
CHECK, and the receipt route refuses any action not in
`ActionDefinitions::receiptActions()`.

To add an action: write its class and add one definition. A `line` binding is then bound and re-checked for
you (`$lineActionOrigins[<name>]` in `request.php`); a `custom` one is bound by hand. Pass its gate through
`buildPromptMessages(actionGates: [...])` into `DialogueContextRequest::$actionGates`, and build its published
fields in `dialogueActionFields`. No receipt migration and no new positional parameter are needed.

## Companion orders

The player asks the NPC they speak to directly to follow them, to wait where it stands, or
to end CHIM's order. The game (CHIM) owns the whole order; the server only lets the model
pick one verb for that exact line.

### Request

### Multiple companions on one player line

The health flag GROUP_ORDERS enables an optional group_orders roster with dialogue actions and
receipts. The client captures two to five actors, their registrations and supported orders on the game
thread. An explicit group replaces the active follower list. A speaker can answer without taking an order.
The API keeps the original roster away from request filters and drops it if the direct line changes.

The roster goes only on a line nobody was picked for. A line to an NPC the player aims at with the crosshair,
chose in the Scene drawer or addressed by name (routing reason `crosshair` or `chosen`) is for that NPC alone:
the client sends no `group_orders` (it logs `group_orders_skipped reason=targeted`), the server makes no
`group_plan` call, and an order in it is that NPC's own, through the single-companion offer. To give a group
order, the player speaks without aiming at anyone. This also keeps the extra decision call (about 2 s on a
chat model) off every line said to one NPC.

For an action-capable player turn with a roster, one decision request classifies the line and
checks the explicit action and target for each companion against the player's words. The server
offers only eligible choices and checks coverage, confidence and follow targets. An uncertain
group plan asks for clarification. There is no second model check of the proposed orders.
The roster says where it came from: `selected: true` for a group the player chose in the chat,
`false` for the active followers nearby when no group is selected. With `false` and a listener the
player picked (routing reason `crosshair` or `chosen`, from a client that still sends the roster on such
a line), the plan's state names that companion (`addressed`), and an order that names no companion and
uses no group word ("come here", "follow me") stays that companion's own: the scope is `normal`. A
listener the client chose only because it was nearest (reason `nearest`, or no reason) was not
addressed. With `selected: true`, or `false` and reason `nearest`, the state says
`"spoken_to": "all companions"` and the scope and per-companion questions say that an unnamed order
("let's go", "follow me", "wait here") is for everyone. Without that hint the decision model read
"let's go" said to the air as one person's line (`normal` 0.99). A client that sends no `selected`, or
no reason, gets neither hint. A line that contains a word of a companion's name ("Nodie" for "Nodie
Softstep", leaving out a bracketed title) never gets the everyone hint either: with it, the model let a
named order reach the companions not named.
When the group decision cannot be had on a line aimed at nobody (`selected: true`, or routing reason
`nearest`): decisions off, no decision connector, a failed or empty answer, or one after the time limit,
`GroupOrders::plan` reports it as failed. The line then loses the listener's own Follow, Wait, Sit,
Sleep and Release offer, and the reply asks the player to clarify the companions and their orders
without acting or claiming success. Otherwise "let's go" to the air would move only the nearest
follower. A scope of `normal` is an answer, not a failure, and an aimed line keeps its offer.
A sleeping companion hears only what is said to it: the client leaves a sleeping (or falling asleep)
member out of the roster unless it is the line's listener, so "come here" to an awake companion never
wakes another.
The plan request is saved in `core_llm_request_log` (purpose
`decision` on the decision model, `decision.dialogue.group_plan` on the chat connector); the willingness request, which carries profiles and memories, is not.
The plan and the willingness request always ask the decision model first, even with `llm.action_fallback_always` on:
that switch is for choosing an action, and the chat connector only retries a group decision the decision model could not give.
Group replies wait for the whole answer. One willingness request covers all eligible companions.
The decision model sees their profiles, feelings toward the player and recalled memories together, keyed
by question. It judges each order separately. Only accepted orders proceed. Ties, low confidence
and missing decisions do not authorize actions. The speaker receives outcomes without private reasons.
The configured chat fallback can retry a failed decision request once for the whole group within the
same five-second budget. When Single Model Mode shares the dialogue model, planning and
willingness draw from one five-second budget. Private recall and decision payloads stay out of the logs.
Ordinary replies keep the single-action resolver.

The first reply segment carries the marked action messages with separate IDs. Publication claims each
hold under the dialogue lock. The client accepts the batch once after playback admission and checks
each member again on a player update. Recent terminal receipts feed that character's existing action
outcomes context. Rechat cannot repeat the group instruction.

### Single companion

A typed or spoken `dialogue.request` from the player carries `"companion_orders": 1` only
while that NPC could take an order now. `api/index.php` reads the flag from the original body,
binds it to the line with `CompanionOrders::origin()` (the direct player line with its exact
`dialogue.text`, its `chain_id`, session, game times, `routing.listener_rid`, and that NPC in
`actors.present` of the `location.cell_rid`), and removes it before any plugin sees the
request. The binding is kept in a server variable, never in the request body.
`dialogue/request.php` keeps the binding only while the same fields, text included, are
unchanged after the `dialogue.request.received` filter; a plugin that rewrites the line
removes the offer. The result never echoes the text. The flag in any other form, on Rechat or narrator requests,
a companion comment or a Soulgaze observation is ignored.

The actions are listed only when, in addition, the reply is the NPC's own answer to that line:
no Rechat follow-up, no observation or book reading, a resolved listener whose runtime ID equals
the bound `owner_rid` and whose character ID is known, and MiniMe did not rule out actions.

### Reply

The model writes `follow_player`, `wait_here` or `end_order`. It never names an actor or a
place. The first line of the reply, and only that one, then carries:

```json
"result": {
  "kind": "npc_reply",
  "companion_order": {
    "verb": "follow",
    "chain_id": "the line's chain_id",
    "owner_rid": "the bound listener rid",
    "character_id": 42
  }
}
```

`verb` is `follow`, `wait` or `release`. A `dialogue.reply.parsed` plugin may drop the
order by changing the action, but an order it adds or changes is not sent. The reply text is
spoken as usual; the order does not replace it.

Follow waits 60 in-game seconds after a published follow, and Wait waits 300 after a
published wait, each for that playthrough and character. Those are the donor FollowPlayer
and WaitHere cooldowns. WaitHere is HerikaServer `015c076e` `data/core_action_seed.sql`
line 71, `cooldown_seconds` 300, the same number as
`herikaActionCatalogGetBuiltinCooldownSeconds()`. Neither hold blocks the other. Release
and Sit do not wait. The choice is left off the list while its own hold is running.
One read covers both offered holds. Publication claims that order's row under the
playthrough dialogue lock. The payload shape stays the existing `companion_order` verb
bound to the line, NPC and character. In single-step mode, including
the direct line that opens Rechat, a late loss removes only `companion_order` and the
speech still goes out. Director sends its usual no-action result. In two-step mode the
reserved `dialogue.action` is not sent. A cancelled line, a failed publication, a
direction-only line and a result with no order do not start the hold. A receipt does not
start it either. A save or load drops later issues. Active-playthrough and cancellation
checks are unchanged.

The game checks every field against its own record of the line, takes the order at most once,
and checks the NPC again before it acts. See the CHIM repository,
`docs/design/companion-orders.md`, for the game side.

### Sit (take_seat)

A game that can also carry out a Sit order sends `"seat_orders": 1` next to `"companion_orders": 1`.
`api/index.php` keeps it only next to a bound companion order offer and removes it before any
plugin sees the request. The line's actions then also list `take_seat` ("Sit down on a free seat
near the player"), and the model writing it gives the verb `sit` in the same `companion_order`
field (single mode) or `dialogue.action` message (two-step). `end_order` also covers standing up.

When the server and client negotiate `seat_outcomes` on that same line, single-step Sit also uses
one receipt-bearing `dialogue.action` and omits the spoken-line order. The game reports whether
the NPC sat on the exact selected seat. Waiting in place remains a fallback without a seating success.

The model never names a seat. Any target, item, amount or other argument it writes next to
`take_seat` is ignored and the action still runs; one a plugin adds is refused. The game picks
the free one nearest to the player, walks the NPC there, tries other seats when the NPC gets stuck or the seat is taken, then sits on the ground or
waits. The NPC stands up after a few real minutes, when the player leaves or on another order, and
follows again if it was following. See the CHIM repository, `docs/design/companion-orders.md`.

Without the flag `take_seat` is neither listed nor turned into a verb, so an older game never
receives `sit`.

### Sleep (go_to_sleep)

A game that can send the NPC to a bed sends `"sleep_orders": 1` on that same direct line, next to
`"companion_orders": 1`, `"dialogue_actions": 1` and `"action_receipts": 1`. `api/index.php` keeps
the flag only when all four are the integer 1 and name the same actor, line and load, then removes
it before any plugin sees the request. The line then also lists `go_to_sleep` ("Take a nap in a
nearby bed"). The model names that action and no bed. The server publishes verb `sleep` in one
receipt-marked `dialogue.action`, in single-step and in two-step mode, and does not also put the
order on the spoken line. Core `go_to_sleep` metadata can turn that listing off, or replace the
summary and description the model sees on both passes. The action name stays `go_to_sleep`. No
stored row keeps it enabled. A failed read, or an enabled flag the declaration rejects, leaves
only this action unlisted. The same row is read again before the receipt is published.

Donor `GoToSleep` is offered to NPCs and followers, not the narrator, with no cooldown. It is
excluded while the actor is dead, unconscious, sleeping, in combat or attacking. Those checks stay
with the game. This path does not list the action for instruction, cheatmode, welcome, group speech
An older client never sends the flag, so it never sees
`go_to_sleep` and never receives `sleep`. Arguments the model writes next to `go_to_sleep` are
ignored, as for `take_seat`. A forged value, a stale binding, arguments a plugin adds, or a
reply that does not exactly match the model's `go_to_sleep` publishes nothing. Wait, Sit, Follow
and Release stay on their existing gates.

An admitted `dialogue.rechat` can list `go_to_sleep` when it sends integer
`sleep_orders: 1` and `action_receipts: 1`, and its responder's profile allows
Rechat actions. The same continuation may independently offer Toast. The
resolver picks at most one offered action. The resulting receipt-marked
`dialogue.action` carries the admitted `result.rechat_parent_request_id`.
Profile permission and sleep policy are checked again before publication.
The root's follow-up budget is independent.

A single-actor `POST /api/v1/dialogue/director` lists `go_to_sleep` only when that same request
sends integer `sleep_orders: 1` and integer `action_receipts: 1`. Any other value for either flag
refuses the request. Omitting either flag leaves Follow, Wait, Release and Sit on their existing
gates and does not list sleep. The instruction uses the current request, playthrough and listener
checks, and those checks run again before publication. The model names `go_to_sleep` and no bed,
actor, place or fee. Core metadata can remove that row or replace its summary and description, and
the same row is read again inside the publication lock. A disabled or unreadable policy publishes
`director_no_action` and no receipt. A listener that no longer matches the admitted actor publishes
nothing. A published sleep is exactly one `dialogue.action` with `action_receipt: 1` and
`result.companion_order.verb` `sleep`, bound to that instruction's chain, actor and character.
Follow, Wait, Release and Sit stay unmarked. This slice does not offer sleep for a multi-actor scene.

### Compatibility

Client and server must be updated together for orders to work:

- New server, older client: no request carries the flag, so the actions are never listed.
- New client, older server: the flag is stored with the request and ignored; no reply carries
  an order.

Not verified with a live model or in game.

## Confirmed trading

The player asks the NPC they speak to directly to sell them something it carries. The NPC
answers in its own words and may offer exactly one unit of one item for a price. The game
(CHIM) shows the player a Yes/Cancel box and moves the item and the gold only after Yes. The
player selling to an NPC is not supported yet.

### Request

A typed or spoken `dialogue.request` carries `"confirmed_trading": 1` only while that NPC could
trade now. That flag lists `offer_sale` when the turn uses single-step resolution. Two-step
resolution uses `"confirmed_trading_two_step": 1`. `api/index.php` binds each flag on its own
with `ConfirmedTrading::origin()` (the same fields as `CompanionOrders::origin()`, text included)
from the original body and removes it before any plugin sees the request;
`dialogue/request.php` keeps each binding only while those fields are unchanged after the
`dialogue.request.received` filter. Either action is listed only on the same terms as the orders
(the NPC's own answer to that line, a resolved listener equal to the bound `owner_rid` with a
known character ID, no Rechat, observation, book reading or journal reply, and MiniMe did not
rule out actions) and only when the line carries the NPC's `listener_inventory`.

`"confirmed_trading"` alone does not list a sale in two-step mode. A newer line, a
`dialogue.cancel`, or a failed reply cancels the reserved action message before publication.

The dialogue reply has no item or price field. A reply that names `offer_sale` goes to
`ActionResolver`, which builds one option per sellable item at the price the player's line states
and maps the chosen option to `trade_item`, the exact inventory name of the item, and `trade_gold`,
its price. A `trade_item` or `trade_gold` the dialogue model writes is discarded.

### Reply

The resolved reply carries `action: "offer_sale"`, `trade_item` and `trade_gold`. `ConfirmedTrading::offerFor()`
accepts the offer only when:

- `trade_gold` is a whole number written as `^[1-9][0-9]{0,5}$` and at most 100000 (no sign,
  leading zero, decimals or spaces);
- the line's `listener_inventory` belongs to the bound NPC and is complete (`truncated: false`);
- `trade_item` equals the name of exactly one inventory entry, that entry is not equipped and
  has at least one unit.

The first line of the reply, and only that one, then carries:

```json
"result": {
  "kind": "npc_reply",
  "trade_offer": {
    "chain_id": "the line's chain_id",
    "owner_rid": "the bound listener rid",
    "character_id": 42,
    "item_name": "Red Apple",
    "count": 1,
    "price": 3
  }
}
```

`count` is always 1 and `price` is a JSON integer. The model never names an actor, a form or a
count. When `action` is `offer_sale` the reply is not streamed line by line, so the first line
leaves with the item and price known; other replies stream as before. A `dialogue.reply.parsed`
plugin may drop the offer, but if it changes `action`, `trade_item` or `trade_gold` the
offer is not sent. An offer that fails any check is dropped and the reply is spoken as usual.

The game checks every field against its own record of the line, takes the offer at most once,
finds the item in the NPC's inventory again and asks the player before anything moves. See the
CHIM repository, `docs/design/confirmed-trading.md`, for the game side.

### Compatibility

- New server, older client: no request carries `confirmed_trading_two_step`, so a two-step sale
  is never listed. `confirmed_trading` still offers a sale only in single-step mode, on the reply.
- New client, older server: the server ignores the new flag. Sales the server already supports use its existing reply or action payload.

Not verified with a live model or in game.

## Action metadata

Authors can override declared fields of an action without changing its owner, its stable ID or the protocol name the model writes. Every built-in, including `run_console_command` and `take_held_item`, declares enabled, label, summary, description, `return_message` and `category`, plus `confirmation` where Ask first applies; see [Customizing actions](#customizing-actions-context-rules-and-plugin-content-actions). The text below describes the self-managed declarations (`ActionMetadata::SELF_MANAGED`), which also carry their own typed values. They include core `offer_sale`, core `wait_here` and core `go_to_sleep`. Use Edit metadata in the Action Catalog details. Dialogue reads the effective enablement, prompt text, and price cap for single-step and two-step sales. It reads Wait's enablement, summary and description the same way, on a dialogue turn and for Director, and reads that row again before sending the wait verb. It reads Go To Sleep's enablement, summary and description on a negotiated direct line, for the single-step prompt and for both two-step calls, and reads that row again before publishing the sleep receipt. Director lists `go_to_sleep` only when that instruction sends integer `sleep_orders` and `action_receipts`, and reads that row again before publishing its receipt. The display label is catalog text. When the metadata table can be read, each declared action's catalog entry gains a `metadata` object. Its effective label is shown in the catalog and does not change what the model writes. A price cap of zero disables the sale. `wait_here` and `go_to_sleep` have no price cap. Disabling Wait removes only that action; Follow, Release and Sit stay on their existing gates. Disabling Sleep removes only `go_to_sleep`. The game still applies the verb `wait` or `sleep`.

Overrides are sparse and installation-wide. They are not save data. A missing row is revision `0`, and every field is at its default. A stored value equal to the default is not kept. `false` and `0` are real values: omit a field, or list it in `reset`, to clear it. `null` is not a value.

Local access is required. A write also needs `Content-Type: application/json`, `X-Chim-Request: action-metadata`, and the same-origin headers used by the other editors. Responses are `no-store`. There is no query string. `expected_revision` is a JSON integer, never a string.

| Method | Path | Body | Answer |
| --- | --- | --- | --- |
| GET | `/api/v1/edit/action-metadata` | | `{"actions": [<action>], "unowned": [<unowned>]}` |
| GET | `/api/v1/edit/action-metadata/core/offer_sale` | | `{"action": <action>}` |
| PUT | `/api/v1/edit/action-metadata/core/offer_sale` | `{"expected_revision": 0, "set": {"enabled": false, "max_price": 0}, "reset": ["summary"]}` | `{"action": <action>, "changed": true}` |
| POST | `/api/v1/edit/action-metadata/core/offer_sale/reset` | `{"expected_revision": 1}` | `{"action": <action>, "changed": true}` |
| POST | `/api/v1/edit/action-metadata/batch` | `{"changes": [<field change or action reset>]}` | `{"actions": [<action>], "changed": true}` |

A field change in a batch adds `"owner": "core"` and `"id": "offer_sale"` to the PUT body. An action reset in a batch is `{"owner", "id", "expected_revision", "reset_action": true}`. Each action appears once. The batch is one transaction: a stale revision writes nothing and answers `409` with `error` `stale_revision`, `index` (batch only), `owner`, `id`, `revision`, and `action`. The first write of a missing row must send `expected_revision` `0`. A second writer that also sends `0` gets that `409`. Resetting the last stored field or the action restores defaults and advances the revision. Editors holding an earlier revision must refresh.

`<action>`:

```json
{
  "owner": "core",
  "id": "offer_sale",
  "protocol_name": "offer_sale",
  "revision": 0,
  "immutable": ["id", "protocol_name"],
  "scopes": ["npc"],
  "problems": [],
  "fields": {
    "enabled": {"type": "boolean", "default": true, "supplied": null, "effective": true},
    "label": {"type": "string", "default": "Offer sale", "supplied": null, "effective": "Offer sale", "min_length": 1, "max_length": 80},
    "description": {"type": "string", "default": "<ConfirmedTrading description>", "supplied": null, "effective": "<same>", "min_length": 1, "max_length": 500},
    "summary": {"type": "string", "default": "Sell the player one item you carry, for a price.", "supplied": null, "effective": "<same>", "min_length": 1, "max_length": 240},
    "max_price": {"type": "integer", "default": 100000, "supplied": null, "effective": 100000, "minimum": 0, "maximum": 100000}
  }
}
```

`supplied` is the stored override, or `null` when the field is at its default. `effective` is `supplied` when that is not `null`, otherwise `default`. `problems` entries are `{"code": "incompatible", "field": "<name>", "reason": "..."}` when a stored value is no longer one the declaration accepts. Those values are not copied into `supplied` or `effective`. Unrelated edits preserve them, and only explicit edits or reset remove them. `has_overrides` reflects saved values or problems even after revisions advance. `sale_blocked_by_invalid_override` means a saved enablement or price cap prevents the sale from being offered until repaired.

`unowned` is a stored row whose owner and ID this server does not declare: `{"owner", "id", "revision", "problems": [{"code": "missing_owner", "reason": "No loaded action definition owns this override."}]}`. The stored values are not returned. `offer_sale`, `wait_here` and `go_to_sleep` are editable actions, along with the other declarations this server already exposes. `owner`, `id` and `protocol_name` cannot be written. `scopes` is read-only: `offer_sale` is `["npc"]`, `wait_here` is `["npc", "director"]`, and `go_to_sleep` is `["npc", "director"]`, the scopes those actions already have. `id` and `protocol_name` are the wire name. `enabled` is a JSON boolean. `max_price` is only on `offer_sale`, a JSON integer from 0 through `ConfirmedTrading::MAX_PRICE` (100000). Label, description and summary are text within the lengths above, not blank and not containing control characters. `sale_blocked_by_invalid_override` is only on `offer_sale`. `GET /api/v1/edit/action-metadata/core/wait_here` and `GET /api/v1/edit/action-metadata/core/go_to_sleep` return the same shape without `max_price` or that flag. Enabled defaults to true for both. A confirmed empty store keeps that default. A failed read or a stored enabled value the declaration rejects leaves that one action unlisted. An undeclared stored field does not change the offered action name. A batch may name these actions once each; a stale revision on any one writes nothing.

## Offer policies and cooldowns

Every built-in action can carry a sparse offer policy in `core_action_custom.policy`
(see Storage below), beside its metadata overrides and under the same row
revision. A built-in with no saved policy uses the rules it ships with in `core_action.policy` (none today). `ActionEligibility` owns the fields and their checks:

- `allow_npcs` / `deny_npcs`: NPC names, matched whole and without case. A deny entry wins.
- `allow_knowledge_tags` / `deny_knowledge_tags`: tags matched against the NPC's stored Oghma knowledge tags.
- `role_check` and `role_names`: guard (`add_bounty`, `pay_bounty`, `arrest_player`,
  `forgive_crime`), innkeeper (`rent_room`) and trainer (`training`) only. The server checks the
  stored name and actor class, or the extra names. Carriage and ferry rides already check their
  driver roster, so they have no role check here.
- `cooldown_seconds`: actions with an in-game hold only (`come_closer`, `toast`,
  `follow_player`, `wait_here`, `follow_actor`, `use_soulgaze`, `return_back_home`,
  `open_inventory`), from 0 (no hold) to 86400 in-game seconds. The ledgers (`core_come_closer_issued`, BGL history) are
  unchanged; only the window each hold check and claim compares against is read from here.
  `travel_to` has no hold of its own: it waits on the same Background Life drive history as
  `return_back_home`, so that action's saved cooldown governs both. `accept_gift` shares the hold
  of `open_inventory` the same way. Defaults come from each
  F39 definition's `cooldownFor()`; the owner classes still enforce them.

The restrictions are a second gate: the dialogue route applies `ActionEligibility::filterRows()`
after the last gate has added its row (registry rows, rides, travel/move/pace, take held item),
so a row is removed only when the game's flag already offered it. Every registered F39 family,
opt-in ones included, can carry a policy. The removed ids and reasons go into the offer capture as `withheld`, with the line's
`gamets`. Rechat rows (sleep, toast, song) take the same policies and context rules. Director scenes and group orders apply
the NPC, faction and role lists and the enabled switch, but not the context rules or generic cooldowns. A policy read that
fails is logged and the defaults apply. The catalog edits policies through
`/api/v1/edit/action-policy` (`ActionPolicyEditor`), and Offer Preview uses the NPC's newest
capture by default to say why each action was or was not offered.

## Customizing actions, context rules and plugin content actions

Every action can be edited in Configuration > Actions. The values are installation configuration, stored sparse in
`core_action_custom` (text and switches in `overrides`, rules in `policy`), never in saves.

**Storage.** The release schema keeps actions in two tables, read together through one view:
- `core_action`: one row per built-in with its shipped defaults (enabled, label, summary, description, return message,
  category, confirmation, cooldown, default rules in `policy`, typed caps such as `max_price` or `cost_gold` in
  `settings`) and a `defaults_hash`. It is the source of truth for shipped defaults: `ActionMetadata::definition()` takes
  each built-in's default from here (`ActionBase::defaults()`, read once per process) and falls back to the code only
  before the table is read. Only `ActionBase::sync()` writes it, from `ActionMetadata::shippedDefinition()`, and only rows
  whose hash changed. It runs in `ServerStatus::runPendingMigrations()` and when the worker
  supervisor starts, never on a request. User edits never write it. Executors and resolvers stay in code.
- `core_action_custom`: every user and mod row, keyed `(owner, action_id)`, with `revision` for optimistic concurrency.
  A built-in edit is a sparse row under owner `core` (absent field = shipped default). A plugin opt-in or plugin
  `content.actions` edit, settings included, is a sparse row under the plugin id.
- `core_action_combined`: `core_action` full-joined with `core_action_custom`. Every read (offers, metadata and
  eligibility, return messages, the catalog, Offer Preview, Director and group orders) goes through it; writes go to
  `core_action_custom` only.
- **Nothing is deleted from the catalog.** Reset to default clears an action's overrides and policy, back to
  `core_action` or the plugin's file. A content action leaves when its plugin is disabled or uninstalled.

**Text and switches.** `ActionMetadata::definition()` declares, for every built-in: `enabled`, `label`, `summary`,
`description`, `return_message` (empty = standard wording), `category` (one of `ActionMetadata::CATEGORIES`) and, only where
`ActionMetadata::confirmable()` holds, `confirmation` (`none` or `ask`). Confirmable means the action has no confirmation of
its own (`ActionDefinition::CONFIRM_NONE`), is not self-managed, and reports a receipt. The self-managed actions keep their
own override path and computed suffixes (fees, fares, targets). For every other built-in, `ActionMetadata::applyToRows()`
drops a disabled row (withheld reason `disabled`) and puts an edited summary or description in place of the owner's text.
When the offered text starts with the default text, the list the server adds for the line (targets, choices) is kept after
the edited text. `enabled = false` applies
on dialogue, Rechat, Director scenes (single and multi-actor) and group orders.

**Ask first.** When `confirmation` is `ask`, the direct-line `dialogue.action` that carries `action_receipt` gets
`result.confirm = {"label"}` (`DialogueActions::askFirst()`). The game holds the action until its reply is accepted for
playback, as a two-step sale does, then asks Confirm or Cancel in the CHIM confirmation view, or in the game's message box
when that view cannot own the screen. A menu or another open question delays the question. Confirm runs the action only
while its receipt, load and direct line are still current (otherwise `stale`). Cancel, a newer line, a reply that was not
played or no answer within 60 seconds reports the receipt `cancelled` or `expired`, and nothing runs. An action with an
in-game hold (`ActionEligibility::cooldownOwner()`) claims it when the message is published, before the question. The first
recorded `cancelled` or `expired` receipt of an asked message deletes that claim (`ComeCloserIssuedDAO::release()`: the row
of that NPC, hold and line gamets), so a cancelled question does not use up the cooldown. A later claim keeps its own row.

**Return messages.** `NpcActionOutcomes` attaches each receipt's effective `return_message`. `PromptManager::actionOutcomes()`
writes an applied action with that template instead of "x: happened". The tokens are `{{npc}}`, `{{player}}`, `{{target}}`,
`{{item}}`, `{{amount}}` and `{{result}}`; a token with no value is left empty. A built-in receipt has no arguments.

**Context rules.** `ActionEligibility::CONTEXT_FIELDS` extend the policy: `available_to` (npc, follower), `require_state` and
`forbid_state` (`in_combat`, `weapon_drawn`, `sitting`, `sleeping`, `sneaking`), `location_type`, `allow_locations` and
`deny_locations` (text found in the location name), `hours_from` and `hours_to` (from `BglNeeds::hour(gamets)`, wrapping
past midnight), `rechat` (`hide` or `only`; built-ins only, because content actions are not offered on Rechat turns) and
`require_actor_state` and `forbid_actor_state` (up to 8 keys `<plugin id>.<name>` a plugin set on the NPC with
`CHIM_API.SetActorState`), `require_game_faction` and `forbid_game_faction` (up to 16 `<game file>:<form id>` factions from the
answering NPC's `scene_observation` speaker row) and `require_player_state` and `forbid_player_state` (`in_combat`,
`weapon_drawn`, `sneaking` from `scene_observation.player`, or plugin keys on the player).
- **Replaces.** A content action's `replaces` lists built-ins it stands in for. After the rules, request.php asks
  `ContentActions::replacements()` which offered built-ins an offered content action replaces (its `replace_builtins`
  switch on) and withholds them with reason `replaced`. The catalog shows `replaced_by` on the built-in.
- `ActionEligibility::turnContext()` reads them from the resolved listener's `scene_observation` speaker state, the turn
  location (`interior`, `name`), `actors.companions` and `gamets`, and the listener's live plugin state keys from
  `ActorStates::keysOf()`.
- A state the game did not report fails a require rule and passes a forbid rule. An unknown location, location type or
  hour fails the rule that needs it.
- Rules only remove rows. They are checked in `request.php` after every gate has added its row, on dialogue and Rechat
  lines.
- **Scene moods (`scene_moods`).** The one rule that adds instead of removing, under Configuration > Actions > Offered
  ("Always Offer When The Scene Mood Is", several moods, none by default). Accepted by plugin content actions and by the
  built-ins a Rechat continuation can carry out (`SceneMoodActions::BUILTINS`: `toast`, `go_to_sleep`, `perform_song`,
  and the `RechatActions::FLAGS` actions).
  On a `dialogue.rechat`, `SceneMoodActions::currentMood()` reads the mood the scene classifier stored
  (`SceneClassifier::storedGenre()`: same place as the player now, not expired, scene classifier switch on). When it is
  one of the action's moods, the action is offered even though the responder's profile has
  `dialogue.rechat.allow_actions` off, a content action joins without `on_rechat`, and a `rechat: hide` rule does not
  hide it. No stored mood, an expired one, `none` or a failed read pins nothing. The game's own Rechat flags
  (`toast`, `sleep_orders`, `action_receipts`), `bard.autonomous`, the other rules and the cooldowns still apply, and
  publication rechecks the pin for the mood it was offered for (`SceneMoodActions::stillPinned()`).
- The withheld entry keeps the rule's own words (`detail`), and Offer Preview shows them.
- **Direct-line actions on Rechat (`RechatActions`).** A `dialogue.rechat` continuation can also carry `end_conversation`,
  `take_seat`, `equip_gear`, `remove_gear`, `consume`, `give_item_to` and `pick_up_item`. Each needs its own integer flag
  and `action_receipts: 1`; any other value refuses the continuation. `api/index.php` keeps those flags and the frozen
  lists (`listener_inventory`, `give_item_recipients`, `give_item_stacks`, `pick_up_item_targets`) on the private body,
  and `acceptRechat` freezes them for the admitted responder only (`RechatActions::freeze()`: an inventory whose
  `owner_rid` is not the responder lists nothing). The actions are offered only while Rechat actions are allowed or the
  action is pinned to the scene mood, and each list goes through the action's own gate, rows and resolver choices.
  Publication rechecks the flag, the chain, the responder, the permission or pin and the actor binding, and adds
  `result.rechat_parent_request_id`. `take_seat` publishes only a `sit` order.

**Cooldown for every action.** A built-in with an in-game hold keeps it. Every other built-in that reports a receipt, and
every plugin content action, takes `cooldown_seconds` in real seconds:
- a built-in counts from that NPC's last `applied` receipt in this playthrough. `take_held_item` is one: on a line
  that holds `action_receipts` its message is marked (`TakeHeldItemAction::coversReceipt`), and the game reports
  `applied` / `item_transferred` once the item is in the NPC's inventory, so its saved cooldown and Ask first apply;
- a content action counts from its last `core_plugin_request` push in this playthrough that `succeeded` or `failed`, so
  a question the player cancelled starts no cooldown.

<a id="follow-up-turn"></a>
**Follow-up turn.** `ActionFollowUp` adds two fields to every built-in that reports a receipt, except those with a
follow-up of their own (`inspect`, `inspect_surroundings`, `check_inventory`, `use_soulgaze`, `add_bounty`, `pay_bounty`),
the terminal ones (`end_conversation`, `arrest_player`), `attack`, `brawl`, `vampire_feed` and the narrator actions:
- `follow_up` (boolean, default off): the UI's **Follow-Up Turn**;
- `follow_up_instruction` (text up to 1000 characters, empty = `ActionFollowUp::DEFAULT_INSTRUCTION`): the direction the
  NPC gets. Tokens: `{{npc}}`, `{{player}}`, `{{action}}` (the label, the item and the game's reason, such as
  "Take held item: Leg of Goat Roast (item transferred)"), `{{item}}` and `{{result}}` (the reason). The item is the one
  the reply line noted with that action message in its history (`ContextEvent::replyActionItem()`): the reply's
  `action_item`, the carried name for `consume`, and the held item the game captured for `take_held_item`.

Both are stored like the other fields (`settings` in `core_action`, sparse overrides in `core_action_custom`). When
`ActionReceipt::record()` stores the first `applied` receipt of such an action, outside the playthrough lock, and
`ActionFollowUp::grants()` holds (switch on, action enabled, a known character, and the action was published for the
NPC's answer to the player's own typed or spoken line to that same NPC), it starts one full turn with
`GameBridge::startTurn()` under plugin id `chim-core`, source `follow_up`, no `as_player` and `rechat` false. The game
asks for that turn once the floor is free and sends it as a player-shaped line, with the NPC's inventory read again and
every action offer it sends on a typed line, so the ordinary pipeline offers the actions and the model may pick one
more (eat the food it was just given, equip the weapon). An action chosen on that turn is a `chim-core` plugin turn, so
its receipt grants nothing: at most one follow-up per player line. Chat models tend to speak of the result in the past
("Good meat.") and leave the action empty, so the turn's direction always ends with `ActionFollowUp::ACTION_RULE`: the
action is what the NPC's body does with this line, an immediate past still needs it named, and the action just finished
is not repeated. When the reply still names none, the agreed-mode question over every offered action (below), or
with no action connector the agreed-order check (`ActionResolver::agreedOrder()` with its `followUp` argument), does not
ask about the player's line, which is only the turn's marker: it reads the NPC's own line
(`npc_line`) against the direction (`just_done`), and an immediate past counts. The chat fallback copies the order's
words from the NPC's line in the same way. The floors are unchanged (0.75 for a carried consumable). The receipt answer is unchanged. A failed start
(no game connected) is logged and changes nothing else. Not verified with a live model or in game.

**Plugin content actions.** A plugin ships data-only actions in a JSON file named by `content.actions` in its
`plugin.json`; a plugin with only content needs no `entry`. `ContentActionFile` checks the file whole when the manifest
is read, and the registry keeps it (`PluginRegistry::contentActions()`), so the actions follow the plugin's state and
version. The format is documented for modders in `client/docs/plugins/actions.md`.
- **Owners.** Owner = plugin id; wire names are `<plugin id with "-" as "_">_<id>`. A name a built-in uses is refused.
- **Edits.** The user edits text, enabled, Ask, category, cooldown and rules like a built-in; edits stay in
  `core_action_custom` under the plugin id and survive plugin updates. Reset returns to the plugin's values. A content
  action keeps its plugin's rules, and its `available_to` as a rule, until the user saves a non-empty policy. An empty
  policy cannot be told apart from a row that holds only text edits, so saving one goes back to the plugin's rules.
- **Settings.** An action may declare up to 8 `settings` (`integer`, `number`, `boolean`, `string`, `enum`), each an
  editable field on Behaviour with the plugin's label and note. `ActionMetadata` checks them like every other field; a
  stored value the plugin's new version no longer accepts falls back to the default.
- **Offering.** `ContentActions::offeredRows()` joins an ordinary line to a resolved NPC, with `arguments` for `target`
  and `item`, before the rules are checked.
- **Summary length.** A content action's summary may still be up to 240 characters (`ActionMetadata::SUMMARY_MAX`), but
  it is written on every line that offers the action. Keep it to one clause of about 80 characters, as the built-ins do.
- **Running.** When the NPC chooses one, `ContentActions::run()` calls `GameBridge::runAction()` with
  `confirmation: ask` when it asks first. The game calls `<script>.OnChimAction` with akTarget set to the
  loaded actor near the player named by `target` (or None) and `args_json` holding `target`, `item` and the effective `settings`; a call over the game's 4 KiB `args_json` limit is not
  sent. The script answers with `CompleteRequest`.
- **Results.** `NpcActionOutcomes` reads the finished push rows of content action owners
  (`PluginGameDAO::recentActionResults`) into the next prompt, with the action's label, result text and return message.

Routes: `/api/v1/edit/action-metadata/{owner}/{id}` and `/api/v1/edit/action-policy/{owner}/{id}` take a core or plugin
owner.

## Donor action migration preview

Preview a donor custom-action CSV or an exported JSON record from `core_action_custom` in a local shell. Add the original metadata reads when you want the corrected plan, and the saved batch response when you want the rollback.

```text
php bin/action-migration-preview.php csv <file.csv>
php bin/action-migration-preview.php records <file.json>
php bin/action-migration-preview.php csv <file.csv> <snapshots.json>
php bin/action-migration-preview.php records <file.json> <snapshots.json>
php bin/action-migration-preview.php csv <file.csv> <snapshots.json> <applied.json>
php bin/action-migration-preview.php records <file.json> <snapshots.json> <applied.json>
```

The donor seed and `core_action_custom` columns checked for this shape are HerikaServer `2bdde7173c133a70153a80a17d415c2767c689d1`: CSV columns follow `handleCustomActionImport`, and JSON columns follow `core_action_custom` in `data/database_default.sql`. Input is limited to 256 KiB and 128 records. The preview reports header and column problems, field sizes, parameter-schema JSON, unknown parameter ids, duplicate codes and action names, dispatch, a script proxy program that is missing or the wrong shape, and `missing_executor` for every donor dispatch. Proxy program text is discarded. Each file-level and per-record problem list holds at most 16 entries (`bounds.max_problems`). A duplicate donor-code `conflict`, `missing_executor`, `missing_editable_mapping`, and `mapping_refused` stay on the record when lower-priority diagnostics exceed that bound. `problems_truncated` is true when any diagnostic was omitted to stay within that bound. Three arguments print the preview JSON. `outcome` `preview` exits 0. `outcome` `refused` exits 1. The command does not write, call the network, or open the database.

The preview reports name collisions and missing editable mappings. Matching a chim wire name does not establish the same behavior in the donor. `OpenInventory` and `offer_sale` remain separate. `FollowPlayer` is not `follow_player`. `wait_here`, `Wait_Here`, and any other spelling are not `WaitHere`.

Explicit `is_activated` maps to `enabled` for `WaitHere`, `GoToSleep`, `TakeGoldFromPlayer`, `RentRoom`, `HireCarriage`, and `HireFerry`. Explicit `metadata.custom_config` is limited to the fields in `managers/ActionsManager/DONOR-ACTION-METADATA.md`. `is_activated` must be present and be one of the accepted donor boolean dialects (`1`, `0`, `true`, `false`, `t`, `f`, `yes`, `no`, `y`, `n`, `on`, `off`, in either case). A blank or omitted cell keeps the donor default and is not written. The value is a JSON boolean in `edit.set.enabled`. Description, return message, action name, availability, cooldown, game function, parameter schema, dispatch, and any script proxy stay out of the edit. `missing_executor` remains on the record because the donor command is not imported. The pinned seed's `parameters_json.required` value `[""]` remains `unknown_id` and is not written. An `invalid_schema` problem, a script proxy program, a dispatch other than `plugin_command`, a duplicate or other conflict produces `mapping_refused` and no proposal. A deprecated campfire import reports `deprecated_import` and produces no proposal. The pinned seed explicitly enables Wait Here, so applying that value can re-enable a locally disabled action.

`proposals` lists each edit the preview can write. `edit` has `owner`, `id`, `set`, and `reset`. It has no revision yet. For a proposal that only changes `enabled`, `reversal.saved_supplied_null` resets `enabled`. `reversal.saved_supplied_false` sets `enabled` back to false when the declaration default is true. `true` is then not a stored enabled value, because it equals the declaration default and the metadata store drops it.

Four and five arguments read the donor file again and print `DonorActionMigrationPreview::plan()`. Snapshots, the explicit-default review, rollback from the saved batch response, and the single-row Wait Here helpers are one workflow in `managers/ActionsManager/DONOR-ACTION-METADATA.md`. Post that plan's `batch` string to the existing batch route. The command does not write, call the network, or open the database.

An unreadable donor, snapshot, or response file, a file larger than 256 KiB, JSON that does not decode as an array, or any refusal from `plan()` writes the reason to stderr, writes no plan, and exits 1. A wrong command, including `apply`, exits 2.

There is no `apply` command on `bin/action-migration-preview.php`.

This CSV is the pinned `OpenInventory` seed row. Its parameter text and description are checked and then left out of the preview:

```csv
code_name,action_name,description,return_message,available_to_npc,available_to_followers,available_to_narrator,is_activated,parameters_json,metadata,game_function,import_version,script_proxy_program
OpenInventory,Trade_Items,Initiates trading or exchange items with #PLAYER_NAME#.,Initiates trading or exchange items with #PLAYER_NAME#.,TRUE,TRUE,FALSE,TRUE,"{""type"":""object"",""required"":[],""properties"":{""target"":{""type"":""string"",""description"":""Keep it blank""}}}","{""source"":""functions.php"",""status"":""active"",""builtin"":true,""dispatch"":""plugin_command""}",TRUE,0,
```

The same row as JSON is `tests/ActionsManager/Fixtures/donor-open-inventory.json`. For that input the record's `proposal` is null, `dispatch` is `plugin_command`, and the problems include `missing_executor` and `missing_editable_mapping`. `proposals` is empty. A campfire import name is `deprecated_import` and is not turned into a metadata change.

This CSV is the `WaitHere` row from `data/core_action_seed.sql` at that same donor commit. Its description, cooldown, and parameter text are checked and left out of the preview. `is_activated` is the only mapped cell:

```csv
code_name,action_name,description,return_message,available_to_npc,available_to_followers,available_to_narrator,is_activated,parameters_json,metadata,game_function,import_version,script_proxy_program
WaitHere,Wait_Here,"#HERIKA_NAME# waits and loiters at the current location.","#HERIKA_NAME# waits and stands at the place.",TRUE,TRUE,FALSE,TRUE,"{""type"":""object"",""required"":[""""],""properties"":{""target"":{""type"":""string"",""description"":""""}}}","{""source"":""functions.php"",""status"":""active"",""builtin"":true,""dispatch"":""plugin_command"",""cooldown_seconds"":300}",TRUE,0,
```

The same row as JSON is `tests/ActionsManager/Fixtures/donor-wait-here.json`. The record's proposal sets core `wait_here` `enabled` to true. The problems still include `missing_executor` and `unknown_id`.

Not verified against a live donor database, a model, or a game.

## Grouped selectors

The closed decision choice can show a donor selector and mode when two or more of that group's leaves are already checked for the line. The table is HerikaServer `2bdde7173c133a70153a80a17d415c2767c689d1` `lib/core/action_groups.php`. `ActionGroups` holds the rows. `ActionRegistry::donorActionGroups()` returns them. Single-step dialogue, two-step dialogue, Rechat sleep and a single-actor Director order all enter through `ActionResolver::resolve()`. One call is still the whole choice. The opaque keys, the 8 second limit, the context bound, cancellation and the confidence floor are unchanged.

The model-facing line is `Selector; mode <mode>;` plus the leaf summary and the arguments that line already proved. Inventory adds `no item filter`: the native read ignores a search string, so the choice does not grow an item-filtered inventory option. The selected key returns the checked leaf and its fields. The published action is `inspect`, `take_seat`, `follow_player`, `open_inventory` and the other existing wire names. It is never `Observe`, `Rest`, `Follow`, `Exchange` or another group name. Receipts, prices, recipients, targets and policies stay on those leaves.

A group appears only for leaves present in the checked answers. Catalog rows that this line did not offer stay hidden. A leaf whose sibling modes are absent keeps the choice line it already had, including a book control and a server plugin action, which are not members of these groups. `offer_sale` is not an Exchange mode. Exchange `trade` is `open_inventory` and `receive_gift` is `accept_gift`. Rest `sit` is `take_seat` and `sleep` is `go_to_sleep`, each with the eligibility and receipt it already has. Follow `follow_actor` keeps the exact frozen target, `follow_player` stays the player order, and `approach_player` is `come_closer`. Give `item` keeps the exact stack and clamped amount, and `gold` keeps the exact recipient and amount. Handle Crime `add_bounty` keeps one option per typed crime, including a custom amount the player stated. `arrest`, `forgive` and `collect_bounty_payment` stay `arrest_player`, `forgive_crime` and `pay_bounty`.

These donor modes have no leaf here and are not offered:

| Selector | Mode | Donor code |
| --- | --- | --- |
| Travel | destination | `TravelTo` |
| Start_Combat | lethal | `Attack` |
| Start_Combat | brawl | `Brawl` |
| Set_Pace | faster | `IncreaseWalkSpeed` |
| Set_Pace | slower | `DecreaseWalkSpeed` |

Travel `home` is the existing `return_back_home` leaf. It stays ungrouped until a destination leaf exists. Return home's own request gate is unchanged.

Multi-actor Director continues to use individual action names in the scene schema, stored plans and decision approval. Scene admission and receipts still bind to the exact speaker and action.

## Two-step actions

Whenever the game sends `"dialogue_actions": 1` on the direct player line, the action is chosen
in two calls. This is the only resolution path: the old per-NPC `dialogue.action_resolution`
setting is retired, and a stored `single` or `two_step` value is kept and ignored. The single-call
path, where the reply writes the action name and its arguments, remains only for a game that does
not send that flag. Like
single-call lines, these lines also get the task reminders, the requested diary entry and the
Background Life drive, all after every plugin hook and never in the resolver's request.

The second call runs for the reply to the player's own line also when that line opened a
conversation (`rechat_mode`, so other NPCs may answer after it): the player still spoke to this
NPC. A companion that joins in puts almost every player line in that mode, and before
2026-11-28 those lines were left out, so a two-step NPC never followed or sat while a companion
was near although its reply said yes. A Rechat continuation (`dialogue.rechat`, an NPC's
follow-up turn) is not the player's words and resolves no action this way
(`DialogueActions::resolverRuns()`).

**All offered actions (agreed mode).** When a two-step reply names no action and an action connector is set (the
decision model, or the chat connector alone or with `llm.action_fallback_always`), the line goes through
`ActionResolver::resolve()` in agreed mode instead (`agreed: ''`): every action offered to the reply model is an option, complete with its target or item as
the ordinary second call builds them (equip a carried piece, give an item, inspect someone...), not only the orders
below. The question asks for the action the player's line asks for and the reply agrees to, or that the reply says the NPC
does now on its own (purpose `dialogue.agreed_order`). Each kind keeps its floor: sit 0.65, follow, wait, sleep, release
and an entrance 0.9, toast 0.7, and every other action, carried items included, 0.75 (an item's weight is summed over that
action's items, as "Let's drink" splits it). A failed or unsure answer sends nothing and shows no notice, and nothing is
noted as unfulfilled. The chat connector (chat only, `llm.action_fallback_always`, or after the decision model failed) gets
the same actions in its ordinary action prompt, with an agreed system prompt (`AGREED_CHAT_PROMPT`, on a follow-up
`FOLLOW_UP_CHAT_PROMPT`): it writes `request` first, the words of the line that ask for or say the action, and an
answer whose request quotes no two words in a row of the player's line or the reply (on a follow-up, the NPC's line; one
word for a one-word request) is none and is logged. The rest of the request is not checked: phi-4 joined words of both
lines ("pick up a piece", log 16492) and wrapped the quote in an explanation ("Drascua will 'take a piece' of food, which
can be interpreted as...", log 16497), and stricter checks dropped right answers.

Arguments an action does not use are ignored rather than refused (`ActionResolver::fieldsFor()`, 2026-12-26): an item
and an amount on attack, brawl, surrender and vampire feed (log 16677 sent an arrow and "amount": 1 with an attack), an amount
on consume, equip, remove gear, follow an actor, cast a known spell and the bare actions (check inventory, toast, pay
bounty...), and a target on consume, equip and remove gear. Chat models write `"amount": 1` for "drink one" (log 16619
dropped a right Alto Wine that way). Consume also takes the exact name of one offered item that no other shares. A
target or an item on a bare action still publishes nothing, as it may mean another action. The question runs
before the lines are sent, as for a named action: its answer feeds the same checks and fields. The first line is voiced
ahead meanwhile, and on the shared model the lines go out first and the action follows in its reserved message. On a follow-up turn after an action the same question reads the
NPC's own line against what it just did (`agreed` = the turn's direction, context `just_done` and `npc_line`).

With no action connector the older, narrower check runs: when a two-step reply names no action but orders, toast or
consume were offered, `ActionResolver::agreedOrder()`
asks one short question: which order (sit, follow, wait, sleep, a way in or out, toast, or eating or
drinking one carried item) the player's line asks for and the reply agrees to in words, such as "I'll sit",
"Aye, to the Naked Dragon!" or "I'll have the mead". Each carried food, drink or potion whose name no other
offered form shares is one option (`ConsumeAction::agreedOrders()`, at most 8), and the chosen one is sent with
its base id as `action_item`, checked like a named consume. This uses the dedicated model or Small background.
The explicit two-step Actions backup only applies to named actions here.
A clear answer is sent like a named action: sit at 0.65, follow, wait, sleep and an entrance at 0.9, toast at
0.7 and a carried item at 0.75. The toast and consume floors were set on 87 logged drink and toast lines
(2026-12-24): no line that asked for neither reached them. "Let's drink" splits the weight between the
carried drinks, so their sum is compared with the consume floor and the likeliest one is drunk, also when the
decision model's own floor rejected the split choice. No answer within 2.5 seconds or an unsure answer sends nothing.

The game offers no toast to a seated NPC (`rechat_toast_not_offered reason=seated`). When the listener's scene
observation says `posture: sitting`, consume is offered and it carries a drink, a toast it agrees to or is ordered
becomes drinking one carried drink: the rescue offers one "toast or drink" option (`ConsumeAction::TOAST_ORDER`),
and a resolved or directed `toast` becomes consume. The drink is the one the line or reply names, else the first
whose last word it says ("the mead"), else the first carried drink (`ConsumeAction::toastDrink()`). Food and
potions are never a toast, and without a drink nothing happens.

When several offered items fit a request, the decision model is told to choose the likeliest one (`ITEM_RULE`,
`REFERENCE_RULE`). A choice the model splits between items of one action and one target, under the decision floor,
still takes the likeliest item when the items together weigh at least 0.6 and more than none
(`ActionResolver::likeliestItem()`). Between people a split or weak choice is still none.

A Cheat Mode line (`dialogue.compliance: obey`) is an order. Its decision questions say so: the player typed a
direction this NPC carries out now, so the action it names is chosen even when the reply does not mention it. When
the reply names no action, the direction itself is the intent ("toast", "consume wine"). A direction that is exactly
the name of an offered action or of a grouped mode, ignoring case, punctuation, underscores and spaces ("toast",
"trade", "accept gift", "receive gift"), is that action without a question when it has one option; an action that
needs an item or a target still asks for it among its own options only. Any other direction asks the full question,
which may still answer none.

In Single Model Mode, an ordinary two-step reply can finish speaking before a named action is
resolved on the shared model. The action has its own cancellable queue entry. Turns where
the choice can change the words or end a conversation keep their original ordering.

1. **The dialogue call** shows one line per action (`summary`, or the first sentence of
   `description`) and asks for `action` as a short free-text intent (`"Follow Varek"`, `"Inspect
   the dead bandit"`), or an empty string. Its schema has no target, item or price fields. The
   book controls are the exception: the reply still writes `read_book`, `resume_reading` or
   `stop_reading` and `action_item` exactly, as in single mode. The lines stream as usual.
   With `dialogue.actions.family_lines` on (off by default), `DialogueActions::familyRows()` folds
   the offered rows of each family (schedule, task, reading, order, move, look, give, exchange,
   crime) into one line such as `order: Follow the player, wait here or sit down.`; a family with
   one offered member keeps its own line, and the reading line still names each control. Only
   this list changes: the decision options below still name each leaf ID. A reply that writes
   the family name `schedule` reads as an empty schedule intent, so its `action_item` prefix
   still names the operation. The family name `reading` is not accepted.
2. When the intent is empty or only talk (`Talk`, `none`...), nothing else happens. Otherwise
   `ActionResolver` asks one decision choice (`TypedChoice::forDecisionConnector` on the global
   `llm.decisions_connector_id`). The options are complete actions built from the line: bare
   orders, one captured actor or form, an attested destination, and a price or count only when
   the line states one amount of gold or the action already has a game price. The player's own
   number always wins. When the player names none, the NPC's own number in its reply is used for
   a sale, `take_gold_from_player` (the game asks the player before gold moves) and
   `give_gold_to` (the NPC's own gold), never for a custom bounty. Other numbers in the line are
   allowed when a word follows them, as in "2 apples for 10 gold"; "100 or 200 gold" stays
   ambiguous and gives no amount. A spelled-out number counts the same as digits: "five gold" is
   5 and "a hundred and fifty septims" is 150, so "five or ten gold" is ambiguous too. When two
   or more checked modes of one donor group are in that list, those options name the selector
   and the mode; the key still returns the leaf. The model
   picks an opaque key or `none`. It does not write a target, item or amount. Options whose lines
   would be identical, such as two bodies or two guards with the same name, get a label each:
   `nearest`, `2nd nearest` and so on when every one of them targets an actor of `actors.present`
   or `actors.nearby` with a distinct distance, otherwise `choice 1`, `choice 2` in list order.
   An intent that is exactly `take_seat` or `go_to_sleep` and is offered leaves only that action and
   `none`, in both lanes: the NPC already chose it, so it cannot become `follow_player` because the
   player also said "come here".
   Before that check, `ActionOptionPruning` trims the large expansions (people for `inspect`,
   `follow_actor`, `give_gold_to` and attack; recipients x stacks for `give_item_to`; items for
   `equip_gear` and `consume`; frozen labels such as `move_to`). It keeps every option whose name
   shares a word with the player's line, the NPC's reply, the spoken intent or the named item
   (ignoring case, "the", plurals and possessives), always keeps the player as a target, and keeps a
   floor when nothing is named: the nearest people, the first items or labels. Loose floors (4
   people, 3 recipients x 4 stacks, 4 items, 4 labels) are used when the list then fits 32 options,
   else tight ones (2 each); still over 32 keeps the full list for the family question below. Names
   in recent dialogue or voice name hints only add options, and a voice line always keeps the floor.
   Bare options, sales, bounties, reminders, spells, rides and plugin content actions are never
   pruned. The knobs are constants in `ActionOptionPruning`; `llm.action_option_pruning` (on by
   default, Connectors > Decisions, advanced) turns it off.
   When the options still do not fit one choice (more than 32, or over the 12 000-byte budget), the
   resolver narrows them instead of giving up. An intent that is exactly an offered action name
   keeps that action. Otherwise, with two or more actions left, one short decision choice
   (`dialogue.action_family`) picks the kind of action, and its `none` is the final answer. One
   action that still has too many options keeps those sharing a name word with the player's line,
   the NPC's reply or the named item, best match first; with no such word, actor options are kept
   nearest first and item options are not guessed. A list that still does not fit uses the full action prompt on the
   explicit Actions backup or Small background. Without either, no action is taken. Family selection, the final choice and any backup
   share one 8-second deadline. When the dedicated model is missing or fails, Small background
   answers the same closed question. A configured Actions backup overrides Small
   for this step. A tie, cancellation or unclear answer sends no action.
3. `ActionResolver::fieldsFor()` checks that option against the line (an inspect target must be
   a listed actor; a sale needs an item and a price) and maps it to the reply fields of single
   mode (`trade_item`, `trade_gold`, `action_target`, `action_item`). The `dialogue.reply.parsed`
   filter and `ActionProvider::chosen()` then run as before, and a plugin still cannot add or
   change an order, a sale or an inspection. A versioned plugin action lists only the `target` and
   `item` arguments its declaration can check; those become `action_target` and `action_item`. `amount`
   stays the sale price. A sale is among the offered actions only when the
   original line carried `confirmed_trading_two_step`.
4. The resolved order, sale or inspection leaves after the lines in its own `dialogue.action`
   queue message, with the same checks as in single mode (`CompanionOrders::verbFor()`,
   `ConfirmedTrading::offerFor()`). The second call stops when a newer line has superseded the
   request; a cancel or a failed reply cancels the reserved action message with the unfinished
   lines, so a sale is not published after the reply was dropped:

```json
{
  "type": "dialogue.action",
  "origin_request_id": "…", "chain_id": "the line's chain_id", "session_id": "…", "gamets": 1, "gametm": 2,
  "result": {
    "kind": "npc_action", "action": "inspect", "owner_rid": "the NPC's rid", "character_id": 42,
    "inspect": {"target_rid": "FF000123", "target_name": "Wolf"}
  }
}
```

`companion_order` and `trade_offer` have the shapes described above. A failed or cancelled second
call (a newer line supersedes the request) means no action; the NPC has already spoken.

The choice uses the global Decisions connector or Small background.
`llm.action_fallback_connector_id` (Settings, Connectors, Decisions, "Two-step actions chat
fallback") names an optional chat connector. `ActionResolver` does not send it the decision question.
It gets a chat prompt instead: the full definitions of the offered actions (with their offered
forms, recipients and targets), then the line's data as JSON (player line, NPC, reply, intent,
the first call's `action_item` as `intent_item`, nearby actors, inventory with offered base ids,
nearby items, cast choices). It answers one strict `{action, target, item, amount}` object
(`ActionResolutionParser`), which `fieldsFor()` checks like any other answer. A price or gold
amount it writes for a sale, take gold, give gold or a custom bounty must equal the amount the
decision options could have offered (the same rule as above), or the answer is no action. It is asked when
the decision choice reports no connector, a failed call, a timeout or an invalid answer. It is not
asked when decision answers, says `none`, falls under the confidence floor or the turn was cancelled.
`decisions.enabled` and the confidence floor apply to it too. A decision connector is refused there,
and explicit backup requests are saved in `core_llm_request_log`. Automatic Small requests omit payload logs.
`llm.action_fallback_always` ("Use always fallback chat connector", off by default) sends every
choice to the effective backup when available, skipping the dedicated decision model.
An empty Actions backup inherits Small background. Without either, the decision model is asked as usual.
It covers choosing an action only. The group decisions (`group_plan` and `group_willingness`, see "Multiple
companions on one player line") ignore it: the decision model is asked first and the chat connector only when that fails.
A direct single-step line uses that same choice. Its dialogue reply does not keep a model-written
action, target, item or price; book controls still write their own names. It is logged as
`decision.dialogue.action`. A Director order is the same choice, logged as `decision.director.order`,
and does not call the Director chat model.

### Inspect

`inspect` (`InspectAction`) is offered on a direct line in two-step mode, and in single-step mode
when the line has at least one inspect candidate. The NPC walks to one actor of
the line (the player, a managed NPC present, or an actor of `actors.nearby`, such as a body) and
looks at it: a living actor shows what it wears and wields, a dead one everything it carries. The
game walks the NPC there (`CHIM_Helpers.InspectTarget`), reads the target and posts the reading to
`dialogue/observe`:

```json
{"type": "dialogue.request", "dialogue": {"input_mode": "action_result", "observation": "…", …},
 "action_message_id": 123, "routing": {"listener_rid": "the NPC's rid", …}, …}
```

`action_message_id` must name a completed or delivered `dialogue.action` inspect message of the
same session and NPC, at most 120 s old; otherwise the request is refused (400). The observation
may be up to 4 KiB. The NPC then makes one short comment on what it saw, with no action, like a
Soulgaze scene. An action receipt, below, does not replace this observation and does not read it.

### Inspect surroundings

`inspect_surroundings` (`InspectSurroundingsAction`) is separate from targeted `inspect`.
The game offers it with integer `inspect_surroundings: 1` on the original direct line, and
only a server that advertises `server.capabilities.inspect_surroundings` as the JSON literal
`true` is sent that flag. The flag is bound and removed before plugins run, and it is kept
only while that line's origin is unchanged after the request filter. An older game sends no
flag, so the action is never listed. Targeted `inspect` stays as it is.

It is listed on that line in single-step and two-step resolution. Single-step mode writes the
exact name. Two-step mode resolves it from the intent. The model supplies no target, item or
amount. A single-step reply that fills `mode`, `action_target`, `action_item` or `amount` is
spoken as talk and publishes no action. The spoken `dialogue.result` never carries
`inspect_surroundings`. The `dialogue.action` message then has `result.action` `inspect_surroundings` and
`result.inspect_surroundings` `true`, bound to `owner_rid`, `character_id`,
`origin_request_id`, `chain_id` and `session_id`. A line that still holds `action_receipts`
also gets top-level `action_receipt: 1`.

The game looks around from where the NPC stands and posts one `dialogue/observe` request with
`input_mode: "action_result"` and `action_message_id`. That request must match the message's
session, chain, owner and playthrough, be at most 4 KiB, and arrive within 120 s. A second
report of the same message is refused. The NPC comments through the existing observation path.
The instruction is the donor follow-up sentence; the game report is the only evidence. The
comment offers no action and writes nothing beyond that observation reply.

An accepted action receipt is not required before this observation, and it does not order the
two requests. The game may post the receipt and the observation in either order. The receipt
still does not start the comment, replay the look, or write context or memory.

Not verified with a live model or in game.

### Check inventory

`check_inventory` (`CheckInventoryAction`) is separate from targeted `inspect` and from
`inspect_surroundings`. The donor function is `CheckInventory`. `ListInventory` is an alias of
that name and is not a second action. The game offers it with integer `check_inventory: 1` on
the original direct line, and only a server that advertises `server.capabilities.check_inventory`
as the JSON literal `true` is sent that flag. The flag is bound and removed before plugins run,
and it is kept only while that line's origin is unchanged after the request filter. An older game
sends no flag, so the action is never listed.

Native `Commands.cpp` `CheckInventory` reads the answering NPC's inventory fresh (`GetInventory` on
that NPC, lines 2484-2514), writes each count and name, and marks a worn item `(currently equipped)`.
It does not read the optional parameter, so an item name is ignored. This server does not send a
target, item or amount, and it does not transfer, drop, equip or trade.

It is listed on that line in single-step and two-step resolution. Single-step mode writes the
exact name. Two-step mode resolves it from the intent. A single-step reply that fills `mode`,
`action_target`, `action_item` or `amount` is spoken as talk and publishes no action. The spoken
`dialogue.result` never carries `check_inventory`. The `dialogue.action` message then has
`result.action` `check_inventory` and `result.check_inventory` `true`, bound to `owner_rid`,
`character_id`, `origin_request_id`, `chain_id` and `session_id`. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`.

The game posts one `dialogue/observe` request with `input_mode: "action_result"` and
`action_message_id`. That request must match the message's session, chain, owner and playthrough,
arrive within 120 s, and belong to the active load. The legacy observation text is at most 4 KiB.
A second report of the same message is refused. The NPC comments through the existing observation
path. The instruction is the donor follow-up sentence; the game report is the only evidence. The
comment offers no action.

An accepted action receipt is not required before this observation. The receipt does not start the
comment, replay the read, or write context or memory.

A server that advertises `server.capabilities.check_inventory_detail` as the JSON literal `true`
accepts an optional `dialogue.inventory_observation` on that action result only. The object is
`{items:[{name,count,equipped}], gold, truncated}`: at most 500 named stacks, each name at most 160
UTF-8 bytes, each count a positive 32-bit integer, gold a non-negative 32-bit integer or null when
the game does not know it, and `truncated` true when the game left stacks out. Compact JSON of that
object is at most 96 KiB. It is taken from the original body before request hooks. It is used only
after the bound check above (same actor, message, chain, active load, one report). A different
action, or an object that does not match, is refused. An older game sends no object, and the text
observation is unchanged. When the object is accepted, the same follow-up uses it once instead of
that text. Every count is written, including one. A worn stack stays marked equipped. Zero gold and
unknown gold stay distinct from a list the game cut short. `context.max_tokens` limits history
only, so it does not drop this turn. Stacks that do not fit the inventory section's character
budget, and item names the prompt hides, are counted in the text. The ordinary inventory section
and its 64-item cap are unchanged.

Not verified with a live model or in game.

### End conversation

`end_conversation` (`EndConversationAction`) follows the donor command `EndConversation`.
The seed at HerikaServer `015c076e` describes it as the NPC ending the conversation and becoming
unavailable to talk for a short time, with a blank target. The game offers it with integer
`end_conversation: 1` on the original direct line, and only a server that advertises
`server.capabilities.end_conversation` as the JSON literal `true` is sent that flag. The flag is
bound and removed before plugins run, and it is kept only while that line's origin is unchanged
after the request filter. An older game sends no flag, so the action is never listed.

It is listed in both resolution modes on that direct line. A Rechat continuation lists it too when the game sends
integer `end_conversation: 1` and `action_receipts: 1` on that `dialogue.rechat` (`RechatActions`) and the responder's
profile has `dialogue.rechat.allow_actions` on, or a scene mood pins it. The published message then also carries
`result.rechat_parent_request_id`, is receipt-marked, and anchors to that continuation's last line. The model names no one. A target, item or
amount drops it. The `dialogue.action` message then has `result.action` `end_conversation` and
`result.end_conversation` `true`, bound to `owner_rid`, `character_id`, `origin_request_id`,
`chain_id` and `session_id`. A line that still holds `action_receipts` also gets top-level
`action_receipt: 1`. There is no observation and no second line.

The game applies that message to the named NPC only after the closing spoken line of that chain.
It then ends that NPC's part of the conversation: its remaining lines stop, it gets no Rechat turn,
its listener hold, reply wait and head turn end, it leaves a group conversation (the other members
go on), and its own AI package resumes, so it may walk away. No walk is ordered. In a one-to-one
exchange the client also closes the Rechat exchange here, so no follow-up is requested. It keeps
that actor from being chosen as a listener for 60 seconds. Nothing is saved, nothing is spoken for
the action, and no follow-up reply is generated. A cancelled or unspoken closing line ends nothing.

The receipt is `applied` / `conversation_ended`, or `applied` / `ended_scene`, `ended_combat` or
`ended_quest_package` when the game left the NPC's AI to that scene, fight or quest package. The
donor Papyrus `EndConversation` reset AI-agent packages and could restart a scene or quest; CHIM
never clears or restarts a package, so companion orders, Background Life and scripted packages stay
as they are.

Not verified with a live model or in game.

For `end_conversation`, `result.closing_message_id` is the exact last published NPC reply message. The client requires completed playback of that message, bound to the same chain, request, NPC and load, before applying the action.

### Sheathe weapon

`sheathe_weapon` (`SheatheWeaponAction`) follows the donor command `SheatheWeapon`.
The seed at HerikaServer `015c076e` offers it to followers only (`available_to_followers`
true, `available_to_npc` and `available_to_narrator` false), with a blank target, and
only while a fresh activity read shows `is_weapon_drawn` and the actor is not dead,
unconscious or sleeping. The return message is the same sentence as the description.
The seed has no follow-up prompt. The game offers it with integer `sheathe_weapon: 1`
on the original direct line, and only a server that advertises
`server.capabilities.sheathe_weapon` as the JSON literal `true` is sent that flag. The
flag is bound and removed before plugins run, and it is kept only while that line's
origin is unchanged after the request filter. Any other value is ignored. An older game
sends no flag, so the action is never listed.

It is listed in both resolution modes on that direct line. Rechat, Director and ambient
turns are excluded. The model names no one and no amount. A target, item or amount drops
it. The `dialogue.action` message then has `result.action` `sheathe_weapon` and
`result.sheathe_weapon` `true`, bound to `owner_rid`, `character_id`, `origin_request_id`,
`chain_id` and `session_id`. It does not carry `closing_message_id`. A line that still
holds `action_receipts` also gets top-level `action_receipt: 1`. There is no observation.

The native peer checks the same actor, load and drawn, awake, conscious follower state
again before it sheathes. This server does not read that state and does not ask the game
to unequip the weapon. A malformed, rewritten or outdated line publishes nothing. A
receipt that does not match the stored message, or that arrives after the load has moved
on, is refused. The same receipt again changes nothing.

Not verified with a live model or in game.

### Come closer

`come_closer` (`ComeCloserAction`) follows the donor command `ComeCloser`.
The HerikaServer seed offers it to ordinary NPCs and followers
(`available_to_npc` and `available_to_followers` true, `available_to_narrator`
false), with empty parameters, an empty return message, `plugin_command`
dispatch and `cooldown_seconds` 120. `herikaActionCatalogGetBuiltinCooldownSeconds()`
pins the same 120. The catalog applies that hold from in-game time since the last
issued action, and `core_action_custom` metadata can replace it. The seed has no
activity requirement and no follow-up prompt. `functions.php` describes the NPC
approaching the player. Its "keep the target blank" property is not nested under
`parameters`, so it is not the seed schema. Rechat, when actions are allowed, and
instruction mode remove the function. A later updater writes `dialogue_timing`
`before`; that key is not on the seed row. Papyrus walks the actor near the
reference it is given. Package `0x000268B0` is the near-player walk.

This server applies that 120 in-game-second hold. `convert_gamets2seconds()` is
`floor(gamets * 0.00864)`, and `gamets` stays GameDaysPassed × 10,000,000.
The hold is the answering character in that playthrough, measured from the
line gamets stored in `core_come_closer_issued` when the `dialogue.action` is
published. Receipts do not affect it. A save or a load deletes issues after that point, including
a load that switches playthrough, the same cut as a context event. The row at
the point stays. The message queue is not the ledger: it is not rewound, and
its retention is wall-clock. The NPC-versus-follower split, dialogue timing and
the package are not applied. The game offers it with integer `come_closer: 1`
on the original direct line, and only a server that advertises
`server.capabilities.come_closer` as the JSON literal `true` is sent that flag.
The flag is bound and removed before plugins run, and it is kept only while
that line's origin is unchanged after the request filter. Any other value is
ignored. An older game sends no flag, so the action is never listed.

It is listed in both resolution modes on that direct line. Rechat, Director and
ambient turns are excluded. The model names no one and no amount. A target, item
or amount drops it. The player is the approach target by the client contract.
The `dialogue.action` message then has `result.action` `come_closer` and
`result.come_closer` `true`, bound to `owner_rid`, `character_id`,
`origin_request_id`, `chain_id` and `session_id`. It does not carry
`closing_message_id` or `cooldown_seconds`. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`. There is no
observation.

CHIM owns the movement and reports the result. Both resolution modes omit
the action while the hold is running, and
the publication takes the playthrough dialogue lock and checks again before
it records the issue. A second publication in that hold is cancelled. The
spoken lines stay. A malformed,
rewritten or outdated line publishes nothing. A receipt that does not match the
stored message, or that arrives after the load has moved on, is refused. The
same receipt again changes nothing. This is not full donor parity.

### Remove gear

A direct player line with `dialogue_actions: 1` and `remove_gear: 1` can offer removal outside combat.
The game requires `server.capabilities.remove_gear` to be JSON `true`. The server freezes a separate
copy of the listener inventory before hooks. Only unique worn armor and clothing with `wear_slots`
qualify. Equip can be offered alongside it for unworn items. Two-step replies name worn pieces.
Single-step replies use their offered base IDs.

`dialogue.action` returns `result.action = "remove_gear"` and `result.remove_gear` with
`base_rid`, `base_plugin` and optional `also` for up to nine more pieces. The first piece owns
the receipt. `applied` with `gear_removed` means it was present and unworn after the call.
The NPC may put it back on later. There is no original CHIM dialogue action to port.
HerikaServer has only the raw `UnequipItem` script command.

### Equip gear

`equip_gear` (`EquipGearAction`) follows the donor command `EquipGear` at HerikaServer
`015c076e`. The seed equips one piece of gear or cloth. Its required `item` is an exact
base FormID from inventory, its target stays empty, and the post-filter calls `EquipItem`
on the answering NPC with prevent removal true. The game offers it with integer
`equip_gear: 1` on the original direct line, and only a server that advertises
`server.capabilities.equip_gear` as the JSON literal `true` is sent that flag. The flag
is bound and removed before plugins run, and it is kept only while that line's origin
is unchanged after the request filter. Any other value is ignored. An older game sends
no flag, so the action is never listed. It is listed only beside `dialogue_actions: 1`.

It is listed in both resolution modes on that direct line when the fenced
`listener_inventory` still has at least one unique typed `base_rid` and `base_plugin`.
Rechat, Director and ambient turns are excluded. The model names no one and no amount.
Single-step mode writes the form in `action_item`. Two-step mode writes it in `item`.
The text must contain `0x` and eight hex digits, or be eight hex digits itself. A name,
a short or long id, two different forms, a target or an amount drops it. The form must
be one offered row. A repeated base FormID is not offered. An item a plugin adds
or edits loses its identity at the fence and cannot be equipped.

In two-step mode the first call names the items in `action_item`, usually by their
inventory names, separated by commas. When one of them can be put on, the second
call's forms must include one of the named items and may add the rest of the outfit;
otherwise nothing is published. A worn item is not offered. When every named item is
already worn, the chosen clothes may go on beside it but may not share a body slot
with it: asking for the worn dress never swaps in other clothes, while a worn wig
named by mistake does not stop the NPC from getting dressed. A name the inventory
does not hold does not limit the choice.

Several pieces go on with one action. The item is then a comma separated list of at
most 10 offered FormIDs (`EquipGearAction::matchSet()`). This needs the optional
`wear_slots` the game puts on a clothing or armor row of `listener_inventory`: the
32-bit mask of body slots that piece covers. A piece that shares a slot with an
earlier one is left out. A game that sends no `wear_slots` gets the first piece only.

The `dialogue.action` message then has `result.action` `equip_gear` and
`result.equip_gear` `{base_rid, base_plugin}`, plus `also`, the list of the other
pieces in that same shape, when there is more than one. `base_rid` is the canonical eight
uppercase digits. `base_plugin` is the registered wire identity from that same row.
The message is bound to `owner_rid`, `character_id`, `origin_request_id`, `chain_id`
and `session_id`. It does not carry a target or `closing_message_id`. A line that still
holds `action_receipts` also gets top-level `action_receipt: 1`. There is no observation.
Book `action_item` and sale `trade_item` / `trade_gold` stay on their own actions.

The native peer checks the same actor again and equips that form without creating an
item. It claims a receipt only from the equipped outcome. This server does not call
`EquipItem`.

Not verified with a live model or in game.

### Use Soul Gaze

`use_soulgaze` (`UseSoulGazeAction`) looks at the scene the player is seeing.
The model names nobody and no amount. It is listed in both resolution modes
on a direct player line that sent integer `use_soulgaze: 1` beside
`dialogue_actions: 1`. Rechat, Director and ambient turns are excluded. The
flag is bound and removed before plugins run, and only the integer `1`
binds. Health advertises `server.capabilities.use_soulgaze` as the JSON
literal `true`.

The listener must already have a vision connector, chosen by the same profile
rule as key-press Soul Gaze. `actions.use_soulgaze.authorized` is off until
it is turned on. While it is off, or there is no connector, the action is
not listed and the provider is not called.

The hold uses the same gamets conversion as come closer,
`floor(gamets * 0.00864)`, for 300 in-game seconds. Rows live in
`core_come_closer_issued` with `action` `use_soulgaze`. Another action's row
does not block it. A save or load cuts issues after the restored point. The
published `dialogue.action` has `result.action` `use_soulgaze` and
`result.use_soulgaze` `true`. It carries no target, cooldown or closing
message id. A line that still holds `action_receipts` also gets top-level
`action_receipt: 1`. A receipt does not start the hold. Nothing here starts
a follow-up line.

The JPEG is `POST /api/v1/vision/describe` with
`X-Chim-Vision-Mode: soulgaze_action` and the delivered message id. That
message is claimed once, before the provider, and only when the origin, the
active load and the switch still match. The key-press and background paths
are unchanged.

Not verified with a live model or in game.

### Toast

`toast` (`ToastAction`) follows the donor command `Toast` (`Make_A_Toast` is
not a second published name) at HerikaServer `015c076e`. The seed offers it
to ordinary NPCs and followers, not the narrator, with a blank target and
`cooldown_seconds` 60. The builtin map pins the same 60. The seed excludes
sitting. This server does not read that state. The native peer sends integer
`toast: 1` when the actor is standing and awake, and checks again before the
idle.

The hold uses the same gamets conversion as come closer,
`floor(gamets * 0.00864)`, for 60 in-game seconds. Rows live in
`core_come_closer_issued` with `action` `toast`. Existing rows stay
`come_closer` and do not block a toast. A save or load cuts both. The
published `dialogue.action` has `result.action` `toast` and `result.toast`
`true`. It carries no target or closing message id. A direct Toast on a
line that still holds `action_receipts` also gets top-level
`action_receipt: 1`, like other flag actions, so Ask first applies and a
cancelled or expired question gives the hold back. The game reports
`unknown` / `idles_dispatched` once both idles were requested, or why it did
not play them. A Director scene Toast stays unmarked, because the scene's
toast posts no receipt. A receipt never starts or refreshes the hold.

A Rechat continuation can offer Toast with integer `toast: 1` and
`action_receipts: 1`, and the current responder's profile permission.
Publication rechecks that permission and actor binding and claims the same
cooldown. Rechat adds the admitted parent ID and marks the action for a
receipt. The native helper can report that both idle requests were issued.
That outcome leaves visible animation completion unconfirmed.

### Open inventory

`open_inventory` (`OpenInventoryAction`) follows the donor command `OpenInventory`
(seed action `Trade_Items`). It is not `offer_sale` and it does not move an item.
The game offers it with integer `open_inventory: 1` on the original direct line,
and only a server that advertises `server.capabilities.open_inventory` as the
JSON literal `true` is sent that flag. The flag is bound and removed before
plugins run, and it is kept only while that line's origin is unchanged after
the request filter. Any other value is ignored. An older game sends no flag, so
the action is never listed.

It is listed in both resolution modes on that direct line. Rechat is excluded.
The model names no one. A target, an item or a nonzero amount drops it. The
`dialogue.action` message then has `result.action` `open_inventory` and
`result.open_inventory` `true`, bound to `owner_rid`, `character_id`,
`origin_request_id`, `chain_id` and `session_id`. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`. There is no
observation and no second line. The native peer chooses the menu and may report
`menu_opened`, `menu_not_observed`, `throttled` or `pending` on the existing
receipt reason field. Outcomes stay `applied`, `refused`, `cancelled`,
`expired`, `failed` or `unknown`.

Publishing `open_inventory` or `accept_gift` holds both menus for that NPC and
playthrough, so a second line about the same present does not open a second menu
and a held gift menu is not answered with the inventory menu. The default is
`OpenInventoryAction::COOLDOWN_SECONDS`, 1200 in-game seconds: 60 real seconds of
play at timescale 20, not counting time in paused menus. While it runs neither
action is listed, and publication checks it again under the dialogue lock: a late
choice cancels only the action message and the speech stays. The hold is an
`open_inventory` row in `core_come_closer_issued`, which a save or load rewinds. Director scenes use it too.

Not verified with a live model or in game.

### Accept gift

`accept_gift` (`AcceptGiftAction`) follows the donor command `OpenInventory2`
(seed action `Accept_Gift`). It is separate from `open_inventory` and from a
sale. The game offers it with integer `accept_gift: 1` on the original direct
line, and only a server that advertises `server.capabilities.accept_gift` as
the JSON literal `true` is sent that flag. The flag is bound and removed before
plugins run, and it is kept only while that line's origin is unchanged after
the request filter. Any other value is ignored. An older game sends no flag, so
the action is never listed.

It is listed in both resolution modes on that direct line. Rechat is excluded.
The model names no one. A target, an item or a nonzero amount drops it. The
`dialogue.action` message then has `result.action` `accept_gift` and
`result.accept_gift` `true`, bound to `owner_rid`, `character_id`,
`origin_request_id`, `chain_id` and `session_id`. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`. There is no
observation. The native peer opens the gift menu and may report the same four
reason codes as `open_inventory`, and shares the hold described there.

Not verified with a live model or in game.

### Forgive crime

`forgive_crime` (`ForgiveCrimeAction`) follows the donor command `ForgiveCrime`.
The seed at HerikaServer `015c076e` (`data/core_action_seed.sql` line 33) is guard-only,
leaves the target blank, and describes clearing the player's bounty. Native CHIM
`3764eea9` `Commands.cpp` 2347-2372 resolves the guard's crime faction and calls
`AIAgentAIMind.ForgiveCrime` (`AIAgentAIMind.psc` 3356), which sets both the violent
and nonviolent crime gold of that faction to zero. This server does not add a bounty,
arrest the player, confiscate items, or take a payment. The game offers it with integer
`forgive_crime: 1` beside `dialogue_actions: 1` on the original direct line, and only a
server that advertises `server.capabilities.forgive_crime` as the JSON literal `true`
is sent that flag. The flag is bound and removed before plugins run, and it is kept
only while that line's origin is unchanged after the request filter. Any other value is
ignored. An older game sends no flag, so the action is never listed.

It is listed in both resolution modes only when that same original line still holds the
already-fenced `GuardBountyObservation` for the same actor, chain and load, the known
bounty is greater than zero, and the active load order owns the observation's
faction. Rechat, Director and background turns are excluded. The model names no one and
supplies no target, item, amount or mode. A filled one drops the action. The prompt does
not contain the faction id. The `dialogue.action` message then has `result.action`
`forgive_crime` and `result.forgive_crime` `{faction_rid, faction_plugin}`. `faction_rid`
is the observation's runtime id folded to eight uppercase digits. `faction_plugin` is
that observation's original wire plugin text. The message does not carry
`closing_message_id`, a gold amount, or a crime mode. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`. There is no observation.

The native peer clears both gold pools for the published faction and no other crime.
It uses synchronous TESFaction setters for that same guard and faction, then reads
both components again and keeps the change only when both are zero. It does not take
a payment and it does not arrest. A zero or unknown bounty, a rewritten line, or a
faction the manifest does not own publishes nothing. A receipt that does not match
the stored message, or that arrives after the load has moved on, is refused. Pending,
cancelled and expired messages are late. The same receipt again changes nothing.

Not verified with a live model or in game.

### Add bounty

`add_bounty` (`AddBountyAction`) follows the donor command `AddBounty`. The seed at
HerikaServer `015c076e` (`data/core_action_seed.sql` line 18) requires `target`
and uses `item` only as the custom gold amount. Native CHIM `3764eea9`
`Commands.cpp` 642-676 prices the crime, and 2241-2282 reads that guard's own
crime faction. `AIAgentAIMind.psc` 3219-3266 adds the gold. This server does not
pay a bounty or arrest the player. The game offers it with integer
`add_bounty: 1` beside `dialogue_actions: 1` on the original direct line, and only a
server that advertises `server.capabilities.add_bounty` as the JSON literal `true`
is sent that flag. The flag is independent of `forgive_crime`.

It is listed in both resolution modes only when that same original line still holds
the already-fenced `GuardBountyObservation` for the same actor, chain and load, the
bounty total is a known integer, including zero, and the active load order owns
the observation's faction. Rechat, Director and background turns are excluded. The
model supplies the crime in `target` / `action_target` and, for custom only, the
amount in `item` / `action_item`. A faction id is not a prompt field. The
`dialogue.action` message then has `result.action` `add_bounty` and
`result.add_bounty` `{faction_rid, faction_plugin, crime_type, amount, violent}`.
`crime_type` is `assault`, `murder`, `theft`, `pickpocketing`, `trespassing`,
`jailbreak` or `custom`. The prices are 40 violent, 1000 violent, and 100, 25, 5
and 100 nonviolent. Custom is nonviolent.

Donor deviations: an empty or unrecognized crime is refused, where the donor turns
an empty target into Assault and any other word into 40 nonviolent gold. A partial
numeric custom string is refused, where `atoi` would keep a leading integer. A
missing or canonical nonpositive custom amount still becomes 40. Explicit assault
is 40 violent gold. A known zero bounty is eligible. The existing action metadata
editor is not used, because a stored description could disagree with those prices
and the editor has no crime enum. The catalog row is the ordinary builtin entry.

The native peer adds the gold on the game thread for the published faction. It
preflights the selected pool and the sum, then reports `applied` only when the
violent and nonviolent deltas match the published amount and zero on the other
pool. It does not write a compensating correction and it does not retry. A receipt
that does not match the stored message, or that arrives after cancel, supersession,
reconnect or a new load, is refused. The action-specific reasons are
`bounty_added` and `bounty_overflow`.

Not verified with a live model or in game.

### Pay bounty

`pay_bounty` (`PayBountyAction`) follows the donor command `PayBounty`. The seed at
HerikaServer `2bdde717` (`data/core_action_seed.sql` line 48) is guard-only, leaves the
target blank, and says stolen items are confiscated. Native CHIM `3764eea9`
`Commands.cpp` 2283-2311 reads that guard's crime faction. `AIAgentAIMind.psc`
3268-3310 checks a positive bounty and enough Gold001, waits for the guard's speech
with a 12 second ceiling, then calls `PlayerPayCrimeGold(true, false)`. This server
does not call the engine, open a sale, or speak the seed's follow-up line. The game
offers it with integer `pay_bounty: 1` beside `dialogue_actions: 1` on the original
direct line, and only a server that advertises `server.capabilities.pay_bounty` as
the JSON literal `true` is sent that flag. The flag is independent of `forgive_crime`
and `add_bounty`.

It is listed in both resolution modes only when that same original line still holds
the already-fenced `GuardBountyObservation` for the same actor, chain and load, the
known bounty is greater than zero, and the active load order owns the
observation's faction. Rechat, Director and background turns are excluded. The model
names no one and supplies no target, item, amount or mode. A filled one drops the
action. The prompt does not contain the faction id or the gold figure. The
`dialogue.action` message then has `result.action` `pay_bounty` and
`result.pay_bounty` `{faction_rid, faction_plugin, amount}`. `amount` is the
observation's positive total. `result.closing_message_id` is the exact last
published NPC reply, the same id End Conversation uses, and it sits beside
`pay_bounty` rather than inside it. No action is published when that reply id is
missing. A line that still holds `action_receipts` also gets top-level
`action_receipt: 1`. There is no observation.

The native peer waits for completed playback of that line, or for the 12 second
donor ceiling, and does not pay when playback, the chain, or the load was
explicitly cancelled or is stale. On the game thread it checks the same guard and
exact faction, the same load, connection and player, the same positive debt,
current Gold001 at least equal to the quote, and no int32 overflow. It calls
`TESFaction::PlayerPayCrimeGold(true, false)` once. `applied` requires both debt
pools to read zero and the player's gold to fall by the bound quote. Confiscation
is requested by that call and is not a separate observation. A partial or unread
result is not retried and is not corrected. The action-specific reason is
`bounty_paid`.

Not verified with a live model or in game.

### Arrest player

`arrest_player` (`ArrestPlayerAction`) follows the donor command `ArrestPlayer`. The seed at
HerikaServer `2bdde717` (`data/core_action_seed.sql` line 19) is guard-only and leaves the
target blank. Native CHIM `3764eea9` `Commands.cpp` 2312-2345 reads that guard's crime faction.
`Papyrus.cpp` 2585-2633 asks for a confirmation and returns without a change when the view is
missing. `AIAgentAIMind.psc` 3311-3355 waits for the guard's speech with a 12 second ceiling,
then either calls `SendPlayerToJail(true, true)` or marks the player an enemy and starts combat
with that guard. This server does not call the engine and does not speak the seed's follow-up
line. The game offers it with integer `arrest_player: 1` beside `dialogue_actions: 1` on the
original direct line, and only after it has verified this managed guard and the exact live
jurisdiction. Only a server that advertises `server.capabilities.arrest_player` as the JSON
literal `true` is sent that flag. The flag is independent of `pay_bounty`.

It is listed in both resolution modes only when that same original line still holds the
already-fenced `GuardBountyObservation` for the same actor, chain and load, the bounty total
is known (including zero), and the active load order owns the observation's faction. An
unknown total publishes nothing. Rechat, Director and background turns are excluded. The model
names no one and supplies no target, item, amount, faction or answer. A filled argument drops
the action. The prompt does not contain the faction id or a gold figure. The `dialogue.action`
message then has `result.action` `arrest_player` and `result.arrest_player`
`{faction_rid, faction_plugin}`. `result.closing_message_id` is the exact last published NPC
reply, the same id Pay Bounty uses, and it sits beside `arrest_player` rather than inside it.
No action is published when that reply id is missing. A line that still holds
`action_receipts` also gets top-level `action_receipt: 1`.

The native peer waits for completed playback of that line, or for the 12 second donor ceiling.
An explicit interrupt, a cancelled chain, or a stale load does not open the confirmation.
Reaching the ceiling without that interrupt still opens it. The view is
`ConfirmationView::openArrest(token, epoch, message, handler)` with `ArrestAnswer` of submit,
resist or dismiss, using the existing answerable check and close. A false open is
`helper_unavailable` and changes nothing. Dismiss, a missing view, cancellation, and an
expired or stale callback neither jail the player nor start combat. Immediately before either
change, the original guard, load, connection, exact faction and one-shot token are checked
again. A Papyrus handoff, when one is used, is an owned one-shot claim.

Submit calls `SendPlayerToJail(true, true)` once. `applied` with `player_jailed` requires a
witnessed jail entry. A call that only queues jail is `unknown` with `jail_queued` and is not
repeated or compensated. The item-removal argument is not proof that inventory was confiscated.
Resist marks the player an enemy and starts combat with that guard. `applied` with
`arrest_resisted` requires the faction to be hostile to the player and that guard to be in
combat with the player. A dispatch without both reads is `unknown` with `combat_dispatched`
and is not repeated. An unreadable result is `unknown`. Dismiss is `dismissed` and changes
nothing.

Not verified with a live model or in game.

### Training

`training` (`TrainingAction`) follows the donor command `Training` at
HerikaServer `2bdde717` (`data/core_action_seed.sql` line 65). The seed leaves
the target blank and requires a training service. `lib/core/action_catalog.php`
lines 1189 and 1854 offer it when the NPC's class teaches a skill.
`functions/functions.php` lines 3164-3175 dispatch `ShowTrainingMenu` for the
answering actor. Native CHIM `3764eea9` `Plugin/Papyrus.cpp` 1329-1357 treats
the actor as a trainer only when `maximumTrainingLevel` is positive and
`teaches` is an enumerated skill. `Commands.cpp` 2092-2135 binds that trainer
and calls `Game.ShowTrainingMenu`. This server does not read the class, a
distance or a cooldown, and it does not change a skill or take a fee.

The game offers it with integer `training: 1` beside `dialogue_actions: 1` on
the original direct line, and only after it has verified this managed trainer.
Only a server that advertises `server.capabilities.training` as the JSON
literal `true` is sent that flag. The flag is bound and removed before
plugins run, and it is kept only while that line's origin is unchanged after
the request filter. Any other value is ignored. An older game sends no flag, so
the action is never listed. The flag is independent of `open_inventory` and
`accept_gift`.

It is listed in both resolution modes on that direct line. Rechat, Director and
ambient turns are excluded. The model names no one, no skill, no item and no
amount. A filled one drops the action. The `dialogue.action` message then has
`result.action` `training` and `result.training` `true`, and no other action
field. It is bound to `owner_rid`, `character_id`, `origin_request_id`,
`chain_id` and `session_id`. A line that still holds `action_receipts` also
gets top-level `action_receipt: 1`. There is no observation. The native peer
opens `TrainingMenu` and reports `menu_opened` only for the captured trainer.
The donor handler has no range gate
or cooldown. The game owns the skill change and the fee.

Not verified with a live model or in game.

### Consume

A game that receives the JSON boolean `server.capabilities.consume: true` may send integer
`consume: 1` and `dialogue_actions: 1` on a direct player line outside Rechat.
The listener inventory can include the optional `consume_kind` hint on a row with a base identity.
The allowed values are `food`, `drink`, and `potion`. The server uses the original, load-bound
inventory. A request plugin cannot add or restore that hint.

Both resolution modes require one exact offered base FormID. The result is a separate
`dialogue.action` with `result.action` set to `consume` and `result.consume` containing exactly
`base_rid` and `base_plugin`. The game rechecks the live stack and calls DrinkPotion once.
A marked receipt reports `applied` with `item_consumed` only after engine acceptance and an exact
one-item inventory decrement. Potion effects are unobserved.

A toast that drinks a carried drink shows the same game notice as Consume, `[CHIM] <NPC> consumes
<item>.`, so a drink used up by a toast is not a surprise later.

When a two-step reply names `consume` with an item the NPC does not carry and the decision chooses
nothing, no action is sent (log 14862: a toast had already drunk the Wine). `ConsumeAction::missingItem()`
keeps the reply's item only as a plain name of at most 40 bytes, never a FormID, and not when an
offered form shares a word of three or more letters with it. Then:

- The reply's closing line to the player carries `result.action_feedback` `item_missing` and
  `result.action_feedback_item` with that name. The game shows `[CHIM] <NPC> has no <item>.` once
  the line is spoken. It checks the name again and shows nothing for any other text. On the shared
  model (Single Model Mode), lines that already went out before the decision carry no notice.
- The turn's unfulfilled intent is stored as `consume: <item> (not carried)`, and the next prompt's
  outcome says the NPC meant to consume it but has none left. There is no second model call and no
  spoken follow-up line.

### Give gold to

`give_gold_to` (`GiveGoldToAction`) follows donor `GiveGoldTo` at HerikaServer `2bdde717`
`data/core_action_seed.sql` line 34. The model names one exposed recipient and a positive
amount. The server clamps that amount to the fenced listener gold and publishes
`result.give_gold_to` as exactly `{recipient_rid, amount}`. Recipients are the player or one
living NPC within 2048 units. Zero or unknown gold publishes nothing.

The game offers it with integer `give_gold_to: 1` beside `dialogue_actions: 1` on the original
direct line. Rechat, Director and ambient turns are excluded. The native peer validates the
captured handles, load, chain, distance and Gold001 inventory count. An NPC within 512 units can
transfer once without a prompt. A farther NPC reuses the existing movement package and does not
replace another active movement order. The player confirms with the game's Yes/No message box.
A partial result stays unknown.

Not verified with a live model or in game. The pinned `data_functions.php` 6262-6294,
`Commands.cpp` 3635-3755, and `AIAgentAIMind.psc` 3049-3087 and 3385-3419 were not inflated from
this checkout.

### Give item to

`give_item_to` (`GiveItemToAction`) hands one carried stack to the player or one nearby NPC.
The game sends integer `give_item_to: 1` beside `dialogue_actions: 1` on the original direct line.
`give_item_recipients` uses the `give_gold_recipients` schema. `give_item_stacks` is a list of
exact `{base_rid, name, count}` rows from the native transferable inventory. Both sidecars are
stripped before plugins run and are not stored. Gold001 is never a stack.

The model names one unique exposed recipient and one exact base FormID or one unique exact name.
An omitted amount is one. A positive int32 amount is clamped to the frozen count. Both resolution
modes publish `result.give_item_to` as exactly `{recipient_rid, base_rid, amount}`. The exact
choices go to the provider only, after the prompt hook, under the same current-load gate as give
gold. The existing metadata editor is unchanged.

A marked receipt uses `item_transferred` when the transfer is observed, and the existing common
fail and unknown codes otherwise.

Not verified with a live model or in game.

### Follow actor

`follow_actor` (`FollowActorAction`) follows the donor command `Follow`. It is not
`follow_player`. Follow Player is the blank-target companion order: the order quest holds
the NPC with the player. Selecting the player reuses the existing player-follow package and
keeps the Targeted Follow result and receipt.

The game sends integer `follow_actor: 1` beside `dialogue_actions: 1` on the original direct
line, with `follow_actor_targets` rows of exactly `{rid, name, player, distance}`. Eligible targets
share an attached interior cell or exterior worldspace with the giver and are within 1024 units.
Both sidecars are stripped before plugins run and are not stored.

Either decision mode accepts one exposed actor by unique exact name or exact runtime ID.
An unexpected item, a nonzero amount, a repeated runtime ID, or an ambiguous name without an
exact ID drops the action. The `dialogue.action` message has `result.follow_actor` with `{target_rid}`.
A line that still holds `action_receipts` gets the standard receipt mark. Rechat, Director,
ambient, stale, and cancelled lines publish nothing.

Health advertises `server.capabilities.follow_actor` as the JSON literal `true`. Publishing the action
claims a 60-second in-game hold independent of `follow_player`.

Not verified with a live model or in game.

### Closed choices: travel to, move to, set pace

`travel_to` (`TravelToAction`), `go_through` (`GoThroughAction`), `move_to` (`MoveToAction`) and `set_pace` (`SetPaceAction`) are
closed choices frozen per line (`ActionChoices`). The game attests the candidates on the original
direct line, `index.php` binds and strips them before plugins run, and `request.php` adds each
row only on the resolver path (`dialogue_actions: 1`, outside Rechat and Cheat Mode), with the
labels it still accepts in the row's `choices` key and in its description. `ActionResolver`
expands such a row into one complete option per label and accepts only an answer whose target
is one of those labels. The owning class maps the label back to its frozen candidate before
anything is published, so the model never names a place, person or pace the line did not offer.
The three are registered in `ActionRegistry` for the catalog only; `builtinRows` leaves them off.

- **Travel to** (donor `TravelTo` / `LeadTheWayTo`). The game sends `travel_to: 1` and
  `travel_to_destinations`: at most 25 discovered places on the listener's map, also when it is indoors, each exactly
  `{rid, name, distance}` with the location's eight-digit runtime ID. The server decodes each ID and
  keeps only game locations of the location catalog that are not hidden and not where the NPC
  already is (`BglDrive::attestedDestinations()`), by catalog name. It is offered to any
  managed NPC, with or without Background Life, while the action is enabled in Configuration >
  Actions, that is not on its way home and not within the shared one-minute dialogue-drive hold. Nothing goes out as a
  `dialogue.action`: like Return home, the chosen place becomes a Background Life dialogue drive bound
  to the reply's closing line (`BglDrive::propose()` now accepts a dialogue `travel`), carried out with
  `bgl.drive.for_dialogue` once that line has played. A cancelled reply never starts it. The outcome is
  the drive's `core_bgl_history` row (`unknown_place`, `already_there`, `going_home`, `too_tired` for a
  driven NPC, or the game's code such as `no_free_slot`), not an action receipt. The trip replaces a
  companion order the NPC held, and a player follower follows again after arriving. On arrival a driven NPC stays there; any other is released to its own AI.
- **Go through** (`GoThroughAction`, no donor). The game sends `go_through: 1` and `go_through_targets`:
  at most 12 load doors within 4096 units of the NPC (house doors, trapdoors, cave mouths, city gates,
  interior exits), each exactly `{rid, name, distance}`, the name saying where it leads. Entrances that
  share a name are offered once, as the nearest. The first call's summary names them, and a reply that agrees in
  words only may still pick one (`ActionResolver::agreedOrder()`). The `dialogue.action` has `result.go_through` =
  `{entrance_rid}` and the receipt mark. The game walks the NPC through and keeps it there; it needs no
  Background Life. Receipt reasons: `went_through` (applied), `entrance_unavailable`, `no_free_slot`,
  `out_of_reach`, `interrupted`, `actors_unavailable`, `binding_mismatch`, `superseded`, `replaced`,
  `helper_unavailable`.
- **Move to** (donor `MoveTo`). The game sends `move_to: 1` and `move_to_targets`, the same row shape
  as `follow_actor_targets`. The player is never a target (that is `come_closer`), and a name two
  actors share is not offered. The `dialogue.action` has `result.move_to` = `{target_rid}` and the
  standard receipt mark. Receipt reasons: `arrived` (applied), `out_of_reach`, `interrupted`,
  `actors_unavailable`, `target_unavailable`, `movement_held`, `actor_not_eligible`,
  `binding_mismatch`, `superseded`, `replaced`, `helper_unavailable`, `not_game_thread`.
  The nearby names make the turn private, as for `follow_actor`.
- **Set pace** (donors `IncreaseWalkSpeed` / `DecreaseWalkSpeed`). The game sends `set_pace: 1` and
  `set_pace_options` only while the NPC holds a CHIM Follow or Follow Actor order, listing the paces
  it may switch to (`walk`, `jog`, `run`, `default`). The `dialogue.action` has `result.set_pace` =
  `{pace}` and the receipt mark. The game changes only that order slot's own follow packages and
  resets them when the order ends. Receipt reasons: `pace_set` (applied), `no_follow_order`,
  `unchanged`, `actors_unavailable`, `binding_mismatch`, `superseded`, `helper_unavailable`,
  `records_missing`.
- **Pick up item** (`PickUpItemAction`, no donor). The game sends `pick_up_item: 1` and
  `pick_up_item_targets`: at most 12 loose objects the answering NPC can see near it, each exactly
  `{rid, name, distance}` (distance from the NPC, at most 1024). The game already leaves out objects
  the player would steal and quest objects. Objects that share a name are offered once, as the
  nearest of them, so every label maps to exactly one reference. The row's description lists each
  object with its distance (`Loose objects near you: Dreamstride (2 m away).`) before the
  accepted labels. The `dialogue.action` has `result.pick_up_item` = `{item_rid}` and the receipt
  mark. The game walks the NPC to the object, picks it up and reports `item_picked_up` (applied),
  `item_absent`, `out_of_reach`, `interrupted`, `actors_unavailable`, `movement_held`,
  `not_observed`, `unobservable`, `binding_mismatch`, `superseded`, `replaced`,
  `helper_unavailable` or `not_game_thread`. The object names make the turn private, as for
  `move_to`.

Each is one `ActionDefinitions` entry (opt-in, bound by hand because its candidate list is frozen
with the flag). The definitions supply the receipt allowlist (`move_to`, `pick_up_item`, `go_through`, `set_pace`,
each with its own `coversReceipt` shape) and the health capabilities `travel_to`, `move_to`,
`set_pace`, `pick_up_item` and `go_through`. No receipt migration is needed. Not verified with a live
model or in game.

### Combat: attack, brawl, surrender

`attack`, `brawl` and `surrender` (`CombatAction`) rebuild the donor commands Attack, Brawl and
Surrender. The donor Surrender zeroed Aggression and Confidence for good, so nothing is ported.
All three are **off by default**: each has its own `enabled` switch in action metadata
(Configuration > Actions), and the prompt never lists a disabled one.

The game sends a separate integer flag for each one it allows, `attack: 1`, `brawl: 1` and
`surrender: 1`, beside `dialogue_actions: 1` and `action_receipts: 1` on the original direct line.
Attack also needs `combat_targets`: at most 32 rows of exactly `{rid, name, player, distance}`,
the same shape and 1024-unit range as `follow_actor_targets`. The NPC itself, a mismatched player
flag and a repeated runtime ID are left out. All four keys are stripped before plugins run and
are not stored. The game decides eligibility: no child, surrender only while the NPC is fighting,
brawl only while neither side is.

They are offered only on resolver lines (not Cheat Mode, Rechat follow-ups, Director, observation,
book or ambient turns). The reply names an intent and `ActionResolver` picks one closed option:
one option per frozen attack target, plus one bare option each for brawl and surrender. Attack
takes exactly one frozen target. Brawl and surrender take no argument and always name the player.
An item, a mode or a nonzero amount drops the action. The published `dialogue.action` carries
`result.<action>` as exactly `{target_rid}`, with the standard receipt mark.

The game asks the player to confirm every one of them in the Prisma confirmation view
(Confirm/Cancel) before anything happens. Cancel, Escape, a dialog that lost the screen, a newer
line, push-to-talk or a reply cancel hard-cancel the action: a `cancelled` receipt
(`player_declined`, `dismissed`, `superseded`, `player_cancel`, `push_to_talk`) is posted and no
reply is created. Applied receipts are `combat_started`, `brawl_started` and `surrendered`.

- **Attack** starts a real fight with the confirmed target. Crime and hostility are the game's.
- **Brawl** is non-lethal: the NPC's weapons and spells are unequipped and it is made essential;
  the fight ends when either side is at a quarter of its health, after 90 seconds or when the NPC
  unloads. Equipment, the essential flag, Aggression, the relationship rank and the player's crime
  gold with the NPC's crime faction are then put back, so the brawl adds no bounty.
- **Surrender** stops the NPC's combat with Aggression 0 and keeps it from re-engaging for 60
  seconds, then puts Aggression back. Nothing else is changed.

Each action is its own `ActionDefinitions` entry (opt-in, custom binding, Prisma confirmation,
`CombatAction::coversReceipt`), so the receipt allowlist includes it. Health advertises
`server.capabilities.combat_actions` as the JSON literal `true` from the attack definition.

Known limits: bystanders who are allied to the NPC may still join a brawl. Not verified with a
live model or in game.

### Vampire feed

`vampire_feed` (`VampireFeedAction`) lets a vampire NPC drink from a helpless person: someone knocked
down and bleeding out, or asleep. It is **on by default** (its own `enabled` switch in action
metadata, category Combat) but is only offered when the game says a victim is there.

The game sends `vampire_feed: 1` beside `dialogue_actions: 1` and `action_receipts: 1` on the
original direct line, with `vampire_feed_targets`: at most 16 rows of exactly
`{rid, name, state, distance}`, where `state` is `bleeding_out` or `sleeping`. The NPC itself, the
player, a zero runtime ID and any other shape are dropped; a repeated runtime ID drops the whole list.
Both keys are stripped before plugins run and are not stored. The game decides eligibility: only a
vampire NPC (`is_vampire` on its stored link, set by each `npc.add`; the release baseline creates the column), not a Vampire Lord and not fighting, with no wait between feeds; only
adult NPC victims, vampires included.

It is offered only on resolver lines (not Cheat Mode, Rechat follow-ups, Director, observation, book
or ambient turns). The prompt row adds "People here: Name (state), ..." so the model knows
who is on offer. `ActionResolver` builds one closed option per frozen victim; the action takes exactly
one of them. An item, a mode, a nonzero amount or the player drops the action. The published
`dialogue.action` carries `result.vampire_feed` as exactly `{target_rid}` with the standard receipt
mark.

The game plays the vanilla paired feeding idle (standing feed for a bleeding-out victim, the bed or
bedroll feed for a sleeper), heals the feeder and leaves the victim alive and unchanged. There is no
player confirmation and no bounty. Applied receipts are `fed`; other reasons are listed in
`VampireFeedAction::RECEIPT_REASONS`. Witnesses learn about it from the `npc.action` context event
`vampire_feed`. Health advertises `server.capabilities.vampire_feed` as the JSON literal `true`.

Known limits: not verified with a live model or in game.

### Combat decisions before the reply

While the player or the answering NPC is fighting (`scene_observation` speaker or player
`in_combat`), a direct line that also sends the integer `combat_decide_first: 1`
(`CombatDecision`) decides `attack`, `surrender`, `consume`, `equip_gear` and
`cast_known_spell` before the reply, so the action starts at once:

1. `ActionResolver::combatChoice()` asks the global decision model or Small background (`forDecisionModel()`, so
   `decisions.enabled` applies), purpose `dialogue.combat`, logged as
   `decision.dialogue.combat`. The limit is 2.5 seconds, or 6 seconds when Single Model Mode shares the dialogue model. The floor is 0.55.
2. The state holds the fight as labels: the player's line, the NPC's health and magicka words
   (`ConditionObservation`), who it fights and whether its weapon is drawn, the player's health,
   and the enemies with close, near or far. Enemies are living actors marked `hostile`, plus the
   NPC's `combat_target`.
3. Options are the same checked answers the resolver builds, except that every frozen spell is
   paired with every target it can take. Each line names the action with its facts and a few
   example phrasings. Attacking anyone but an enemy, a helpful spell on an enemy, a harmful spell
   on anyone else, and food or drink are never offered. "None" spells out encouragement,
   questions, "don't", later or conditional orders, uncovered orders and unclear targets.
4. A chosen action is published at once, before any line of the reply. Attack and surrender carry
   `combat_direct: 1` and run without the confirmation dialog; consume, equip and cast keep the
   Ask-first setting. Brawl is never decided this way, since it is offered only out of combat.
5. Those rows then leave the reply's offer, and the reply gets one instruction naming the
   decision (or saying none was made), so it matches what the NPC does.

The wording and floor were chosen on 62 double-labelled combat lines run on the default decision model: 93–95%
correct, against 84% for the ordinary question. Health capability `combat_decide_first`.

### Cast known spell

`cast_known_spell` (`CastKnownSpellAction`) casts one fire-and-forget spell from the frozen
`cast_spell_offer` on a direct player line. The answering NPC is that line's listener. The
prompt stays off until the same line sends integer `cast_spell_executor: 1` and bound action
receipts. Health `server.capabilities.cast_spell` means those offer fields are stripped. It
does not mean the client can cast.

A single-step reply names the player with the word `player` or an exact offered actor. The
word `me` is not the player. On the player's own line, `me` names the player after
`on`, `at`, `onto`, `upon`, `against`, `toward`, or `towards`. `for me` and `tell me` do not.

The published message is one `dialogue.action` whose `result.cast_known_spell` is a complete
selection a receipt can mark. An empty, extra, or incomplete field publishes nothing. Other
actions keep the shared fallback. A marked receipt repeats that selection. Applied stays
`cast_witnessed` on the caster and `effect_witnessed` on an actor. A location cast has no
applied report. `failed` / `dispatch_not_run` means the helper never ran. `unknown` /
`dispatch_confirmed` means the cast was dispatched and that witness did not prove it.
`cancelled` / `superseded` means the token was dropped before Spell.Cast was accepted.
`expired` / `lifetime` means the observation window closed without that proof. A load is
discarded and is not one of those reports.

Not verified with a live model or in game.

### NPC tasks

`create_task` and `resolve_task` (`NpcTaskAction`) let the NPC record a commitment it just made and close one
of its own open task reminders (`core/entities/NPC_TASKS.md`, "Dialogue actions"). Both are listed only on the
resolver path, on the player's ordinary direct line to a registered placed NPC that sends integer
`npc_tasks: 1` beside `dialogue_actions: 1` and `action_receipts: 1`.

- `create_task` is a bare choice. Its text is the first call's `action_item` (the reply schema asks for it while
  the action is offered), 3 to 200 characters of plain text, stored as a reminder and never run. It is listed
  only while one more task fits under the task limits.
- `resolve_task` offers one option per open reminder of this NPC and outcome (`done` or `dropped`). The model
  never writes a task ID. The reminders reach only the closed choice, whose payload is not logged.
- The published `dialogue.action` carries `result.create_task` = `{task_id, text}` or `result.resolve_task` =
  `{task_id, revision, outcome, text}` and always the receipt mark. **Nothing is written before the game
  confirms**: only a first (or repeated) `applied` / `task_confirmed` receipt writes the task, after the receipt
  transaction (`NpcTaskAction::commit()`). The game sends that only while the line is still its current direct
  line, so a cancelled reply or a newer line writes nothing. Profile locking does not block the write.

Health advertises `server.capabilities.npc_tasks`. Their `ActionDefinitions` entries add both receipt actions.

Not tested in game.

### Action receipts

A game that sends integer `action_receipts: 1` on the original direct line can be asked to
report any action whose `ActionDefinitions` entry declares a receipt shape (`ActionDefinitions::receiptActions()`). Narrator actions are always marked (see [Narrator actions](#narrator-actions)). The flag is bound and removed with the other offers,
and it is kept only while that line's origin is unchanged after the request filter. The published
`dialogue.action` then carries top-level `"action_receipt": 1`. Trade offers, Director Follow, Wait, Release and Sit orders, and
every other action are not marked. A Director `go_to_sleep` from a request that sent integer `sleep_orders` and `action_receipts` is marked on that one message. Single-step orders stay on the reply and are not marked.

The game posts one report to `POST /api/v1/dialogue/action-receipt`:

```json
{"action_message_id": 123, "origin_request_id": "…", "chain_id": "…", "session_id": "…",
 "playthrough_id": "…", "owner_rid": "FF000D62", "character_id": 42, "action": "follow_player",
 "outcome": "applied", "reason": "already_following"}
```

`outcome` is `applied`, `refused`, `cancelled`, `expired`, `failed` or `unknown`. `reason` is
optional and is a short code, not a sentence. The server checks the report against that delivered
message (or a completed one that has not expired, which is the payload a fetch is about to hand
out) and against the active playthrough's current load. The first report is stored. The same
report again changes nothing. A different report, a report for an unmarked or other message, or a
report after the load has moved on is refused. Nothing in this slice replays the order, starts the
inspect comment, or writes context or memory.

The NPC still learns what happened. On its next ordinary direct line from the player, in either
resolution mode, the prompt carries an `<action_outcomes>` message read from these stored rows
(see the PromptManager README): up to four recent receipts of that NPC in the same load session,
with `unknown` left out. When the model named an action on a direct line, the resolver ran, and no
`dialogue.action` was sent, the turn's `core_action_offer_capture` row keeps that name in
`unfulfilled_intent`, and the same message tells the NPC its action was not carried out. Neither
creates a reply, and the prompt-selection key `action_outcomes` leaves the message out.

An older game sends no flag and sees no mark. An older server does not advertise
`server.capabilities.action_receipts`, so a newer game does not send the flag to it.

## Narrator actions

Typed, bounded effects the private narrator may grant, owned by `NarratorActions`. Cheat Mode is never
offered a console command; console commands are the in-game assistant's (`AssistantManager`).
They are offered only on a private narrator reply to the player, and all five ship **disabled**
(catalog metadata `enabled` defaults to `false`; turn each on in Configuration → Actions, Narrator
group, where their caps are edited too). The NPC actions live in `NarratorNpcActions`.

**Per narrator.** The Actions page decides first: the global switch and the caps. Then the speaking
narrator's own settings can take them away: `narrator_actions_enabled` `false` (Narrators page,
Behaviour tab, "Narrator actions") keeps every narrator-scoped action from that narrator, so none is
offered to the decision model, and a choice for one is never published. Absent counts as on, so a
narrator saved before the switch existed follows the Actions page alone. The value is read from the
applied checkpoint (`narrators[id].settings`), like the narrator's name, so a change reaches the game
with the next sync. `NarratorActions::narratorAllows()` checks every action registered with the
`narrator` scope, not a list of names, so a new narrator action is covered without a change there.
The in-game assistant's item, gold and teleport tools (`AssistantTools`) check neither switch.

| Action | What the game does | Built from | Metadata cap |
|---|---|---|---|
| `narrator_spawn_item` | Adds `count` of one item to the player. | A closed catalog of 28 vanilla `Skyrim.esm` forms (`NarratorActions::ITEM_CATALOG`, checked with xEdit), each with its own cap: potions, arrows, lockpicks, torches, food, soul gems, ingots, leather, firewood. | `max_count`, default 5, 1-100 |
| `narrator_give_gold` | Adds `amount` gold to the player. | The one gold amount the player's line writes ("250 gold"), held to the cap. | `max_amount`, default 500, 1-10000 |
| `narrator_teleport` | Moves the player to the place's map marker. | Game locations of the location catalog with an enabled outdoor `map_marker`, not hidden from prompts, whose every name word the player's line names. Two places of one name are left out. | none |
| `narrator_teleport_npc` | Moves one registered NPC next to the player. | Registered NPCs (one actor link, not reported essential) whose full name or given name the player's line names, at most 8. Two NPCs of one name are left out. | `max_per_playthrough` 20 (1-500), `cooldown_minutes` per NPC 10 (0-1440) |
| `narrator_spawn_npc` | Places a new character near the player. | One option when the line asks for someone (a creation verb such as bring, send, summon or spawn, and a person word). The character is drafted only after it is chosen. | `max_per_playthrough` 10 (1-100), `max_per_hour` 2 (1-20), `max_active` 3 (1-10) |

**Offer.** The game adds `"narrator_actions": [...]` (the allowed subset, 1-5 distinct names) to a
`POST /api/v1/narrator/checkpoint` `generate` that answers the player's own line: no `trigger`,
`book`, `book_summary`, `smart_wait`, `commentary: true` or bound `object`. It sends it only when
health reports `server.capabilities.narrator_actions`. Anything malformed offers none. The list is
part of the generate body, so it is part of that operation's retry digest. NPC dialogue, Rechat,
Director, scenes and automatic narrator lines never offer them.

**Choice.** The reply is generated, committed and announced exactly as before. Only then does the
route build options from the offered, enabled actions and the player's line (at most 8 items and 8
places), and ask the decision lane once (`ActionResolver::chooseClosed()`: the decision model, then the action chat
fallback; 8 s; `none` allowed). The context is the narrator's configured name, the player's line
and the narrator's reply. The model never writes a form, count, amount, place or console text, and
nothing is chosen when no option exists, no lane is set, the lane fails, or the answer is `none`.

**Message.** A chosen option is one `narrator.action` in scope `narrator_action:<playthrough>`,
always marked `action_receipt: 1`:

```json
{"type": "narrator.action", "action_receipt": 1, "origin_request_id": "<request uuid>",
 "chain_id": "<generate operation_id>", "session_id": "<uuid>", "narrator_id": "<uuid>",
 "narrator_name": "<configured name>",
 "result": {"kind": "narrator_action", "action": "narrator_give_gold", "owner_rid": "00000014",
            "narrator_give_gold": {"amount": 250}}}
```

`result.<action>` is exactly `{base_plugin, base_id, name, count}`, `{amount}`,
`{name, location_plugin, location_id, marker_plugin, marker_id}`, `{name, character_id, plugin, refid}`
or `{name, occupation, race, sex, idea}`; plugins are lower case and ids are `00` plus six hex digits
(the local FormID). An NPC's `plugin` is `""` with an `FF` `refid` for a runtime actor.

**NPC actions.** The game lists `narrator_teleport_npc` and `narrator_spawn_npc` only while health
also reports `server.capabilities.narrator_npc_actions` (their `ActionDefinitions` capability): an
older server refuses an offer list with an unknown name. The Teleport NPC game checks (protected,
combat, scene, sleeping, dead, other worldspace) are in the client's `docs/design/narrator-actions.md`.
An applied move is recorded in `core_narrator_npc_action`, which the cap and
the per-NPC cooldown count, and the NPC gets one `editor.event` ("<narrator> moved <name> to the
player's side…").

**Spawn NPC.** Once the decision lane picks the spawn option, `NarratorNpcActions::drafted()` asks
`CharacterDraft::forRole()` for one character from the player's line (the idea, at most 300
characters), with the bundled Create Character catalog: one call to the connector `forRole` resolves
(`biography.generation.connector_id`, else the background large connector, else the character
connector), never the decision model. The generator validates every model value against its closed
lists; the server then refuses a draft that is protected or essential, hostile, has a place or a
destination, turns Background Life on, or takes a name an NPC already has. A missing connector, a
failed call or a refused draft publishes nothing. The draft (`{name, document}`) stays in the
message's request, which only the server reads. On Allow the game posts
`{"action": "spawn_npc", playthrough_id, session_id, operation_id, message_id, request_id}` to
`POST /api/v1/narrator/checkpoint`; `NarratorNpcActions::spawn()` checks that the message is that
delivered spawn, the action is still on and within its caps, checks the stored draft again, imports
it (`EntityEditor::importCatalogNpc()`, as Create Character's `create`), records its provenance
(narrator id and name, idea, time) in `core_narrator_npc_action`, gives the new NPC an `editor.event`
saying who brought it and why, and calls `CharacterCreation::spawn()`. The game's `character.spawn`
accepts that call with the one-use ticket its Allow granted. A repeated call for the same message
places the same character again; Create Character never doubles it. Profile and voice follow the
created-character rules: the draft's voice, no profile rules.

**Cleanup and rollback.** Narrator-made NPCs are the `narrator_spawn_npc` rows of
`core_narrator_npc_action` (`character_id`, `narrator_name`, `idea`, `created_at`), so a cleanup tool
can find them; none is built yet. The actor exists only in saves made after it was placed, so a
loaded earlier save has none, and SaveState makes an NPC registered after that save point inactive.
The active cap counts only linked, active NPCs, so it follows the timeline; the total and hourly caps
never give a spawn back. A spawn whose game placement definitely failed keeps its unplaced profile,
which Create Character lists and can place or the player can delete. The game accepts it only for the operation it offered
the list on, at most once, shows the exact effect in the CHIM confirmation (Allow / Cancel), and
runs it only on Allow. Cancel, a new line, push-to-talk, a cancelled reply, a load or no answer in
time runs nothing and asks for no reply.

**Receipts.** The game reports to the shared action-receipt route with `owner_rid` `00000014` (the
player) and `character_id` `null`; a narrator has no NPC. `null` is accepted only for these five
actions, and `core_action_receipt.character_id` allows it only for them.
The receipt is checked against the stored `narrator.action` (type, mark, request, operation,
session, playthrough, action and a still well-formed result). Narrator receipts never reach an
NPC's `<action_outcomes>`, which reads one character's rows.

Not verified with a live model or in game. The NPC actions were not tested in game: the game side
was only built.
