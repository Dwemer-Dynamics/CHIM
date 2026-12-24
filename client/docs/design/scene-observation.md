# Scene observation

Every request that asks an NPC to speak says what is going on right now, read
once on the game thread when the request is built. Nothing is polled or kept,
so a reading is never older than its request.

Physical grabs are separate from inventory pickups and equipped gear. The live
`player.grabbed` reading maps `flat` or VR `right` and `left` to object names.
An empty object clears the previous hold. Without a hand interface the field
is omitted. This reading never grants permission to take an item.

The game checks for changes after grab and release notifications and every
250 ms while playing. VR notifications settle for 75 ms so switching hands
can preserve the same reference. A queued gesture expires after five seconds. The game sends `grab_item` and `release_item`
as player actions with `item_name`, base `item_rid`, exact `reference_rid` and
`hand`. Only a nearby witness with sight of the player can comment.
Grabbing an object has a 1% base chance and a five-minute cooldown. Releasing
updates context and cancels a queued grab remark without prompting a new one.

## NPC contact

With GRIP events enabled, `[Context] GripEvents=1` (default) records the
affected NPC and the body part reported by the mod, including left or right
when supplied. Grabs, yanks and pins use `body_part`. Touches and brushes
use `body_area` and suppress repeats on the same NPC and area for ten seconds.
Release, leading, unpinning, mood and fed-up events also enter context.
Ending a touch is ignored. No body part is inferred from a release or from
the crosshair. These events do not trigger automatic speech or use the
object grab chance. Without the mod, normal object handling is unchanged.

`SceneObservation` is the one builder. It writes only while the server's health
answer has `capabilities.scene_observation: true`.

| Request | What is added |
|---|---|
| Typed or spoken line, action result, Soulgaze, book summary, continue | `scene_observation`: the listener's state, the player's look. The line already carries location, actors, condition and inventory. |
| Rechat follow-up | `scene_observation`: location, actors, player's look, and the responder's state, equipped items and condition. |
| Post-combat comment, bored line, extension comment | The same, for the one speaker. |
| Game event comment | The same, with every candidate speaker described, because the server picks one. |

Actor rows (`actors.present`, `actors.nearby`) also get `busy` (in a scene),
`restrained`, `unconscious` (or in bleedout), `sleeping` and `hostile` (to the
player), each only when true.

## Readers

- `skyrim/ActorActivity`: posture (sitting, sleeping), occupied furniture,
  sneaking, weapon drawn, combat and its target, restrained, unconscious,
  bleedout, in a scene.
- `skyrim/VisibleGear`: the weapon or torch in each hand and the worn armor of
  the vanilla clothing slots, the player included. At most 8 items.

## Size

Lines without a player utterance carry at most 8 speakers, 16 present actors
(nearest first), 8 companions and the nearby actors a direct line lists. They
carry no skills, spells or full inventory. The server keeps a further character
budget for the prompt.

## Not covered

Combat barks, quest comments and Director lines send no observation.

## In-game checks still needed

Sitting, sleeping, furniture names, weapon drawn, sneaking, a combat target,
restrained and unconscious actors, an actor in a scene, the player's worn and
drawn gear (also as werewolf or vampire lord), and one Rechat, bored, companion
and event comment each.
