# World observations: location and weather sent by the plugin

Status: implemented 2026-11-05. Locally built (Release `chim`); not tested in game. The server does not yet check or use the new keys and rejects unnamed location events (see "Server gates").

`skyrim/WorldObservation` reads where the player is. `ContextEvents::locationJson` turns that reading into JSON. Both the `location` context event and the `location` object of `dialogue.request` use this same reader and JSON, so the two always describe a place the same way.

## Keys

All keys are optional. A key the game does not report clearly is left out. It is never sent as `null`, and its absence means "unknown", not "none".

| Key | Value | Left out when |
|---|---|---|
| `name` | The location's full name, else the cell's full name | Both are unnamed |
| `location_rid` | rid of the player's current location | The player is in no location |
| `cell_rid` | rid of the player's parent cell | There is no parent cell |
| `interior` | `true` or `false`, from the cell | There is no cell |
| `hold` | Name of the first location, starting with the current one and walking up its parents, that has the `LocTypeHold` keyword | No hold is found, the chain is broken (see below), or the hold has no name |
| `weather` | `clear`, `cloudy`, `rain` or `snow` | The weather is not certain (see below) |

The plugin never invents a name and never sends `location_id`, which belongs to the server.

## Hold rule

`WorldObservation::findFirst` walks parent locations (`BGSLocation::parentLoc`). It gives no hold when:

- a location is reached a second time (any loop, not only one back to the start),
- more than 16 parent links would be needed (the start plus 16 parents are checked),
- the chain ends without a match.

A location is a hold only through an exact `LocTypeHold` keyword. A top-level parent is never assumed to be a hold, and the worldspace is never used. So places outside every hold, such as most of Solstheim, have no `hold`. The game's `IsChild`/`IsParent` are not used because they have no limit.

## Weather rule

`WorldObservation::classifyWeather` checks these in order and stops at the first that applies:

1. No cell, an interior cell, a sky mode other than full, or no current weather: unknown.
2. The blend value `currentWeatherPct` is outside 0..1, NaN or infinite: unknown. This comes before precipitation, so a malformed reading never reports rain or snow.
3. The game reports rain and snow at the same time: unknown.
4. The game reports only rain or only snow (`Sky::IsRaining`/`IsSnowing`): `rain` or `snow`. This holds during a weather change too, because falling rain or snow can be seen.
5. The weather is changing (a previous weather is set and differs from the current one) and the blend value is below 1: unknown. A dry sky that is still part old weather is not reported.
6. The current weather's flags, without the aurora bits, are exactly "cloudy": `cloudy`. Exactly "pleasant": `clear`. Any other combination, including a rainy or snowy weather with nothing falling yet: unknown.

So weather is not left out on every transition: rain or snow that the game reports as falling is sent during a change, and only a dry blend is left out.

## Location event flow

1. `GameEvents` receives `TESActorLocationChangeEvent`. The source does not guarantee it arrives on the game thread. For the player only, it takes three values: the new location's form ID (0 for no location), the ready load epoch and `gametm` (real time). It sends nothing when the epoch is 0, the same rule every context event follows. Then it queues a game-thread task that holds only those three values, not engine pointers.
2. On the game thread, `ContextEvents::onPlayerLocationChanged` drops the event when the load epoch changed (`location_event_dropped reason=epoch_changed`). It also drops it when the player's current location ID is no longer the event's ID, with 0 equal to 0 (`reason=superseded`). Each drop logs one line and is not retried.
3. The current location, the parent cell and the sky are read again in that task. The event's old location is never read, so nothing from it can leak into the event.
4. `sendFrom` drops the event unless `LoadEpoch::isReady` still accepts the captured epoch, because a load may have started on the game thread since the event was captured. It then adds the common fields, using the captured epoch and `gametm` as given. It never replaces the captured epoch with `LoadEpoch::ready()` and never turns 0 into a ready epoch. `gamets` is read in the task, so it can be one task later than `gametm`. `ApiClient::post` still carries the captured epoch, so a newer load withdraws the request.

`send`, which every other context feature uses, reads the epoch and `gametm` once and passes them to `sendFrom`. Its behaviour is unchanged.

Each change that passes the checks above queues at most one event, including a change into no location or into an unnamed place; the drops above and the timing limits below can leave a real change unsent. The characters are still `{player, "actor"}`.

## Timing limits

These come from the engine and are not solved by this change:

- The event is not an atomic snapshot taken when the change happened. The JSON describes the current state when the task runs, labelled with the event's `gametm` and the task's `gamets`.
- Nothing guarantees that `GetCurrentLocation` is updated before the event fires or before the task runs. If it updates late, the event is dropped as `superseded` and nothing is sent in its place.
- A quick A to B to A change within one load can pass the first A task against the later A state, so A can be sent twice and B dropped as `superseded`. The order in which the location and the parent cell update is not documented. `TESObjectCELL::GetLocation()` does not map one-to-one to the current location, so it is not used as a check.
- Changes before the load's session is ready are not sent, as before.

## Server gates

Checked read-only against the original server commit `a4f65e7`. Until these land, the server keeps the new keys unchanged but does not check or use them, and rejects unnamed location events with 400.

| Gate | Server today | Needed |
|---|---|---|
| S4: unnamed location events | `managers/ContextManager/Normalizer/LocationEventNormalizer.php:33-34` requires `payload.name` through `Normalizer/EventRequirements.php:20-24` unless `location_id` is set. `managers/ContextManager/ContextEventInput.php:119-120` rejects a game-sent `location_id`. `api/v1/context/event.php:67-68` answers 400. So an unnamed transition is rejected with **400**, which the plugin logs once as `context_event_failed`. | Accept a missing name when `location_rid` or `cell_rid` is present, decide what to do with an empty payload, and decide how `managers/ContextManager/NarrativeText.php:43,62` (`locationLine`) writes it. |
| S1: dialogue fields | `api/v1/dialogue/request.php:660` passes `location` on as an unchecked array. | Check `location_rid`, `cell_rid`, `interior`, `hold` and `weather`. |
| S2: use in context | `managers/ContextManager/ContextManager.php:347` gives `describe` only `location['name']`. | Pass the observation on. |
| S3: prompt | No prompt line uses `interior`, `hold` or `weather`. | Add one. |

Until then, the dialogue keys are sent but not checked or used, and unnamed location events are rejected. Do not claim server acceptance.

This key set is not final until the server changes above land and the loaded context is checked end to end. B3 (durable world identity, with fencing so only accepted observations count) is still open. B3 is more than reconciling the location tree. A reported location, hold or weather does not grant knowledge to any NPC and does not change what is private. It only says what the plugin observed.

## Game checks still needed

These need the game, with authorization:

| Gate | Checks |
|---|---|
| N1 | `hold` is present in a city and in hold wilderness, and left out on Solstheim and with no location |
| N2 | `interior` is correct in both directions |
| N3 | Each weather word appears; weather is left out indoors and during a dry blend; rain or snow is kept during a change |
| N4 | Through a door, the event's `cell_rid`/`interior` match the new cell |
| N5 | A move from a named place to an unnamed one sends exactly one event with no old keys, and the next dialogue request carries no old `location_rid`/`hold` |
| N6 | How often `superseded` and `epoch_changed` appear on ordinary transitions |
