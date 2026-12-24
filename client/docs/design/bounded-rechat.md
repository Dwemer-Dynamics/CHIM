# Bounded Rechat

[Conversations](multi-conversation.md) describes the server controls, migration
and speaker policies. A conversation keeps its UUID across exchanges. A
player line starts a new chain. Nearby groups start with an NPC opener.
Every chain owns its cancellation state, frozen turn budget and playback
queue. Only the player's chain can offer actions or host a private narrator.

The plugin checks registered actor handles on the guarded engine input poll. It records who can hear each NPC segment just before the segment starts and keeps sampling the actors while it plays. It checks the candidate again before submission and the child before playback. If input polling is unavailable, late or off the engine main thread, continuation stops.

A player-group continuation sent on the engine main thread can also carry integer `sleep_orders` and `action_receipts` for the pinned responder, when that actor can be sent to bed, would pass the direct offer's distance, slot and quest checks, and both capabilities are the same live generation. The continuation does not advertise Follow, Wait, Sit or Release. The offer keeps the cancellation fence from when it was stored. A result is taken only when its action is `go_to_sleep`, its verb is `sleep`, and `result.rechat_parent_request_id` matches that parent and the owner is that responder. A wrong action or a malformed verb leaves the offer in place. The next continuation can be chosen while an earlier turn's sleep action is still unread, so each parent keeps its own offer until that action is taken, it times out, or the offer is invalidated. A normal end does not invalidate it: the last turn, no next speaker, and a rejected later continuation leave earlier admitted offers in place. A rejected or unsent continuation withdraws only that latest parent. Reset, a new root, new input, push-to-talk, a fence change, player cancellation, disconnect, a changed load, and an unsafe break drop the chain's remaining offers. A new line does that by resetting the exchange. An order already taken under an older fence is refused when that fence has moved. An unsafe break is unproven or interrupted speech, a changed turn, a missing speaker, no hearers, a departed group member, sneaking, or a spoken receipt that was withdrawn or rejected. At most 1000 offers wait. That is the upper bound accepted for `Max turns` and for the server's `rechat_max_turns`; a setting of 0 still allows unlimited turns, and further sleep offers stop at the bound. A rejected continuation still ends the exchange and withdraws only the parent it did not admit. Turn limits, speaker selection and speech proof stay as they are. An older server ignores the two fields. A continuation that is not built on the engine main thread stays speech-only. Group text, group voice, instruction, welcome, cheatmode and multi-actor Director scenes are not part of this offer.

A continuation can independently offer Toast for its pinned responder. The game requires the same live generation for `toast` and `action_receipts`, checks that the actor is eligible to raise a toast, and stores one offer for this parent. The server also checks the responder's profile permission and the in-game cooldown. It returns `result.toast: true` with the admitted `rechat_parent_request_id` and a receipt marker. The result consumes that actor's offer. The same exchange cancellation and load checks fence the toast until it ends. A normal end leaves the offer available until its expiry. The receipt records when the two idle requests were issued and leaves animation completion unconfirmed.

Each segment's spoken receipt is sent as the segment starts playing, so the server can choose and generate the next turn while the final segment is playing. A player-facing line without audio can play as timed subtitles. Nearby groups require audio. The follow-up normally waits until the current line ends. An approved overlap or interruption can advance the next turn within the shared start limits. New input, cancellation, load, disconnect, an interrupted segment and departure invalidate the exchange. Leaving the place of the root line also ends it and closes the server's Rechat (`rechat_ended reason=place_changed`): an interior is its own place, and every exterior cell of one worldspace is one place, the narrator's rule, so walking across a cell border in the wild keeps the exchange going while going through a door does not.

A segment with an inline stage direction can carry ordered playback parts when both the game and server support part receipts. The NPC still owns the reply and its listener. The direction does not get a separate turn, change the addressed actor, or trigger a gesture. This segment sends one playback receipt after its parts end. The receipt distinguishes finished audio, timed text, and parts whose delivery could not be proven. An interrupted multipart segment never advances the exchange. A completed multipart segment still participates in the existing rules for picking the next speaker.

The group is captured again for each turn. A speaker must still have the
joining number that qualified for the reply. Audience changes never alter
a sealed reply. The server copies the conversation ID from the root onto
each follow-up and its witnessed events.

## Streamed reply lines

A root request that carries `rechat_mode` also carries `rechat_streaming: true`, a JSON boolean. It tells the server this plugin can play a reply's lines before the server knows how many there will be. The flag is sent only on the root request. The server applies it to every follow-up of the exchange, and `dialogue.rechat` does not repeat it. A root request without Rechat fields (Rechat off, the player sneaking, too small an audience) carries no flag. An older server ignores it.

Two line shapes are accepted:

- Negotiated streaming: when the root request carried the flag and the server streams the reply, lines published during generation have `segment.count: null`. The final line carries the real count and has `segment.index == count - 1`.
- Counted fallback: an older server, a root request without the flag, or a reply the server does not stream sends every line with its index and the real count, as before.

Each Rechat line's `segment` decides whether it is the last line of its reply. Only when `segment.count` is a positive whole number and `segment.index` equals `count - 1` is the line the last. A missing `segment`, a missing, null or non-integer `count`, or a missing, null, negative or out-of-range `index` means the line is not the last. Values above the signed 64-bit range are also read as not last.

Next turn: the reply's set of lines is sealed once its counted final is known. Only the spoken receipt that completes the full sealed set (the server has a receipt for every index from 0 to `count - 1`) can return `rechat_next`. Receipts are separate requests and can arrive out of order, so the completing receipt may be an earlier index than the final, for example index 1 arriving after index 3 of a four-line reply. The plugin accepts `rechat_next` from the receipt of any line of the current turn. Every line of a reply shares its request and speaker, so whichever line carries it becomes the parent of the follow-up.

Playback start and output completion are separate events:

- Playback start sends the line's spoken receipt (`status: "spoken"`), with or without audio. It records that the line began.
- Output completion is the line's end. The exchange closes after the last turn only when the known last line of that turn has ended as played. A line that ends interrupted or skipped after its receipt closes the server's Rechat and ends the exchange. The relationship output report is sent only when audio output completes.

Effects:

- If the last turn's counted final never arrives, the exchange is not closed by playback. The next player line, cancellation, load or disconnect clears the idle exchange.
- With the counted fallback, the last line is still recognised and nothing changes.
- Root (ordinal 0) and follow-up lines are read the same way.
- The load epoch, session, chain and ordinal checks, and the cancel and interruption paths, are unchanged: a line from a replaced game or a stopped exchange is still dropped or skipped.

## Next speaker

The last qualifying receipt reserves the decision under the dialogue lock.
The server releases the lock during inference, then rechecks the load,
root, seal and eligible listeners before storing the choice. The reply
returns the selected NPC in "rechat_next". A continuation claims that
choice once and reuses the saved timing and genre. A later load, cancellation
or departure can invalidate an outstanding choice.
