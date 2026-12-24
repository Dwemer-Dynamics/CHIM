# Voice samples API

Voice samples let TTS providers that clone a voice from a WAV sample
(PocketTTS through audio.cpp) speak with the game's own voices. The DLL's
voice export (the **Utilities** window in game) sends one
sample per voice type, and the DLL also sends one by itself the first time an
NPC of a voice type without a sample registers; the server converts it and keeps it in
`cache/voices/<voice>.wav`, with `<voice>.json` beside it saying where it
came from. The code is `TTSWrapper::storeVoiceSample()`, `VoiceSampleCache`
and `VoiceSampleConverter`.

## `POST /api/v1/tts/voice-sample`

```json
{
  "type": "tts.voice_sample",
  "voice_id": "femalenord",
  "format": "fuz",
  "source_path": "Sound\\Voice\\Skyrim.esm\\FemaleNord\\dialogueg_00012345_1.fuz",
  "audio": "<base64 of the game file>"
}
```

| Field | Required | Notes |
|---|---|---|
| `type` | yes | `tts.voice_sample`. |
| `voice_id` | yes | The voice type editor ID, as `npc.add` sends it. Stored lowercased, spaces as `_`; only letters, digits, `_`, `-` and `.`, up to 128 characters. |
| `format` | yes | `fuz`, `xwm` or `wav`: the extension of the game file. |
| `audio` | yes | The game file, base64 encoded, up to 4 MiB before encoding. |
| `source_path` | no | The game path of the file, up to 512 bytes. Kept for information. |
| `reference_text` | no | What is said in the sample, up to 2000 bytes. Kept for providers that want a transcript. |
| `keep_existing` | no | `true` for a sample the DLL sends on its own after an NPC registers: it replaces only an earlier automatic sample with a lower `auto_score`, never one from the export or TTS Studio. |
| `auto_score` | no | With `keep_existing`: how good the DLL judged the line (length, full sentence, calm delivery), from -100 to 1000, default 0. Stored with the sample's details. |

The audio is decoded with ffmpeg (which must be installed on the server) into
24 kHz 16-bit mono WAV, cut to its first 15 seconds, so it also fits inline in a
request to a remote audio.cpp service (1 MiB limit). A new sample replaces the
earlier one of the same voice. Every write of a sample, this one and TTS
Studio's, holds `cache/voices/.samples.lock`, so Studio's check that a sample
did not change and its replacement happen as one step.

Responses:

- `200 {"type":"tts.voice_sample.stored","voice_id":"femalenord","bytes":480044,"duration_seconds":10.0,"replaced":false}`
- `200 {"type":"tts.voice_sample.kept","voice_id":"femalenord","replaced":false,"kept":true}`: with `keep_existing`, the voice keeps its sample (from the export or Studio, or an automatic one that scored at least as high).
- `400 {"error":...}`: malformed request, unknown format, or a file that is not what its format says.
- `503 {"error":...}`: the server could not convert or store it (ffmpeg missing or failing, disk error).

## `GET /api/v1/tts/voice-samples`

Lists the stored samples: `{"voice_samples":[{"voice_id","bytes","sha256","stored_at","format","source_path"}],"count":N}`.

## TTS Studio: `/api/v1/tts/studio`

For the configuration UI's Studio page (`TtsStudio`, script `studio.php`).
The application has no login, so every Studio request, reads included, is
answered for any browser that reaches the server, from any machine. Every
POST also needs the header `X-Chim-Request: tts-studio`, JSON, and the page's
own origin (`SameOriginRequest`), or it gets `403 {"code":"invalid_origin"}`.
These checks run in `api/index.php` before any plugin sees the request, and
again in the route. A POST without `Content-Length`, or with a larger one
than the route takes, is refused (411, 413) before its body is read.

| Route | Answer |
|---|---|
| `GET tts/studio` | `{"samples":[{"voice_id","sha256","bytes","source_path"?}],"connectors":[{"id","label","driver"}],"active_connector_id"}`. Hash and size come from each sample file; `source_path` is the game file the export named. Connectors carry no URL, key or setting. `active_connector_id` is the connector NPCs speak with by default (`NpcVoice`), or `null`; the page tests voices on it unless another is chosen. No provider is contacted. |
| `GET tts/studio/sample?voice_id=...` | The stored sample, `audio/wav` (at most 8 MiB), with its SHA-256 in `X-Chim-Sample-Sha256`; `404 unknown_sample` without one. |
| `POST tts/studio/sample` | Body `{"voice_id","audio","expected_sha256"}`: a `.fuz`, `.xwm` or WAV file (told by its bytes), base64, up to 4 MiB, converted like the export's. `expected_sha256` is required: the hash of the sample the page shows, or `null` when it shows none. Answers the new sample `{"voice_id","sha256","bytes"}`, or `409 {"code":"sample_changed","sample":{...}\|null}` with the sample kept when the current one is another. |
| `POST tts/studio/audition` | Body `{"connector_id","voice_id","text"}` (1 to 300 characters). Answers one line spoken with that connector, `audio/wav`. Only for a voice the connector really speaks: from its sample, or through an explicit entry of its voice map; otherwise `422 voice_not_spoken`, never the provider's default voice. On Inworld or Cartesia a voice without an account copy is first linked to an account voice of the same name or cloned from its local sample (`StudioAdmin` sync, billed), as the original Studio's voice test did; the game then uses that voice too. The line is spoken as the voice preview speaks (`VoicePreview`: pronunciation rules, the `tts.text` hook, one preview at a time, files deleted at once); nothing is saved or assigned. Each audition is a provider call, possibly paid. |
| `POST tts/studio/pronunciation-test` | Same body and audio response as `audition`. The selected spoken spelling bypasses the saved pronunciation dictionary. |

Failures answer `{"error","code"}` with fixed text (`TtsStudio::ERRORS`).

Studio uploads batches, including ZIP archives, through repeated guarded sample
writes. Provider tabs have their own routes under `tts/studio`.

| Route | Purpose |
|---|---|
| `GET providers` | Lists supported services and saved connectors without contacting a provider. |
| `POST provider/status`, `POST speakers`, `POST libraries` | Checks service status, lists voices, and lists or switches an OmniVoice library. |
| `POST voice`, `POST cache` | Syncs, rebuilds, forgets or removes a voice where supported, or clears a connector's cloud voice ID cache. These actions preserve local samples. |
| `POST provider-test` | Speaks the Studio test sentence and returns WAV audio. It may prepare a copy of the voice first. |
| `GET fallbacks`, `POST fallbacks` | Reads or updates the race and gender fallback matrix used for NPC speech. |

The browser supplies a saved connector ID for provider actions. Service
addresses and credentials are read on the server. Only explicit actions
contact a provider, and cloud synthesis or cloning may be billed.

## How the samples are used

`TTSWrapper::open()` (and `synthesize()`/`run()`) looks up the request's voice
in the cache when the connector's driver reports the `voice_samples`
capability. For PocketTTS that is the audio.cpp API: the sample is sent as
`voice_ref`, by path to a service on the same machine and inline (base64) to a
remote one. A sample found in the connector's `voice_directories` still comes
first. Without any sample the driver behaves as before (default voice on a
local service, the voice name on a remote one).

## Voice preview: `GET` and `POST /api/v1/tts/voice-preview`

The configuration UI uses this to check an NPC's saved voice without the game.
Both methods are answered for any browser that reaches the server. This runs in `api/index.php` before any plugin sees
the request and before a body is read or bounded, and again in the route
(`VoicePreview::refusal()`).
The code is `managers/CharacterManager/VoicePreview.php`; the connector is
chosen by `NpcVoice::connectorFor()`, the same rule as dialogue (the NPC's
profile, then Global), and the voice is the
NPC's stored voice (`Npc::findVoiceId()`). A voice sent with a game dialogue
request is used only when none is stored; a preview sends none, and applies no
mood, emotion or reply language. Without a stored voice the preview uses the
legacy race and gender voice (`NpcVoiceFallback`) only when every actor linked
to the NPC gives the same one (`NpcVoice::fallbackCandidate()`) and the
connector really speaks it (`NpcVoiceFallback::select()`, which reads only the
voice map and local samples); no link, a link without race or gender, or links
that disagree give the provider default. Dialogue reads the one actor link the
request resolved to instead. The shared pronunciation rules
(`tts.pronunciation.*`) apply as in dialogue, in `TTSWrapper::open()`.

`GET /api/v1/tts/voice-preview?character_id=N` describes the voice and never
contacts the provider:

```json
{
  "type": "tts.voice_preview.info",
  "character_id": 12,
  "connector": {"id": 4, "label": "audio.cpp", "driver": "pockettts", "source": "default_profile", "profile_id": 1, "status": "ok"},
  "stored_voice": "femalenord",
  "fallback_voice": null,
  "provider_voice": "femalenord",
  "speaks_from_samples": true,
  "exported_sample": true,
  "previewable": true,
  "voice_filter_preset": "warm",
  "voice_filter_presets": [
    {"id": "none", "label": "None (default)", "description": "No additional filter. Speech uses the voice engine output."},
    {"id": "warm", "label": "Warm", "description": "Adds subtle warmth and presence while keeping volume even."}
  ]
}
```

- `source` is `npc_profile`, `default_profile` or `fallback`; `status` is `ok`,
  `connector_missing` or `connector_unusable` (then `previewable` is false).
- `fallback_voice` is the race and gender voice spoken without a stored
  voice, as above, or null when none is used (always null with a stored voice
  or an unusable connector).
- `provider_voice` is the stored (or fallback) voice as the provider resolves it (for Inworld,
  through its voice map); null means the provider's default voice.
- `exported_sample` only says whether a sample from the game's voice export
  exists for that voice. A missing sample is not an error, and a voice file set
  on the connector (`voice_directories`) is used first.
- `voice_filter_preset` is the NPC's saved filter, the `core_npc.voicefilter`
  column read through `Npc::findVoiceFilter()` as dialogue does: `none` when
  it is missing or not a known ID. `voice_filter_presets` is
  `VoiceFilterCatalog::options()`, every filter in catalogue order, `none`
  first (shortened above); filter graphs are never returned. Both are present
  whatever the connector status.
- URLs, API keys, paths and connector settings are never returned.

`POST /api/v1/tts/voice-preview` with `{"character_id": 12, "text": "..."}`
speaks one line with the NPC's saved voice filter and answers the audio
itself: `200 audio/wav`, `Cache-Control: no-store`. There is no URL to fetch
it again.

- Only those two fields and an optional `voice_filter_preset` are accepted.
  The text is trimmed and must have 1 to 300 characters, with no control
  characters except tab and line break. The body is at most 4096 bytes and
  needs a Content-Length. Requests without `voice_filter_preset` behave as
  before, except that the saved filter is now applied.
- `voice_filter_preset`, when sent, auditions that filter instead of the saved
  one for this preview only, with the saved connector and voice. It must be a
  string exactly equal to an ID of `voice_filter_presets` (no trimming or case
  folding; anything else is 400 `unknown_voice_filter`, a non-string is 400
  `invalid_input`). It is never saved here: the UI's Apply writes the choice
  into the record's `voicefilter` field, and the NPC's own Save stores it
  through `/api/v1/edit` (never as `voice_filter_preset` there).
- `none` returns the provider's audio as it is, without running ffmpeg. Any
  other filter runs `VoiceFilter` (ffmpeg, no shell, 10 second limit) on the
  dry audio in `cache/tts-preview/`; its output must be 24 kHz mono 16-bit PCM
  of under 8 MiB. When it fails the answer is 500 `filter_failed`, and the dry
  audio is not returned in its place.
- Besides that access, the request must come from the UI page: an
  `X-Chim-Request: voice-preview` header, JSON, and an `Origin` (or
  `Referer`) with the server's own scheme, host and port; `Sec-Fetch-Site`,
  when sent, must be `same-origin`. This stops other web sites. Proxies that
  rewrite the host or scheme are not supported. A POST without
  `Content-Length`, or with a larger one, is refused (411, 413) only once
  access is granted.
- Every Preview is a new provider call and may be charged; nothing is reused.
  The audio is written to `cache/tts-preview/` (not `cache/audio`, which is
  served by URL) under a random name, read back and deleted at once. The
  filtered copy is published there too, under `VoiceFilter`'s own
  `<sha256>.wav` key, and deleted with the dry file whether the preview
  succeeds or fails; the filter's temporary files are removed by the filter.
  Files an interrupted preview left behind (dry, filtered or temporary) are
  removed by the next one.
- One preview runs at a time (`cache/tts-preview.lock`), filter included. The
  provider call has 5, 20 and 45 second connect, read and total limits and an
  8 MiB audio limit.
- Nothing else is written: no message, game command, event, memory or NPC
  change. The `tts.text` plugin hook runs, as for every spoken line.
- Filtering needs the backend voice filter processor
  (`drivers/tts/Audio/VoiceFilter.php`, `VoiceFilterCatalog.php` and
  `FfmpegProcess.php`) and ffmpeg on the server's `PATH`.

Errors are `{"error": "...", "code": "..."}` with fixed text; details go to the
server log: 400 `invalid_input` or `unknown_voice_filter`, 403 `forbidden`
or `invalid_origin`, 404 `unknown_npc`, 411 `length_required`, 413 `too_large`,
422 `connector_missing` or `connector_unusable`, 429 `busy`, 500
`filter_failed`, 502 `provider_failed`, 503 `unavailable`, 504
`provider_timeout`.

## Connector test: `POST /api/v1/tts/connector-test`

The configuration UI's per-connector Test dialog (the donor page
`ui/tests/tts-test.php`: one saved connector, a voice the user types, and the
line to speak). It is not TTS Studio. Studio still refuses a voice the
connector does not really speak (`voice_not_spoken`) and never substitutes the
provider default. This route asks for the voice the user typed.

There is no GET. The POST is answered only from the UI page: `X-Chim-Request: voice-preview`,
JSON, and the server's own origin (`VoicePreview::refusal()`). These checks
run before plugin request and response filters. A POST without `Content-Length`, or with one larger than 4096 bytes, is
refused (411, 413) before the body is read.

The body is exactly `{"connector_id","voice_id","text"}`. `connector_id` is a
positive integer. The server loads that saved connector and never accepts a
URL, API key or other field. `voice_id` is text of at most 128 bytes after
trimming, or `""` for the provider default; it is passed through
`resolveVoiceId()`. `text` is 1 to 300 characters after trimming, with no
control characters except tab and line break.

Success is `200 audio/wav` with `Cache-Control: no-store` and
`X-Content-Type-Options: nosniff`. The line is spoken by
`VoicePreview::auditionConfigured()`: no voice filter, the shared preview lock
and `cache/tts-preview/` files, pronunciation rules, the `tts.text` hook, an
8 MiB WAV limit, and the same 5, 20 and 45 second provider limits. The file is
deleted at once. Nothing is saved or assigned. Each test is a provider call
and may be charged.

Failures are `{"error","code"}` with fixed text
(`VoicePreview::CONNECTOR_TEST_ERRORS`). Provider details, URLs and keys are
not returned: 400 `invalid_input`, 403 `forbidden` or `invalid_origin`, 404
`connector_missing`, 405 `method_not_allowed`, 411 `length_required`, 413
`too_large`, 422 `connector_unusable`, 429 `busy`, 502 `provider_failed`, 503
`unavailable`, 504 `provider_timeout`.
