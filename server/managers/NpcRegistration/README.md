# NpcRegistration: DLL contract

How the DLL registers an NPC it meets and learns its `character_id`, who
manages it, and whether it is active. Send the load order first (see `../ReferenceResolver/README.md`).

See [Automatic NPC profiles](profile-rules.md) to choose an initial profile for newly registered NPCs.

Authored [biography templates](../../api/v1/editing/README.md#authored-npc-biography-templates) can also
fill a newly created NPC inside its registration transaction. They match explicit
stable actor/base identities, never names. Existing registrations are not
rewritten. `GET /api/v1/edit/npc/{character_id}/biography-application` reads the
template revision and field report used at creation; it never reapplies it.

When no template matches, registration checks the [stock biography catalog](../../data/npc_biographies.md).
The original placement and base IDs win even after plugin or race overrides.
Several reviewed placements can share a profile. These variants require exact
actor and base matches. For other eligible rows a unique, non-generic
canonical name can match within a race family. Runtime and template actors
cannot use this fallback. As with the command-line import, only NULL fields
are filled once. The import ledger records `imported_by_name` or
`imported_with_race_override` and any race difference.
Biography autofill leaves matched and previously imported stock profiles alone.

## 1. Request

`POST /api/v1/npc/add`

```json
{
  "type": "npc.add",
  "session_id": "5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b",
  "request_id": "c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f",
  "gamets": 123456,
  "npc": {
    "rid": "0001A694",
    "base_rid": "000A2C8E",
    "plugin": "Skyrim.esm",
    "name": "Lydia",
    "race": "NordRace",
    "gender": "female",
    "class": "Housecarl",
    "voice_id": "femaleeventoned",
    "voice_type_rid": "00013AE6",
    "activation": "auto"
  }
}
```

| Field | Required | Notes |
|---|---|---|
| `session_id` | yes | Top level. UUID of the load the DLL is playing, the same one it sends with dialogue (see `../SaveState/README.md`, "Session ID"). Trimmed and lowercased, never stored, and echoed unchanged at the top level of every `npc.add.result`. |
| `request_id` | yes | Top level. A new UUID for each attempt, made by the DLL. Trimmed and lowercased, never stored, and echoed unchanged at the top level of every `npc.add.result`. It is correlation only: the server keeps no receipt and does not deduplicate attempts. |
| `gamets` | yes | Top level, as in `dialogue.request`. In-game time (`GameDaysPassed` × 10,000,000, not seconds); loading a save older than this makes the NPC inactive again (see `../SaveState/README.md`). |
| `rid` | yes | FormID of the actor **reference** in the game, as hexadecimal text. It identifies the NPC. |
| `base_rid` | no | FormID of the base NPC record. Used for placed-actor profile rules when it resolves to a loaded plugin. |
| `plugin` | yes, except `FF` rids | Plugin that owns `rid`. It must match the plugin `rid` decodes to. Omit it for actors created at run time (`FF` rid), which no plugin owns. |
| `template_rid`, `template_plugin` | no | For `FF` actors: the nearest base NPC record that comes from a plugin (for example the leveled list entry the actor was spawned from). When both are sent they are cross-checked like `rid` and `plugin` (`plugin_mismatch`). Profile rules use the decoded template for these actors. |
| `name` | yes | Up to 255 characters. Display only, never used to identify the NPC. |
| `previous_name` | no | Up to 255 characters. Send it, with the new name in `name`, when the game renamed an NPC you already registered (for example RealNames Extended renaming a generic guard). The stored name is then overwritten; see section 3. An empty string counts as not sent. Ignored for `FF` rids. |
| `race`, `gender`, `class` | no | Up to 128 characters each. An empty string counts as not sent. |
| `voice_id` | no | The NPC's voice type editor ID (`BGSVoiceType`), up to 128 characters, such as `femaleeventoned` or `malenord`. Stored lowercased and trimmed in `core_npc.voiceid`, and used as the TTS voice name of the NPC's replies. Omit it when the NPC has no voice type. |
| `voice_type_rid` | no | FormID of the voice type, as hexadecimal text. Accepted for diagnostics only because load order can change. Omit it when the NPC has no voice type. |
| `factions` | no | List of every faction the actor belongs to: `{"rid", "plugin", "name", "rank", "vendor"?, "crime"?}`. `rid` and `plugin` are the faction's, checked like the actor's; `name` is its display name and may be empty; `rank` is 0 to 127. Up to 128 entries, and an unusable one is left out. A list, also `[]`, replaces the NPC's stored factions; without the field they stay. A value that is not a list is a `400`. See `../FactionManager/README.md`. |
| activation | no | auto (default), inactive, manual or manual_off. Other strings return 400. See section 5. |
| `kind` | no | `object` registers a world object the player turned into an NPC (Make this an NPC); `rid` is then the object reference. Absent or null is an ordinary actor; any other value is a `400`. See section 6. |
| `bio` | no | With `kind` `object` only: the player's short biography, up to 2000 characters, line breaks allowed. Written to `core_npc.npc_static_bio` when the NPC is created; later requests only fill an empty one. |
| `private` | no | With `kind` `object` only: `true` when only the player may hear the object. Stored as `metadata.private` when the NPC is first registered; later values are ignored. Absent counts as `false`, any non-boolean is a `400`. See section 6. |

One NPC per request. Responses:

- `202 {"type":"npc.add.accepted","status":"accepted"}`: the result follows over WebSocket.
- `400 {"error":...}`: malformed request, including a missing or invalid `session_id` or `request_id`. Nothing is processed and no result follows.

## 2. Result (WebSocket)

Arrives on the notification WebSocket, normally a few milliseconds after the
`202`. There is no message to fetch with `GET /api/v1/messages/{id}`.

```json
{
  "type": "notification",
  "data": {
    "type": "npc.add.result",
    "session_id": "5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b",
    "request_id": "c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f",
    "status": "managed",
    "reason": null,
    "npc": {
      "reference_type": "actor",
      "rid": "0001A694",
      "base_rid": "000A2C8E",
      "received_plugin": "Skyrim.esm",
      "plugin": "skyrim.esm",
      "reported_plugin": "Skyrim.esm",
      "refid": "0001A694",
      "template_plugin": null,
      "template_formid": null,
      "base_plugin": "skyrim.esm",
      "base_formid": "000A2C8E",
      "character_id": 42,
      "created": true,
      "managed_by": "plugin",
      "activation": "auto",
      "active": true,
      "activation_reason": "policy"
    }
  }
}
```

- `session_id` and `request_id` are the values you sent, lowercase, on every
  status (`managed`, `rejected` and `failed`). Drop a result whose
  `session_id` is not your current session (it belongs to an earlier load)
  or whose `request_id` is not the latest attempt for that agent.
- `npc.rid` is always the value you sent, normalized to 8 uppercase digits.
- `received_plugin` is the `plugin` you sent, unchanged. `plugin` and
  `reported_plugin` are the plugin that owns `rid` according to the manifest
  (canonical name and the name the game reported). In a `plugin_mismatch`
  they differ from `received_plugin`, which shows what went wrong. The owner
  is always the plugin of the rid's load-order prefix (`FE` + index for light
  plugins), never a plugin that overrides the reference.
- `status`:
  - `managed`: `character_id` and `managed_by` are set. `created` tells
    whether the NPC is new.
  - `rejected`: nothing was stored. `reason` is `unknown_plugin_prefix` (no
    loaded plugin owns the rid),
    `plugin_mismatch` (the rid, or an `FF` actor's template, belongs to another plugin than the one sent),
    `player_reference` (the rid is the player, `00000014`; do not send it),
    `invalid_rid`, or `ambiguous_reference`.
  - `failed`: a server error. A new attempt (with a new `request_id`) can be sent.
- `managed_by` is always `plugin` for now.
- `activation` echoes the mode you sent (`auto` when omitted). `active` tells
  whether the NPC is active now, and `activation_reason` why (section 5).
- `base_plugin` / `base_formid` are null when `base_rid` was not sent or has no
  stable identity (for example a leveled actor's `FF` base). That never rejects
  the registration.

## 3. Repeating requests

The result is not stored or retried, and the server keeps no receipt. The
paired DLL does not resend an attempt whose result did not arrive; a later
`npc.add` for the same actor (a new attempt with a new `request_id`) is
registered as usual. Registration keeps its plain rules: the same `rid`
(and, for `FF` rids, the same name) always returns the same `character_id`,
with `created: false`. Values already stored for an NPC are
never overwritten; a repeated request only fills fields that were empty.
This includes `voice_id`: a stored voice is never
replaced or cleared by a later request. The exceptions are activation (section 5) and a changed `name` (below).

**Paired release (2026-11-06).** `session_id` and `request_id` are required
from this release on, and the guarded fields of the previous DLL
(`operation_id`, `load_generation`, `client_load_id`,
`registration_protocol`) and `GET /api/v1/npc/receipt` are gone. An older
DLL's `npc.add` is answered `400`; the new DLL drops results from an older
server, which echoes no `session_id`. Deploy both together.

### Renamed NPCs (`previous_name`)

Mods such as RealNames Extended rename generic NPCs (guards, bandits) a few
seconds after they load, so an NPC can be registered as "Bandit" and be
called "Nistacey" in game a moment later. When the DLL sees that a
registered plugin NPC changed its name, it sends `npc.add` again with the new
name in `name` and the old one in `previous_name`:

```json
{"type":"npc.add","gamets":123456,"npc":{
  "rid":"0008FC15","plugin":"Skyrim.esm",
  "name":"Nistacey","previous_name":"Bandit", "...": "..."}}
```

- The NPC is found by `rid` (and `plugin`) as in any `npc.add`. Its name
  (`core_npc.canonical_name` and the link's `core_npc_actor.name`) is
  overwritten with `name`. No NPC is created: the result is the usual
  `managed` one with the same `character_id` and `created: false`.
- Every other field follows the usual rule: only empty values are filled.
- The DLL is the source of truth for the visible name, so the new name is
  applied even when the stored name is not `previous_name`. The server logs
  that case as a warning.
- When the rid is not registered yet, the request is a normal registration
  under `name` (`created: true`).
- Prompts, character profiles and memory workers read the name from the NPC
  each time, so they use the new name at once. Earlier context events keep
  the speaker and listener names they were recorded with, and free text
  written by the user (biography, personality...) is not rewritten.
- The name is part of the NPC's saved state: loading a save made before the
  rename gives the NPC the old name back until the DLL sends the rename again.
- `FF` rids ignore `previous_name` for now: another name still means the
  game reused the rid (see below). Treating it as a rename needs a way to tell
  a rename from a reused FormID (perhaps the same `base_rid`).
- A plugin rid that arrives with a different `name` and no `previous_name` is
  renamed too. RealNames Extended can give a placed leveled actor a new name
  on every load, and a new load has no earlier name for the DLL to report.
  The NPC keeps its `character_id` and its history.

### Runtime (`FF`) actors

Actors spawned while the game runs (PlaceAtMe: random encounters, summons,
many quest and mod NPCs) have an `FF` rid. No plugin owns them, and the game
reuses the rid of a deleted runtime form for the next one. The database holds
a single playthrough (other playthroughs will be other schemas, managed
elsewhere), so the rid alone identifies the actor. So:

- They are stored in `core_npc_actor` with `plugin = ''` and the full rid as
  `refid` (that is why `core_npc_actor.plugin` has no foreign key to
  `core_game_files`). The result has `plugin`, `reported_plugin` and `refid` set
  to null. `playthrough_id` is not needed and is ignored.
- The same rid and the same `name` again is the same NPC (`created: false`).
- The same rid with another `name` means the game reused it: a new NPC is
  created and the link moves to it; the previous NPC keeps its data and is
  remembered in `replaced_character_id` / `replaced_name`. The mod uses
  RealNames Extended, so spawned NPCs get their own names; two spawned NPCs
  with the same name reusing one rid count as one.
- Loading a save from before a reuse keeps the rid linked to the newer NPC;
  links are not save state. The next `npc.add` for the rid corrects it (see
  `../SaveState/README.md`).
- Dialogue and context events resolve an `FF` rid like any other actor, so
  send `npc.add` before them. Events that arrive first are resolved when the
  registration ends.

## 4. Voices

The server stores voice names here; it sends no audio. Voice samples are
stored separately, per voice name, by the DLL's voice export (see
`../../api/v1/tts/README.md`). When the server synthesizes a line, the voice is chosen by who speaks:

- NPC reply: the responding NPC's stored `voice_id`, then the request's
  `options.voice_id`, then the TTS provider default.
- Player line: the player is never registered with `npc.add` (it is rejected
  with `player_reference`), so its voice comes from the `player.voice_id`
  setting (see `../ConfigManager/README.md`), then the provider default. The
  NPC's voice is never used for the player.

Providers that clone a voice from a sample (PocketTTS/audio.cpp) use the
sample stored under the same `voice_id`, when there is one.

## 5. Activation

An NPC is either active or not. `managed_by` (who controls the NPC) is a
separate decision and does not change with activation.

| Situation | `active` | `activation_reason` |
|---|---|---|
| Auto discovery (auto) | true | policy |
| Manual discovery (inactive) | false | inactive |
| Activate key on (manual) | true | manual |
| Activate key off (manual_off) | false | manual_off |
| Rejected or failed | false | rejection reason or null |

**Other > Deactivate** and the activation key both store `manual_off`. Only manual
activation can turn that NPC back on. Plugin edits use the reason `plugin` for
either direction and respect manual deactivation, including during uninstall.

Key choices survive later discovery, retries and renames. Both fields are stored
in core_npc.metadata under a row lock and restored with the save. Repeated
activation of an already active NPC preserves its original reason.

### Client rules

In the NPC Activation page or [Npcs], use Auto (0), Manual (1) or Off (2).
Off skips new discovery. The key can still register any valid actor. Restart
after changing the rules. Hostility does not affect discovery.

Never wins over Always, then legacy Races and extra ActorKeywords count as
Always. The stock ActorTypeNPC keyword follows Humanoids. Lists use commas.
Always and Never accept race or keyword editor IDs and actor base records
such as Example.esp|012345. NamedOnly checks the unique flag.
Followers take precedence, then dragons, automatons, daedra, undead, pets,
wildlife, creatures and humanoids. Guards only restrict.
Pets include horses, unique animals, dogs, huskies and domestic livestock.

onActorLoaded and readActor admit Auto and Manual for registration.
isAllowedKind admits new Auto actors and known active actors, including key
overrides. DialogueRequests uses it for listening and answering, BglNearbyRpc
for nearby candidates and registration, ActionEvents for witnesses and range,
ContextEvents for speakers and nearby actors, CrimeEvents for witnesses and
QuestMemory for followers. Each keeps its existing distance and safety checks.

## 6. Object NPCs (`kind: "object"`)

The game sends `kind: "object"` for a world object the player turned into an
NPC (CHIM `client/docs/design/object-npcs.md`). It uses the same identity as
an actor: `core_npc` linked through `core_npc_actor` by the object's plugin and
local refid, or by its full `FF` rid. The object is not an actor, so this is a
deliberate use of the actor link for another reference type; about 40 server
files resolve NPCs through `ActorReferenceResolver`, and a separate object
reference type would have to be taught to all of them. `race`, `gender` and
`class` are absent.

On every such request the server:

- stores `metadata.kind = "object"`, which the prompt reads to say the NPC is
  an object that can see, hear and speak but cannot move or act, and which
  makes the dialogue offer it no action;
- sets `lock_profile = 1` and `dynamic_profile = 0`, so biography autofill and
  the dynamic biography never rewrite the player's text;
- sets the NPC's own `bgl.enabled` setting to `false` unless one is already
  stored, so Background Life never enrolls it automatically;
- writes `bio` over a creation template on a new NPC, and otherwise only into
  an empty biography;
- stores `metadata.private` from `private` on the first registration only.
  After that the NPC editor's Item tab owns it, with
  `metadata.talk_while_carried` (absent means `true`); a saved change is
  pushed to the game at once as the notification
  `{"type": "npc.settings", "character_id": id, "object_settings": {...}}`,
  and every `npc.add.result` of an object NPC carries the stored values as
  `npc.object_settings` (`{"private": bool, "talk_while_carried": bool}`).
  While a private object NPC is the
  listener of a player line, `dialogue/request.php` marks every present actor
  `hears: false`, clears the companions and drops the Rechat and shared
  conversation fields, so no other NPC witnesses the exchange;
- gives an NPC without a voice (a `voice_id` the player picked is stored first)
  one random game voice, once: a voice name from
  the race voice table that the NPC's TTS connector speaks (its voice map or
  local samples, never the provider), or any of them when none can be
  confirmed. The stored voice is kept from then on, so the object is never
  voiced by race or gender.

The client always sends the name the player chose, never the item's display
name, so a renamed runtime reference is never moved to a new NPC.
