# Request to the server: tell CHIM when an AI line was spoken

Status: DLL side implemented 2026-10-29 (features/dialogue/DialogueResults::reportSpoken); server side requested. Based on a read of CHIM's dialogue flow
(`api/v1/dialogue/request.php`, `managers/ContextManager/`); nothing here exists yet.

## Why

AI replies are stored by the ContextManager as `dialogue` events with status `pending` until they are
heard. `ContextManager::markDialogueSpoken(eventId, SpeechConfirmation, reason)` exists, but nothing calls
it, and the game has no way to say "this line was played". Rechat already marks prefetched lines as
`assumed` on the server; this request covers every other line.

## What the DLL does today

1. WebSocket `{"type":"message_available","message_type":"dialogue","message_id":N,...}`.
2. `GET /api/v1/messages/{N}` → `dialogue.result`; the audio is downloaded from
   `ApiUrl/cache/audio/<speech.audio_file>`.
3. SpeakerManager plays it and knows, for each line, whether it finished, was interrupted (the speaker
   died or unloaded, a save was loaded, `stopAll`) or was skipped (speaker not loaded).

## Proposal

`POST /api/v1/dialogue/spoken`, one line per request, sent when SpeakerManager finishes the line:

```json
{
  "type": "dialogue.spoken",
  "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "message_id": 42,
  "request_id": "origin_request_id from dialogue.result",
  "chain_id": "…",
  "status": "spoken",
  "gamets": 123456,
  "gametm": 987654
}
```

| Field | Notes |
|---|---|
| `message_id` | The ID the DLL fetched; the server maps it to the `dialogue` context event. |
| `status` | `spoken` (played to the end), `interrupted` (stopped part way), `skipped` (never played). |
| `gamets`, `gametm` | When the line ended, same scales as everywhere else. |

Server behaviour:
- `spoken` → `markDialogueSpoken(eventId, Confirmed)`.
- `interrupted` → either `markDialogueSpoken(..., reason: "interrupted")` or `cancelDialogue`; the
  server decides whether a half-heard line belongs to the context.
- `skipped` → `cancelDialogue`.
- A line that is no longer `pending` (rechat already assumed it, or a load cancelled it) is ignored
  without error, as `markDialogueSpoken` already does.
- Answer `200 {"type":"dialogue.spoken.recorded"}`; `404` for an unknown message; `409
  inactive_playthrough` as in ContextManager.

## Timing omitted (2026-11-26)

The plugin no longer measures or sends `timing` (`fetch_ms`, `download_ms`, `queue_wait_ms`,
`audio_ms`). Those durations existed only for CHIM's retired Latency tab. Spoken, interrupted and
skipped receipts are otherwise unchanged, including `gamets` and `gametm`,
Rechat hearers and presentation-part proofs. Playback length, lip sync and subtitle time stay in
the game and are not reported.

A server must accept a `dialogue.spoken` body that omits `timing`. Older servers that already
treated the field as optional keep accepting these reports. A server must not require the field or
refuse the receipt because it is absent.

## Needed on the server for this to work

1. Record the player's line and each NPC reply as `dialogue` context events from `dialogue/request`
   (the DLL must not send `dialogue` events).
2. Keep the link between the queued message (`message_id`) and the reply's context event.
3. Optionally, an `utterance_id` per reply in `dialogue.result`, so a reply split into several lines can
   be confirmed line by line. The DLL would then send `utterance_id` instead of, or next to, `message_id`.
