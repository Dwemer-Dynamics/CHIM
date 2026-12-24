# Request to the server: update an NPC's name when it changes in game

Status: DLL side implemented 2026-11-05 (`NpcRegistration::checkRenames`, field `previous_name`); server side
requested. Not yet tested in game. The server code was not read for this request: what it says about the server
comes from the DLL logs and from the note that a repeated `npc.add` only fills empty values. Please correct anything
that does not match.

## Why

Mods such as RealNames Extended rename guards, bandits and other generic NPCs some seconds after they load. The
server then keeps a name the player never sees. Seen on 2026-11-05: `0008FC15` was registered as `Bandit`, but its
name in game is `Nistacey`.

## What the DLL does now

1. A loaded NPC is registered only once its name has not changed for `[Npcs] NameSettleSeconds` (default 10) and it
   is within `[Npcs] AddDistance` (default 4096). This avoids most renames, and it makes the first `npc.add` of a
   loaded NPC arrive later than before.
2. An event involving the NPC, such as talking to it, still registers it at once, so the server can still receive the
   first name.
3. Every 2 seconds the DLL compares the NPCs near the player with the names it registered. When a plugin NPC (a rid
   that does not start with `FF`) has a new name, it sends `npc.add` again with `previous_name`.

## What the server must do

The request is the usual `POST /api/v1/npc/add`, with one new optional field. `name` is the new name, and all other
fields are the same as in the first request, including `gamets`, the time the NPC was first met:

```json
{
  "type": "npc.add",
  "gamets": 1685860138,
  "npc": {
    "rid": "0008FC15",
    "plugin": "Skyrim.esm",
    "base_rid": "FF000EE2",
    "name": "Nistacey",
    "previous_name": "Bandit",
    "gender": "female",
    "playthrough_id": "7a129ba8-336e-46d6-888a-6362a7baba11"
  }
}
```

(The field values other than `rid`, `plugin`, `base_rid`, `name` and `previous_name` are illustrative.)

When `previous_name` is present and the NPC exists:

1. Overwrite the stored name with `name`, even though the stored name is not empty.
2. Keep the same `character_id`, its history and its activation. Do not create a second character.
3. Answer with the usual `npc.add.result`: `status: "managed"`, the same `character_id`, `created: false`.
4. Use the new name from then on in prompts and in anything shown to the player. Old events can keep the old text.

Other cases:

- **The stored name is not `previous_name`, or is already `name`.** Apply `name` anyway. The request can arrive twice,
  and the latest name in game is the right one.
- **The NPC does not exist on the server.** Create it with `name`, as a normal `npc.add`.
- **Empty or missing `previous_name`.** Behaviour as today.

## Order of deployment

Until the server supports this, it must ignore `previous_name` instead of answering 400. On a 400 the DLL marks the
NPC as rejected and forgets its `character_id` for the rest of the session. Please confirm how the server treats an
unknown field today; if it answers 400, the server change has to go first.

## Questions for the server developer

1. **Names after a load or a reconnect.** `previous_name` is only sent at the moment the DLL sees a rename. The DLL
   forgets its NPCs on every load, and after that it sends `npc.add` with the current name and no `previous_name`.
   The same happens when a request is sent again after a reconnect. If the server still has the NPC under its old
   name, the name stays old, because a repeated `npc.add` only fills empty values. Should a repeated `npc.add` from
   the plugin always update the name? That would solve this case, and `previous_name` would then only be information
   for logs. If a name can be edited by hand on the server, an edited name should probably not be overwritten.
2. **Run-time (`FF`) NPCs.** These never send `previous_name`. A rid seen under another name may be a new actor that
   reuses the FormID, so it is sent as a new actor and the server creates a new character, as agreed in
   [runtime-references.md](runtime-references.md). A rename after the wait still leaves two characters: on 2026-11-05
   `FF000F69` was `Thalmor Justiciar` (character 61) and then `Uryaamo` (character 64). The wait should make this
   rare. Is that acceptable, or does the server want a way to tell the two cases apart?
3. **Manual activation.** An NPC the player activated by hand is sent again with `activation: "manual"` when it is
   renamed. The server should treat this as the same activation, not as a new one.
