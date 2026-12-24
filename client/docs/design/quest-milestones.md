# Quest milestones

Status: plugin side implemented 2026-11-30 (`features/quests/QuestMilestones`, plain-data rules in
`features/quests/QuestMilestoneWatch`). Not yet tested in game.

The server keeps lore that changes with the story (dynamic Oghma entries). It tells the plugin which quest
stages and actor deaths it cares about, and the plugin reports only those. Radiant and background quests
never leave the game: every other stage event ends at one hash lookup.

## Requests

- `GET /api/v1/quests/watch?playthrough_id=<uuid>&gamets=<int>` with `If-None-Match` when the plugin holds
  an ETag for the playthrough. Read at a compatible handshake while a game is played, after the
  activating `save/loaded` (or a new game's `save/created`) is answered 200, using that save's `gamets`,
  and after a `409 watch_stale`. There is no polling. Until the first 200 or 304 the watch is empty.
- `POST /api/v1/quests/progress`, type `live` (1 to 16 adds, no remove list) or `snapshot` (adds and
  removes, at most 512 items and 64 KiB per body; a larger difference is split into several bodies).

Forms are `{plugin, form_id}` exactly as `vanilla-decide` sends them: the file that first defines the
record and its local FormID as six upper-case hex digits (light plugins included).

## Behaviour

- Live: `TESQuestStageEvent` and the death event queue watched milestones that are not known and not
  yet sent in this load. The queue is sent 2 s after its first item, or at once when it holds 16.
- Snapshot: the first successful watch read after a load checks every watched stage with the game's
  `GetStageDone` (completed and stopped quests included) and every watched actor base with
  `GetDeadCount`. `done − known` is added, `known − done` removed, and nothing is sent when both are
  empty. Adds then count as known.
- Answers: `409 inactive_playthrough` / `inactive_session` drop the request; `409 watch_stale` reads
  the watch again and resends once; `503` retries once after 5 s; anything else is logged and dropped.
  The next load's snapshot repairs anything lost.
- `log_entry` is `null` by default. With `[QuestMilestones] ReadJournalEntry=1` in `chim.ini` it is
  read from the player's quest log (`PlayerCharacter::questLog`): among the logged entries of that
  quest stage that have text, the lowest entry index whose conditions pass now, or `null`. An entry
  the game never wrote to the log cannot be seen, so it never counts. The list is read at its runtime
  offset on 1.6.1170 only; on any other runtime `log_entry` stays `null`. With the key at 0 nothing
  reads the quest log or that offset. Stage-done and death checks do not depend on this key.
- Alias fills: a requested reference alias gives its reference's base form and display name. Location
  alias fills are not exposed by CommonLibSSE-NG and are left out.
- Civil War holds (`hold_owner`, added 2026-12-01): the game keeps each hold's owner as `CWOwner`
  keyword data on its hold location (1 Imperials, 2 Stormcloaks), not in a quest stage. The watch's
  `holds` list names the locations, their starting side and the sides a rule wants. The plugin reads the
  value with the `GetKeywordDataForLocation` condition function in every load snapshot and once 10 s
  after any stage of a `hold_probes` quest (sieges, the finale, the Season Unending council), and reports
  a side that is neither known nor sent. The starting side is reported only after the other side held the
  hold. Hold sides are history: they are never removed. A game without the `CWOwner` keyword reports none.
- Hold Jarls (`hold_jarl`, added 2026-12-13): vanilla quests (MQ302, CWResolution01) find a hold's sitting
  Jarl with `GetInFaction JobJarlFaction`; the Civil War swaps Jarls by moving them in and out of that faction.
  The watch's `jarls` names the faction and, per hold, the placed actors that can be its Jarl (the server's
  `jarls.json`, from a read-only xEdit dump: 20 actors for the nine holds). The plugin asks the same condition of
  each candidate that is alive, at the same moments as the holds, and reports the first that sits (or none) when
  it differs from the server's newest. A hold none of whose candidates is loaded is not read. Jarls are history
  too and never removed.
- Houses and bounties (`house_owned`, `hold_bounty`, added 2026-12-13): the house purchase script
  (`HousePurchaseScript.PurchaseHouse`) makes `PlayerFaction` the owner of the house's interior cell, and Raven Rock makes
  the player the owner of Severin Manor. The watch's `houses` lists the cells World Oghma rules name; the plugin reports
  a cell whose owner is `PlayerFaction` (Skyrim.esm 000DB1) or the player once. The watch's `bounties` names each hold's
  crime faction; `TESFaction::GetCrimeGold()` is the player's bounty there, reported whenever it differs from the
  server's newest (a clean record is never sent). Both are read in the load snapshot, at the hold checks and when the
  player settles in a new location.


## Before turning on ReadJournalEntry

The quest log read uses engine memory that has not been checked in game. Verify on 1.6.1170 first:

1. **Offset.** `BSSimpleList<TESQuestStageItem*>` at `PlayerCharacter + 0x578`. It comes from
   CommonLibSSE-NG's single-runtime layout (`questLog` at 0x570, `objectives` at 0x580, plus 8 from
   1.6.629), and the repository already reads `objectives` at 0x588 (`QuestJournal`). Check that the
   first nodes' `owner` are quests the player has journal text for and `owningStage->data.index` are
   their stages.
2. **`index`.** `TESQuestStageItem::index` must be the entry's 0-based position in its stage's log
   entry list, in record order, counting entries without text. Compare with xEdit for a stage with
   several entries, such as CWSiegeObj (Skyrim.esm 096E71) stage 9000 (expect 1 to 4, never 0) and
   DLC1VQ08 (Dawnguard.esm 007C25) stage 20.
3. **`hasLogEntry`.** It must be true exactly for entries with journal text (CNAM), so the
   empty-text entry 0 of CWSiegeObj 9000 is skipped.

The `quest_milestone_sent` log lines and the server's stored rows show the values that were sent.

Log lines start with `quest_watch_` and `quest_milestone_`.
