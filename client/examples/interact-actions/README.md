# Sample Interact action

Source only. The CHIM Papyrus build compiles `papyrus/Source` and does not compile this folder,
and CHIM.esp has no quest for these scripts.

`SampleInteractActionHandler.psc` registers `sample:acknowledge` for the current load with
`CHIM_API.RegisterInteractAction` and, when the player starts that action in the Interact chooser,
reports `skipped` without changing the target. `SampleInteractActionPlayerAlias.psc` registers
again from `OnPlayerLoadGame`.

Copy both into the mod that owns the action, attach them to that mod's start-game-enabled quest
and player alias, and compile with `papyrus/Source/CHIM_API.psc` and the SKSE sources on the
import path.

Interact actions are game only: the player picks them, and no server plugin is needed. An action
the AI picks is a server plugin's manifest action with `OnChimAction` and `CHIM_API.CompleteRequest`.
