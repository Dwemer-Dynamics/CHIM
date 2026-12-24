# Request to the server: support runtime (`FF`) references

Status: proposal from the DLL side, 2026-10-28. The server accepted it with changes in its SaveState
contract: reused IDs are detected by **name** (not template), `reference_type` stays `actor`, and
the playthrough ID is the one SaveState already keeps. It extends the ReferenceResolver and
NpcRegistration contracts.

Implemented on 2026-11-05 on both sides. The server contract is CHIM's
`managers/NpcRegistration/README.md` ("Runtime (`FF`) actors"). The server database holds a single
playthrough, so an `FF` actor is identified by its rid alone (stored in `core_npc_actor` with an
empty plugin) and `playthrough_id` is not needed.
The DLL registers `FF` actors (no `plugin`, with `template_rid`/`template_plugin` from the base's
root face NPC when it comes from a plugin), and an `FF` rid seen again under another name is sent
again as a new actor. Results are still matched by `rid`: the agent registry is cleared on every
load and new game, so it only holds one playthrough.

## Why

Today `npc.add` rejects any `rid` that starts with `FF` with `unknown_plugin_prefix`. In Skyrim,
`FF` means the form was created while the game runs, not loaded from a plugin. Many NPCs the
player talks to are like this:

- Actors spawned with `PlaceAtMe`: random encounters, summoned followers, NPCs added by quests
  and many mods.
- Leveled actors. The reference itself usually has a normal plugin ID, but its base NPC record is
  an `FF` copy that the game builds from the leveled list. This is already handled: `base_rid` is
  informational, and the server stores `base_formid: null`.

We need the first group to get a `character_id` like any other NPC.

## What makes `FF` references different

1. **No owning plugin.** The DLL cannot send `plugin`, because no file owns the form.
2. **They only exist in one playthrough.** `FF000D21` in one save and `FF000D21` in an unrelated
   save are different actors.
3. **IDs are reused.** Within a playthrough, the game hands out the ID of a deleted runtime form
   to the next one it creates. The same `rid` can later be a different NPC.

So `rid` alone is not an identity for these references. It has to be scoped to a playthrough, and
the server needs a way to notice that an ID was reused.

## Proposal

### 1. Playthrough ID (DLL)

When a new game starts, the DLL creates a random ID (a UUID) and stores it in the SKSE co-save,
the file SKSE writes next to every `.ess` save. Every save of that character carries the same ID,
and loading the save restores it. Saves made before this feature existed get a new ID the first
time they load.

### 2. `npc.add` for an `FF` reference

```json
{
  "type": "npc.add",
  "npc": {
    "rid": "FF000D21",
    "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
    "base_rid": "0001B0F2",
    "template_rid": "0001B0F2",
    "template_plugin": "Skyrim.esm",
    "name": "Bandit Marauder",
    "race": "NordRace",
    "gender": "male",
    "class": "Warrior"
  }
}
```

| Field | Required | Notes |
|---|---|---|
| `rid` | yes | Starts with `FF`. |
| `playthrough_id` | yes when `rid` starts with `FF` | Identity scope. Ignored, or rejected as invalid, for normal `rid`s. |
| `plugin` | no | Omitted for `FF` references; there is no owning plugin. |
| `template_rid` + `template_plugin` | yes when available | The nearest base NPC record that comes from a plugin: the base itself for `PlaceAtMe` spawns, or the leveled list's template for leveled spawns. It tells what kind of NPC this is. |
| `base_rid` | no | As today. May itself start with `FF`. |

The other fields work as they do today.

### 3. Server behaviour

- Identify an `FF` NPC by **(`playthrough_id`, `rid`)** instead of (`plugin`, `rid`).
- **Reused ID:** if (`playthrough_id`, `rid`) is already stored with a different
  `template_plugin`/`template_rid`, treat it as a new NPC. Create a new `character_id`, return
  `created: true`, and stop matching the old one to this `rid`.
- Same template: idempotent, as today (`created: false`, empty fields filled in).
- Missing or malformed `playthrough_id` on an `FF` rid: reject with a new reason, for example
  `missing_playthrough_id`.
- The result echoes the identity so the DLL can match it:

```json
{
  "type": "notification",
  "data": {
    "type": "npc.add.result",
    "status": "managed",
    "reason": null,
    "npc": {
      "reference_type": "runtime_actor",
      "rid": "FF000D21",
      "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
      "plugin": null,
      "template_plugin": "skyrim.esm",
      "template_formid": "0001B0F2",
      "character_id": 57,
      "created": true,
      "managed_by": "plugin"
    }
  }
}
```

### 4. Other requests that carry a `rid`

Any future request that sends an `FF` rid should send `playthrough_id` with it, and the server
should resolve it the same way. Normal `rid`s and the plugin manifest do not change.

## Open questions for the server developer

1. **Branched saves.** Two saves from the same playthrough share an ID. After they branch, each
   may create a different NPC with the same `FF` rid. The template check catches the common case
   (different kind of NPC) but not two NPCs of the same template. Is that acceptable?
2. **Cleanup.** Runtime NPCs are often temporary (a bandit killed and removed). Should the server
   expire `FF` characters nobody has talked to, or keep them forever?
3. **Scope field.** The proposal sends `playthrough_id` in every request. The alternative is to
   send it once with the plugin manifest and have the server remember it per connection, but HTTP
   requests are not tied to a WebSocket connection today, so the explicit field looks simpler.

## DLL side, once the server agrees

- Create and store the playthrough ID in the SKSE co-save.
- Stop skipping `FF` actors in `NpcRegistration::readActor`.
- Send `playthrough_id`, `template_rid` and `template_plugin`, and omit `plugin`, for `FF` rids.
- Match results by (`playthrough_id`, `rid`).
