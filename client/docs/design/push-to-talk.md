# Push-to-talk speech input

Status: first written and tested on its own branch (client commit `5f19ef5`, with the Escape key fix
`5ef7897`). On 2026-11-05 it was carried over by hand onto the current client (`bded334`), next to
the connection notice, book reads and delayed NPC registration that came after it. This integrated
version is untested: it has not been run in game, with a microphone or with a speech provider. The
evidence under "Earlier evidence" belongs to `5f19ef5` only.

Hold `[Voice] PushToTalkKey`, speak, release. The server turns the recording into text and the
text is sent to the NPC as if it had been typed. Off by default (`PushToTalkKey=0`).

Scope: one physical NPC listener, chosen like a typed line. Narrators and other non-NPC characters
are not supported by push-to-talk. Open mic (hands-free) reuses this take pipeline and is described
in `open-mic.md`. Settings stay in `chim.ini`; there is no MCM page.

## Live recognition for NPCs

Set `StreamPushToTalk=1` under `[Voice]` and restart. Supported connectors are Local Whisper,
the unkeyed Parakeet preset (`parakeet-tdt-0.6b-v3`), and Deepgram `nova-3`.
The default is off. Once the take passes 300 ms and has sound, CHIM checks support without
sending audio. When supported, the capture worker hands off 16 kHz mono PCM to a separate
upload thread. Audio can reach the server and provider **before release**, including audio
from a take later discarded. Cancellation prevents dialogue but cannot retract audio.
Use only on a trusted connection to CHIM. The plugin uses HTTP and the server uses TLS to Deepgram.

Deepgram receives live audio. For Local Whisper and Parakeet, CHIM starts one recognition
attempt during a quiet pause. If you speak again, CHIM discards the provisional words and
recognizes the entire recording at release. Continuous speech or background noise can leave
no time to start early. This works with the existing service versions.

Release finishes recognition. Only the final text enters the normal targeting path.
Open mic, narrator and assistant input retain their completed-recording paths. A failed stream
can cause one normal WAV upload and a second provider charge. An empty final or a busy response
does not trigger a retry. Set the option back to 0 to use completed recordings exclusively.

## Where the code lives

| File | Responsibility |
| --- | --- |
| `src/audio/Microphone` | Records the default Windows microphone, or the one named by `[Voice] MicrophoneDeviceId` (WASAPI shared mode, converted by Windows to 16 kHz mono 16-bit), into a WAV, and lists the recording devices in the log. No game or network code, no thread of its own |
| `src/net/ApiClient::postWav` | Blocking, cancellable `audio/wav` upload outside the JSON request queue, like `fetch()`, with its own time and answer-size limits. It fills `ApiResponse::connected` like queued requests but does not tell the connection notice |
| `src/features/speech/SpeakerManager` | The microphone hold: keeps NPC voices silent from before recording until the text is sent |
| `src/features/dialogue/PushToTalk` | Coordinates one take: key, hold, recording, upload, and delivery on the engine input poll |
| `src/features/dialogue/DialogueRequests` | `prepareTarget()` and `sendPlayerLine(text, target)` use the typed line's routing rules and keep the NPC chosen at key down. The listener is registered at once (`NpcRegistration::registerActor`), as for a typed line |
| `src/skyrim/GameEvents` | The key sink, menu, load and new-game events, and the chat callbacks. The one chat-open callback first ends a take, then runs the connection check (`ConnectionNotice::checkNow`) |
| `src/ui/ChatView` | `isVisible()` and the on-open callback; the UI knows nothing about push-to-talk |

## Settings (`chim.ini`)

| Key | Meaning |
| --- | --- |
| `[Voice] PushToTalkKey` | DirectInput code held while speaking, or on flat Skyrim an SKSE gamepad button code (266 D-Pad Up to 281 Right Trigger), as for every CHIM key; `0` (default) turns push-to-talk off. A value equal to `[Chat] ToggleKey`, `[Utilities] ToggleKey`, `[Npcs] ActivateKey` or `[Npcs] ResetKey` is refused at load (logged) and push-to-talk stays off |
| `[Voice] MaxSeconds` | Longest recording, 1 to 30 (default 30). Reaching it with the key still down discards the recording |
| `[Voice] MicrophoneDeviceId` | Windows endpoint ID of the microphone to record from. Empty (default) uses the Windows default recording device. See "Choosing the microphone" |

### Choosing the microphone

- **Where the ID comes from.** When push-to-talk starts, its worker thread (never the game thread)
  logs every active recording device once, before it waits for the first take:
  `microphone_available index=... default=yes|no selected=yes|no name="..." id=...`, then one summary
  `microphone_devices role=configured|default_capture_console count=... default_present=yes|no|unknown
  selected_present=yes|no|unknown|invalid|not_set`. Copy the `id=` value. The listing only reads the
  device list: nothing is activated or recorded. If it fails, each HRESULT or C++ exception is logged
  (`microphone_devices_failed step=...`) and the presence it could not establish is `unknown`; later
  takes still open the microphone themselves.
- **How it is written.** The raw ID, unquoted, as the whole value: `MicrophoneDeviceId=<id>`. The
  value is trimmed of surrounding spaces and otherwise used exactly; the client does not parse it,
  change its case or check its shape. A `;` after the ID is part of the value, not a comment, so put
  comments on their own line. The file is read once at startup: restart the game after a change.
- **Empty.** Every take asks Windows for the current default recording device (`eCapture`,
  `eConsole`), so changing the default in Windows applies from the next take.
- **Set.** Every take converts the ID strictly from UTF-8 to UTF-16 (a NUL byte or invalid UTF-8 is
  refused), opens it with `IMMDeviceEnumerator::GetDevice` only, and requires the device to be
  active and a recording endpoint (`IMMEndpoint` data flow `eCapture`). Any refusal ends the take
  without recording and is never answered with another device: the player sees "The microphone in
  chim.ini ([Voice] MicrophoneDeviceId) cannot be used; see the CHIM log." (or the usual privacy
  setting text when Windows denies access). The log names the step, `conversion`, `get_device`,
  `device_state` or `data_flow`, with its HRESULT, the state or data flow, and the requested ID in
  quotes (for `conversion` only its length in bytes, so unreadable bytes never reach the log).
- **Which device recorded.** Each take logs `microphone_device role=configured|default_capture_console`
  with the device's friendly name and the ID Windows reports for it.
- **Lost device.** A device that stops working during a take (for example unplugged) ends it: the
  whole recording so far is dropped, nothing is uploaded, and the player is told. Every capture call
  (`GetNextPacketSize`, `GetBuffer`, `ReleaseBuffer`) is checked, and so is the final `Stop`, which
  runs before the WAV is built; a failure in any of them, logged as `microphone_failed step=capture`
  or `step=stop`, drops the take the same way. There is no retry
  and no switch to another device during a take; the next key press looks the device up again.
- **IDs can change.** Windows may give the same microphone a new ID after a driver update, or when it
  is plugged into another port. The configured ID then fails as above; take the new one from the log.

The client has no speech provider setting. On the server, the recogniser is an STT connector
(`stt-connector` in the edit API, stored in `core_stt_connector`) chosen by the global setting
`stt.connector_id`. The choice is install-wide, with no profile or NPC override. The default `0`
turns speech input off, and the server answers 503 until an administrator creates and chooses a
connector; installation and migration choose none. The server no longer reads an `stt` block from
`config/config.inc.php`.

## One take

1. **Key down** (game thread). Ignored in menus that pause the game, the dialogue, item and console
   menus and the open chat. The listener is chosen now, exactly as for a typed line (crosshair NPC,
   else the nearest), and stored as an actor handle and FormID with the load session. A new key down replaces any older take.
   Speaking interrupts the NPCs: `DialogueRequests::cancelRepliesForMicrophone()` queues the existing
   `POST /api/v1/dialogue/cancel` (`reason` `"push_to_talk"`, no chat line) and raises the reply
   fence (see Half-duplex). This happens even if the take later records nothing.
2. **Hold** (push-to-talk worker). `SpeakerManager::holdForMicrophone` refuses new lines, reports
   queued lines `skipped` to the server, stops the line being spoken, waits until that line's worker
   has left it, then stops the audio thread and waits for its acknowledgement (`appliedId()`;
   `playingId()==0` alone can be a moment before a queued `play()`). The wait is at most
   `QUIET_TIMEOUT` (4 s) and happens only on the push-to-talk worker, never the game thread, so the
   speaker's own game-thread tasks keep running. If it fails the take ends: nothing is recorded.
   Recording starts only after this acknowledgement.
3. **Recording**. "CHIM: Listening..." is shown. Every 10 ms the worker asks whether to go on and
   checks, with plain Win32 (`GetForegroundWindow`), that a window of the game process is in front;
   if not, the recording is discarded. The input poll also checks `RE::Main::gameActive` and blocking menus. Each recording
   logs the device it opened (`microphone_device`: how it was chosen, friendly name and endpoint ID)
   and, once the device has really started capturing, `microphone_capture_started`.
4. **Key up**: the recording ends. Shorter than 0.3 s, silent (peak below 200), at the limit, or
   failed: the player is told why and no dialogue is sent. Live audio may already have left the client.
5. **Finish recognition**. With streaming enabled, wait for the final result. Otherwise use the following upload. "CHIM: Transcribing..." is shown. The input poll keeps checking focus and menus.
   `POST /api/v1/speech/transcribe` with the WAV, unchanged, and the take's headers, up to 30 s; the
   answer is at most 64 KiB, and the text is cut to the chat's 1,000-byte line limit. Empty text is not sent. While the upload blocks, a
   scoped observer thread polls `GetForegroundWindow` every 10 ms; the first time the game is not in
   front it marks the take and stops the upload. The observer is stopped and joined when the upload
   returns and touches nothing but that upload. A take whose focus was lost during the upload is
   dropped even if focus came back before the answer, and the worker checks once more that the game
   window is in front. A failed upload shows the server's error text when it sent one; otherwise
   `connected` tells "could not be reached" from "did not answer in time".
6. **Delivery**. The worker publishes one transcript and waits up to one second for the engine
   input sink to take it. The sink accepts empty input batches, processes key edges first, and
   checks that it is running on the engine main thread. It releases that take's hold before
   delivery. The original load session and actor handle must still resolve to the same eligible
   NPC. The game must have focus with no blocking menu or chat open. The client captures current
   context through the same request builder as typed dialogue, including available inventory,
   condition, skills, spells, active effects and guard bounty. Missing readings stay unknown.
   The final enqueue and take cancellation share a lock. The request uses `input_mode` `"voice"`.

## Listener name hint

The original CHIM prompted the recognizer with the character's name, `Dragonborn` and `Whiterun`.
To do the same for the NPC the player is speaking to, the upload carries two optional headers:

| Header | Value |
| --- | --- |
| `X-Chim-Listener-Rid` | The listener chosen at key down, as `ReferenceResolver::toRid` writes it (8 uppercase hexadecimal digits) |
| `X-Chim-Playthrough-Id` | The playthrough of that take's session (lowercase UUID) |

Both are made at upload from the take's `DialogueTarget`, frozen at key down, so a later crosshair,
load or session cannot change them. Both are
sent or neither: when the session has no valid playthrough ID, the upload has no headers and is the
same request as before. The client never sends the listener's name, recent words or history; the
server looks up the name and decides whether to use it. A runtime (`FF`) listener's rid is sent, but
the server never uses it for a name, and an NPC not registered yet (registration happens when the line
is sent) gets no name. The upload's cancellation, focus checks, take and load checks and the NPC the
line is finally sent to are unchanged.

## Cancellation

A take is cancelled by a new key down, a typed line, Cancel reply, opening the chat, a pausing,
dialogue, item or console menu, loss of window focus, loading a save and starting a new game.
Cancelling increases the take ID; every later step compares IDs and drops a stale take, including a
transcript already queued for the game thread. A cancel stops an upload without waiting: before the
body is sent the upload is abandoned, after it the connection is closed (`httplib::Client::stop()`).
The stop runs on the cancelling thread, often the game thread; in the pinned httplib 0.61 the socket
lock is held while connecting (the stop then only sets a flag) and afterwards only briefly to finish
the request, so the game thread does not wait on the network. The pinned httplib sends
`Expect: 100-continue` for the WAV body and waits up to about 1 second for the server's go-ahead, so
an early cancel can take about 1 second plus the connect time to end the upload; that wait is on the
push-to-talk worker, not the game thread. The server's provider call may still finish; its answer is
dropped. There are no automatic retries.

**Lost key release.** If the release never arrives (alt-tab), focus loss cancels the take; if it is
missed too, reaching `MaxSeconds` discards the recording rather than sending words the player may
not have meant to send.

## Half-duplex: NPC voices stay silent while recording

- `SpeakerManager::speak()` checks for a stop or hold after the download, before the begin task,
  before BFA and `play()`, and on every tick. A line downloaded across a hold never makes a sound.
- `DialogueResults` stamps every line with `SpeakerManager::microphoneEpoch()` when its message is
  announced. The epoch changes when a hold starts and when it ends, so a reply announced before or
  during a hold is reported `skipped`, even when its fetch finishes after the hold.
- The epoch alone cannot stop a reply the server finishes after the hold ends (for example after a
  silent or failed take). Key down therefore cancels the player's undelivered replies on the server
  (`dialogue.cancel`, which also makes an in-progress reply fail its `complete()`), and raises a
  reply fence in `DialogueResults`: while it is up every fetched dialogue result is dropped and NPC
  replies are reported `skipped`. The cancel travels in the `ApiClient` queue ahead of every later
  fetch, so once its 200 arrives no fetch can return a cancelled reply and the fence drops. If the
  cancel fails or is not queued, the fence stays up (fail closed) until the server confirms a later
  cancel or accepts (202) the next player line, typed or voiced; the server cancels older
  undelivered player replies before it answers 202.
- The hold has an owner (the take ID). A release by a stale take never ends a newer take's hold.
- Nothing writes to faces, resets mouths or changes voice volume for push-to-talk.

## Threads

- The existing input event subscription checks the engine main thread before processing a take,
  showing a notice or reading live request data. It does not install a native hook.
- Push-to-talk worker (one thread for the process): the startup device listing, the hold wait, WASAPI
  capture, the upload. At most one take waits for it; COM is initialised for the listing and for each
  recording on this thread, and the device is opened again for every take.
- The worker hands back bounded value data through one transcript slot and one notice. SKSE task
  dispatch can run on a gameplay worker and is not used for this capture.

## Logs

`push_to_talk_*` and `speech_hold_*` lines record take IDs, durations, peak level, HTTP status and the
transcript's length. `microphone_*` lines record device names, endpoint IDs and failure steps. Audio
and the transcript's words are never logged.

## Known limits

- If the input poll stops or never runs on the engine main thread, the transcript expires and the
  microphone hold is released. Idle delivery and input-hook compatibility need native verification.
- A dropped open WebSocket cancels the take before enqueue. A request already in the API queue
  follows the ordinary dialogue cancellation and load-epoch rules.
- After a cancel that failed (server unreachable, 409 for an inactive playthrough, full queue), every
  dialogue result is dropped until the next accepted player line or confirmed cancel, including NPC
  lines the server sends on its own. Nothing retries the cancel.
- Busy server (deliberate limit). A new key down replaces the current take on the client, but
  closing the upload does not reliably abort the server's provider call (PHP notices a closed client
  only when it writes, and the route does not poll the connection while cURL runs). The server allows
  one transcription at a time, so an immediate new take or retry may get 429 until the earlier
  provider call finishes or reaches its time limit (at most 20 seconds). The player is told the take
  failed; nothing retries.
- `dialogue.cancel` covers the player's scopes only (`player`, `user_input`); replies of other scopes
  are not cancelled on the server and are only held back by the epoch while the hold lasts.
- Any menu that opens and pauses the game ends a take, so reading a book while holding the key ends it.

## Earlier evidence (commit `5f19ef5` only)

This was gathered before the integration and does not cover the current code. It was not a full
acceptance pass: the strict result was INCONCLUSIVE because coverage of the native guards was
incomplete. It also predates the server's STT connector and `stt.connector_id`: the server then took
its recogniser from its install configuration, so it says nothing about the connector selection
described above.

- x64 Release build of the DLL.
- Native Skyrim 1.6.1170 with a local Whisper endpoint: the default physical microphone recorded
  synthetic speech played aloud from the speakers (acoustic capture, not a human voice). Two test
  phrases were recognised verbatim and reached the chosen NPC with `input_mode` `voice`.
- Interruption: a playing reply was cut off by the next key down, capture started after the stop,
  and the following reply played to completion.
- A 100 ms key hold was discarded, and opening the Escape menu cancelled a take with no transcript.

## Still to verify

For this integrated version, everything above, plus:

- The composed chat-open callback: opening the chat during capture and during upload ends the take
  and still runs the connection check; Escape closes the chat and gives focus back.
- Push-to-talk next to the connection notice (server down and back), book reads and delayed NPC
  registration, including speaking to an NPC that was not registered yet.
- The listener name hint in the game: a placed listener's upload gets that NPC's name in the
  provider hint; a runtime (`FF`) listener's upload gets the configured vocabulary only; a take made
  obsolete by a load or a newer take is rejected and its text is never sent. An upload already at
  the provider cannot be recalled; only its result is dropped.

Not verified before or since:

- Focus loss (`GetForegroundWindow`, `gameActive`): alt-tab while held and during transcription,
  including returning before the reply.
- Typed line, save load or new game during transcription.
- Device unplug, other device formats, and a denied microphone privacy setting.
- `[Voice] MicrophoneDeviceId`, pending:
  - Two-source WAV check: with two microphones hearing different sounds, a take with each one's ID
    configured, and one with the setting empty, contains only the expected device's sound.
  - In game: the startup listing, a configured device recording and reaching the NPC, and each
    refusal (`conversion`, `get_device`, `device_state`, `data_flow`), including a playback device's
    ID and a disabled or unplugged microphone.
- The failure path of the key-down `dialogue.cancel` (fence kept until the next accepted line), late
  replies after a silent or failed take, and cancellation latency of a slow upload.
- Recognition quality with human speakers.
- Visual lip sync of voiced replies.
- A paid or commercial STT provider.
- The busy-server limit above (429 for up to 20 seconds).

## Ambiguous targeting pilot

Ordinary push-to-talk and open mic actor takes ask the server who the player is
addressing after transcription when two to eight eligible candidates are present,
so spoken names take priority over crosshair/VR focus targets and nearest-NPC
fallbacks. An active group limits the offered candidates to its current roster on
group takes; in crowds, the aimed actor and followers stay ahead of distant
bystanders within the eight-candidate cap. Aimed or held object NPCs keep their
existing path.

The game sends one short request on the voice worker, outside the ordered
dialogue queue, including `aimed_id` when a crosshair or focus actor is among
the candidates. The server setting `speech.target_connector_id` inherits the
global decision model by default. Without an accepted spoken-name result, the
game falls back to the aimed/focus target first and otherwise uses local
nearest-listener routing within the original scope. The normal dialogue request
still uses the full transcript. The offered actor and group joining must still
match when a choice arrives. New input, cancellation, another load, connection
replacement or a player cell change cancel the pending result.
