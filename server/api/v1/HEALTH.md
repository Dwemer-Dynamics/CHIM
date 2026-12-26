# Health route and server build identity

`GET /api/v1/health` answers at once, without the database. Besides
`"status": "ok"` it names the running server build and the plugin protocol it
speaks, so the plugin can tell which server it reached:

```json
{
  "status": "ok",
  "server": {
    "version": "unknown",
    "product_version": "4.0.0",
    "protocol": 1,
    "min_client_protocol": 1,
    "capabilities": {
      "actor_power_observation": true,
      "combat_bark": true,
      "director_scene_notes": true,
      "nearby_equipped_items": true,
      "scene_observation": true,
      "npc_perception": true,
      "nearby_actor_factions": true,
      "dialogue_target_equipment": true,
      "inline_narration_parts": true,
      "inline_narration_part_receipts": true,
      "narrator_sync_authored": true,
      "action_receipts": true,
      "inspect_surroundings": true,
      "check_inventory": true,
      "end_conversation": true,
      "sheathe_weapon": true,
      "come_closer": true,
      "equip_gear": true,
      "remove_gear": true,
      "toast": true,
      "forgive_crime": true,
      "open_inventory": true,
      "accept_gift": true,
      "add_bounty": true,
      "pay_bounty": true,
      "training": true
    }
  }
}
```

The fields are additive: `status` is unchanged and stays first, so a reader
that only checks it, or only checks that the route answers, works as before.
The other health routes (`health/db`, `health/internal`,
`health/api-keys-configured`, `health/npcs-available`, `health/llm`) are
separate from the build check and carry no build fields.

`GET /api/v1/health/db` returns 200 only when the database has the expected migration
history and the required schema and data checks pass. It returns 503 on connection,
history or readiness failures. Run `php bin/migrate.php` under the maintenance
procedure in [server releases](../../SERVER-RELEASES.md) before restarting workers.

## Product version and build identity

The tracked product SemVer is reported as `server.product_version`. It is used
to identify the release. The existing `server.version` field remains the build
stamp used by the native handshake. See [server releases](../../SERVER-RELEASES.md).

`lib/ServerBuild.php` reads `build-info.json` at the project root on each
request to this route. The file is at most 4 KiB, so a new stamp shows on the
next request without restarting Apache:

```json
{ "version": "git-be9d6b8c1f2a" }
```

The build stamp is ignored by Git. Release packages carry their own stamp.
Manual installations stamp the checkout's Git revision as shown in step 6 of
`install.txt`. Run from the project directory before live use:

```sh
rev="$(git rev-parse --short=12 HEAD)" && [ -n "$rev" ] \
    && printf '{"version":"git-%s"}\n' "$rev" > build-info.json.tmp \
    && mv build-info.json.tmp build-info.json
```

If git fails (not a checkout, or git is missing) nothing is written and an
earlier stamp, if any, stays; fix the checkout and run it again. The same revision always gives the same stamp. The rename replaces the file in
one step, so a request never reads half of it. Run the step again after every
update of the checkout: a stamp left from an earlier revision still names that
revision. Local changes that are not committed are not marked in the stamp.

A checkout without the file reports `"unknown"`. A file that cannot be read,
is over 4 KiB, is not a JSON object, or whose `version` is not 1 to 64 letters,
digits and `. _ + -` (starting with a letter or digit) also reports
`"unknown"` and logs `server_build_file_unusable`. The server never runs Git
to find a version. Apart from this one small file the route still reads
nothing: no database, no configuration file.

## Protocol numbers

- `protocol`: the protocol this server speaks with the plugin, a whole number
  from 1. It is raised only for a change an older plugin cannot follow; added
  fields and routes do not raise it.
- `min_client_protocol`: the oldest plugin protocol this server still serves,
  from 1 up to `protocol`.

Both live in `ServerBuild` (`PROTOCOL`, `MIN_CLIENT_PROTOCOL`). The plugin
holds its own pair, its protocol and the oldest server protocol it supports.
They are compatible when the server's `protocol` is at least the plugin's
oldest supported server protocol and the server's `min_client_protocol` is at
most the plugin's protocol.

## Capabilities

`server.capabilities.distro_assistant` is `true` on a server with the distro assistant routes
(`assistant/game`, `assistant/audio`, `assistant/cancel`, `assistant/transcribe`; see
`managers/AssistantManager/README.md`). `server.assistant` is `{enabled, in_game, name}`. The assistant has no
settings, so it is always `{"enabled": true, "in_game": true, "name": "Assistant"}` and the health route still
opens no database; the plugin shows that name and never a fixed one.

`server.capabilities.assistant_game_actions` is `true` on a server whose `assistant/game` route takes
`game_actions: true` and may then answer with `action`: one narrator action result (give an item, give
gold, teleport) that the plugin runs on the game thread as it presents the answer, with no confirmation.
A plugin sends `game_actions` only when this flag is `true`, so older plugins and older servers keep working.

`server.capabilities.assistant_console` is `true` on a server whose `assistant/game` route takes
`console: true` and may then answer with `console`: a list of up to 20 Skyrim console commands, any verb, that the
plugin runs in order on the game thread as it presents the answer, with no confirmation. A plugin sends `console` only
when this flag is `true`, so older plugins and older servers keep working.

`server.capabilities` names optional request fields this server knows how to
handle. Adding a capability does not raise `protocol`. The server advertises:

- `server.capabilities.actor_power_observation`: `true` on a server whose
  dialogue route reads `actor_power_observation` from a direct player turn,
  validates it against that turn, and removes it from the body before the body
  is stored, logged or passed to request and prompt hooks (`api/index.php`,
  `api/v1/dialogue/request.php`). An older server does not know the field and
  stores it with the rest of the request, so it must never receive it.
- `server.capabilities.combat_decide_first`: `true` on a server that reads
  `combat_decide_first: 1` on a direct line and, in a fight, decides attack,
  surrender, consume, equip_gear and cast_known_spell before the reply
  (`CombatDecision`). Attack and surrender decided this way carry
  `combat_direct: 1` and run without the game's confirmation. An older server
  never sends `combat_direct`, so the game keeps asking.
- `server.capabilities.combat_bark`: `true` on a server whose dialogue route
  answers a `dialogue.combat_bark` request on its own, keeping only the bark's
  fields and none of the request filters, observations or quest binding of an
  ordinary turn, and whose cancel route accepts `combat_bark_only: true`
  (`api/index.php`, `api/v1/dialogue/combat-bark.php`,
  `api/v1/dialogue/cancel.php`). An older server would treat the bark as an
  ordinary dialogue request.
- `server.capabilities.npc_auto_greeting`: the JSON literal `true` on a server that
  admits `dialogue.npc_greeting` on `POST /api/v1/dialogue/request`, queues it
  in the companion-comment slot, returns `result.kind` `npc_greeting`, accepts
  `npc_greeting_only: true` on cancel, and keeps the lease.
  An older server would treat the request as an ordinary dialogue turn, so the
  game sends it only after this value is `true`.
- `server.capabilities.continue_speaking`: the JSON literal `true` on a server
  whose `dialogue/observe` route answers `dialogue.input_mode` `continue` with
  no text or observation. An
  older server refuses that input mode with 400.
- `server.capabilities.continue_scene_note`: the JSON literal `true` on a server
  whose Continue Speaking turn accepts `dialogue.scene_note`, the `chain_id` of
  a Director scene note of the same load, and has the NPC react to that note
  (the chat's Inject & Chat). An older
  server ignores the field and only carries the conversation on.
- `server.capabilities.chat_delivery_extras`: the JSON literal `true` on a server
  whose `dialogue.request` accepts `dialogue.speech_mode` `close`,
  `dialogue.player_mood_custom` and a game-sent `rechat_mode` of `group` or
  `random`. An older server refuses
  `close`, `group` and `random` with 400, so the game sends them only after
  this value is `true`.
- `server.capabilities.auto_chat_suggestions`: when true, the chat can call
  `POST dialogue/suggestions` to preview two player lines in Auto Chat mode.
  Without it the game keeps typed Auto Chat and never requests previews.
- `server.capabilities.auto_chat`: the JSON literal `true` on a server whose
  `dialogue.request` accepts `dialogue.auto_chat` and answers the player line
  it writes from the typed instruction. An older server
  refuses the field with 400, so the game sends it only after this value is
  `true`. A line no player line could be written for is refused with 409
  `{"error": "auto_chat_unavailable"}`.
- `server.capabilities.player_compliance`: the JSON literal `true` on a server
  whose `dialogue.request` accepts `dialogue.compliance` `obey` on a direct
  player line (`input_mode` `standard` or `voice`), the chat's Cheat Mode. The
  NPC acts the text out as the player's direction, using only the actions already
  offered on that turn; no action is added, and the text is never voiced, shown
  or recorded as a player line. An older server ignores or refuses the
  field, so the game sends it only after this value is `true`.
- `server.capabilities.cheat_console` is retired and no longer reported: Cheat
  Mode is never offered a console command. Console commands are the in-game
  assistant's (`server.capabilities.assistant_console`).
- `server.capabilities.npc_hypnosis`: the JSON literal `true` on a server that
  answers `POST /api/v1/npc/hypnosis` (the chat's Hypnosis): `npc.hypnosis.apply`
  rewrites the addressed NPC's personality, speech style and active goals from the player's
  instruction and saves them as a new profile revision, and `npc.hypnosis.undo`
  restores the profile from before while nothing changed since. See
  [NPC Hypnosis](../../managers/CharacterManager/README.md#npc-hypnosis). An older
  server answers 404, so the game offers Hypnosis only after this value is `true`.
- `server.capabilities.smart_wait`: the JSON literal `true` on a server whose
  `context/event` route accepts a root `smart_wait` object `{"text"}` on a
  finished, uninterrupted, identified `time.skip` wait (the chat's Smart Wait
  mode), and whose `narrator/checkpoint` `generate` accepts `smart_wait`
  `{"request_id"}`: the selected private narrator then tells only the player
  what happened during that wait (see
  [Automatic NPC diaries after waiting, "Smart Wait"](../../managers/Diary/WAIT.md#smart-wait)).
  An older server refuses both with 400, so the game sends them only after this
  value is `true`.
- `server.capabilities.player_song`: the JSON literal `true` on a server that
  answers `POST /api/v1/music/perform` (the chat's Perform mode): the player
  names a topic, the bard pipeline writes and records a song, and a
  `player_song` message brings it to the game for the player's character to
  perform (see [Bard performances, "Perform mode"](../../managers/Bard/README.md#perform-mode)).
  An older server answers 404, so the game offers Perform only after this value
  is `true`.
- The private narrator's checkpoint route (`POST /api/v1/narrator/checkpoint`,
  see `managers/Narrator/NarratorCheckpoints.php`) adds six flags, each the
  JSON literal `true`:
  - `server.capabilities.narrator_skip_status`: `generate` with `trigger.kind`
    `welcome`, `random` or `bored` may answer HTTP 200
    `{"status":"skipped","reason":<code>}` instead of an error. The codes are
    `bored_miss`, `combat_bark`, `busy`, `cooldown`, `disabled` and
    `gate_unavailable`. Nothing is claimed for a skip, so a skipped bored
    moment can still go to an NPC. The game honours a `skipped` answer whatever
    the flags say.
  - `server.capabilities.narrator_cancel`: the route accepts exactly
    `{"action":"cancel","playthrough_id","session_id","operation_id"}` and
    answers 200 `{"cancelled": true|false}`; false for an unknown operation, one
    already published, or one another load claimed. It is idempotent. A
    cancelled operation never appends history, a manifest child or voice, and
    its `reply` is 409.
  - `server.capabilities.narrator_retire`: the route accepts exactly
    `{"action":"retire","playthrough_id","session_id","parent","operation_id","narrator_id"}`,
    answered like `select` with the child manifest, which leaves the narrator
    out of `narrators` (its history stays stored). Retiring the selected
    narrator selects the shipped narrator
    (`6e617272-6174-4f72-8d65-6661756c7401`) when it is an ordinary entry, else
    nothing. The shipped narrator cannot be retired (409). The Narrators page
    can also retire an authored narrator offline; the next `sync_authored`
    applies it.
  - `server.capabilities.narrator_triggers`: the server handles the welcome,
    random and bored triggers and the quest comment narrator fallback.
  - `server.capabilities.narrator_books`: the server handles `book` and
    `book_summary` on `generate`.
  - `server.capabilities.narrator_prompt_texts`: the server stores the seven
    narrator prompt texts (`narrator_context`).

  The game sends `cancel` and `retire` only when their flag is `true`. A
  missing `narrator_triggers`, `narrator_books` or `narrator_prompt_texts`
  does not stop the game sending those requests, because older servers handle
  them without the flags; it only changes the game's message on a 400.
- `server.capabilities.event_comments`: the JSON literal `true` on a server whose
  `dialogue/request` route accepts `dialogue.event_comment`, one nearby NPC's
  comment on a player level-up, learned shout or Word of Power, or bleedout (see
  [ConfigManager, "Game event comments"](../../managers/ConfigManager/README.md#game-event-comments)).
  An older server refuses the type, so the game asks only after this value is `true`.
- `server.capabilities.event_comment_candidates`: the JSON literal `true` on a
  server that accepts `candidates` (1 to 8 NPCs with `rid`, `character_id`,
  `distance`, `follower` and optional `sees_player`) and `details` on
  `dialogue.event_comment` and picks the speaker itself. The `dialogue.result`
  names the chosen `speaker_rid`; the game plays it only for an offered NPC.
- `server.capabilities.event_comment_types`: the list of event names this
  server comments on, in rank order. The game holds and sends only these.
- `server.capabilities.take_held_item`: the JSON literal `true` on a server
  that, on a direct line carrying the integer flag `take_held_item: 1` and
  `held_item` `{"rid", "name"}` (the object the player holds with the grab key),
  tells the NPC what the player holds, offers the action `take_held_item` and
  publishes `dialogue.action` with `result.take_held_item` `{"item_rid"}`.
  The game sends the flag only after this value is `true`.
- `server.capabilities.narrator_actions`: the JSON literal `true` on a server
  that reads `narrator_actions` (a list of `narrator_spawn_item`,
  `narrator_give_gold` and `narrator_teleport`) on a narrator checkpoint
  `generate` answering the player's own line, and may then publish one
  `narrator.action` for the game to confirm (see
  [ActionsManager, "Narrator actions"](../../managers/ActionsManager/README.md#narrator-actions)).
  The game sends the list only after this value is `true`.
- `server.capabilities.narrator_npc_actions`: `true` on a server that also reads
  `narrator_teleport_npc` and `narrator_spawn_npc` in that list and answers the checkpoint action
  `spawn_npc`. The game lists them only after this value is `true`.
- `server.capabilities.director_scene_notes`: `true` on a server that accepts
  `dialogue.director.note` on `POST /api/v1/dialogue/director-note` and keeps
  its text from request hooks.
  An older server answers that route with 404 only after its request hooks
  saw the body, so the game sends a note only on the same `true` rule as below.
- `server.capabilities.director_scene`: `true` on a server that accepts
  `dialogue.director.scene` on `POST /api/v1/dialogue/director-scene`,
  publishes one checked plan on `dialogue.director.scene` with each line's
  `audio_file`, and accepts a spoken line on
  `POST /api/v1/dialogue/director-scene/line`.
  The plan route does not dispatch actions. The line route prepares the
  existing argument-free `dialogue.action` envelopes for that line,
  `follow_actor` or `inspect` only when that actor's scene offer included
  grounded targets and the stored fields still match, and `rent_room` only
  when that actor's scene offer was the integer `1`, a fee was frozen from
  the existing rent policy, and `RentRoomAction::quoteFor()` still seals that
  fee. An older
  server answers that route with 404 only after its request hooks saw the
  body, so the game sends a scene only after this capability is `true`.
- `server.capabilities.director_scene_sleep`: the JSON literal `true` on a
  server that accepts integer `sleep_orders: 1` and `action_receipts: 1`
  together with `companion_orders` on one actor in a
  `dialogue.director.scene` roster, and may list `go_to_sleep` for that actor.
  `director_scene`, `sleep_orders` and `action_receipts` do not imply this. A
  server that advertises those three and not `director_scene_sleep` still
  answers 400 when the roster carries the per-actor sleep flags. The game
  sends those flags only when this value is `true`. A missing value, `false`,
  `1`, `"true"` or any non-boolean leaves the flags off. Direct-line and
  single-actor Director sleep stay on `sleep_orders` and `action_receipts`.
- `server.capabilities.conversation_settings` enables the conversation settings
  snapshot and the nearby NPC opener. Without it, new clients disable follow-ups
  and automatic conversations. Requested scenes remain separate.
- `server.capabilities.dialogue_target_equipment`: `true` on a server whose
  dialogue route reads `dialogue_target_equipment` (the addressed NPC's own
  equipped items) from a direct player turn, validates it against that turn
  and NPC, and removes it from the body before the body is stored, logged or
  passed to request and prompt hooks.
  It is independent of `nearby_equipped_items`; the game sends the field only
  on the same `true` rule as below.
- `server.capabilities.time_skip_nearby`: the JSON literal `true` when native
  may send `diary_nearby` on a completed identified `time.skip`. The list is an
  observation, distinct from recipients, and is kept only for an accepted local
  diary job. Any other health answer leaves `diary_nearby` out. It is
  independent of `nearby_equipped_items`.
- `server.capabilities.inline_narration_parts`: `true` on a server whose
  dialogue route reads `inline_narration_parts` from a dialogue request and,
  when it is the JSON literal `true` on an NPC's ordinary direct answer to the
  player's typed or spoken line, may answer with `result.presentation_parts`
  (`api/v1/dialogue/request.php`, `managers/ListenerManager/InlineNarration.php`).
  It names the supported request field and answer shape, not the saved
  choice: it is `true` even while `dialogue.inline_narration.mode` is
  `disabled` (Off, the default). Off keeps every reply as one speech line and
  does not ask for a stage direction. On ordinary direct and Rechat answers, Off
  drops marked directions and parenthetical asides when `dialogue.inline_narration.strip_npc_marks`
  is on (the default). Cleanup, mode (`dialogue.inline_narration.mode`) and
  marked history (`dialogue.inline_narration.preserve_in_context`, default `false`)
  are Global only.
  All three settings use the generic settings routes. An inactive or invalid
  mode, a non-boolean effective flag, or a failed read keeps single speech lines.
  Journal, book, observation and scene turns are never changed.
  A direct request without `inline_narration_parts`, or with anything but `true`,
  still uses the single-speech payload without presentation parts.
  In Off mode known-emote removal does not depend on that flag. Rechat uses
  parts only when the root request also sends `inline_narration_part_receipts`
  as `true`; a continuation repeats both flags and may send a fresh
  `inline_narration_checkpoint`. In `narrator` mode a request that names that
  checkpoint, with or without receipts, uses the selected narrator's
  stored voice and profile from that checkpoint in the same playthrough, and a
  receipt-capable request without one leaves the direction as text. A blank
  configured voice uses that selected narrator connector's default voice. Only
  a direct request with parts that names no checkpoint and asks for no receipts
  uses the Global TTS
  connector and its default voice. An unavailable selection, profile connector, or audio file
  leaves the direction as text.
  NPC mode speaks the direction in the NPC's voice. Text only shows it.
  Enabled modes ask for one optional leading direction; Off does not.
  The saved mode values, in order, are `disabled`, `text_only`, `npc` and
  `narrator` (Off, Subtitles only, NPC voice, Narrator voice).
- `server.capabilities.inline_narration_part_receipts`: `true` when a multipart
  reply that opted in can be closed by one `dialogue.spoken` whose
  `presentation_parts` lists `audio_completed`, `subtitle_completed` or `none`
  in the published order. Such a result sets
  `result.inline_narration_part_receipts` to `true` and does not carry the
  server's proof. `subtitle_completed` completes a part even when audio was
  attached; `audio_completed` is accepted only then. `none` is incomplete.
  A full mark is `spoken`. Rechat continues only when that proof includes
  delivered NPC speech. A direction-only line and a partial mark (`skipped`)
  do not advance Rechat or qualify a quest. History keeps only the proved
  eligible text, and a direction is never quest evidence. The pending line
  stores no source text until that receipt. A duplicate or a receipt from an
  earlier load changes nothing. A request that did not opt in to receipts
  keeps the previous single `dialogue.spoken` status. The game sends the
  field only on the same `true` rule as below.
- `server.capabilities.narrator_sync_authored`: the JSON literal `true` when
  this server accepts `sync_authored` on the narrator checkpoint route for the
  exact parent the game names. JSON `false` means the game must not call it.
  A missing key, a non-boolean (`1`, `"true"`, `null`), a missing or non-object
  `capabilities` value, and a legacy, mismatch or malformed health answer mean
  the same: do not call it. The action and this flag were introduced together,
  so a server that omits the key has no `sync_authored` to probe. The game does
  not send a compatibility request in that case, and it does not apply a child.
- `server.capabilities.action_receipts`: `true` on a server that reads
  integer `action_receipts: 1` from an original direct player line, removes it
  before the body is stored, logged or passed to request hooks, and may set
  top-level integer `action_receipt: 1` on a core `inspect`, `inspect_surroundings`,
  `check_inventory`, `end_conversation`, `sheathe_weapon`, `come_closer`, `equip_gear`, `remove_gear`, `forgive_crime`, `open_inventory`, `accept_gift`, `add_bounty`, `pay_bounty`, `training` or companion-order `dialogue.action` from that line. The game then reports one terminal outcome
  to `POST /api/v1/dialogue/action-receipt`. An older server does not know the
  field. The game sends it only on the same `true` rule as below.
- `server.capabilities.npc_perception`: the JSON literal `true` on a server that
  reads `npc_perception` (an NPC's point-of-view scan: `{owner_rid, cell?, tags}`) on a
  request for that NPC's reply: `dialogue.request` (owner `routing.listener_rid`),
  `dialogue.rechat` (owner `responder_rid`) and `dialogue.companion_comment`,
  `dialogue.npc_bored` and `dialogue.event_comment` (owner `speaker_rid`). The server stores the scan for the active playthrough's
  current load and strips it from the dialogue body before anything else reads it.
  Each tag is `{name, category, distance, bearing, height, flags, rid?, leads_to?}`
  with the allowlists in `managers/VisionManager/NpcPerception.php`; at most 24 tags
  and 8 KiB. An older game omits the field.
  A tag may carry `base: {plugin, baseid}` (the object's base form) so the server can
  add a short note on what it is for. `GET /api/v1/vision/policy` also answers
  `perception_image` (`off`, `shared` or `blink`): whether the game may send a picture of
  the NPC's view to `POST /api/v1/vision/describe` with `X-Chim-Vision-Mode: perception`,
  `X-Chim-Subject-Rid`, `X-Chim-Gamets` and optional `X-Chim-Perception-Marks`
  (`[{name, x, y}]`, 0 to 1 from the top left).
- `server.capabilities.scene_observation`: the JSON literal `true` on a server
  that reads `scene_observation` (the speaker's state, the player's look and, on
  lines without a player utterance, the scene) and the state flags on actor rows.
  The game sends them only on this `true`. See
  [Scene observation](../../managers/ContextManager/SCENE-OBSERVATION.md).
- `server.capabilities.inspect_surroundings`: the JSON literal `true` on a
  server that reads integer `inspect_surroundings: 1` from an original direct
  player line, removes it before the body is stored, logged or passed to
  request hooks, and may publish `dialogue.action` with
  `result.action` `inspect_surroundings` and `result.inspect_surroundings`
  `true`. An older server has no such field. An older game omits the flag, and
  targeted `inspect` is unchanged.
- `server.capabilities.check_inventory`: the JSON literal `true` on a
  server that reads integer `check_inventory: 1` from an original direct
  player line, removes it before the body is stored, logged or passed to
  request hooks, and may publish `dialogue.action` with
  `result.action` `check_inventory` and `result.check_inventory`
  `true`. The game reads the answering NPC's inventory fresh, including counts
  and equipped state. The donor's optional item name is ignored by native code,
  so the server sends no target, item or amount. `ListInventory` is an alias of
  donor `CheckInventory` and is not a second action. An older server has no such
  field. An older game omits the flag. Targeted `inspect` and
  `inspect_surroundings` are unchanged.
- `server.capabilities.sheathe_weapon`: the JSON literal `true` on a server
  that reads integer `sheathe_weapon: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `sheathe_weapon` and
  `result.sheathe_weapon` `true`. The result has no target, amount or closing
  message id. The native peer checks that the answering actor is still a drawn,
  awake, conscious follower before it sheathes. An older server has no such
  field. An older game omits the flag.
- `server.capabilities.come_closer`: the JSON literal `true` on a server
  that reads integer `come_closer: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `come_closer` and
  `result.come_closer` `true`. The result has no target, amount, cooldown or
  closing message id. The client walks that NPC toward the player. The donor
  seed pins cooldown 120 in-game seconds from the published action, for that
  character and playthrough. Publication starts the hold. Older clients
  omit the flag and receive no offer.
- `server.capabilities.use_soulgaze`: the JSON literal `true` on a server
  that reads integer `use_soulgaze: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `use_soulgaze` and
  `result.use_soulgaze` `true`. The result has no target, amount, cooldown or
  closing message id. The action is listed only when
  `actions.use_soulgaze.authorized` is on and the listener has a vision
  connector. The hold is 300 in-game seconds from the published action, for
  that character and playthrough. The JPEG is a later
  `POST /api/v1/vision/describe` and does not start a follow-up line. Older
  clients omit the flag and receive no offer.
- `server.capabilities.toast`: the JSON literal `true` on a server that
  reads integer `toast: 1` from an original direct player line, removes it
  before the body is stored, logged or passed to request hooks, and may
  publish `dialogue.action` with `result.action` `toast` and `result.toast`
  `true`. The result has no target, amount, cooldown, closing message id or
  completion field. Publishing it does not mark `action_receipt` and does not
  mean the idle finished. The native peer checks that the answering actor is
  standing and awake. The donor seed at HerikaServer `015c076e` pins cooldown
  60 in-game seconds from the published action, for that character and
  playthrough, on the same issued timeline as come closer and stored as
  action `toast`. Older clients omit the flag and receive no offer.

- `server.capabilities.remove_gear` must be JSON `true` for the game to send integer
  `remove_gear: 1` on a direct line. The listener must be outside combat and have a worn
  `listener_inventory` row with `wear_slots`. Missing or false leaves the flag off.
- `server.capabilities.equip_gear`: the JSON literal `true` on a server
  that reads integer `equip_gear: 1` from an original direct player line,
  next to `dialogue_actions: 1`, removes it before the body is stored, logged
  or passed to request hooks, and may publish `dialogue.action` with
  `result.action` `equip_gear` and `result.equip_gear` set to the offered
  `{base_rid, base_plugin}`. The form comes from the fenced listener inventory.
  The native peer equips that form on the same actor and does not create an
  item. An older server has no such field. An older game omits the flag.

- `server.capabilities.forgive_crime`: the JSON literal `true` on a server
  that reads integer `forgive_crime: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `forgive_crime` and
  `result.forgive_crime` `{faction_rid, faction_plugin}`. The faction is copied
  from that line's fenced guard bounty when the known total is positive and
  the active manifest owns it. The result has no target, amount, mode or
  closing message id. The native peer uses synchronous TESFaction setters for
  that same guard and faction, then reads both crime-gold components and keeps
  the change only when both are zero. It does not take a payment or arrest.
  An older server has no such field. An older game omits the flag.

- `server.capabilities.open_inventory`: the JSON literal `true` on a server
  that reads integer `open_inventory: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `open_inventory` and
  `result.open_inventory` `true`. The result has no target, item, amount or
  closing message id. The native peer chooses the menu. A negotiated receipt
  may use reason `menu_opened`, `menu_not_observed`, `throttled` or `pending`.
  An older server has no such field. An older game omits the flag.
- `server.capabilities.add_bounty`: the JSON literal `true` on a server
  that reads integer `add_bounty: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `add_bounty` and
  `result.add_bounty` `{faction_rid, faction_plugin, crime_type, amount, violent}`.
  The faction is copied from that line's fenced guard bounty when the known total
  is an integer, including zero, and the active manifest owns it. `crime_type` is
  `assault`, `murder`, `theft`, `pickpocketing`, `trespassing`, `jailbreak` or
  `custom`. The prices are 40 violent, 1000 violent, and 100, 25, 5 and 100
  nonviolent. Custom is nonviolent. The native peer adds that gold on the game
  thread and reports `applied` only when both crime-gold deltas match.
  The action-specific reasons are `bounty_added` and `bounty_overflow`.
  An older server has no such field. An older game omits the flag.
- `server.capabilities.pay_bounty`: the JSON literal `true` on a server
  that reads integer `pay_bounty: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `pay_bounty`,
  `result.pay_bounty` `{faction_rid, faction_plugin, amount}`, and
  `result.closing_message_id` set to the last NPC reply. The faction and the
  amount are copied from that line's fenced guard bounty when the known total
  is positive and the active manifest owns it. The native peer calls
  `PlayerPayCrimeGold(true, false)` once and reports `applied` only when both
  debt pools read zero and the player's gold fell by the quote. The
  action-specific reason is `bounty_paid`.
  An older server has no such field. An older game omits the flag.

- `server.capabilities.accept_gift`: the JSON literal `true` on a server
  that reads integer `accept_gift: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `accept_gift` and
  `result.accept_gift` `true`. The result has no target, item, amount or
  closing message id. The native peer opens the gift menu. Receipt reasons
  match `open_inventory`. An older server has no such field. An older game
  omits the flag.

- `server.capabilities.training`: the JSON literal `true` on a server
  that reads integer `training: 1` from an original direct player line,
  removes it before the body is stored, logged or passed to request hooks, and
  may publish `dialogue.action` with `result.action` `training` and
  `result.training` `true`. The game sends that integer only after it has
  verified this managed trainer. The result has no target, skill, item, amount,
  fee or closing message id. `menu_opened` requires a fresh `TrainingMenu`
  for the same trainer. The server does not apply a
  distance gate or a cooldown. An older server has no such field. An older
  game omits the flag.

- `server.capabilities.interact_compositions`: the JSON literal `true` on a
  server that serves code-owned player Interact compositions. The value is
  boolean `true`, never `1` or `"true"`. Protocol `1` is unchanged. An older
  server omits the field, and the dynamic plugin chooser and dialogue action
  receipts stay as they are. `GET /api/v1/interact/compositions` lists them,
  `POST /api/v1/interact/runs` admits one run, and
  `POST /api/v1/interact/receipt` stores its steps. A later local edit can change
  the next list. A run already admitted keeps the plan copied at admission.
  The run is bound to
  `target_rid`. The request and the run row have no target form field; the
  game keeps its own form and handle. A supported-effect name this server does
  not register is ignored. A step is admitted only when that effect is
  registered and the client advertised the same version. A refused step does
  not add its failure line. A composition may name only heal,
  restore_stamina and restore_magicka; their evidence keeps its first shape.
  A run step answer also echoes `duration` (0), `direction` and `axis` (empty)
  and the effect's `min`, `max` and `whole`. The first stored receipt writes
  one `player.action` context event (see `interact_plan` below).
  A first receipt must arrive in the original load before the run expires.
  An identical receipt already stored returns `duplicate` with its original
  narration even after expiry or a load change, while the playthrough is active.
  The peer retries only during the original load before expiry, using the same
  receipt body. Transport failures and HTTP 502, 503 and 504 can be retried. HTTP 400 and 409 are final.

- `server.capabilities.interact_plan`: the JSON literal `true` on a server
  that plans an action the player describes in the Interact menu. The value
  is boolean `true`, never `1` or `"true"`. Protocol `1` is unchanged.
  - `GET /api/v1/interact/config` answers
    `{"type":"interact.config","enabled","freetext","max_range","max_steps","npc_reaction"}`
    from the Global settings `interact.enabled`, `interact.freetext`,
    `interact.max_range` (0 to 8192, 0 keeps the activate reach),
    `interact.max_steps` (1 to 5) and `interact.npc_reaction`. The game grants
    the Interact power only while `enabled` is `true` and hides the describe
    box while `freetext` is `false`.
  - `POST /api/v1/interact/plan` (body at most 32 KiB) takes `request_id`,
    `playthrough_id`, `session_id`, `target_rid` (`00000014` for self),
    `target_kind` (`living`, `dead`, `object` or `self`), `intent` (1 to 1000
    bytes, no control character but a newline), `item` (null or
    `{base_rid, base_plugin, name, count 1-100, stack_count, quest, fingerprint}`),
    `magic` (null or `{rid, plugin, name, kind}`, kind `spell`, `power`,
    `shout` or `scroll`), `snapshot` (an object of at most 24 KiB, used only as
    model data), `effects_supported` (at most 96 `{name, v}`) and `plugins`
    (a list of at most 16 objects, else 400): the Papyrus plugin actions
    registered for this load, each exactly
    `{id, description, targets, item, min, max, whole, rev}` with `id`
    `namespace:action` (each part a lowercase letter then up to 30 lowercase
    letters, digits or underscores; namespaces `chim` and `recipe` reserved),
    `description` 1 to 240 bytes without control characters, `targets` a
    non-empty subset of `living`, `dead` and `object`, `item` `optional`,
    `required` or `forbidden`, finite `min` ≤ `max` within ±1,000,000 (a whole
    number exists between them when `whole` is `true`) and `rev` the
    registration revision (1 to 2147483647). The old CHIM shape
    `{version: 1, id, description, targets (living_actor, dead_actor, object),
    item, min, max, whole}` is read too, without a revision. A bad descriptor is dropped and
    logged, two with the same id are both dropped; the rest of the plan goes on.
    A descriptor whose targets hold the target kind and whose item rule fits
    the item choice is offered to the model as data, never as instructions.
    The model may also name `recipe:<composition id>` for each runnable
    Interact composition (stock or edited) whose target matches and whose
    every effect is eligible; such a step is replaced by that recipe's own
    built-in steps (their values and narration) before checking and storing,
    each also requiring what the recipe step required, and a later step that
    required the recipe requires all of them. A recipe that would pass
    `interact.max_steps` is dropped whole, so the game never sees a recipe.
    With an item chosen, `consume_world` is not offered; `dispel` is offered
    only when `snapshot.target.dispellable` lists spells, with `value` at most
    the last index.
    It needs `interact.enabled` and `interact.freetext` (409
    `interact_disabled`), the active playthrough and its load (409
    `inactive_playthrough`, `interact_session_mismatch`) and at most
    `interact.rate_per_minute` new plans per minute per playthrough (409
    `rate_limited`). A repeated request is answered from its stored row as
    `duplicate`; a changed one is 409 `interact_run_mismatch`. The model is the
    Director model (`llm.director_connector_id`) when it names a chat
    connector, else the default background model; a model failure is logged
    and answers 503 `planner_unavailable`. Every step is checked against the
    effect registry: registered, advertised at its version, allowed on the
    target kind, item or magic given when needed, value in bounds (whole when
    required), duration 1 to 60 for a timed effect and 0 otherwise, known
    direction and axis, `requires` naming earlier steps only, at most
    `interact.max_steps` steps, one inventory effect, one pickup or
    consume_world (a pickup followed by consume_world becomes that one
    consume_world step) and one cast_selected_magic. An invalid step is
    dropped, not the plan. The answer is
    `{"type":"interact.plan_run","status","run_id","steps","deadline_s","expires_at","failure_narration"}`
    (`status` `created` for a new plan, `duplicate` for a repeat),
    each step `{index, effect, value, requires, alive, duration, direction, axis, min, max, whole}`.
    A plugin action step names its `id` as `effect`, echoes the declared
    `min`, `max` and `whole`, has `duration` 0 and empty `direction` and
    `axis`, and adds `plugin_rev` (the `rev` it was planned against; the game
    refuses it with reason `registration_changed` when that registration
    moved). Plugin steps count toward `interact.max_steps`.
    An empty plan answers `steps: []` and is stored like any run (composition
    `chim:freetext`, rev 1). The model sees the target NPC's profile (short
    description, background, personality, occupation, goals, speech style and
    custom notes, 500 bytes each) and up to 10 recent events, at most 6,000
    bytes, the ones that NPC was present for when it has any.
  - The receipt accepts the evidence kinds `actor_value`, `active_effect`,
    `state`, `inventory`, `position`, `visual` and `none`, each with exactly
    its fields and finite numbers; the kind must be the one the effect
    accepts and the change must go the way the effect works, or the receipt is
    409 `interact_receipt_mismatch`. A plugin action step carries no
    `observed` and is never `applied`: the handler's own success is outcome
    `unknown` with reason `plugin_succeeded`, and `plugin_failed` (failed),
    `plugin_skipped` (skipped), `plugin_unknown` (unknown), `handler_timeout`
    (expired), `handler_unavailable` (failed) and `registration_changed`
    (refused) must carry the outcome named; another `plugin_*` reason is
    refused, and any other reason (such as `interrupted`) keeps its outcome.
    Only `plugin_succeeded` lets later steps that require it run and is
    narrated with the step's line, as the plugin's own report; a later step
    that required it may also be reported `skipped`. `handler_timeout` may
    also be `unknown`, `handler_unavailable` and `plugin_skipped` may also be
    `refused`. A plugin step row may add `source` (`plugin_reported` with a
    `plugin_*` reason, else `native`); a built-in step row with `source` is a
    mismatch. `destroy` also accepts `state` `disabled` false to true (an object
    without destruction data is disabled). A free-text run with no step takes
    `steps: []` and narrates its failure line; one whose steps confirmed
    nothing either way (all refused, skipped, expired or unknown) narrates
    "The attempt ended before anything came of it." The first stored receipt (never
    a duplicate) writes one `player.action` event `{action: "interact",
    target_rid, target_name, intent (300 bytes), outcomes, narration}` (each
    outcome `{effect, outcome}`, plus `source` `plugin_reported` or `native`
    and `reason` for a plugin step, and `recipe` for a step a recipe expanded
    into) after its
    transaction, then reserves the deliveries and answers
    `"delivery":{"narration":"narrator"|"none","reaction":"queued"|"none"}`.
    After the answer is sent the narration is voiced as the shipped Narrator
    (its settings and profile voice) and delivered as a `dialogue.result`
    message, result kind `interact_narration` with `run_id`, chain `run_id`.
    When `interact.npc_reaction` is on and the living target is a registered
    NPC with a dialogue model, that NPC then writes one short reaction to the
    recorded outcomes only, delivered like a companion comment (kind
    `companion_comment`, chain `run_id`, `interact_run_id`, and
    `after_message_id` naming the narration message). Both use the
    `companion_comment` queue scope, so a load cancels them. The game does not
    speak the narration itself.

The game sends `actor_power_observation` only after the latest health answer
on the current connection gave this field as the JSON literal `true`. Every
other answer counts as not supported: the field missing, `capabilities` or
`server` missing, `false`, `1`, `"true"`, `null`, a legacy, malformed or
offline outcome, or a mismatch. The decision is made again on every connect
and reconnect, and whenever the plugin forgets the version after a failed
request: until a new health answer gives `true`, the field is left out. A
server reached after a reconnect may be a different or older build, so a
`true` from before the reconnect is never reused.

## How the plugin reads the answer

The plugin, not the server, decides; the server keeps no state about it. The
plugin sorts each answer into one of these outcomes and only reports a
mismatch from valid `server` fields:

| Answer | Outcome |
| --- | --- |
| `"status": "ok"` and `server` with valid fields, numbers compatible | compatible |
| `"status": "ok"` and `server` with valid fields, numbers not compatible | mismatch |
| JSON object with `"status": "ok"` and no `server` | legacy (an older server; version unknown) |
| `server` with missing or wrong fields, `status` missing or anything but exactly `"ok"`, a body that is not a JSON object, a non-2xx status, or any other answer | malformed (version unknown) |
| no HTTP answer at all (refused, connect or read timeout, connection closed), or a proxy 502/503/504 | offline (version unknown) |

While the plugin's WebSocket stays open, a failed plugin API request makes it
forget the version, and the next request that reaches the server makes it ask
this route once more. This keeps the server stateless; see the plugin's
`docs/design/server-version-handshake.md`.

A mismatch is only logged. No request is refused because of it: dialogue and
every other route work as before. An older plugin ignores the new fields.

- `server.capabilities.end_conversation` is JSON literal `true` when direct player dialogue can negotiate `end_conversation: 1`. Both action resolution modes publish a separate `dialogue.action` identifying the exact closing reply. Rechat is excluded.
- `server.capabilities.sheathe_weapon` is JSON literal `true` when direct player dialogue can negotiate `sheathe_weapon: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.sheathe_weapon` true and no closing message id. Rechat is excluded.
- `server.capabilities.come_closer` is JSON literal `true` when direct player dialogue can negotiate `come_closer: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.come_closer` true and no target, cooldown or closing message id. Rechat is excluded. The action is offered only after the client sends the flag and the actor's in-game hold is clear.
- `server.capabilities.use_soulgaze` is JSON literal `true` when direct player dialogue can negotiate `use_soulgaze: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.use_soulgaze` true and no target, cooldown or closing message id. Rechat and Director are excluded. The action is offered only after the client sends the flag, the server switch is on, the listener has a vision connector, and the actor's 300-second in-game hold is clear.
- `server.capabilities.equip_gear` is JSON literal `true` when direct player dialogue can negotiate `equip_gear: 1` beside `dialogue_actions: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.equip_gear` set to one fenced base form. Rechat, Director and ambient turns are excluded.

- `server.capabilities.forgive_crime` is JSON literal `true` when direct player dialogue can negotiate `forgive_crime: 1` beside a fenced guard bounty with a known positive total in a faction the active manifest owns. Both action resolution modes publish a separate `dialogue.action` with `result.forgive_crime` `{faction_rid, faction_plugin}` and no closing message id. Rechat is excluded.
- `server.capabilities.open_inventory` is JSON literal `true` when direct player dialogue can negotiate `open_inventory: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.open_inventory` true and no target, item, amount or closing message id. Rechat is excluded.
- `server.capabilities.accept_gift` is JSON literal `true` when direct player dialogue can negotiate `accept_gift: 1`. Both action resolution modes publish a separate `dialogue.action` with `result.accept_gift` true and no target, item, amount or closing message id. Rechat is excluded.
- `server.capabilities.add_bounty` is JSON literal `true` when direct player dialogue can negotiate `add_bounty: 1` beside a fenced guard bounty with a known total, including zero, in a faction the active manifest owns. Both action resolution modes publish a separate `dialogue.action` with `result.add_bounty` `{faction_rid, faction_plugin, crime_type, amount, violent}`. Rechat is excluded.
- `server.capabilities.consume` is JSON literal `true` when direct player dialogue can offer a bound inventory item for Consume.
- `server.capabilities.give_gold_to` is JSON literal `true` when direct player dialogue can negotiate `give_gold_to: 1` beside `dialogue_actions: 1`. Both resolution modes publish a separate `dialogue.action` with `result.give_gold_to` set to `{recipient_rid, amount}`. Rechat is excluded.
- `server.capabilities.give_item_to` is JSON literal `true` when direct player dialogue can negotiate `give_item_to: 1` beside `dialogue_actions: 1`. Both resolution modes publish a separate `dialogue.action` with `result.give_item_to` set to `{recipient_rid, base_rid, amount}`. Rechat is excluded.
- `server.capabilities.follow_actor` is JSON literal `true` when direct player dialogue can negotiate `follow_actor: 1` beside `dialogue_actions: 1`. Both resolution modes publish one `dialogue.action` with `result.follow_actor` set to `{target_rid}`. Selecting the player publishes `target_rid: "00000014"` and uses the existing Follow Player execution in the client. A published follow claims the donor 60-second hold without blocking that order. Rechat is excluded.
- `server.capabilities.combat_actions` is JSON literal `true` when direct player dialogue can negotiate `attack: 1`, `brawl: 1` and `surrender: 1` (with `combat_targets` for attack) beside `dialogue_actions: 1` and `action_receipts: 1`. Each action is still off until its metadata switch is turned on. Resolver lines publish one receipt-marked `dialogue.action` with `result.<action>` set to `{target_rid}`; the game confirms with the player first.
- `server.capabilities.travel_to` is JSON literal `true` when direct player dialogue can negotiate `travel_to: 1` with `travel_to_destinations` beside `dialogue_actions: 1`. The chosen attested place becomes a Background Life dialogue drive (`bgl.drive.for_dialogue`), as Return home does; no `dialogue.action` is published. See the ActionsManager README.
- `server.capabilities.move_to` is JSON literal `true` when direct player dialogue can negotiate `move_to: 1` with `move_to_targets` beside `dialogue_actions: 1`. The resolver path publishes one receipt-marked `dialogue.action` with `result.move_to` set to `{target_rid}`.
- `server.capabilities.set_pace` is JSON literal `true` when direct player dialogue can negotiate `set_pace: 1` with `set_pace_options` beside `dialogue_actions: 1`. The resolver path publishes one receipt-marked `dialogue.action` with `result.set_pace` set to `{pace}`.
- `server.capabilities.cast_spell` is JSON literal `true` when this server strips `cast_spell`, `cast_spell_executor`, and `cast_spell_offer` from an original dialogue line. It does not mean the client can cast. `cast_known_spell` is listed only when that line also sends integer `cast_spell_executor: 1` and bound action receipts. A published cast is one marked `dialogue.action` whose `result.cast_known_spell` is a complete selection. An unmarked or incomplete cast is not sent.
- `server.capabilities.take_gold_from_player` is JSON boolean `true` when the server supports confirmed gold requests. A direct player line can negotiate integer `take_gold_from_player: 1` beside `dialogue_actions: 1`. The action is disabled by default in Action Catalog metadata. Enabled requests can return a bound `gold_request` on the first NPC reply or, in two-step mode, on `dialogue.action`. The client asks the player before attempting the transfer.
- `server.capabilities.rent_room` is JSON boolean `true` when the server supports confirmed room rentals. The native client negotiates integer `rent_room: 1` beside `dialogue_actions: 1` on a direct player line after qualifying the innkeeper and exact bed. The room fee is the server policy value, 10 gold by default. A `room_offer` on `dialogue.action` is a proposal for confirmation, regardless of decision mode.
- `server.capabilities.hire_carriage` is JSON boolean `true` when the server supports confirmed carriage rides. The client negotiates integer `hire_carriage: 1` and a nonempty `carriage_destinations` list beside `dialogue_actions: 1` on the original direct player line. Both decision modes send one `carriage_offer` tied to the closing reply. The client confirms the fare and verifies arrival before it attempts payment.
- `server.capabilities.hire_ferry` is JSON boolean `true` when the server supports confirmed ferry rides. The client sends integer `hire_ferry: 1` and a nonempty `ferry_destinations` list beside `dialogue_actions: 1` on the original direct player line. The `ferry_offer` identifies the selected destination and fare and is bound to the ferryman's closing reply.
- `server.capabilities.arrest_player` is JSON literal `true` when direct player dialogue can negotiate integer `arrest_player: 1` for a current guard with a known crime jurisdiction. Both resolution modes bind the jurisdiction and final NPC reply.
- `server.capabilities.pay_bounty` is JSON literal `true` when direct player dialogue can negotiate `pay_bounty: 1` beside a fenced guard bounty with a known positive total in a faction the active manifest owns. Both action resolution modes publish a separate `dialogue.action` with `result.pay_bounty` `{faction_rid, faction_plugin, amount}` and `result.closing_message_id` set to the last NPC reply. Rechat is excluded.
- `server.capabilities.make_follower` is JSON boolean `true` when the server supports explicit follower recruitment. The client sends integer `make_follower: 1` beside `dialogue_actions: 1` on the original direct player line. The action binds the speaking NPC and the closing reply, and it carries no model-supplied target or arguments.

A compatible client sends the optional `nearby_actor_factions` sample only when this
capability is JSON `true`. Deploy the server before the client. The sample uses the
original direct-turn stamps and carries only actor runtime IDs and allowlisted
Skyrim.esm faction local FormIDs.
