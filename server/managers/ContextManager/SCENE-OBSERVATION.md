# Scene observation

What the game reads about the scene at the moment it asks an NPC to speak, so a
Rechat follow-up, a bored line or an event comment knows as much about the
moment as a direct line does. Nothing is polled: a value is never older than
the request that carries it.

The game sends these fields only to a server whose health answer has
`capabilities.scene_observation: true`.

## `scene_observation`

Accepted on `dialogue.request` and `dialogue/observe` lines, `dialogue.rechat`,
`dialogue.companion_comment`, `dialogue.npc_bored`, `dialogue.event_comment` and
`dialogue.plugin_comment`.
Every part is optional. `api/index.php` takes the field out of the body before
the body limits of the short comment requests apply and before any plugin
sees it; one larger than `SceneObservation::MAX_WIRE_BYTES` (24 KiB) as JSON is
dropped. `SceneObservation::canonical()` keeps only valid values; a malformed
part is dropped on its own and never refuses the line.

| Part | Sent on | Contents |
|---|---|---|
| `speakers` | every request | Up to 8 `{rid, state?, equipped?, condition?}`. Only the NPCs the request may be answered by are kept; an event comment lists every candidate. |
| `speakers[].state` | every request | `posture` (`sitting`, `sleeping`), `furniture`, `combat_target`, and true flags `sneaking`, `weapon_drawn`, `in_combat`, `restrained`, `unconscious`, `bleeding_out`, `in_scene`. |
| `speakers[].equipped` | lines without a player utterance | Up to 8 `{name, slot}`; slot is `head`, `body`, `hands`, `feet`, `shield`, `circlet`, `amulet`, `ring`, `right_hand` or `left_hand`. |
| `speakers[].condition` | lines without a player utterance | `health`, `stamina`, `magicka` as `{current, max}`. |
| `player` | every request | `race` (the current race's name), `sex`, `equipped` as above, `weapon_drawn`, `sneaking`. |
| `player.grabbed` | when observable | Current world object names by flat grab or right and left hand. Empty means released. Equipment visibility and item exclusions apply. |
| `location` | lines without a player utterance | As `dialogue.request`'s `location`. |
| `actors` | lines without a player utterance | `present` (16 kept), `companions` (8) and `nearby` (12), rows as on a direct line. |

A direct or observation `dialogue.request` already carries `location`,
`actors`, `condition_snapshot` and `listener_inventory`, so it adds only
`speakers[].state` and `player`.

Rows of `actors.present` and `actors.nearby` may also carry `busy`,
`restrained`, `unconscious`, `sleeping` and `hostile` (to the player), each
only when true.

## What the prompt gets

- The speaking NPC: its stored sex and race (`core_npc_actor`), and its state
  as `<activity>`. On lines without a player utterance also its equipped items
  and condition words.
- The actors around: stored sex and race beside each name, and `asleep`,
  `busy in a scene`, `restrained`, `unconscious` or `hostile to the player`.
- The player: `<player_identity>`, unless the NPC's Prompt sections list leaves
  `player_identity` out. What the player wrote about their character is separate.
- A Rechat follow-up describes the actors of its own observation. The request's
  `actors`, which say who witnesses the line, are unchanged. The location stays
  that of the observation, else that of the line that opened the exchange.
- A plugin comment is written with the full prompt, so the scene appears in
  its usual sections.
- A bored line carries the whole dialogue prompt, scene included.
- Its Director request, and companion and event comments, get one scene block of at most
  `PromptManager::MAX_SCENE_CHARACTERS` characters: world, the speaker right
  now, the player, up to 8 actors, the party and creatures. No skills, spells,
  full inventory, lore or actions.

The NPC's prompt exclusions apply to all of it. Combat barks, quest comments
and Director lines do not read the observation.
