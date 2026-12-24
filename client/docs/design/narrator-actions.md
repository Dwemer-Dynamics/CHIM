# Typed narrator actions

The private narrator can grant the player one bounded effect after its reply to the player's own
line. These are typed actions that the player confirms:

| Action | Effect | Checked again in the game |
|---|---|---|
| `narrator_spawn_item` | Adds `count` of one item to the player. | The form loads from its plugin (matched without regard to case) and local FormID. Its type is weapon, armor, potion, ingredient, misc item, ammo, book, scroll, soul gem or light. It is a playable inventory object and not gold. `count` is 1 to 100. The player's count must rise by exactly `count`. |
| `narrator_give_gold` | Adds `amount` gold (Gold001). | `amount` is 1 to 10000. The player's gold must rise by exactly that much. |
| `narrator_teleport` | Moves the player to a place's map marker. | The location and marker load. The marker has map data and is `kCanTravelTo`: the player discovered it, the same rule the world map uses for fast travel. The player is not in combat. |
| `narrator_teleport_npc` | Moves one registered NPC next to the player. | See [Teleport NPC](#teleport-npc). |
| `narrator_spawn_npc` | Places a new character, drafted by the Create Character generator, near the player. | See [Spawn NPC](#spawn-npc). |

The server owns the choice and ships all five disabled (see the chim ActionsManager README,
"Narrator actions"). The model never writes a form, count, amount, place, NPC or console text; the
spawn's character comes from the Create Character generator's closed choices.

Source: `src/features/narrator/NarratorActions.{h,cpp}`.

## Offer

Only while health reports `server.capabilities.narrator_actions` as JSON `true`
(`ServerHandshake::narratorActionsGeneration()`). Only on the narrator checkpoint `generate` that
answers the player's own line: no trigger, book reading, book summary, Smart Wait or scene commentary.
That generate carries:

```json
"narrator_actions": ["narrator_spawn_item", "narrator_give_gold", "narrator_teleport",
                     "narrator_teleport_npc", "narrator_spawn_npc"]
```

The last two are listed only while health also reports `server.capabilities.narrator_npc_actions` as
JSON `true` (`ServerHandshake::narratorNpcActions()`): an older server refuses a list with a name it
does not know, which would turn off the first three too.

The plugin records that operation id, the load session and the connection generation. A newer offer
replaces it. A question of another operation that is still waiting is cancelled (`new_line`).

## narrator.action

A `message_available` frame with `message_type` `narrator.action` is fetched from
`/api/v1/messages/<id>`, like a dialogue result:

```json
{"type": "narrator.action", "action_receipt": 1, "origin_request_id": "…", "chain_id": "<operation id>",
 "session_id": "…", "narrator_id": "…", "narrator_name": "<configured name>",
 "result": {"kind": "narrator_action", "action": "narrator_give_gold", "owner_rid": "00000014",
            "narrator_give_gold": {"amount": 250}}}
```

The plugin accepts it only when all of these hold:
- the session is the one being played;
- `chain_id` is the recorded operation;
- the connection generation is unchanged;
- no other narrator question is waiting;
- the result has exactly the documented shape.

`result.narrator_teleport_npc` is exactly `{name, character_id, plugin, refid}` (`plugin` `""` and an
`FF` `refid` for a runtime actor) and `result.narrator_spawn_npc` exactly
`{name, occupation, race, sex, idea}` (`sex` `Male` or `Female`).

It is accepted at most once. A replayed message id does nothing. A malformed result is refused
(`binding_mismatch`, `form_invalid`, `count_invalid`, `amount_invalid`, `marker_unavailable` or
`npc_invalid`). A message for another operation is cancelled (`superseded`).

## Confirmation

The question waits until the narrator's reply of that operation has finished playing and its child
was applied (`noteReplyPlayed`), the chat is closed and no menu, pause or other CHIM window owns the
screen. While the chat is open, the player sees one notice. The question names the narrator by its
configured name, never by a fixed word ("Your narrator" only when no name is known), and states the
exact effect:

> Sheogorath wants to give you 3 x Potion of Healing.

It is shown in the CHIM confirmation (kind `narrator`, buttons Cancel / Allow, Cancel focused,
page version 8). The game's message box (Cancel / Allow) asks instead when the dialog cannot own
the screen. Only Allow runs it.

These all run nothing and ask for no reply:
- Cancel, Escape or the close control: `player_cancel`.
- An NPC direct line: `new_line`.
- Push-to-talk: `push_to_talk`.
- Cancel Reply, a target switch, a disconnect, or a reply that could not be played: `reply_cancelled`.
- Waiting more than 90 s to be shown, or 60 s for an answer: `expired`.
- A game menu over the dialog: `interrupted`.
- A load discards the question and its report.

## Teleport NPC

On Allow, the game finds the actor by its plugin and local FormID, or by the runtime rid, and moves it
next to the player (`MoveTo` the player, the engine's own safe cell move) only when all of these still
hold. Each refusal reports its reason, runs nothing and tells the player why.

| Rule | Refusal |
|---|---|
| The actor loads, is not the player, deleted or disabled, has a cell, and shows the published name. | `npc_unavailable` |
| It is the CHIM NPC the server named: this load's registration has that `character_id`. A runtime (`FF`) actor must be registered in this load, because the game reuses those ids. | `npc_not_registered` |
| It is alive. | `npc_dead` |
| It is not essential or protected (quest-critical). No allow rule exists for these. | `npc_protected` |
| It is not a summon or commanded actor, and not riding. | `npc_unavailable` |
| Neither it nor the player is in combat. | `npc_in_combat`, `combat` |
| Neither it nor the player is in a scene (vanilla scripted scenes, including a follower's). | `npc_in_scene` |
| It is not asleep or getting into or out of bed. | `npc_sleeping` |
| When both are outside, they are in the same worldspace. An actor indoors, or outside in the player's worldspace, is moved. | `npc_other_worldspace` |

The server already left out NPCs the game reported essential, NPCs with more than one actor link,
two NPCs of one name, NPCs moved within the cooldown and every NPC once the playthrough cap is used.
An applied move is written to the server's ledger and the NPC gets one event: "<narrator> moved <name>
to the player's side in an instant, by the player's wish."

## Spawn NPC

The server drafts the character before it publishes the action (one bounded call to the configured
background large model connector, with the decision model on or off). On Allow, the game first checks
the player's place: not in combat (`combat`), not in a scene or the dialogue menu (`in_scene`), with
the player's 3D and cell loaded (`place_unavailable`), and not in an interior marked "Can't Travel From
Here" (`place_forbidden`; the engine headers name that cell bit `kCanTravelFromHere`). It then lets
`character.spawn` place one character without the open Create Character menu
(`CharacterCreator::approveNarratorSpawn()`, a one-use ticket for 30 s), and posts:

```json
{"action": "spawn_npc", "playthrough_id": "…", "session_id": "…", "operation_id": "<chain_id>",
 "message_id": 123, "request_id": "<the ticket>"}
```

to `/api/v1/narrator/checkpoint`. The server checks the message, the switch and the caps again,
imports the profile, records its provenance and calls `character.spawn`, the same placement Create
Character uses: a persistent actor at the player, named, dressed and registered (`npc.add`) like any
created character, kept in the save's `CCRT` record. The answer is `{"spawned": true, "character_id",
"rid", "complete"}` (receipt `applied`, `npc_spawned`; the player sees "<name> arrives.") or
`{"spawned": false, "reason"}`: `cap_playthrough`, `cap_hour`, `cap_active`, `disabled`,
`session_mismatch`, `binding_mismatch`, `name_taken` or `draft_invalid` are reported as refused,
`place_failed` and any other failure as failed (`apply_failed`). A load withdraws the request with
the question.

**Rollback.** The actor exists only in saves made after it was placed, so loading an earlier save
has no such actor; Create Character's `CCRT` record of that save has no placement either, so the same
character is never placed again by a retry. The server's existing rule makes an NPC registered after
the loaded save point inactive, and the narrator's event about it is discarded with that timeline. The
caps' total and hourly counts keep it (a rollback never gives a spawn back); the active count does not.

## Receipts

Every narrator.action is marked `action_receipt: 1`. The report uses the shared route
(see [Dialogue actions, "Action receipts"](dialogue-actions.md#action-receipts)) with `owner_rid`
`00000014` and `character_id` `null`, because a narrator has no NPC. `ActionReceipts::prepare()`
accepts a `narrator_action` result only with that owner and no `character_id`.

| Outcome | Reasons |
|---|---|
| applied | `item_spawned`, `gold_given`, `teleported` (the move was started), `npc_teleported` (the move was started), `npc_spawned` |
| refused | `binding_mismatch`, `form_invalid`, `count_invalid`, `amount_invalid`, `marker_unavailable`, `marker_undiscovered`, `combat`, `confirm_unavailable`, `npc_invalid`, `npc_unavailable`, `npc_not_registered`, `npc_dead`, `npc_protected`, `npc_in_combat`, `npc_in_scene`, `npc_sleeping`, `npc_other_worldspace`, `in_scene`, `place_unavailable`, `place_forbidden`, and the server's spawn refusals above |
| cancelled | `player_cancel`, `new_line`, `push_to_talk`, `reply_cancelled`, `superseded`, `expired`, `interrupted` |
| failed | `apply_failed` (the count did not change as expected, or the spawn answer did not arrive), `place_failed` |

The narrator's prompt does not read receipts, as for the first three actions: a refusal reaches the
player as a notice and the server as a receipt reason.

## Not done

- Not tested in game. The two NPC actions were built and checked on the server only.
- There is no INI switch on the game side. The server metadata switch (off by default) decides, and a narrator whose own `narrator_actions_enabled` is false gets none of them (Narrators page, Behaviour tab).
- The in-game assistant never runs the NPC actions: `runForAssistant()` refuses them (`binding_mismatch`).
- A spawn whose server answer takes longer than the API read timeout (10 s) is reported failed, even
  if the character was placed; the server's ledger and Create Character show it.
