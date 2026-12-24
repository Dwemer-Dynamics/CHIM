# Open mic speech input

Status: built (capture and speech detection, the feature, and the server settings and
transcript guards). Compiled; not yet run in game with a microphone.

Open mic lets the player talk to NPCs without holding a key. The plugin listens, cuts each
utterance, and sends it through the same path as a push-to-talk take (`push-to-talk.md`): listener
chosen when the take starts, NPC voices held, upload to `POST /api/v1/speech/transcribe`, delivery as
the player's line, and the same cancellation. Push-to-talk keeps working beside it and always wins.

## Turning it on

1. `chim.ini` `[Voice] OpenMicKey`: a DirectInput code. Without a key open mic is not installed
   at all. A short press mutes and unmutes open mic (a notice says which); holding it for 1.5 s or
   more calibrates the microphone (see Calibration). Both act when the key is released. It gives way
   to every other CHIM key.
2. On the server, Settings > Models > Speech input: an STT connector (as for push-to-talk) and
   **Open mic** on.

The plugin reads the settings from `GET /api/v1/speech/open-mic` after a compatible handshake that
reports the `open_mic` capability. A server without it, a lost connection or an incompatible server
turns open mic off.

## Where the code lives

| File | Responsibility |
| --- | --- |
| `src/audio/Microphone` | `stream()`: opens the device once and hands every captured block to a callback until told to stop. Same device choice and refusals as `record()` |
| `src/audio/SpeechSegmenter` | Pure audio: 20 ms frames, adaptive noise floor, libfvad (WebRTC VAD), onset and end rules, 400 ms pre-roll |
| `src/features/dialogue/OpenMic` | Listener thread, server settings, mute, pause rules, NPC-voice gate, HUD state, utterance hand-over |
| `src/features/dialogue/PushToTalk` | `startOpenMicTake()`: a take without a key whose recording is the open mic utterance; open mic uploads carry `X-Chim-Input-Source: open_mic` |
| `src/ui/StatusHudView` | `mic` fact on the overlay card and the mini HUD |

## Detecting speech

- **Frames.** 16 kHz mono 16-bit, 20 ms (320 samples).
- **Speech frame.** Louder than the tracked noise floor by the margin **and** voiced according to
  libfvad (mode 2; mode 3 for the strict onset). The energy test rejects quiet sounds; libfvad
  rejects steady noise, music and most clatter that is loud enough.
- **Noise floor.** A minimum statistic: the quietest frame of the last 2 s, reached at once when it
  falls and approached by 10% per frame when it rises. Speech has quiet gaps between syllables, so the
  floor stays on the background while the player talks; a steady sound (a fan, music, a hum) lifts it
  within about 2 s. It starts at the calibrated level when there is one and is clamped to
  -90..-25 dBFS. Frames while an NPC line plays, or while listening is paused, never move it.
- **Steady sounds.** An utterance whose speech frames vary by less than 1.5 dB (standard deviation)
  is a hum or tone and is dropped. libfvad alone calls broadband noise and pure tones voiced.
- **Margin.** `speech.open_mic.margin_db` when set; otherwise half the gap between the calibrated
  speaking level and noise floor (6–25 dB); otherwise 10 dB.
- **Onset.** 200 ms of speech frames within 400 ms. The utterance then starts 400 ms before the
  first candidate frame (pre-roll), so the first word is kept.
- **End.** `end_delay_ms` (default 800) of non-speech frames. 200 ms of that quiet is kept; the
  rest is trimmed. Less than `min_speech_ms` (default 400) of speech is dropped without a word.
- **Length.** At 15 s the utterance is ended and **sent** (nobody is holding a key by mistake).
- **CPU.** One RMS and one libfvad call per 20 ms frame: well under 1% of one core.

## Not hearing NPCs or the game

- NPC voice lines are played by CHIM's own `AudioManager`, so the plugin knows when one is audible
  (`playingId() != 0`, plus a 300 ms tail for room echo and output latency).
- **`gate` (default).** While an NPC line plays, no utterance can start, and the noise floor is not
  updated. An utterance already started continues.
- **`barge_in`.** While an NPC line plays, the strict onset applies: 400 ms of speech, 6 dB more
  margin and libfvad mode 3. From the first candidate frame of speech over the NPC until the NPC
  stops, every voice line is lowered to 35% (`AudioManager::setDuck`; no face or mouth change), so a
  false start only dips the NPC. A confirmed onset starts a take, and the take's hold stops the NPC (exactly
  what a push-to-talk key press does).
- The server adds the **echo guard** and **filler filter**, and caps open
  mic uploads per minute.
- No utterance starts while the game is paused, a CHIM window or the chat is open (the Prisma text
  field owns input), the game is not in front, the narrator is the chat target, a push-to-talk take
  is in progress, an open mic line is still being transcribed, or (with `pause_in_combat`) the player
  is in combat.
- **Nobody to hear it.** When no NPC is in range at onset, no take starts and nothing is uploaded.

## Takes

1. **When the take starts.** An ordinary utterance starts its take only after it has ended and passed
   every check (minimum speech, steadiness). A cough, a short sound or a hum therefore never cancels a
   pending NPC reply or anything else. Only a barge-in onset (speech over an NPC line with
   `barge_in`) starts its take at the onset, because interrupting is its purpose.
2. **Next player update** (game thread): if listening is not paused and the utterance (or barge-in
   onset) is under 2 s old, `PushToTalk::startOpenMicTake()` runs the key-press steps: listener
   chosen (crosshair, else nearest, limited to the group), undelivered replies cancelled, unpaid
   purchases withdrawn. It shows nothing when it cannot start.
3. **Worker**: NPC voices held, then the worker takes the utterance (a barge-in take waits for it to
   end, at most 20 s, checking the take and game focus every 50 ms).
4. **Upload** with `X-Chim-Input-Source: open_mic` and the listener headers. HUD shows
   *Transcribing*.
5. **Delivery** and ambiguous targeting are unchanged. The server's name rule routes
   "Lydia, wait here" to Lydia.

Open mic takes show no progress notices and no "nothing heard" notices. Problems the player must
fix (microphone unavailable, server unreachable, per-minute cap, misconfigured STT) are shown at
most once per 30 s each.

Cancellation is the push-to-talk cancellation (typed line, Cancel reply, chat opened, menus, focus
loss, load, new game, disconnect, a push-to-talk key press) plus muting.

## Calibration

Releasing `OpenMicKey` after holding it for 1.5 s or more (open mic on and unmuted) starts it: "Stay quiet for 3 seconds",
then "Now speak normally for 4 seconds". The first 0.5 s of each part is not measured. The room is
the median 20 ms frame of the quiet part; the voice is the mean of the loudest 40% of the speaking
frames. Nothing is detected as speech meanwhile. With the voice at least 6 dB above the room, both
levels are saved to the server (`speech.open_mic.noise_floor_dbfs`, `speech_level_dbfs`, through
`PATCH /api/v1/edit/config/{key}`) and read back; otherwise nothing is saved. The levels set the
automatic margin (half the gap, 6–25 dB) and the starting noise floor.

## Whisper and shout from loudness

With `speech.open_mic.loudness_speech_mode` on and a calibrated speaking level, an utterance whose
speech is 8 dB or more below that level is sent with `speech_mode` `whisper`, and 8 dB or more
above it with `shout`. A speech mode chosen in the chat window for the next line wins. Nothing
changes without calibration.

## HUD

The overlay card and the mini HUD show `Open mic` / a mic badge only when open mic is installed:
*Mic off* (server setting off or not ready), *Muted*, *Paused* (a pause rule above, or an NPC line
under `gate`), *Listening*, *Hearing you*, *Transcribing*. Page version 4.

## Microphone

The microphone is the server's `speech.open_mic.device_id` when set, else `[Voice]
MicrophoneDeviceId`, else the Windows default. In the in-game Settings window (Global Settings,
group `speech`) that setting is a list of this PC's active recording devices by name, the Windows
default first and marked, plus "chim.ini MicrophoneDeviceId, else the Windows default" (empty). A
saved device that is not connected now is listed as "Saved microphone (not connected)". The list is
read on open mic's listener thread at start and again each time the window opens (never on the game
thread). Saving it reloads the open mic settings, and the stream reopens on the new device at once,
without restarting the game. Push-to-talk keeps using `[Voice] MicrophoneDeviceId`. A configured device that cannot be used is never
replaced by another. A device that fails while streaming stops open mic with one notice; it is
opened again after 5 s. Muting closes the microphone.

## Logs

`open_mic_*` lines: settings (values, never the device ID), onset levels (level, floor, margin),
utterance length, speech time and level, refusals and their reasons. Audio and words are never
logged.

## Limits

- Untested in game; needs a microphone, speakers and headset passes, combat noise, and VR.
- From the start of an open mic take until its line is sent (upload, delivery and ambiguous
  targeting), no new utterance starts, so a later utterance can never replace a line that was heard;
  speech in that time is not kept (simpler than merging). The HUD shows *Transcribing* meanwhile.
- `barge_in` with speakers relies on the strict onset, the duck and the server echo guard; there is
  no acoustic echo cancellation.
- Narrator conversations use push-to-talk only.
- VR: nothing VR-specific was added; the key binding needs a keyboard or a key mapper.
