# Post-combat companion comments

After the player and participating nearby teammates finish fighting or searching, CHIM waits three quiet seconds. It selects the nearest living, registered participant who is still following, breaking ties by reference ID. If nobody qualifies or dialogue is busy, the encounter is consumed without a comment and `companion_comment_skipped` logs the reason. Outdoors a follower may stand in the next cell of the same worldspace.

Comments are disabled by default. In chim, set `dialogue.companion_comments.enabled` and `dialogue.companion_comments.chance` (default 50) at the global, profile or NPC scope. An admitted generation attempt starts the shared 30-second cooldown. A reply that cannot start within 15 seconds is dropped.

The [player update](narrators.md#player-update-hook) observes combat and searching on the game thread, whether or not push-to-talk or open mic is set up, so a player without a voice key still gets post-combat comments and combat barks. A verified desktop hook or the VR input fallback can keep comments available when another plugin owns the slot. The request pins the follower's handle, RID, character ID, session and encounter UUID. New input, renewed combat, a load, loss of the socket or departure of that follower stops only the owned line. The server queues one voice result separately from ordinary dialogue and stores no player utterance for it.

Client and server changes must be used together. The feature is independent of the informational combat events.

## Game event comments

These events can get one remark from a nearby NPC:

| Event | Game source |
| --- | --- |
| `level_up`, `shout_learned`, `dragon_soul`, `lockpick` | Tracked statistics (`TESTrackedStatsEvent`: `Level Increases`, `Shouts Learned` and `Words of Power Learned` (both `shout_learned`), `Dragon Souls Collected`, `Locks Picked`). `lockpick` sends the lockpicking menu's target name and whether it belongs to someone else. |
| `bleedout` | The player's `TESEnterBleedoutEvent` |
| `woke_up` | A sleep of at least 4 hours that ran to its end (`time.skip` cause `sleep`, not interrupted), with `hours` |
| `fast_travel_arrival` | `TESFastTravelEndEvent`, with `hours`. Vanilla carriages and carriages hired through CHIM travel this way too. The location's name is read when the comment is asked for, after the destination has loaded. |
| `location_entered` | A settled change to a named location, other than the first location of a load |
| `overheard_conversation` | Two NPCs talking near the player (see below), offered to followers only |
| `mighty_kill` | The player or a follower brought down a dragon or a far stronger foe, offered to followers only, with `foe`, `victim`, `killer_rid`, `finisher` and `means` |

Each is also recorded as a `player.action` context event (or `time.skip` and `location`), whatever the server's comment settings.

**Holding events.**
- Up to three events are held, each for up to 90 seconds (`mighty_kill` up to 5 minutes; it also waits for the followers to stop fighting, and replaces that fight's ordinary post-combat comment). They wait until the player is out of combat, any fight is settled, and no speech, capture, narrator reply or other comment has priority.
- The same event again replaces the one held.
- A Word of Power is noted as `shout_learned`, so one word wall raising both statistics gives one comment.
- When the moment is quiet, the most important event is asked for and the others are dropped. The order is: notable kill, shout, dragon soul, level-up, bleedout, waking up, arrival, entering a place, lockpick, overheard conversation. An overheard conversation that cannot be offered (no follower heard both speakers, or the speakers left) is dropped on its own, and the other held events keep waiting.
- An event is dropped when it expires, crosses a load, or the server does not list it in `event_comment_types`. A server that takes event comments but lists no types gets the first four only.
- When nobody who may comment is near (a follower, for every event but `shout_learned`, `dragon_soul` and `level_up`), the event keeps waiting for one until it expires, as followers often arrive a little after the player.
- `location_entered` is also dropped when the player changes location again before it is asked for. An unplayed comment about a place is retired on the next location change, and every comment is retired when the player goes through a door or into another worldspace. Walking across a cell border outdoors retires nothing.

**Who speaks.**
- When the server reports `event_comment_candidates`, the plugin offers up to eight idle NPCs (followers first, then the nearest) with their distance and follower flag, and the server picks the speaker.
- The reply is bound only to an offered rid and character, the same way a quest comment's roster is bound. Before the server chooses, only fights are checked.
- An older server gets one speaker, chosen by the old rule.
- The request carries a small `details` object: lock target and ownership, hours, location name or destination, or the two overheard speakers.

**Overheard conversations.**
- Each ambient subtitle now carries:
  - `topic_kind` (`scene`, `hello`, `combat`, `detection` or `misc`), from the topic the speaker began;
  - `scene_rid` and `quest_rid`;
  - `listener_rid`, when the line answers another NPC.
- A line answers another when both are scene lines of the same scene, or custom topics (dialogue packages) said by two NPCs within 600 units of each other, within 20 seconds of each other, with no player input between.
- Greetings, combat, detection, idle mutters and lines whose topic was not seen never pair. Followers' own lines are not paired.
- Nothing pairs while the player is in the dialogue menu, and the lines before it are forgotten. A scene the player is part of (a briefing) is never an overheard conversation.
- A pair, or a scene, gets at most one `overheard_conversation` every 120 seconds.
- It is offered only to followers who are within `[Context] ListenDistance` of both speakers and are neither of them. It needs a server that picks speakers.

**Server settings.** In chim, these decide at the global, profile or NPC scope whether anyone speaks:
- `dialogue.event_comments.*` (types, readiness, per-event chance and cooldown, per-NPC cooldown);
- `dialogue.interjections.enabled`;
- `dialogue.unprompted.*`.

Event comments share the post-combat comment's single automatic place, playback checks, 15-second start limit and cancellation. They are sampled on the same player update hook, so they are unavailable where that hook is.

## NPC greetings

When the server reports `server.capabilities.npc_auto_greeting`, an NPC the server has just made active (the `npc.add` result with `active: true`, logged as `npc_activation ... active=true`) is queued for a greeting. The game does not look for NPCs on its own. On the player update it checks only the queued NPCs, and asks the first one that is within `[Context] ListenDistance`, can see the player, is not fighting and passes the idle speaker rules. The request is `dialogue.npc_greeting` with only the fields the server reads (`playthrough_id`, `session_id`, a fresh `chain_id`, `gamets`, `gametm`, `speaker_rid`, `speaker_character_id`), because the server caps the body at 2,048 bytes.

- A queued NPC waits at most 60 seconds to come near and in sight. Then it is dropped (`npc_greeting_skipped reason=expired held=...`, where `held` names the last check it failed: `too_far`, `out_of_sight`, `not_idle_speaker`, `fighting`, `not_loaded` or `game_busy`). Being in sight means the NPC sees the player or the player sees the NPC. At most 16 NPCs wait at once.
- The server decides: it greets only an NPC with `dialogue.auto_greeting.enabled` on, two full game days after the last direct exchange with the player. Every answer is logged as `npc_greeting_accepted` or `npc_greeting_skipped` with the server's reason (`disabled`, `too_soon`, `already_played`, ...).
- Only `busy`, a lost answer or a request that could not be queued is asked again, 10 seconds later, at most 4 times.
- Opening the dialogue menu drops every queued greeting: the player is already talking to someone.
- The queue waits while the player fights, uses push-to-talk, while a narrator reply or another comment is pending, or while speech is playing.
- The line takes the companion comment's single place: result kind `npc_greeting` is bound, checked and played like a companion comment, and an unplayed greeting is cancelled with `npc_greeting_only`.
