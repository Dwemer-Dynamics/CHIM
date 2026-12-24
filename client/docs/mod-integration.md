# Integration for other mods

Other mods talk to CHIM through `CHIM_API`, the game API: context events, turns, a busy mouth,
overrides and the Interact chooser. See [plugins/game-api.md](plugins/game-api.md).

The old `CHIM_Functions` calls `sendContextEvent`, `requestExtensionComment`, `setMouthBusy` and
`isMouthBusy` were removed. Use `CHIM_API.SendContextEvent`, `CHIM_API.RequestTurn`,
`CHIM_API.SetMouthBusy` and `CHIM_API.IsMouthBusy`.

The previous plugin's `setAnimationBusy` and `setLocked` are `CHIM_API.SetAnimationBusy` and
`CHIM_API.SetLocked`. They take the actor instead of its name, and a Bool instead of 0 or 1.
