# Voice export (Utilities window)

Status: implemented 2026-11-05 (`features/voices/VoiceExport`, `ui/UtilitiesView`). Not yet tested in game.
Server side: `POST /api/v1/tts/voice-sample` in chim (`api/v1/tts/README.md`).

## Why

TTS providers that clone a voice from a sample (PocketTTS through audio.cpp) need a WAV of each game voice.
Without it audio.cpp answers HTTP 500 for voices such as `femalenord`. The previous CHIM plugin had
`sendAllVoices` (Plugin/Papyrus.cpp) for this; it is migrated here and started from a new PrismaUI window,
**Utilities**, separate from the chat (`[Utilities] ToggleKey`, no key by default; for example 80 = Numpad 2).

## What the export does

1. On the game thread it lists every loaded `BGSVoiceType` once, by key: the lowercase editor ID with spaces as
   `_`, the same value `npc.add` sends as `voice_id`.
2. A voice type with a bundled sample (`VoiceSampleList.h`, the previous plugin's list of 134 hand-picked files,
   mostly vanilla and DLC voices whose dialogue is inside .bsa archives) uses it.
3. The others are searched for on a thread of its own in `Data/Sound/Voice/<plugin>/<editor ID>/`; the largest
   `.fuz`, `.xwm` or `.wav` is taken, as before (usually the longest line; the server keeps the first 15 s).
4. Samples are then read one at a time through the game's file system (`BSResourceNiBinaryStream`, game thread) and
   sent base64 encoded:

   ```json
   {"type": "tts.voice_sample", "voice_id": "femalenord", "format": "fuz",
    "source_path": "Sound\\Voice\\Skyrim.esm\\FemaleNord\\....fuz", "audio": "..."}
   ```

   The next sample is read only after the server answered, so the game does not stall and the `ApiClient` queue
   never fills. A server that cannot be reached ends the export; a sample the server refuses is counted as failed.
5. The window shows the progress (stored, failed, voice types without a sample) and has a Stop button. The export
   goes on with the window closed, and a notification gives the summary when it ends.

## Differences from the previous plugin

- No 30 second limit: there is no Papyrus call waiting for the result.
- The bundled sample wins over a loose file for the same voice type (before, a later loose-file upload replaced it).
- The export reports voice types whose dialogue is only inside archives as "without a sample".

## Upload on NPC registration

As the previous plugin did, each registered NPC's voice type gets its sample without the export
(`VoiceExport::sendForNpc`, called after `npc.add` is queued). The first NPC of a voice type in a game session
starts it. A voice type in the bundled list sends that sample. Any other voice type, custom ones included, has its
best genuine line found automatically, so no hand-written voice list is needed:

1. `VoiceArchiveIndex` lists the voice type's lines under every plugin folder (`Sound\Voice\<plugin>\<voice type>`),
   loose and inside `Data/*.bsa`. Archives are indexed once per session from their headers (about 0.7 s for the
   vanilla voice archives, on a worker thread); each line's length comes from its .fuz/.xwm/.wav header.
2. The 24 longest lines from 3 to 14.5 s (the server keeps 15 s) whose names carry the line's form ID are ranked
   on the game thread, one per task (a frame never reads more than one): the registered actor's own line item gives each response's text and emotion,
   and the topic's subtype tells barks (combat, detection, crime, breathing) apart.
3. `scoreLine` keeps full sentences (5 words or more, no stage directions) and prefers long, calm lines. The best one
   is sent with its text as `reference_text` and its score as `auto_score`.

A voice type with only short or unreadable lines sends its longest line with a low score and waits; the first
genuine line heard in game from a speaker of that voice type (`VoiceExport::onTopicBegin`) is scored and sent too.
This replaces the previous plugin's `needsVoiceSample`, `AudioFilesBufferManager` and `_voices.csv` lists.

These uploads send `"keep_existing": true`: the server replaces only an automatic sample with a lower `auto_score`,
never one stored by the export or TTS Studio. They run one at a time on a short thread outside the ordered request
queue, so dialogue requests never wait for them. A failed upload is tried again the next time an NPC of that voice
type registers.

Limits: a line filed under a plugin folder other than its form's plugin is not found; lines of compressed archive
entries have no length and are left out; reverb, music or effects baked into a line cannot be heard by the score.
