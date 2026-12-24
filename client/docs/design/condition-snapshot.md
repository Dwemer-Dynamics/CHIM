# Condition snapshot: health, stamina and magicka sent with a player line

Status: implemented 2026-11-06. Locally built (x64 Release `chim`); not tested in game. The server checks and uses it in CHIM `api/v1/dialogue/request.php` (`ConditionObservation`).

`DialogueRequests::sendTo` adds `condition_snapshot` to every `dialogue.request`, typed or push-to-talk, so the answering NPC knows how it and the player are doing at that moment. `skyrim/ActorCondition` reads the values; it knows nothing about the server.

## Shape

```json
"condition_snapshot": {
  "session_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77",
  "gamets": 2018472960,
  "gametm": 1234567890123,
  "player": {
    "owner_rid": "00000014",
    "health": { "current": 42.5, "max": 150.0 },
    "stamina": { "current": 100.0, "max": 100.0 }
  },
  "listener": {
    "owner_rid": "0001A2B3",
    "health": { "current": 80.0, "max": 80.0 },
    "stamina": { "current": 12.0, "max": 60.0 },
    "magicka": { "current": 50.0, "max": 50.0 }
  }
}
```

- `session_id`, `gamets` and `gametm` are the very values of the request's top level: the times are read once in `sendTo` for both.
- `player` holds health and stamina only; the player's magicka is not sent. `listener` is the request's `routing.listener_rid` actor. `owner_rid` is `ReferenceResolver::toRid` of each.
- The values are read once, in `sendTo`, and never again for that line. `sendTo` is meant to run on the game thread, but only a typed line has been seen to, so `ActorCondition` checks the thread itself before reading.

## Unknown values

A key the game cannot report is left out. Missing means unknown: never zero, never healthy.

| Left out | When |
|---|---|
| Every value | The read is not on the engine's main thread (`RE::Main::threadID` is missing, zero or another thread) |
| The whole actor | The actor is missing, deleted, disabled, dead, not loaded or without an AI process (`currentProcess`), or none of its values is known |
| One value | Its current amount is not finite, or its maximum is not finite or not above zero |
| The whole snapshot | Neither actor has a known value, or it would exceed 1024 bytes of compact JSON (it cannot with five floats; logged as `dialogue_condition_dropped` if it ever did) |

A finite negative current amount, or one above the maximum, is sent as the game reports it; the server limits the share to 0..1 only to choose words.

## Maximum

`max` is `GetPermanentActorValue` plus the temporary modifier (`GetActorValueModifier(kTemporary)`), the estimate CommonLibSSE-NG offers for an effective maximum that includes Fortify effects. It has not been compared with the HUD bars in game: buffs, drains and other modifiers may still make it differ from what the player sees. `current` is `GetActorValue`.

## Cost

Five actor-value reads per player line on the game thread, no lookup, scan, polling or extra request. No state is kept between lines.

## Not covered

- Not tested in game: the main-thread check, the effective maximum and the push-to-talk path are proven only by building.
- No cause (wounds, bleeding, illness), status effects, hunger or sleep; stamina tells only exertion.
- NPC-to-NPC lines and rechats carry no snapshot; the server then shows no condition at all.
