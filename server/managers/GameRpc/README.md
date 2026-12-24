# GameRpc

Synchronous calls from the server to the running game. It replaces the old
ScriptProxy, which could only send commands and left the answer in the game's
log.

```
PHP (GameRpcClient) --POST /rpc--> notify-server --rpc.request--> DLL
PHP <--HTTP answer-- notify-server <--rpc.response-- DLL (game thread)
```

`GameRpcClient::call($method, $params, $timeoutMs)` returns the game's result
or throws:

| Exception | When |
|---|---|
| `GameNotConnectedException` | No game is connected, it disconnected while the call waited, or too many calls are waiting (HTTP 503). |
| `GameTimeoutException` | The game did not answer within `$timeoutMs` (HTTP 504). |
| `GameCallFailedException` | The game answered with an error; `errorCode` holds it (`actor_not_found`, `not_in_game`, `bad_params`, `unknown_method`, `busy`, `internal_error`). |
| `GameRpcException` | notify-server could not be reached or refused the call (for example an unknown method, HTTP 400). |

The call blocks for up to `$timeoutMs` plus one second, so interactive code
should prefer data already stored in the database. For example
`Npc::findInventory()` reads the stored inventory, and
`Npc::fetchInventoryFromGame()` asks the game; workers use the second.

## Calls with a deadline or cancellation

`GameRpcClient::callUntil($method, $params, $gameTimeoutMs, $deadlineNs, $cancelWhen = null)`
is the opt-in variant for callers that must give up on time. `$deadlineNs` is
an absolute value on the `hrtime(true)` clock and covers the whole call:
encoding, connecting, waiting and decoding, with no extra margin and no retry.
`$gameTimeoutMs` (at least 1) is sent to notify-server unchanged as the game's
own limit; it is never shortened to fit the deadline. `$cancelWhen` is checked
before sending, before every curl step (about every 50 ms while waiting) and
once the transfer ends. It must return quickly and never block (no network,
locks or sleeps): the call only checks between its calls to it.

It throws the same exceptions as `call()`, plus:

| Exception | When |
|---|---|
| `GameCallCancelledException` | `$cancelWhen` returned true (checked first). |
| `GameDeadlineExceededException` | The deadline passed, including when an answer arrived after it. |
| `GameRpcException` | Also when the game answers ok without a result object (`call()` returns `[]` then). |

Giving up only stops the caller's wait and closes its connection. The game may
still do the work, and notify-server keeps the abandoned call, and one of its
32 slots, until the game answers or `$gameTimeoutMs` passes, and later if
notify-server's loop is busy or blocked, so there is no fixed upper bound. The
caller's deadline does not shorten that.

The deadline is kept in steps, not as a hard real-time limit: a `$cancelWhen`
that blocks, a blocking DNS lookup, or a busy machine can make the call
return later than the deadline. A game result of `{}` cannot be told apart
from an empty list.

## Methods

The methods notify-server lets through are listed in `RPC_METHODS` in
`bin/notify-server.php`; a new method is added there and in the DLL.

| Method | Params | Result |
|---|---|---|
| `ping` | none | `{"pong": true}`, answered without touching the game |
| `actor.inventory.get` | `plugin` + `refid` (as in `core_npc_actor`), or `rid` for a runtime `FF` reference | `actor` (`rid`, `name`), `items` (`rid`, `plugin`, `name`, `type`, `count`, `equipped`, `value`, `weight`), `gold`, `truncated` |
| `bgl.position.get` | `actors`: up to 20 of `{plugin, refid}`, or `{rid}` for a runtime actor | `samples`: one position sample per actor the game found, as described in `managers/BglManager/README.md` |
| `quests.active.get` | `playthrough_id`, `session_id`, `request_id` | the same three fields, `complete` and `quests`; see "Active quests" below |
| `player.summary.get` | `playthrough_id`, `session_id`, `request_id` | the same three fields, `name`, `inventory`, `stats` and `skills`; see "Player summary" below |
| `actor.info.get` | `playthrough_id`, `session_id`, `request_id`, `plugin`, `refid` | those five fields, `rid`, `stats`, `skills`, and optional `spells`; see "NPC info" below |
| `npc.travel` | `playthrough_id`, `session_id`, `request_id`, `plugin`, `refid`, `action` (`visit`, `teleport` or `return`) | those six fields, `outcome` (`done`, `blocked`, `no_return` or `full`) and `can_return`. Sent by the NPC editor's Actions tab (`managers/ContextManager/NpcTravel.php`); never retried |
| `schedule.clock.get` | `playthrough_id`, `session_id` | those two fields and `gamets`; the broker adds `witness` beside the result. See "NPC schedule" below |
| `schedule.task.apply` | `playthrough_id`, `session_id`, `operation_token`, `actor`, `target`, `mode` (`travel` or `stay`), `until_gamets` (null for travel; for stay an integer after the clock's gamets and at most 20000000 ahead) | the game's result, only while the clock's witness is still the newest game |
| `schedule.task.status` | `playthrough_id`, `session_id`, `operation_token` | the game's result, for that same witness |
| `schedule.task.release` | `playthrough_id`, `session_id`, `operation_token` | the game's result, for that same witness |
| `schedule.task.arrive` | `playthrough_id`, `session_id`, `operation_token` | the game's result, for that same witness; an older game answers `unknown_method` |
| `bgl.encounter.observe` | `playthrough_id`, `session_id`, `request_id`, `actors` (1 to 6 of `{plugin, refid}`) | the same scope, `gamets`, and one actor record each; see "Background Life encounters and courier" |
| `bgl.encounter.apply` | `playthrough_id`, `session_id`, `operation_id`, `actor` (`plugin`, `refid`), `outcome` | the same scope and operation, `actor`, `intended_outcome`, `applied_outcome`, `status` |
| `bgl.encounter.loot` | `playthrough_id`, `session_id`, `operation_id`, `source`, `recipient`, `item` (`plugin`, `baseid`), `count` | the same scope and operation, the same actors and item, `status`, `requested_count`, `applied_count`, `source_count`, `recipient_count` |
| `bgl.letter.queue` | `playthrough_id`, `session_id`, `letter_id`, `title`, `body` | the same scope and `letter_id`, plus `receipt` (`queued` or `observed`), `observed_delivery`, and `courier_holding` when queued |
| `bgl.letter.collect` | `playthrough_id`, `session_id`, `request_id`, `courier_name`, `player_name`, `fee` (total gold), `letters` (1 to 20 of `{letter_id, recipient, fee}`) | the same scope and `request_id`, plus `state` (`pending`, `collected` or `failed`) and `letter_ids` (the letters the courier took when `collected`) |
| `ai_quest.assets.sync` | `playthrough_id`, `session_id`, `quest_id`, `revision`, `step_count`, `assets` (each with `id`, `kind`, `step`, `plugin`, `form_id` and its kind's fields; see `managers/QuestEngine/QuestAssetSync.php`) | the same scope, `outcome`, `current_step` and placement counts; the game places the quest's current step and tracks it in its co-save |
| `ai_quest.assets.retain` | `playthrough_id`, `session_id`, `quest_ids` (every activated quest) | the same scope, `ended_quests` and `deleted` |
| `npc_plan.step.apply` | `playthrough_id`, `session_id`, `operation_token`, `actor` (`plugin`, `refid`), `kind` (`follow_player`, `approach` or `give`), for approach and give `target_name`, for give `item` (`name`, `count`) or `note` (`title`, `body`) | the same three ids and `state` (`walking`, `handing_over`, `queued`, `done` or `failed`), plus `reason` when failed; see `managers/NpcPlanManager/README.md` |
| `npc_plan.step.status` | `playthrough_id`, `session_id`, `operation_token` | the same as apply, after the game moved the step on; `not_held` for a token it does not hold |
| `npc_plan.step.release` | `playthrough_id`, `session_id`, `operation_token` | the same three ids and `released` |
| `bgl.letter.status` | `playthrough_id`, `session_id`, `letter_id` (a JSON integer) | that letter only: the same scope and `letter_id`, plus `receipt` (`queued` or `observed`), `observed_delivery`, `player_holding` and `courier_holding`. This read does not place a note |

## Plugin pushes

`managers/PluginManager/GameBridge.php` sends what plugins push to the
game: `plugin.notify`, `plugin.comment`, `plugin.turn`, `plugin.action`, `plugin.mod_event`,
`plugin.override`, `plugin.say`, `plugin.interrupt`, `plugin.letter`, `plugin.director`
and `plugin.core_event` (core happenings for plugins that list them in
`game_events`), with a 2-second limit. Every call carries
`playthrough_id`, `session_id`, `plugin_id` and `request_id`; the game
drops a push for a load it no longer plays and answers `{"accepted": true}`
at once, before doing the work. The fields of each method are in
CHIM [`client/docs/plugins/`](../../../client/docs/plugins/README.md) ("Talking to the game") and the PR that added them.

## Background Life encounters and courier

notify-server allows these methods in `RPC_METHODS` in `bin/notify-server.php`. The required parameter names checked there are `playthrough_id`, `session_id` and `request_id` for `bgl.encounter.observe`; `playthrough_id`, `session_id` and `operation_id` for `bgl.encounter.apply` and `bgl.encounter.loot`; `playthrough_id`, `session_id` and `letter_id` for `bgl.letter.queue` and `bgl.letter.status`; and `playthrough_id`, `session_id` and `request_id` for `bgl.letter.collect`. Each is also in `NEWEST_GAME_ONLY_METHODS` in that file, so an answer is kept only from the socket the call went to while that socket is still the newest connected game.

`managers/BglManager/BglEncounterBroker.php` builds the encounter calls. Both writes include `allowed` and
`observation_id` from the last check of the pair. Apply also identifies the
other actor in `other`. A revoked write can only retrieve an existing receipt.
The game returns the native `gamets` with each receipt. See
[encounters](../BglManager/README.md#encounter-consent).

`workers/BglLife/BglLifeWorker.php` (`resumeCourier` and `sendCourier`) sends `bgl.letter.queue` with the active playthrough, session, letter id, title and body only while model requests are on and the author's Background Life and Send Letters are on. That includes a replay of a letter this load already queued. While the pause is on or those switches are off, and the latest courier read still says the letter is queued, `observeCourier` sends `bgl.letter.status` with the same scope and letter id and no title or body. A receipt is stored only when the answer repeats that scope and letter and is either `receipt` `queued` with `observed_delivery` false and `courier_holding` true, or `receipt` `observed` with `observed_delivery` true. The letter row stays `delivery` `stored`. Receipts are `core_bgl_letter_courier_receipt`, written by `core/dbmanager/dao/BglDAO.php` (`acknowledgeCourier`). Who may be dispatched, and which older letters are left stored, is in `managers/BglManager/README.md`. The game still answers an older status read that names only the playthrough and session. That read returns the whole pool and does not place a note. The worker does not send it.

`workers/BglLetters/BglLettersWorker.php` sends `bgl.letter.collect` for the letters the player wrote to NPCs. `request_id` is `courier-<first letter id>` and stays the same while that trip lasts, so the game sends one courier and answers the repeats from it: `pending` while the courier walks, `collected` once it took the letters and the fee (the game decides what a player who cannot pay gives), `failed` when it cannot reach the player. An answer for another scope or request, or one not well formed, is read as `pending`. `unknown_method` and `bad_params` are read as a game without a courier, and the letters go without one.

## Active quests

`GET /api/v1/quests/active` shows the UI the player's tracked Skyrim quests
and their displayed objectives, asked live from the game
(`managers/ContextManager/ActiveQuestsRead.php`). It is answered before any
plugin hook, for any browser that reaches the server, takes no query parameters (`400`) and is never cached.

The scope is the active playthrough and the load session last recorded on it
(`core_playthrough.companion_comment_session`), read once without a lock. One
call is sent with them and a new `request_id`, all canonical lowercase UUIDs;
the game has 2 s and the whole wait 2.5 s. The game answers:

```json
{ "playthrough_id": "…", "session_id": "…", "request_id": "…", "complete": true,
  "quests": [{ "plugin": "Skyrim.esm", "form_id": "00012345", "name": "Example Quest",
               "objectives": ["Reach the example place"] }] }
```

with exactly these fields. `form_id` is the plugin-local FormID as eight
uppercase hex digits in the 24-bit form space (`00000001` to `00FFFFFF`);
`plugin` and `name` are plain text of 1 to 256 bytes; every quest has at least
one objective, appears once, and the objectives, plain text of 1 to 512 bytes,
total at most 10 and 2500 bytes. Plain text is the game's own rule: strict
UTF-8, not blank, with no `<`, `>` or C0, DEL or C1 control character; other
characters, such as joiners in localized text, are kept. notify-server passes
an answer only from the socket the call went to, and for this method only
while that socket is still the newest connected game; a successful one must
also echo the three IDs. A dropped answer leaves the call to time out. The
server checks the rest, then reads the session again and drops an answer for
a load that is no longer current.

The answer is `200 {"checked_at": "<UTC ISO 8601>", "complete": …, "quests": […]}`
with no IDs. An empty complete list means no tracked quest shows an
objective. `complete: false` is a partial list, and can be empty too: the game
reached a bound first, or left out every quest it found. Anything else is
`503 {"error": "unavailable", "code": …}` with no quests, `code` being
`no_active_session`, `session_changed` (also when the game is already playing
another load, `session_mismatch`), `timeout`, `not_connected` (also when
notify-server is unreachable, answers unexpectedly or is too old to know the
method), `unsupported` (the game does not know the method, `unknown_method`,
or runs an unsupported runtime, `unsupported_runtime`), `game_error`,
`invalid_reply` or `server_error` (any other fault in the server). The game's
own error text is never returned. Nothing is stored, and no older or stored
objectives are used instead.

## Player summary

`GET /api/v1/player-summary?playthrough_id=<uuid>` shows the Settings Player
page the current load's name, inventory, condition and skills
(`managers/ContextManager/PlayerSummaryRead.php`). It is answered before any
plugin hook, for any browser that reaches the server, takes that one query (`400` for
anything else, including a non-canonical id) and is never cached.

The requested id must be the active playthrough. Its load session is
`core_playthrough.companion_comment_session`, read once without a lock. Any
other playthrough, or no current load, is `200 {"state":"inactive"}` and does
not call the game. One call is sent with that playthrough, session and a new
`request_id`. The game has 2 s and the whole wait 2.5 s. notify-server passes
an answer only from the socket the call went to, and only while that socket
is still the newest connected game; a successful one must echo the three IDs.
There is no unscoped inventory call in its place. The session is read again
afterwards, and a load that moved is `inactive`.

A valid answer is projected to `200 {"state":"available", ...}` with `name`
only when the game sent one, `inventory` (`items` of `name`, `count` and
`equipped`, `gold`, `truncated`; at most 500 stacks, with gold unknown when the game cuts the list), `stats` (`level`,
`health`, `stamina`, `magicka`, each meter `current` and `maximum`) and
`skills` (the eighteen actor skills, shown by their labels, `base` and
`current` only when finite). Anything else the game does, including an older
game that does not know the method, is `200 {"state":"unavailable"}`. The
internal reason is logged and not returned. Nothing is stored.

Lifetime journal counters are not part of this read. The native facility is
the existing Papyrus `CaptureSkyrimStats` report, which is asynchronous and
stored on save or load (`skyrim.stats`). There is no synchronous counter read
on this call, and this route does not reuse the stored snapshot.

## NPC info

`POST /api/v1/npc-info` reads one active managed NPC's level, scale, condition
and skills from the game, and spells when that game sends them
(`managers/ContextManager/NpcInfoRead.php`). It is
answered before any plugin hook, for any browser that reaches the server. The body
must be JSON from a page of this server (`X-Chim-Request: npc-info`,
otherwise `403 invalid_origin`) and must be exactly `playthrough_id`,
`session_id` and `character_id`. Anything else, including a plugin, refid,
rid or request id supplied by the browser, is `400`. The answer is never cached.

The two ids must be the active playthrough and its current load session
(`core_playthrough.companion_comment_session`), read once without a lock. Any
other load is `200 {"state":"inactive"}` and does not call the game. The
character must be one active NPC with exactly one canonical plugin and local
FormID. The player, a runtime alias, a second placed reference, a link owned
by another character, and an NPC that is missing or inactive are
`200 {"state":"unavailable"}`. One call is sent with the load, a new
`request_id`, and that plugin and refid. The game has 2 s and the whole wait
2.5 s. notify-server passes an answer only from the socket the call went to,
and only while that socket is still the newest connected game; a successful
one must echo the five fields. The session and the actor link are read again
afterwards. A load that moved is `inactive`. A link that moved is `unavailable`.

A valid answer is projected to `200 {"state":"available", ...}` echoing
`playthrough_id`, `session_id` and `character_id` to the browser. The server
also keeps `request_id`, `plugin`, `refid` and the returned `rid`; those four
are not in the browser body. `stats` may contain `level` (a whole number from
1 to 65535), `scale` (a finite number greater than 0 and at most 100) and
`health`, `magicka` and `stamina`, each `{current, maximum}`. `skills` lists
only the eighteen actor skills by their names (`one_handed` through
`enchanting`), each with `base` and `current` only when finite. A missing or
null reading is left out. Nothing unread is filled with zero.

`spells` is optional on the game's answer. Omitted or null means this game
did not send a spellbook; the stats and skills are still returned and the
browser body has no `spells`. When present it is
`{"complete": bool, "items": [...]}` with at most 128 items. Each item is
`name`, `plugin`, `base_id`, `casting` and `delivery`. `name` is ordinary
UTF-8, not blank, and at most 160 bytes. `plugin` is already canonical.
`base_id` is an uppercase eight-digit local FormID (`00` plus six hex digits,
never zero); a raw runtime ID is refused. The same plugin and `base_id` may
appear once. `casting` is `concentration`, `fire_and_forget`, `constant`, or
null. `delivery` is `self`, `contact`, `aimed`, `target_actor`,
`target_location`, or null. `complete` true and `items` `[]` means no spells
are known. `complete` false means the list is only part of what the game
found. A spellbook that breaks any of those bounds refuses the whole answer.

The browser body is `stats` (an object) and `skills` (an array), then `spells`
only when a book was kept. Anything else the game does, including an older
game that does not know the method, is `200 {"state":"unavailable"}`. The
internal reason is logged and not returned. Nothing is stored.

## NPC schedule

Server code asks the running game through `ScheduleBroker`. Each of the four
calls is sent once. `clock` names the playthrough and the load session. When
the game answers successfully, notify-server adds `witness` beside that result.
That witness is the one it already keeps for the socket the call was sent to.
It is not put in the parameters, and it is not added to the game's result.

`apply` also sends `mode` and `until_gamets`. The mode is `travel` or `stay`.
`until_gamets` is null for travel. For stay it is an integer after the gamets
`clock` returned and at most two game days (20000000) ahead. The broker checks
that pair before the call is sent. The clock's gamets is the bound for the
check. The game's parameters are the load, the token, the actor, the marker,
the mode and `until_gamets`.

`apply`, `status` and `release` send that same witness beside their parameters.
notify-server forwards the call only when the witness still belongs to the
newest game that has finished its handshake. The game's frame does not contain
the witness. A successful answer is kept only when it comes from that same
socket, that socket is still the newest, and the result repeats the
playthrough, the session and, for a task, the operation token. A success from
a replaced socket, or for another load or token, is dropped and the call then
times out. No game, or a witness that is no longer current, fails before the
game is asked. The call is not sent again.

## notify-server

Calls waiting for the game are kept only in notify-server's memory, never in
the database. Each one is answered and forgotten when the game answers, when
its time limit passes, or at once when the game disconnects; the table is
checked at least once a second. Only one WebSocket client is expected, the
game; calls go to the newest connection.

## Trying it without the game

`bin/dialogue-websocket-listener.php` answers `rpc.request` with fake data:

```
php bin/notify-server.php &
php bin/dialogue-websocket-listener.php --ws=tcp://127.0.0.1:8101 [--rpc-delay-ms=1500] &
curl -d '{"method":"actor.inventory.get","params":{"plugin":"Skyrim.esm","refid":"0001A694"}}' http://127.0.0.1:8102/rpc
```

`tests/GameRpc/GameRpcClientTest.php` runs the same path end to end.
