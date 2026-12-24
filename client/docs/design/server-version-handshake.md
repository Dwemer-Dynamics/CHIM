# Server version handshake

The plugin learns which CHIM server build it is connected to and whether both speak a compatible
protocol. `CHIM_Functions.getChimServerVersion()` returns that version to Papyrus. The server side
is described in chim `api/v1/HEALTH.md`.

## What is asked, and when

`GET /api/v1/health` answers `{"status":"ok","server":{"version":...,"protocol":N,"min_client_protocol":M}}`.
`features/connection/ServerHandshake` asks it:

- once each time the WebSocket connects (`ConnectionNotice::onSocketConnected`),
- once when the API answers again after a failed request while the socket stayed open (see
  "API failures on an open socket"), and
- with the existing connection check when the chat opens (`ConnectionNotice::checkNow`), which
  already sends this request; its answer is now also given to the handshake.

The handshake does not run its own timer, poll, or extra route. The request goes through the shared `ApiClient` queue, in order
with the other requests, and is not withdrawn by a game load: the server build does not belong to a
save.

## Protocol numbers

The plugin speaks protocol `ServerHandshake::CLIENT_PROTOCOL` (1) and supports servers from
`MIN_SERVER_PROTOCOL` (1). A server is compatible when its `protocol` is at least
`MIN_SERVER_PROTOCOL` and its `min_client_protocol` is at most `CLIENT_PROTOCOL`. Raise these only
for a change one side can no longer follow; added fields and routes do not raise them.

## Outcomes

| Answer | State | `getChimServerVersion()` |
| --- | --- | --- |
| 2xx, `"status":"ok"`, valid `server` fields, compatible | `compatible` | the server's version |
| 2xx, `"status":"ok"`, valid `server` fields, not compatible | `mismatch` (a warning) | the server's version |
| 2xx JSON object with `"status":"ok"` and no `server` | `legacy`: an older server | `"unknown"` |
| `server` with missing or wrong fields, `status` missing or anything but exactly `"ok"`, a body that is not a JSON object, a non-2xx answer | `malformed` (a warning) | `"unknown"` |
| Socket down, an API request failed since the last answer, or no HTTP answer at all (refused, connect or read timeout, closed, proxy 502/503/504) | `offline` | `"unknown"` |
| Connected, answer not arrived yet | `pending` | `"unknown"` |

A read timeout still counts as "server reached" for the link notices (`ApiResponse::connected`),
as before; only the handshake treats its missing answer as `offline`.

Valid fields are a `version` of 1 to 64 letters, digits and `. _ + -` starting with a letter or
digit (the server's own `"unknown"` is valid and returned as is), and whole-number `protocol` and
`min_client_protocol` from 1 to 1000000 with `min_client_protocol` not above `protocol`. Only valid
fields can give a mismatch.

Each change is logged once as `server_handshake state=<state> version=<version>` with the protocol
numbers when known. After the first load, CHIM shows a version warning for a protocol mismatch or a
difference between the game plugin release and `server.product_version`. Add-on problems
appear in a separate dialog after the version warning closes or on their own after sync.
The optional product number is independent of the build stamp. Missing or unknown product
numbers do not cause a release warning. The warning does not block requests.

Each unchanged warning is suppressed across loads and reconnects until the result changes.
If the dialog is unavailable or busy, the game HUD shows the details. Offline link notices
remain separate.

## Connections and late answers

Every socket connect and disconnect raises a connection number under the handshake's lock. A health
answer is kept only when it was asked on the current connection and the socket is still open, so an
answer that arrives after the link dropped, after a retry, or after a reconnect to a restarted
server never overwrites the newer state. A disconnect sets `offline` at once.

## API failures on an open socket

The WebSocket can stay open while the HTTP API fails, for example when Apache or PHP is restarted
with another build behind a socket server that keeps running. `ConnectionNotice::onApiResult` is
`ApiClient`'s link handler; it passes every result to `ServerHandshake::onApiResult` before its own
notice logic:

- A failed request (`connected` false) while the socket is open raises the connection number,
  sets `offline` and marks the API down. Every health answer asked before that, queued or on the
  wire, is ignored when it arrives.
- The next request that reaches the server (`connected` true) clears the mark and queues one
  health request with the new number (`server_handshake_recheck reason=api_reachable`).
  If another failure moves the generation before that request is sent, a failure from it is
  ignored. A success is still taken while the socket is open, and that success clears the mark
  and asks again.

A sealed Interact receipt whose answer marks the API down may call `ServerHandshake::recheckApiDown()`
from that receipt's existing stop-aware wait. The waits are one second, then two, then four, and a
wake that would land on the receipt deadline is not scheduled. Three probes is the cap for that one
sealed receipt, across connection generations. The call queues this same health route only while the
socket is open, the generation is still the one the receipt published, no such probe is already
queued, and the handshake is marked down or left offline
(`server_handshake_recheck reason=interact_receipt`). It does not start its own timer. That probe is
separate from the recovery probe above. A receipt probe whose generation is no longer current does
not change the handshake or the link notice (`server_handshake_recheck_ignored`). A failure that
still owns its generation leaves the API marked down (`server_handshake_recheck_held`). It does not
clear the mark, so the next ordinary request that reaches the server still asks for health and can
recover every feature. The receipt callback does not clear a reachable probe's mark, and a reachable
probe's callback does not clear the receipt's queued probe. The receipt wait may arm the next delay
until the cap. A success the handshake ignores because the generation moved does not count as
reached while the socket is still open and the API is still down, so that wait may arm the next
delay. A closed socket does not. If the generation changes before the delay's probe is queued, the
count is given back and the next delay is armed. A refusal on the same generation is not armed
again, including while the handshake is pending, so that wait does not repeat. When the ordinary
recovery probe then fails and the handshake goes from pending to offline, the sealed receipt's
existing wait is told once. That call happens after the handshake lock is released. It keeps the
probe cap and the original load, and the probe itself still requires the open socket and the live
generation. No new wait is armed while the handshake stays pending. A request that is not an
Interact receipt does not get a probe from that notice. A compatible answer uses the existing
handshake path to resend that sealed receipt, and the effects are not applied again.

The `ApiClient` worker calls the link handler before the request's own callback, so the failed
request's callback, if it was a health request, already sees the raised number. A reachable probe's
callback may clear the down mark, and only when that probe is still the failure it just raised
(`server_handshake_recheck_failed`). A receipt-owned mark is left set. When the cleared failure is
the one that moved pending to offline, the sealed receipt wait is told after the lock, as above.
The receipt wait may arm one of the remaining capped delays. It does not leave a probe queued by
itself. The receipt deadline used by that wait is the step-count bound in
[Plugin actions](plugin-actions.md#server-compositions). Both the wall-clock expiry and that steady
deadline have to be open. When the request that
brings the API back is itself the chat check's health request, its answer and the recheck's answer
both count and give the same state. With the socket down the API result is ignored, because the
next connect asks anyway. A connect, a disconnect and an API failure each call
`InteractCompositions::onConnectionLost()` after the handshake lock is released. That stops steps
for the old connection and keeps a sealed receipt with its load.

## Server capabilities

A compatible answer may also carry `server.capabilities`. The handshake reads the gameplay
capabilities below. `actor_power_observation` allows the `actor_power_observation` field of a direct
`dialogue.request` (actor levels), and `combat_bark` (see below).
`interact_compositions` is read by the same boolean rule further down. An older server stores unknown
dialogue fields, so the levels are sent only to a server that has confirmed it understands them:

- The capability counts only when the state is `compatible`, `capabilities` is a JSON object and
  `actor_power_observation` is the JSON boolean `true`. A missing key, `false`, `1`, `"true"`, a
  `capabilities` that is not an object, a `legacy`, `malformed` or `mismatch` answer, `pending` and
  `offline` all leave it off. It never changes the state or the version.
- `ServerHandshake::actorPowerObservationGeneration()` returns the connection number while the
  capability holds for the open socket with no API failure since, under the handshake's lock. A
  connect, disconnect or API failure raises the number and clears the answer, as above.
- `DialogueRequests` asks before it reads any level. Without the capability no level is read and
  the line is sent as before.
- The line keeps the number it was captured with. On the `ApiClient` worker, right before the
  queued POST is written, an optional prepare step asks again; when the answer is gone or the number
  changed, the field is removed and the rest of the line is still sent
  (`actor_power_observation_dropped reason=server_capability_changed`). The step runs after the
  load-epoch and `canSend` checks and never touches game objects; if it throws, the request is
  withdrawn instead of sent with the field.

`combat_bark` allows `dialogue.combat_bark` requests from `CombatBark`. A server without that route
would handle the request as ordinary dialogue, so a server that does not advertise it receives no
combat bark traffic at all:

- It is read by the same rule as `actor_power_observation` (compatible state, `capabilities` an
  object, `combat_bark` exactly JSON `true`) and `ServerHandshake::combatBarkGeneration()` returns
  the connection number under the same conditions.
- `CombatBark` asks before it reads the actor list; without the capability no speaker is chosen.
  The number is kept with the chosen speaker and must be unchanged at the recheck on the next player
  update, and again in the request's `canSend` check on the `ApiClient` worker right before the
  POST is written. A missing or different answer at either point drops the bark unsent (the queued
  request is withdrawn and frees the bark slot). Unlike the levels, there is no reduced request to
  fall back to.
- A server may advertise `combat_bark` only once it binds a bark result to the live speaker at
  playback and can cancel a bark without cancelling other dialogue. `DialogueResults` plays a
  `combat_bark` result only when `CombatBark::bind` ties it to the one outstanding request (chain,
  load, speaker RID and form, character, claimed once); any other bark result is reported skipped.
  The `dialogue.spoken` receipt is the ordinary one (message, request and chain IDs, session); the
  server ties it to the bark through the stored message. A typed, Director, push-to-talk or narrator
  line, the chat's cancel, a load, a new game and a disconnect retire an outstanding bark with a
  bark-only cancel (`combat_bark_only`) while its load is still current.

As with every queued request, the check happens before the write: a connection that drops while
the body is already being written is not recalled, and the next connect raises the number for
every later bark.

`nearby_actor_factions` allows the `nearby_actor_factions` field of an ordinary direct typed or
spoken `dialogue.request`. It is independent of `nearby_equipped_items`, of the listener faction
snapshot, and of every other capability. The field uses the same stamps as nearby equipped items:
`owner_rid`, `session_id`, `chain_id`, `gamets`, `gametm` and `targets`. Each target is
`{rid, factions:[local form ID, ...]}`. The IDs are integers for original Skyrim.esm factions only:
College of Winterhold `127577` (`0x1F259`), Whiterun Guard `179769` (`0x2BE39`), Imperial Legion
`180122` (`0x2BF9A`), Stormcloaks `180123` (`0x2BF9B`), Greybeards `181960` (`0x2C6C8`) and
Companions `295778` (`0x48362`). A membership is sent only when the actor is in that faction and the
current rank is from 0 through 127. The rank itself is not sent. No faction ID or rank is logged.

- It is read by the same rule as `actor_power_observation` (`compatible`, `capabilities` an object,
  `nearby_actor_factions` exactly JSON `true`). `ServerHandshake::nearbyActorFactionsGeneration()`
  returns the connection number under the same conditions.
- `DialogueRequests` asks before it reads, on the game thread, and only for a direct `standard` or
  `voice` line whose load is still current. The read is the existing `actors.present` pass: at most
  eight attempted live named NPC actors, excluding the player, the listener and a reference already
  attempted. A reference that appears twice in `actors.present` adds no row. An actor with no
  confirmed membership adds no row.
- The prepare step on the `ApiClient` worker removes only this field when the capability number
  changed or the captured load no longer matches (`nearby_actor_factions_dropped reason=server_capability_changed`
  or `load_changed`). The line is still sent. A replaced load epoch withdraws the queued line before
  that step, as it does for every other request of that load.

`dialogue_target_equipment` allows the `dialogue_target_equipment` field of an original typed or
spoken direct `dialogue.request`: the items the addressed NPC (the line's `listener_rid`) has equipped,
read with `NearbyEquippedItems` as `{name, base_rid, base_plugin}` with the line's `owner_rid`,
`session_id`, `chain_id`, `gamets` and `gametm`. Non-playable armor the NPC wears (often its default
outfit, which the inventory and trade menus hide) is included when it covers a vanilla clothing slot
(30, 32 to 39 or 42); skins and add-ons on other slots are not. It is independent of every other capability:

- It is read by the same rule as `actor_power_observation`, and
  `ServerHandshake::dialogueTargetEquipmentGeneration()` returns the connection number under the same
  conditions.
- `DialogueTargetEquipment` asks before it reads, on the game thread in the line's load, and again
  after the read; an empty reading adds no field.
- The prepare step on the `ApiClient` worker removes only this field when the number, the load, or
  the line's routing or stamps changed (`dialogue_target_equipment_dropped reason=...`); the line is
  still sent. No item is logged.

`inspect_surroundings` allows a direct typed or spoken line to send `"inspect_surroundings": 1`.
It is read by the same rule (`compatible`, `capabilities` an object, the key exactly JSON `true`).
`ServerHandshake::inspectSurroundingsGeneration()` returns the connection number under the same
conditions. `DialogueRequests` asks before it sets the flag and again on the API worker before the
POST; a different answer removes only that flag. The look itself arrives later as `dialogue.action`
and is described in [Dialogue actions](dialogue-actions.md#look-around).

`check_inventory` allows a direct typed or spoken line to send `"check_inventory": 1`.
It is read by the same rule, on its own. `ServerHandshake::checkInventoryGeneration()` returns the
connection number under the same conditions. `DialogueRequests` asks before it sets the flag and
again on the API worker before the POST; a different answer removes only that flag. The read itself
arrives later as `dialogue.action` and is described in [Dialogue actions](dialogue-actions.md#check-own-inventory).

`check_inventory_detail` does not add a flag to that line. It allows the bound `check_inventory`
action result to include `dialogue.inventory_observation`. It is read by the same rule, on its own.
`ServerHandshake::checkInventoryDetailGeneration()` returns the connection number under the same
conditions. The result asks before the read and again on the API worker before the POST; a different
answer removes only `dialogue.inventory_observation` and leaves the legacy observation sentence.
The field is described in [Dialogue actions](dialogue-actions.md#check-own-inventory).

`end_conversation` allows a direct typed or spoken line to send `"end_conversation": 1`.
It is read by the same rule, on its own. `ServerHandshake::endConversationGeneration()` returns the
connection number under the same conditions. `DialogueRequests` asks before it sets the flag and
again on the API worker before the POST; a different answer removes only that flag. The ending
arrives later as `dialogue.action` and is described in [Dialogue actions](dialogue-actions.md#end-conversation).

`dialogue_plugin_actions` allows that same direct line to send a `plugin_actions` array when at
least one Papyrus action was opted in for dialogue. It is read by the same rule, on its own:
only the JSON boolean `true` counts. `ServerHandshake::dialoguePluginActionsGeneration()` returns
the connection number under the same conditions. `DialogueRequests` asks before it attaches the
array and again on the API worker before the POST; a different answer removes only that array.
Rechat removes it as well. The choice arrives later as `dialogue.action` with `action`
`plugin_action` and is described in [Papyrus plugin actions](plugin-actions.md#dialogue-plugin-actions).

`interact_compositions` is separate. Only the JSON boolean `true` turns it on. An older server
that omits it leaves the Interact chooser as it is. `ServerHandshake::interactCompositionsGeneration()`
returns the connection number under the same conditions. The plugin then asks
`GET /api/v1/interact/compositions` for that connection. The run and its receipt are described in
[Papyrus plugin actions](plugin-actions.md#server-compositions).

`sheathe_weapon` allows that same direct line to send `"sheathe_weapon": 1` when the listener is
also a drawn, awake, conscious, loaded active follower managed in the current session. It is read
by the same rule, on its own. `ServerHandshake::sheatheWeaponGeneration()` returns the connection
number under the same conditions. `DialogueRequests` asks before it sets the flag and again on the
API worker before the POST; a different answer removes only that flag. Rechat removes it as well.
The sheathe arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#sheathe-weapon).

`open_inventory` allows that same direct line to send `"open_inventory": 1` when the listener is
the managed, loaded, living actor within 1000 units. It is read by the same rule, on its own.
`ServerHandshake::openInventoryGeneration()` returns the connection number under the same
conditions. `DialogueRequests` asks before it sets the flag and again on the API worker before the
POST; a different answer removes only that flag. Rechat removes it as well. The menu arrives later
as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#open-inventory-and-accept-gift).

`accept_gift` allows that same direct line to send `"accept_gift": 1` for that same listener. It
is read by the same rule, on its own. `ServerHandshake::acceptGiftGeneration()` returns the
connection number under the same conditions. `DialogueRequests` asks before it sets the flag and
again on the API worker before the POST; a different answer removes only that flag. Rechat removes
it as well. The gift menu arrives later as `dialogue.action` and is described in the same section.

`training` allows that same direct line to send `"training": 1` when the listener's class has a
positive maximum training level and teaches one of the eighteen class skills. It is read by the
same rule, on its own. `ServerHandshake::trainingGeneration()` returns the connection number under
the same conditions. `DialogueRequests` asks before it sets the flag and again on the API worker
before the POST; a different answer removes only that flag. Rechat removes it as well. The menu
arrives later as `dialogue.action` for either resolution mode and is described in
[Dialogue actions](dialogue-actions.md#training).

`come_closer` allows that same direct line to send `"come_closer": 1` when the listener is a
managed NPC who is awake, loaded and not in combat. It is read by the same rule, on its own.
`ServerHandshake::comeCloserGeneration()` returns the connection number under the same conditions.
`DialogueRequests` asks before it sets the flag and again on the API worker before the POST; a
different answer removes only that flag. Rechat removes it as well. The approach arrives later as
`dialogue.action` and is described in [Dialogue actions](dialogue-actions.md#come-closer).

`equip_gear` allows that same direct line to send `"equip_gear": 1` when the line also carries
`listener_inventory` and the listener is the managed, loaded, living answering actor. It is read by
the same rule, on its own. `ServerHandshake::equipGearGeneration()` returns the connection number
under the same conditions. `DialogueRequests` asks before it sets the flag and again on the API
worker before the POST; a different answer removes only that flag. The equip arrives later as
`dialogue.action` and is described in [Dialogue actions](dialogue-actions.md#equip-gear).

`consume` allows that same direct line to send `"consume": 1` when the line also carries
`listener_inventory` and the listener is the managed, loaded, living answering actor. It is read by
the same rule, on its own. `ServerHandshake::consumeGeneration()` returns the connection number
under the same conditions. `DialogueRequests` asks before it sets the flag and again on the API
worker before the POST; a different answer removes only that flag. An older server that does not
advertise `consume` leaves the flag off, and an older plugin ignores the new health field. The
drink arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#consume).

`toast` allows that same direct line to send `"toast": 1` when the listener is a managed NPC who
  is loaded, awake, out of a seat and outside combat. It is read by the same rule, on its own. `ServerHandshake::toastGeneration()`
returns the connection number under the same conditions. `DialogueRequests` asks before it sets the
flag and again on the API worker before the POST; a different answer removes only that flag. Rechat
removes it as well. The action arrives later as `dialogue.action` for either resolution mode and is
described in [Dialogue actions](dialogue-actions.md#toast).

`forgive_crime` allows that same direct line to send `"forgive_crime": 1` when the line's own guard
bounty read has a known total above zero for a faction with an owning plugin. It is read by the
same rule, on its own. `ServerHandshake::forgiveCrimeGeneration()` returns the connection number
under the same conditions. `DialogueRequests` asks before it sets the flag and again on the API
worker before the POST; a different answer removes only that flag. Rechat removes it as well. The
clear arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#forgive-crime).

`add_bounty` allows that same direct line to send `"add_bounty": 1` when the line's own guard
bounty read has a known total of zero or more for a faction with an owning plugin. It is read by
the same rule, on its own, and does not follow `forgive_crime`. `ServerHandshake::addBountyGeneration()`
returns the connection number under the same conditions. `DialogueRequests` asks before it sets the
flag and again on the API worker before the POST; a different answer removes only that flag. Rechat
removes it as well. The add arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#add-bounty).

`pay_bounty` allows that same direct line to send `"pay_bounty": 1` when the line's own guard
bounty read has a known total above zero for a faction with an owning plugin, and the player's
Gold001 count covers that total. It is read by the same rule, on its own, and does not follow
`forgive_crime` or `add_bounty`. `ServerHandshake::payBountyGeneration()` returns the connection
number under the same conditions. `DialogueRequests` asks before it sets the flag and again on
the API worker before the POST; a different answer removes only that flag. Rechat does not carry
it. The payment arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#pay-bounty).

`arrest_player` allows that same direct line to send `"arrest_player": 1` when the line's own guard
bounty read has a known total of zero or more for a faction with an owning plugin. It is read by
the same rule, on its own, and does not follow `pay_bounty`. `ServerHandshake::arrestPlayerGeneration()`
returns the connection number under the same conditions. `DialogueRequests` asks before it sets the
flag and again on the API worker before the POST; a different answer removes only that flag. Rechat
and Director do not carry it. The arrest arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#arrest-player).

`give_gold_to` allows that same direct line to send `"give_gold_to": 1` when the line's
`listener_inventory.gold` is a positive integer. The line also sends `give_gold_recipients` for the
player and the unique NPCs within 2048 units of the giver. It is read by the same rule, on its own.
`ServerHandshake::giveGoldToGeneration()` returns the connection number under the same conditions.
`DialogueRequests` asks before it sets the flag and again on the API worker before the POST; a
different answer removes the flag and the recipient list. Rechat does not carry either. The gift
arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#give-gold).

`give_item_to` allows that same direct line to send `"give_item_to": 1` when the giver has at least
one plain non-gold stack and one exposed recipient. The line also sends `give_item_recipients` in
the same shape as `give_gold_recipients`, and `give_item_stacks` as `{base_rid, name, count}` rows.
It is read by the same rule, on its own. `ServerHandshake::giveItemToGeneration()` returns the
connection number under the same conditions. `DialogueRequests` asks before it sets the flag and
again on the API worker before the POST; a different answer removes the flag, the recipient list
and the stack list. Rechat does not carry them. The gift arrives later as `dialogue.action` and is
described in [Dialogue actions](dialogue-actions.md#give-item).

`take_held_item` allows a direct line to send `"take_held_item": 1` and `held_item`
`{"rid", "name"}` while the player holds a loose object with the grab key. It is read by the same
rule, on its own. `ServerHandshake::takeHeldItemGeneration()` returns the connection number under
the same conditions. `DialogueRequests` asks before it sets the flag and again on the API worker
before the POST; a different answer removes the flag and `held_item`. Rechat does not carry them.
The take arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#take-held-item).

`pick_up_item` allows a direct line to send `"pick_up_item": 1` and `pick_up_item_targets`
`[{"rid", "name", "distance"}]`, the loose objects the answering NPC can see near it. It is read by
the same rule, on its own. `ServerHandshake::pickUpItemGeneration()` returns the connection number
under the same conditions. `DialogueRequests` asks before it sets the flag and again on the API
worker before the POST; a different answer removes the flag and the list. Rechat does not carry
them. The pick-up arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#pick-up-item).

`follow_actor` allows that same direct line to send `"follow_actor": 1` when the line already
carries `companion_orders`. The line also sends `follow_actor_targets` for the player and the
loaded actors within 1024 units in the same attached interior cell or exterior worldspace. It is read by the same rule, on its own.
`ServerHandshake::followActorGeneration()` returns the connection number under the same conditions.
`DialogueRequests` asks before it sets the flag and again on the API worker before the POST; a
different answer removes the flag and the target list. Rechat does not carry either. The choice
arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#follow-an-actor).

`use_soulgaze` allows that same original direct line to send `"use_soulgaze": 1` when local
`[Vision] UseSoulGaze` is on and the listener handle, listener cell, player cell and load still
match the line. It is read by the same rule, on its own. `ServerHandshake::useSoulGazeGeneration()`
returns the connection number under the same conditions. `DialogueRequests` asks before it sets the
flag and again on the API worker before the POST; a different answer removes only that flag. Rechat
does not carry it. The capture arrives later as `dialogue.action` and is described in
[Dialogue actions](dialogue-actions.md#use-soul-gaze).

`time_skip_nearby` allows a completed, uninterrupted, identified `time.skip` to send root
`diary_nearby`. It is read by the same rule, on its own: compatible state, `capabilities` an
object, and `time_skip_nearby` exactly JSON `true`. Missing, `false`, `1` and `"true"` stay off,
as do legacy, mismatch, malformed, pending and offline answers.
`ServerHandshake::timeSkipNearbyGeneration()` returns the connection number under the same
conditions as `actionReceiptsGeneration()`. `ActionEvents` asks before it reads actors and again
in the event's prepare step; a different generation, or a session that no longer matches, removes
only `diary_nearby`. The skip, its identity, party and audience stay.

`smart_wait` is read by the same rule. `ServerHandshake::smartWaitGeneration()` returns the connection
number only while it is exactly JSON `true`. The chat offers Smart Wait only then (and only with a selected
private narrator). A finished, identified wait then carries root `smart_wait` `{"text"}`, the player's
description, and `NarratorDialogue::requestSmartWait` sends `narrator/checkpoint` `generate` with `smart_wait`
`{"request_id"}` (the skip's request ID, also the operation ID). The event's prepare step removes only
`smart_wait` when the generation or session changed, because an older server refuses the field with 400 and
would lose the skip itself.

The compatible log line also shows `actor_power_observation=true|false`, `nearby_actor_factions=true|false`, `combat_bark=true|false`,
`dialogue_target_equipment=true|false`, `inspect_surroundings=true|false`,
`check_inventory=true|false`, `check_inventory_detail=true|false`, `end_conversation=true|false`, `sheathe_weapon=true|false`,
`come_closer=true|false`, `equip_gear=true|false`, `consume=true|false`, `toast=true|false`,
`dialogue_plugin_actions=true|false`, `interact_compositions=true|false`,
`forgive_crime=true|false`, `add_bounty=true|false`, `pay_bounty=true|false`, `give_gold_to=true|false`, `give_item_to=true|false`, `arrest_player=true|false`, `open_inventory=true|false`, `accept_gift=true|false`, `training=true|false`, `use_soulgaze=true|false` and `time_skip_nearby=true|false`,
and a change of a capability alone is logged once. The protocol numbers do not change for an added
capability.

The existing `inline_narration_parts` capability enables multipart direct replies. A compatible
server that also advertises `inline_narration_part_receipts: true` can receive per-part playback
proof and send multipart Rechat replies. A direct request and each eligible Rechat continuation
can include the loaded save's selected narrator checkpoint with the new flag. The client strips
the new flag and checkpoint if the capabilities change while the request waits in the queue. A
multipart result that echoes the receipt flag owns its own terminal playback receipt.

Narrator authoring sync requires a compatible health response whose capabilities object contains
JSON true for narrator_sync_authored. False, an absent key, a non-boolean value, or malformed
capabilities leave it disabled. A pending or offline connection waits for a compatible health
answer. Older servers can still serve the ordinary native narrator flows.

## Scope

`chim.ini` gives the API address and the socket address (by default derived from the API address);
both are read once when the plugin loads and `ApiClient` and `ServerSocket` start once, so they do
not change while the game runs. The version is the one the server behind the API address reports;
the socket only marks when a connection starts and ends. If the two addresses lead to different
servers, the version describes the API server.

`getChimServerVersion()` reads the state under the same lock and may be called from any thread;
Papyrus calls it in step with the game's main thread.

## Older plugins and older servers

An older plugin ignores the new health fields. An older server answers `{"status":"ok"}` only; the
plugin then logs `legacy` and returns `"unknown"`, as it did before.
