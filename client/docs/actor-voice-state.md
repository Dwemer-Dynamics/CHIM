# Actor voice state

`ActorCondition::readVoiceState` reads, once and on Skyrim's verified main
thread, the state an NPC speaks in. It reads nothing unless the actor is
present, enabled, not deleted, loaded and has an AI process. A dead actor is
still read, so that it counts as resting. Nothing is scanned periodically and
nothing is saved.

- `form`: `werewolf` when the race is the one
  `TESDataHandler::LookupForm<TESRace>` returns for local FormID `0x0CDD84` in
  `Skyrim.esm` (WerewolfBeastRace); `vampire_lord` when it is the one
  returned for local FormID `0x00283A` in `Dawnguard.esm`
  (DLC1VampireBeastRace). Both IDs were read from the installed stock
  plugins' RACE records. `normal` for any other race, including when the
  plugin is not loaded. Left out when the actor has no race. Display names,
  editor IDs and partial matches are never used.
- `in_combat`: the actor is in combat, or an attack is in progress (any
  melee, bow or bash attack phase other than none).
- `sneaking`: the actor sneaks.
- `resting`: the actor is dead, unconscious or asleep. Going to bed and
  waking up do not count. Rechat's own, broader resting test, which keeps
  such NPCs out of an exchange, is unchanged.

## Dialogue integration

`DialogueRequests::voiceState` adds `owner_rid`, `session_id`, `chain_id`,
`gamets` and `gametm`, each exactly the value of the request it goes in.
It sends nothing off the main thread, outside the request's session, or for
an actor without a RID.

- A direct typed or spoken line (`dialogue.request`, input mode `standard`
  or `voice`) carries the listener's state as `listener_voice_state`.
  Soulgaze, book summaries and action results do not.
- `dialogue.rechat` carries the pinned responder's state as
  `responder_voice_state`, only when the Rechat poll runs on the main
  thread. A poll from an SKSE task that is not on that thread sends none.

Both keys are optional. A missing key means the server keeps the NPC's saved
voice preset, and an older server ignores them. The plugin build does not
establish in-game behaviour.
