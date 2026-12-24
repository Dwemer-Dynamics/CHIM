# Named gestures

A direct typed or spoken line (`input_mode` `standard` or `voice`) sends `supports_resolved_gesture` as the JSON boolean `true`. Book summaries, Soulgaze scenes and action results do not.

The server may answer an ordinary NPC reply with `result.resolved_gesture`:

```json
{"cue": "point_hand", "variant": "PointClose", "event": "IdlePointClose", "plugin": "Skyrim.esm", "form_id": "000FFA0C"}
```

Stock replies require exactly those five fields.

## Optional animation packs

On SE and AE, the client reads the generated patch index once, on the first direct request.
It requires Animation Injector, the local XML and each loose clip to be visible to the game.
It sends `custom_gestures` with the NPC's `gender` and compatible `tokens`.
Older clients and VR continue using stock gestures.

A custom reply has exactly two fields, `cue` and `custom_token`. The token is the
first 32 hex digits of a SHA-256 hash of the mod, ID, clip and gender separated by NUL.
The game rechecks the local mapping and actor restriction at voice start before sending
`CHIM_<token>` once. No server-supplied graph event or file path is executed.
A refusal leaves speech intact. Stopping the line cancels a pending attempt. Once started,
the clip exits through the behavior graph. CHIM sends no blanket idle reset.

See the [catalog guide](../../../server/core/entities/GESTURE_CATALOG.md) for installation.

## Stock idle validation

- `cue` is a name of up to 48 letters, digits or underscores. The model sees category names. The server selects an enabled variant and sends its internal cue in this field.
- `variant` is the shipped variant identifier of up to 64 characters.
- `event` is the idle record's animation-event name, starting with a letter or underscore, followed by letters, digits or underscores, and at most 64 characters. It is compared with the record later. It is never sent to the animation graph on its own.
- `plugin` is the loaded file name, 5 to 123 characters, ending in `.esm`, `.esp` or `.esl` irrespective of case. The stem can contain letters, digits, spaces, underscores, hyphens and dots. A folder is refused.
- `form_id` is eight uppercase hex digits. The top byte is `00`, and the value is not zero. Use the plugin-local ID. The valid range for a loaded light plugin is 00000001 through 00000FFF, including ESL-flagged ESP files.

A missing object changes nothing. A malformed object is logged as `resolved_gesture_refused` and the line still speaks.

The opening segment of an ordinary `npc_reply` can carry at most one gesture. Later segments leave the gesture out. It is not kept for the player, the narrator, a book, a journal line, a combat bark, a companion comment, a multipart or presentation-part reply, Rechat, a grouped line, or a reply that carries `companion_order`, `trade_offer` or `action`.

The speech loop already watches the line. The first time that loop sees the audio thread playing this line's voice, it queues one game-thread task. The task does not wait, so speech is not held up. A text-only line, or a voice that never starts, queues nothing. It plays only while that line and load are still current, the speaker is the same live 3D actor captured when the line began, the actor's AI is on, and the actor is not in combat, furniture, a mount, a scene, or another non-idle state. The idle is `TESIdleForm` looked up by plugin and local id. Its event must match `event`. `CanUseIdle` and the idle's conditions must pass. The call is `PlayIdle`. There is no second attempt.

Skyrim starts the idle. An installed animation replacer can choose an alternate clip using actor and context rules. The shipped record remains the trigger.

VR plays gestures too: `SetupSpecialIdle` and `CanUseIdle` have VR addresses (see vr.md).

## Not verified

In-game lookup and playback still need testing. The offline program `chim_resolved_gesture_accept` checks the text rules. With a JSON file argument it checks an actual result object emitted by the server fixture. It does not prove lookup, `PlayIdle`, or that a gesture is visible.

A gesture that has already started is not cancelled when the line stops. A stop that lands in the moment between the last check and `PlayIdle` can still start the idle. Whether an installed replacer changes the clip has not been observed.
