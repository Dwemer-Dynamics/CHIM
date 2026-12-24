# Background Life real economy: merchants and transfers

Status: built (game side, server side), 2026-11-27. Not yet tested in game. Background:
`docs/design/background-life.md`, `docs/design/bgl-drive.md`, and chim `managers/BglManager/README.md`
(sections "Economy (simulated)" and "Economy (real) and buying from merchants").

The server decides every deal and its price; the game only reads merchants and moves what the server
already decided. The calls live in `src/features/bgl/BglEconomyRpc` and run on the game thread
(`RpcDispatcher::Thread::Game`). Work shifts (2026-11-30: miner, farmer, services) use the `produce`
shape of `bgl.transfer` and `bgl.item.find`.

## `bgl.merchant.get`

- **Params:** `{"actor": {plugin, refid} | {rid}}`.
- **Merchant:** the first vendor faction of the actor (`TESFaction::IsVendor`) that has a merchant
  container and whose start and end hours differ (equal hours never open; always open is 0-24). Faction
  changes of the save override the base record; a negative rank is not a membership.
- **Answer:** `actor {rid, name}`, `faction {rid, name}`, `container {rid}`, `hours {start, end}`,
  `buys_stolen`, `buys_non_stolen`, `unrolled_leveled` (units of leveled lists the game has not rolled
  yet, so they are not goods), and the container's `items`, `gold` and `truncated` in the shape of
  `actor.inventory.get` (at most 200 stacks; `ActorInventory::read` now takes any reference).
- **Restock:** Skyrim refills a merchant container (goods and gold) every `iDaysToRespawnVendor` game
  days (2 in vanilla), but only when the container's cell loads, so a merchant the player never visits
  kept what the last Background Life deal left (Belethor stayed at 17 gold for weeks, 2026-12). Before
  the read, `BglMerchantRestock` resets the container (`ResetInventory`) once that many game days have
  passed since its last refill. A container whose cell is attached counts as refilled by the game and is
  never reset; neither is one while a barter, container or gift menu is open, nor one the game never
  refills (no Respawn flag, such as a player-run shop chest). A container with no refill noted starts its
  count at its first read, so a read never refills a merchant sooner than the game would. The refill days
  are kept per save in the co-save (record `BGLM`, at most 512 containers). The answer's `restock` says
  what happened: `restocked`, `not_due`, `loaded`, `menu_open` or `no_respawn`; the log line
  `bgl_merchant_restocked` names the container.
- **Errors:** `bad_params`, `actor_not_found`, `not_a_merchant`.

## `bgl.merchant.list`

Lists every merchant the game holds, loaded or not, so the server can keep a catalog of who sells where.

- **Params:** `limit` (1 to 500, default 300) and `offset` (default 0), both optional.
- **Merchants:** every actor reference in the game's form map (`TESForm::GetAllForms`, read under its
  lock; persistent NPCs of cells far from the player are there too) whose vendor faction has a merchant
  container, by the same rule as `bgl.merchant.get`. The player and deleted references are left out; dead
  and disabled merchants are listed with a flag. Ordered by FormID, so `offset` pages the same way every time.
- **Answer:** `{"merchants": [...], "truncated", "total", "offset", "next_offset"}` (`next_offset` null on the
  last page). Each merchant:

```json
{"actor": {"plugin": "Skyrim.esm", "refid": "0001A67C"},
 "name": "Adrianne Avenicci",
 "faction": {"rid": "<faction rid>", "name": "<faction name>"},
 "container": {"rid": "<container rid>"},
 "location": {"plugin": "Skyrim.esm", "baseid": "<location FormID>", "name": "Warmaiden's"},
 "hours": {"start": 8, "end": 20},
 "buys_stolen": false, "buys_non_stolen": true,
 "loaded": false, "dead": false, "disabled": false}
```

  `actor` is `{"rid": "FF..."}` for a reference made at run time. `location` is the actor's editor location
  (where its persistent reference was placed), or else its current location, or null; it is keyed by plugin
  and local FormID like the location catalog. Runs on the game thread in one pass; RpcDispatcher answers
  `not_in_game` before a save is loaded. Errors: `bad_params`. Log line: `bgl_merchant_list`.

## `bgl.transfer`

```json
{"transfer_id": "ledger-42", "actor": {"plugin": "immersive wenches.esp", "refid": "0023FF66"},
 "merchant": {"plugin": "skyrim.esm", "refid": "0001A67C"},
 "give": null, "take": {"item": {"rid": "0005ACE4"}, "count": 2}, "gold": -22}
```

Accepted shapes (anything else is `bad_params`):

| Deal | merchant | give / take | gold |
| --- | --- | --- | --- |
| Wage | null | neither | > 0, added to the NPC |
| Sale to the market | null | give | > 0, added to the NPC; the item is removed from the game |
| Sale to a merchant | set | give | > 0, from the merchant's container |
| Purchase | set | take | < 0, the NPC pays the merchant's container |
| Production | null | neither; `produce` set | 0 to 10000, added to the NPC (0: no pay) |

A services shift is a plain wage. A miner's or farmer's shift is a production (see below).

An item is `{plugin, baseid}` or `{rid}`, never gold or a leveled list; count is 1 to 50 and gold at
most 10000 either way.

Every call also names `playthrough_id` and `session_id`, the load it was decided for (lowercase UUIDs). A
missing one is `scope_required`, a malformed one `bad_params` and another load `session_mismatch`; nothing
moves and repeats are answered only within the named load. Each load also has a rolling budget: at most 30
new transfers moving or making at most 30000 gold in all within 60 s. A call past it answers `busy` and
changes nothing, so the server asks again later. Repeats of a remembered id are not counted.

Steps:

1. A `transfer_id` seen before (the last 256 that moved or may have moved something, kept in memory for the
   session) answers its first outcome again, with `repeat: true` on a success. The server reuses the id
   when it asks again after a lost answer, so a deal never happens twice in one session.
2. The parties are resolved; the merchant must still have a vendor faction with a container. While a
   Barter, Container or Gift menu is open the call answers `busy` and nothing moves.
3. The four stacks (item and gold of the NPC and of the container) are read with a filtered inventory
   read. A stack a deal touches must be usable: no quest flag, worn or enchanted units, and extra data
   only of the count, leveled-item and ownership kinds. Ownership is not checked, whoever it names: what an
   inventory holds belongs to whoever holds it (in game Orianne's 267 gold was marked as the player's,
   00000007, because the player gave it to her). Refusals here: `no_item`, `merchant_no_item`, `item_not_plain`,
   `no_funds`, `merchant_no_funds`, `gold_not_plain`; their message lists the four stacks and why a stack
   is not usable (for example `npc_gold=1332(extra_type=1C)`).
4. The item moves first (`RemoveItem` into the other side, or `kRemove` for the market), and all four
   totals must change by exactly the count. An item that did not move is `item_not_moved`; anything
   else is `uncertain`.
5. Then the gold (`AddObjectToContainer` for wages and market sales, `RemoveItem` between the sides
   otherwise), checked the same way. When no gold moved at all and the item moved between two inventories,
   the item goes back with the mirror call and only an exact return answers `gold_not_moved`; a partial
   move, or an item already removed from the game, answers `uncertain` and is never repaired by guessing.

The answer of a success holds the NPC's new `item_count` and `gold`, and the container's `merchant_gold`
and `merchant_item_count`. Log lines: `bgl_merchant_read`, `bgl_transfer_started`, `bgl_transfer_done`,
`bgl_transfer_refused`, `bgl_transfer_item_not_exact`, `bgl_transfer_gold_not_exact`,
`bgl_transfer_repeated`.

### Production (`produce`)

```json
{"transfer_id": "job-17", "actor": {"plugin": "skyrim.esm", "refid": "0001A694"},
 "merchant": null, "give": null, "take": null,
 "produce": {"item": {"plugin": "Skyrim.esm", "baseid": "00071CF3"}, "count": 3}, "gold": 10}
```

A work shift's output: `count` units of the item are made from nothing in the NPC's inventory
(`AddObjectToContainer`), then the pay, when `gold` is above 0, made from nothing too. `merchant`, `give`
and `take` must be null or absent and `gold` 0 to 10000 (absent counts as 0), else `bad_params`.

The item must be producible: a misc object (ore, ingots, pelts...), an ingredient or a food, playable,
named, not gold, not deleted and not a leveled list. Weapons, armor, books, keys, potions and scrolls are
left out. Refusals before anything moves: `bad_item` (the reference names no producible item), `bad_count`
(not 1 to 50), `item_not_plain` (the NPC's stack of that item holds quest, worn or enchanted units or
other extra data, or would pass 1000000), `gold_not_plain`, `busy`, `gold_unavailable`.

The id, the repeat rule and the before/after checks are the ones above: the item total must grow by
exactly `count` with the gold unchanged (else `item_not_moved` when nothing changed, `uncertain`
otherwise), then the gold by exactly `gold`. When no pay arrived at all the units are removed again
(`kRemove`) and only an exact undo answers `gold_not_moved`; anything else is `uncertain`.

A success answers `{"transfer_id", "item_count", "gold", "merchant_gold": null, "merchant_item_count":
null}` with the NPC's new totals. The log line `bgl_transfer_started` names `produce=<FormID>`.

## `bgl.item.find`

Params: `name` (1 to 255 characters) and optional `limit` (default 5, 1 to 20). Finds the producible items
(the rule above) whose display name equals `name`, ignoring ASCII case and outer spaces, so the server can
turn a name typed in its UI into the item reference `produce` takes. Every form of the game's form map is
read once under its lock (`TESForm::GetAllForms`), like `bgl.actor.find`.

Answer, ordered by FormID:

```json
{"items": [{"rid": "00071CF3", "plugin": "Skyrim.esm", "baseid": "00071CF3", "name": "Iron Ore",
            "value": 7, "type": "misc"}],
 "truncated": false}
```

`rid` is the loaded FormID; `plugin` and `baseid` (the local FormID) are null for a form made at run time.
`value` is the base gold value; `type` is `misc`, `ingredient` or `food`. `truncated` says more items
matched than the limit. Errors: `bad_params`; RpcDispatcher answers `not_in_game` before a save is loaded.
Log line: `bgl_item_find`.

## Not yet

- Leveled lists in a merchant container the game never rolled are counted (`unrolled_leveled`) but not
  rolled; a container nobody ever opened may show no goods.
- Vendor hours, the buy/sell form list and stolen-goods flags are reported but not enforced.
- Sales to a merchant are possible in the game call, but the server still sells at the market.
