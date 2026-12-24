# Director Mode

In chim Global Settings, open Task connectors, choose a Director model, and
enable Director Mode. In CHIM chat, choose Direct to give the current eligible
companion an order. Send and Enter continue to submit normal dialogue.

## Concurrent scenes

Select two or more NPCs and use Direct. A disjoint cast can use another
available channel. Each performer speaks in plan order with the earlier
performances in context. A player turn preserves unrelated casts. A scene
reserves its actors from planning through playback. Nearby NPC conversations
use [Rechat](multi-conversation.md) independently of the Director.

Before planning a scoped scene the server asks the game for up to 40 people
within 1,024 units of the first cast member. A playback report can name only
cast members and these bystanders, and their active registrations must still
match. If the nearby read fails or the game reconnects during it, only the
cast is eligible. Someone arriving later can hear audio but gains no memory
from that plan.

## Director orders

Director supports Follow, Wait, Release and Sit when CHIM can offer a seat
order. It also sends `sleep_orders: 1` and `action_receipts: 1` together when
that same listener can be sent to bed and both capabilities are the same live
handshake generation. Those two flags are checked again on the queued request
and removed before it is written if that generation changed. Sleep then uses
the existing `dialogue.action` receipt and companion sleep execution. A
Director instruction that cannot offer sleep is unchanged. A multi-actor scene
offers sleep for one actor only when that actor's companion offer is present,
that actor can be sent to bed, and `director_scene_sleep`, `sleep_orders` and
`action_receipts` are the same live handshake generation. A server that already
accepts Director scenes, ordinary sleep and receipts, and has no
`director_scene_sleep`, keeps that scene and is not offered Sleep on the roster.
A queued scene sleep is applied only while that actor's exact scene ticket,
the socket epoch, and those three capability generations captured with it are
still current. Aborting, cancelling, or replacing the scene removes
that ticket. Finishing the scene does not. The instruction is sent only to the Director model and
does not appear as a spoken line. If the instruction does not match an offered
action, a server that answers instructions with a line sends that companion's
own spoken line, addressed to the player, as an ordinary NPC reply, then a
`dialogue.action` with kind `director_spoken`. CHIM plays the reply like any
other and drops the order offer without a message. An instruction such as "ask
a personal question" is answered this way. When no order matched and no line
could be made, the server sends `director_no_action` and CHIM shows that no
supported order was found, pointing to selecting two or more NPCs in the group
for a directed conversation between NPCs.

The game submits one companion offer on the current load and chain. It
receives a regular companion action and applies the existing order checks
before starting it. Cancelling, replacing the offer or changing loads drops
a late result. A server without the Director route cannot receive it as dialogue.

## Multi-actor scene playback

Choose Direct with an explicit group of two to six eligible selected actors
to request a scene from a server that advertises `director_scene`. The
single-actor instruction remains available when no group qualifies or the
server lacks that capability. Scene Notes keep their own route.

The client checks the scene and chain IDs, current playthrough and load,
socket generation, exact cast, ordered lines, and per-actor action offers
before playback. An actor who can follow or inspect also sends that actor's
own target list. Follow uses the existing nearby follow scan. Inspect uses
the existing nearby actor scan, measured from that actor. The spoken plan
does not carry the chosen target. Each line is spoken through the existing speech path. The
plan's text is the line. An `audio_file` name is used when the plan includes
one. Any line may address the player; the next line follows it.

An earlier rule, "Addressing the player ends the scripted dialogue", was wrong
and is gone from the server and the DLL. The user may explicitly want several
NPCs to talk to them, so ending the scene there was arbitrary. The Director
decides how long the scene is. Only the player cuts it short, by speaking or
starting something else.

Only a delivered line is reported to the server as complete. Its response lists
the eligible action messages in dispatch order. Playback fetches each message by
ID once, checks its actor and load binding, and passes it to the existing action
executor. The next line waits for dispatch preparation. Long-running execution
and outcome receipts can settle later.

A managed innkeeper whose exact bed can be read, on a connection that advertises
`rent_room`, may also be offered that action. The scene stores that innkeeper
and bed apart from a direct-line room offer. The published plan carries
`cost_gold` for `rent_room` and no target. After that actor's line is spoken,
the fetched `room_offer` has to name the same actor, scene chain and fee. The
existing room confirmation, cancellation, save checks and payment then run.
A scene offer does not replace a direct-line offer, and a second confirmation
is not opened while one room request is already waiting.

Skipped or interrupted output stops the scene. New dialogue, a replacement
Director request, disconnect, or changing loads invalidates pending work.

## Plugin scenes

A plugin can request a scene through the existing game API. The game sends
the offered cast and the single-use moment ID. The server verifies the
source, the current load and the ordered character IDs before using the
stored direction. The usual offer checks, receipts and cast reservations
apply. Idle time never requests a plan.
