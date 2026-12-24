# Background Life conversations between NPCs (game side)

CHIM lets a Background Life NPC that is staying somewhere talk with someone near it, and writes a short
exchange when a roster NPC trades with a merchant. The game's part is to say who is near, and to register
that person with CHIM so the conversation can reach its memories. The conversation itself, the prompt
with both profiles, the cooldown per pair and where it is stored are on the server: CHIM
`managers/BglManager/README.md`, section "Conversations".

`src/features/bgl/BglNearbyRpc` answers two game calls, both on the game thread.

## `bgl.nearby.get`

Params: `actor` (`{plugin, refid}` or `{rid}`), optional `radius` (game units outdoors, default 4800, at
most 16384) and optional `limit` (default 20, 1 to 40).

The NPC's place is its parent cell: an interior cell, or a worldspace outdoors. Every actor of the four
process lists (`highActorHandles`, `middleHighActorHandles`, `middleLowActorHandles`,
`lowActorHandles`, at most 2048 read) is a candidate. The low and middle lists hold persistent NPCs in
cells away from the player; the game keeps their cell and position, so the call also works where the
player is not, which is where Background Life acts. A candidate is near when it is in the same interior
cell, or outdoors in the same worldspace within the radius (3D distance).

A candidate is left out when it is the NPC, the player, dead, disabled, deleted, a child, in combat,
hostile to the NPC, or not a kind of actor CHIM manages (`NpcRegistration::isAllowedKind`, the `[Npcs]`
keyword and race lists of chim.ini, humanoids by default).

Answer, nearest first:

```json
{"actor": {"rid": "0001A694", "interior": true, "cell_rid": "000165A3", "worldspace_rid": null},
 "radius": 4800,
 "nearby": [{"rid": "00013BBB", "base_rid": "00013BBA", "name": "Farengar Secret-Fire", "race": "NordRace",
             "gender": "male", "class": "Farengar", "distance": 312, "loaded": false, "guard": false, "merchant": false,
             "follower": false}],
 "truncated": false}
```

`loaded` is whether the person's 3D is loaded (near the player). `guard` is `Actor::IsGuard()`;
`merchant` is the `bgl.merchant.get` rule (`BglEconomyRpc::vendorFactionOf`, see bgl-economy.md).
`follower` is `PlayerFollowers::isFollower()`: the person follows the player now.
`truncated` says that more people were near than the limit, or that the scan stopped at 2048 actors.
Errors: `bad_params`, `actor_not_found`, `no_cell`.

## `bgl.npc.register`

Params: `actor`. Registers the actor through `NpcRegistration::registerActor`, as when the player meets
an NPC, at any distance: a new NPC is added to `AgentRegistry` and `npc.add` is queued (sent once the
session is ready); an NPC already known this session is skipped. The server learns the `character_id`
from that request. Answer `{"queued": true}`, or `{"queued": false, "reason": "not_managed_kind"}` for
the player and kinds CHIM does not manage. Errors: `bad_params`, `actor_not_found`.

## `bgl.actor.find`

Params: `name` (1 to 255 characters) and optional `limit` (default 5, 1 to 20). Finds the actors whose
display name equals `name`, ignoring ASCII case and outer spaces, anywhere in the game: every actor reference
of the game's form map is read once (`TESForm::GetAllForms` under its lock; persistent NPCs of cells far
from the player are there too). The player and deleted references are left out. Background Life's `find`
uses it for someone the server knows only by name, then asks `bgl.position.get` (which takes any actor) where
that actor is.

Answer, loaded actors first, then by FormID:

```json
{"actors": [{"actor": {"plugin": "Skyrim.esm", "refid": "0001A672"}, "name": "Belethor",
             "loaded": false, "dead": false, "disabled": false}],
 "truncated": false}
```

`actor` is `{"rid": "FF..."}` for a reference made at run time. `truncated` says more actors matched than the
limit. Errors: `bad_params`; RpcDispatcher answers `not_in_game` before a save is loaded. Log line:
`bgl_actor_find`.

notify-server must list the three methods in `RPC_METHODS`.
