# AI quest assets: NPCs, items and letters

Status: implemented 2026-12-09, built only. Not yet tested in game.

A CHIM AI quest step can place a named NPC near the player, give or place an item,
and give or place a letter the player can read. The server (chim) owns the quest
definitions; the plugin owns what is placed, so a placement follows the save that
made it. Code: `src/features/quests/QuestAssets.cpp`.

## Calls

Both run on the game thread as bound tasks, only for the ready load
(`not_in_game`, `session_mismatch` otherwise), and answer only while that load is current.

`ai_quest.assets.sync`: exactly `playthrough_id`, `session_id`, `quest_id`,
`revision` (1 to 2147483647), `step_count` (1 to 8) and `assets` (0 to 8 objects).
Each asset has an `id` slug (1 to 40 bytes, unique in the call), a `kind`, a
`step` (0 to `step_count - 1`), a `plugin` and a `form_id` (eight uppercase hex
digits, plugin-local), and exactly:

| Kind | Other fields | Form must be |
|---|---|---|
| `npc` | `name` (1 to 240 bytes, one line) | NPC_ |
| `item` | `count` (1 to 1000; 1 when placed or named), `delivery` (`give` or `place`), `name` (0 to 240 bytes) | WEAP, ARMO, ALCH, MISC or INGR |
| `letter` | `title` (1 to 320 bytes, one line), `text` (1 to 6000 bytes, line breaks allowed), `delivery` | Skyrim.esm `DBHandPrintNote` (`000C2BE4`) |

Anything else is `bad_params`, and nothing changes. The list is kept for this load.
The quest's current step is read from `QuestProgress` (the `QPRG` co-save). The
answer repeats the scope and gives `outcome` (`reconciled` or `progress_unavailable`,
for a quest this save holds at another revision), `current_step`, and either
`placed`, `present` and `failed` counts or, for a completed quest, `deleted`.

`ai_quest.assets.retain`: exactly `playthrough_id`, `session_id` and `quest_ids`
(0 to 32 lowercase UUIDs, every activated quest). The world objects of every
tracked quest not listed are deleted. Answer: the scope, `ended_quests`, `deleted`.

## What the game does

- Only the current step's assets are placed. When `ai_quest.progress.advance` is
  `applied`, the new step's assets are placed at once from the list kept for this
  load; past the last step, the quest's world objects are deleted.
- An NPC, or anything with `delivery` `place`, is `PlaceObjectAtMe(base, persist)`
  at the player and renamed with `SetDisplayName`. Its reference is tracked.
- A given item or letter is queued to `CHIM_Helpers.QuestAssetGive`: a named one is
  placed, renamed and added to the player, so the name stays on the player's copy;
  an unnamed one is `AddItem(base, count)`. It is tracked without a reference.
- A letter's text is stored first with `BglLetterNotes::storeText` under its title,
  the same file a Background Life letter uses, so the existing note reader shows it,
  with the page the server draws (`bgl-letters.md`).
  A letter and a Background Life letter with the same title share one text.
- Deleting queues `CHIM_Helpers.QuestAssetDelete` (`ObjectReference.Delete`) for each
  tracked reference still in a cell: the object goes once nobody sees it. Items and
  letters the player holds are never taken back.

## Save and load

Record `QAST` version 1: count (`u32`, at most 256), then per placement the quest
ID (36 bytes), the reference FormID (`u32`, 0 for a given item) and the asset ID
(`u8` length, 1 to 40 bytes). It is written only when something is tracked. A
tracked asset is never placed again in that save. Loading an earlier save restores
that save's placements; the server sends its lists again for the new load.

Compiled with MSVC; nothing here was run in the game.
