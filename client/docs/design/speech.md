# Speech: AudioManager and SpeakerManager

Status: phases 1 and 2 implemented 2026-10-28 (builds; not tested in game). Lines are spoken through
`SpeakerManager::say()`; nothing calls it until the server's `dialogue.response` is wired in. Source studied: the CHIM 3 plugin in
CHIM (Legacy) `Plugin/` (`AudioManager.*`, ~1,000 lines; `SpeakManager.*`, ~4,900 lines).

## What the old code does

`SpeakManager` is a queue of `ScriptLine`s (text, expression, listener, animation, phonetic,
volume boost, utterance ID) and one long function, `DownloadAndPlay` (~1,000 lines), that plays a line:

1. Downloads the TTS WAV from the server with WinHTTP (`GET <path>/soundcache/<md5(text)>.wav`).
2. Picks the speaker actor; the narrator and the player are "head voices" with their own volume.
3. Computes spatial volume and muffling (`EvaluatePlaybackSpatialAudioForPlayer`: distance, navmesh path,
   doors, line of sight, interior/exterior dropoff), every 1.5 s during playback.
4. Plays the WAV through `AudioManager` (XAudio2 + X3DAudio), with either the "legacy" 3D path
   (player heading, optional camera heading, optional 180° inversion, distance scaler) or the newer 3D
   path (head position, VR uses the HMD position), or forced mono.
5. Lip sync: splits the text into viseme segments sized to the WAV duration, detects silences in the WAV,
   and every `resolution` µs writes a viseme frame (intensity ramp) to the actor's FaceGen data through an
   SKSE task. Better Facial Animations (BFA) is used instead when present (not in VR).
6. Pauses with the game menu (optional), stops when the speaker dies, is aborted or unloads.
7. Shows the line as a forced subtitle (marked `pad04 = 0xABCD`), mutes the vanilla voice
   (`NullVoiceType`), applies the expression, and calls Papyrus `AIAgentAIMind.FakeDialogue(With)` for
   head tracking and animation.
   The expression comes from the server's `speech.expression` when it sends one: its `name`, its `strength` for the expression override, and
   `clear_on_end`, which releases the face (`ClearExpressionOverride`) `[LipSync] ExpressionHoldSeconds`
   (default 5) after the line ends: while the NPC talks the engine's mouth movement hides most of a smile,
   so the expression shows best right after the words. A later line of the same NPC that sets or drops the
   face calls the release off; 0 releases at once. Without `speech.expression` the plugin maps
   `speech.mood` with its own table at strength 0.9 and leaves the expression on the face.
   With `[LipSync] DCMFEmotions=1`, DCMF loaded and not in VR, an NPC line that has an emotion sends it to
   DCMF as the `CHIM_LineEmotion` mod event instead of applying the expression (the server's canonical
   emotion when it resolved one). `Data/SKSE/Plugins/DCMF/CHIM/config.json` is the DCMF config CHIM ships:
   one clip per emotion, triggered by the event's text, that sets the matching `Dialogue*`/`Mood*`
   expressions, stops the engine's own dialogue emotion and holds the face until the closing `neutral`
   clip fades it out. It does not scale with the strength (`numArg`). DCMF replaces Mfg Fix, so
   `mfgfix.dll` must be removed. The event goes only when the emotion changes, so the sentences of one
   reply keep the face DCMF already shows. The closing `neutral` goes `[LipSync] ExpressionHoldSeconds`
   after the NPC's last line, the same held release as the game expression, and a next line of the NPC
   calls it off. The `neutral` clip fades the face out over 1.5 s; each emotion clip holds up to 10 min.

Around that core it also does rechat chains, director scenes, PrismaUI chat pushes, narrator renaming,
watchdog threads, phase logging and MusicManager special cases.

### VR vs flat differences

| Area | Flat | VR |
|---|---|---|
| Listener position | player ref | HMD node (`SpatialAwareness::GetEffectiveActorPosition`) |
| Viseme intensity curve | ramp ×1.01, cap 1.0, self-adjusting modifier | per-viseme max, attack floor, step ×1.25 capped 0.12 |
| Viseme write | SKSE task | SKSE task, or a per-frame "pump" fallback |
| Facial animation | BFA if installed | never BFA |

The two write paths do the same thing (an SKSE task that locks FaceGen and applies the frame); only the
intensity curve really differs.

### Problems to fix

- All shared state is global, set from Papyrus MCM (`setConfReal` codes), read without synchronization.
- `AudioManager` is called from several threads and protects XAudio2 with a mutex plus `try_lock`.
- `DownloadAndPlay` mixes networking, audio, spatial maths, lip sync, UI and logging in one function.
- Game objects are read from worker threads (`GetPosition`, `IsDead`, `GetFaceGenAnimationData`).
- The playback loop spawns a watchdog thread per line.

## Proposed design

```
src/audio/
  AudioManager      XAudio2 on its own thread. Commands (play, stop, pause, set volume,
                    set position) go through a bounded queue; only that thread touches XAudio2.
  WavData           WAV parsing, duration, silence detection (no XAudio2, no game).
src/features/speech/
  SpeakerManager    One ordered speech queue per active channel. The default channel handles
                    ordinary speech. Multichat adds two Director workers sharing the audio thread.
  LipSync           Text -> viseme segments, intensity curve (flat/VR profile), frame writes
                    through an SKSE task.
  (spatial)         Game-thread snapshot of speaker/listener positions and heading each tick,
                    kept inside SpeakerManager (tickOnGameThread, placementFor) as it is small;
                    VR uses the HMD. Navmesh/door muffling comes later (see phases).
src/skyrim/
  Subtitles         Forced subtitle with the AI mark (already read by ContextEvents).
```

Rules:

- **Threads.** SpeakerManager's worker never touches game objects. Each tick it asks the game thread
  (SKSE task) for a small snapshot (speaker alive/loaded, head position, listener position and heading,
  game paused) and sends results back to AudioManager. Viseme writes are SKSE tasks.
- **One VR switch.** `REL::Module::IsVR()` is read once into a `Platform` value; LipSync picks an
  intensity profile and SpeechSpatial picks the listener position from it. No other VR branches.
- **No networking inside playback.** SpeakerManager receives the audio bytes already downloaded
  (by a net/ component) so playback only plays.
- **Settings from chim.ini** (below), read once at startup like the rest of Config. The future MCM will
  write the same values.

Out of scope for now: rechat, director scenes, PrismaUI pushes, MusicManager,
Papyrus `FakeDialogue` (needs our own scripts), BFA (can be added behind LipSync later).
Narrator naming is not a playback concern: each private narrator is named by its definition's
`settings.name`, which the HUD cue and Recent Context show (see narrators.md).

## Settings moved to chim.ini

| INI key | Old MCM code / global | Default (old code) |
|---|---|---|
| `[Audio] Volume` | `_sound_volume` | 100 (percent, up to 500) |
| `[Audio] HeadVoiceVolume` | `_head_voice_volume` (narrator/player) | 100 |
| `[Audio] Spatial` | `_force_mono`, inverted (1 = positioned at the speaker, 0 = centred) | 1 |
| `[Audio] CameraHeading` | `_camera_based_audio` | 0 |
| `[Audio] InvertHeading` | `_invertheadingstate` | 0 |
| `[Audio] DistanceScaler` | `_sound_ds` | 2.0 |
| `[Audio] InteriorPlaybackDropoff` | `_playback_dropoff_inside` | 100 |
| `[Audio] ExteriorPlaybackDropoff` | `_playback_dropoff_outside` | 100 |
| `[Audio] PauseWithMenus` | `_pause_dialogue_when_menu_open` | 1 |
| `[Audio] DuckMusic` | Lower music during audible foreground speech and bard songs | 1 |
| `[Audio] Muffle` | Soften spatial NPC lines out of sight or underwater | 1 |
| `[Audio] PreClip` / `PostClip` | `_sound_preclip` / `_sound_postclip` (seconds) | 0.1 / 0.1 |
| `[Audio] VanillaVoiceRestoreSeconds` | (new) | 4 |
| `[Audio] HeadTrackingReleaseSeconds` | (new) | 10 |
| `[LipSync] Resolution` | `_lip_res` (µs between frames) | 16000 (old 500; the game applies one update per frame) |
| `[LipSync] Intensity` | `_lip_int` | 1.0 |

The game thread reads Master and dialogue gain for all voices, including head voices.
Music attenuation is temporary and leaves the music slider alone. Visibility is sampled
at most four times a second per speaking NPC. Underwater filtering takes precedence.
The new switches apply after restart. Existing explicit menu pause settings take precedence,
and inventory and book menus keep their existing exceptions.

In **Voice & Audio**, Interior and Exterior Playback Dropoff each range from 25% to 200%.
Restart the game after editing. The speaker's cell selects the percentage. Beyond the full-volume
radius set by DistanceScaler, higher values make spatial NPC voices fade faster. At 100% the
existing curve is unchanged. Direction, muffling and volume settings are independent. Head voices,
centred playback and DistanceScaler at zero bypass dropoff.

Left for phase 3: navmesh and door-specific muffling,
`_curve_legacy_distance` (merged into DistanceScaler: 0 = no
attenuation) and `_bfa_dialogue`.

## Phases

1. AudioManager (own thread) + WavData, played from a test line: positional voice for flat and VR.
2. SpeakerManager queue + subtitles + lip sync (flat and VR profiles).
3. Spatial muffling (navmesh, doors, line of sight) and BFA.
4. Hook into the server's dialogue flow once its contract for speech exists.

## Answers (2026-10-28)

1. Audio is downloaded from `ApiUrl` + `/cache/audio/<path>`; the path comes in `dialogue.response`.
2. Vanilla voice muting is done by `VanillaVoiceMute` (2026-11-12): while an NPC speaks an AI line its
   base gets `CHIM_SilentVoiceType` (CHIM.esp, local FormID 0x801, no audio, no "allow default
   dialogue"), so the engine finds no vanilla line for it, and a vanilla line already playing or
   beginning is stopped with `StopCurrentDialogue`. The NPC spoken to (the line's listener) is muted
   too. When the line ends, speaker and listener keep the silent voice for `[Audio]
   VanillaVoiceRestoreSeconds` (default 4; 0 = at once), so they do not bark between Rechat turns; a
   new line for either in that time keeps it silent. When the time passes the voice comes back. Bases
   shared by several muted actors are counted. Everything is restored on
   `kPreLoadGame` and `kNewGame`, and the co-save record `VMUT` lists bases muted at save time so a
   save made mid-line restores them on load. NPC registration and the voice export read the original
   voice, never the silent one. Not muted: the player and the narrator.
   Scene Safety (`[Dialogue] SceneSafety`, default 1, 2026-12-16): an NPC in a game scene, or the NPC the
   player has vanilla dialogue open with, is never muted, and a vanilla line such an NPC begins while
   muted is kept and its voice given back. An AI line whose NPC speaker or NPC listener is busy that way
   waits before it starts: 10 seconds for a line the NPC started on its own, 60 for a reply to the
   player, then it is skipped (`speech_held`, `speech_dropped_busy`). The start checks again on the
   game thread. A separate `dialogue.action` message waits up to 60 seconds for its NPC the same way
   and is then refused (`dialogue_action_held`, `dialogue_action_dropped_busy`). Rechat and background
   conversations leave out a busy NPC. Push-to-talk, a load and the usual cancels end every wait. A bard
   song the player asked for is exempt: it still mutes and replaces the bard's own performance scene.
3. Every NPC line calls `CHIM_Helpers.FakeDialogueWith(npc, listener, 0, 0)` as it starts (mod event
   `CHIM_SpeechStarted`) and `CHIM_Helpers.EndDialogue(npc)` as it is cleaned up (`CHIM_SpeechStopped`).
   Neither moves the head. No talking animation yet.
4. Head tracking belongs to `HeadTracking` (2026-12-06). When an NPC line begins, speaker and listener
   turn to each other through `CHIM_Helpers.LookAtTracked`, but only when their target changed, so the
   lines of one reply leave the head still. When a line ends, both are released `[Audio]
   HeadTrackingReleaseSeconds` later (default 10; 0 = at once) unless a new line for them begins first;
   at that time an NPC whose line is still queued or being prepared waits. Each turn carries a token that
   the helper checks with `CHIM_Functions.headTrackingCurrent`, so a call that runs late after a release
   does not turn the head again. The player is never turned. Tracking is forgotten on `kPreLoadGame` and
   `kNewGame`.
5. The NPC that will answer the player turns to the player before its reply exists (`PlayerAttention`).
   The `202` answer to `/api/v1/dialogue/request` names it in `responder_rid` (after the server's
   extensions), and the player's own line names it again as its listener when it begins; both turn it
   through `HeadTracking`. The NPC's first line takes over. If no line of it begins within 30 seconds, or
   the player then speaks to another NPC, its look-at is released.
6. The NPC the player addresses drops its vanilla chatter as soon as the words are sent
   (`ConversationManners`, `VanillaVoiceMute::hold`), before the server answers. A reply line takes over;
   a refusal, cancel, disconnect or 45 seconds without a reply gives the voice back.
   The same NPC stops walking and faces the player as soon as the player starts talking to it: a push-to-talk
   press, open mic speech, opening the chat or a sent line (`ConversationManners::holdListener`). It takes the
   shared `ActorApproach` slot as `Converse` and `CHIM_Helpers.HoldForConversation` issues
   `KeepOffsetFromActor` on the player with a follow radius no gap reaches. Any action the reply asks for
   (Come Closer, Inspect, Give Gold and the others) takes the slot over. The hold ends
   `[Audio] HeadTrackingReleaseSeconds` after the NPC's last reply line, 20 seconds after talking started with
   no line sent, 45 seconds after a line with no reply, on a refusal, when the player walks about 15 m away,
   on combat or a load, or when the chat closes with no line sent (an order, a menu or Escape) unless the
   NPC is still answering. Only one NPC is held; seated, mounted and in-scene NPCs are left alone.
7. Entering combat finishes the sentence being heard, drops the lines waiting after it and cancels what is
   still on its way (`[Dialogue] CancelOnPlayerCombat`, default 1). Combat barks and post-combat comments
   are not affected.
8. `SpeakerEligibility` is the one test of who may speak: an unconscious or dead NPC says no queued line,
   and a sleeping or in-scene NPC never starts a comment of its own.
9. The next line's audio downloads while the current line plays (2026-12-09). A prefetch thread takes the
   line at the front of the queue, marks it under the speaker lock and downloads its WAV; the worker then
   takes that download instead of fetching the file as the line starts, so consecutive lines of a reply
   follow each other without a download pause. Only one line is fetched ahead. A line dropped meanwhile
   (stop, combat, microphone hold, new load) never plays: every check in `speak()` still runs, and the
   download is simply discarded. Without the thread, each line downloads its own audio as before. The
   server voices the next line while the current one is generated, so the file is usually ready before it is fetched.

## Former open questions

1. How does the new server deliver a spoken line? (answered above)
2. **Vanilla voice muting** used `NullVoiceType`, a form from the CHIM ESP. Will the new mod ship an ESP
   with it, or should the plugin silence the vanilla line another way?
3. **Head tracking/animation** went through `AIAgentAIMind` Papyrus. Keep that for later with new scripts?
