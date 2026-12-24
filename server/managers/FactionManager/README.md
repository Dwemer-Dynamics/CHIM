# FactionManager

The factions NPCs belong to: what the game reports, what is stored, who may hear
of a membership, and the Factions page.

## What the game sends

`npc.add` carries `npc.factions`, a list of
`{rid, plugin, name, rank, vendor?, crime?}` with every faction the actor
belongs to (see `managers/NpcRegistration/README.md`). The server decodes each
`rid` with the loaded load order and leaves out an entry whose reported
plugin is not the owner. A list replaces the NPC's stored memberships; a request
without the field, from an older DLL, keeps them.

## Send All Factions

NPC registration only lists the factions of NPCs the game has met. **Send All
Factions** in the CHIM MCM sends every faction of the load order, all plugins,
so the Factions page can name them before any member is met. It also runs once
on its own after the first connect of a load order (see sync-status below).

`POST /api/v1/factions/batch` (`api/v1/factions/batch.php`, `FactionExport`):

```json
{"type": "factions.batch", "export_id": "<uuid>", "sequence": 3, "final": false,
 "factions": [{"rid": "0002816D", "plugin": "Skyrim.esm", "name": "Whiterun Guard", "vendor": false, "editor_id": "GuardFactionWhiterun"}]}
```

At most 500 records per batch (the game sends 200). Each record is decoded
with the load order like an `npc.add` membership and written to the same
`core_faction` row: `game_name`, `is_vendor` and, when sent, `editor_id`. The
user's name, description and visibility are never written, and the automatic
visibility rules apply to new rows when they are read. A record that cannot be
stored is refused with its position and a reason (`invalid`, `runtime`,
`unknown_plugin`, `plugin_mismatch`, `duplicate`); the rest are kept. The
answer acknowledges the stored batch:

```json
{"type": "factions.stored", "sequence": 3, "inserted": 180, "updated": 2, "unchanged": 15, "refused": [{"index": 7, "reason": "unknown_plugin"}]}
```

The game sends the next batch only after that answer; a 400 or 503 batch is
counted as failed and the export then never sends `final`. The batch with
`"final": true` records a complete export in `core_faction_catalog_state`:
its ID, the faction count and a fingerprint of the loaded plugins (the same
fingerprint as the location export).

`GET /api/v1/factions/sync-status` answers
`{"type": "factions.sync_status", "game_factions", "last_full_export_at", "load_order_changed", "needs_sync", "reason"}`
with reason `never_exported`, `load_order_changed` or null. The game asks once
after its manifest is accepted and starts the export when `needs_sync` is true.

## Storage

- `core_faction`: one row per plugin and local FormID, shared by every
  playthrough. `game_name` and `is_vendor` follow the game, `editor_id` the
  last faction export that knew it; `custom_name`,
  `custom_description` and `visibility` are written only on the Factions page.
- `core_npc_faction`: the memberships of each NPC with rank and crime flag. It
  is a reading of the running game, so saves and loads do not copy it.

Registering an NPC whose factions are known and unchanged costs two reads,
however large the list is.

## Names and visibility

`FactionCatalog` resolves each value in this order: the user's, the shipped
`resources/factions/skyrim-curated.json` (base-game town, hold, job and guild
factions, many of which have no display name in the game), then a rule applied
to the game's name.

| Visibility | The member is told | NPCs nearby are told |
|---|---|---|
| public | yes | yes, unless the NPC leaves `nearby_actors.factions` out |
| secret | yes, marked secret | never |
| hidden | no | never |

Automatic rules: a faction without a name, an editor ID used as a name, a quest
code, a formula or a bookkeeping word (enemy, ally, dialogue, player, exclusion
and the like) is hidden; covert groups (thieves, assassins, vampires,
werewolves, cults and the like) are secret; every other named faction is public.

## Prompts

- The answering NPC's own factions are the `<groups>` block of its character
  section, on every turn. `character.groups` in the NPC's Prompt sections list
  leaves the block out. A trader whose vendor faction has no
  showable name is still told it trades.
- Nearby NPCs' public factions follow their rows in `<nearby_actors>` while the
  answering NPC's Prompt sections list keeps `nearby_actors.factions` (left out
  by default).
  The game's per-line sample of six base-game groups is merged into the same
  rows and obeys the same visibility.
- The live guild rank reading (`faction-awareness.md` in CharacterManager) is
  unchanged, except that a guild hidden here is left out of it.

An NPC names at most `NpcFactions::MAX_OWN` factions and
`MAX_PER_NEARBY` per nearby NPC (eight NPCs), with a total bound on description
text.

## Profile rules

A rule's `faction` matches a new NPC by any membership, whatever its
visibility: a name (the game's or the shown one, ignoring case) or
`plugin|local FormID`.

## API

`/api/v1/edit/factions` (`api/v1/editing/factions.php`): list with search,
plugin, visibility, source and NPCs (`used`: `yes` or `no`) filters, change one faction, or set the
visibility of every faction found. Changes need a local browser or a logged-in
user and `X-Chim-Request: factions-edit`.
