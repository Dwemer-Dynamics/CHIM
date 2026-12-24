# The answering NPC's guild ranks

Stored memberships of every faction, their visibility and the Factions page are described in
[`../FactionManager/README.md`](../FactionManager/README.md). This file covers the two live readings.

The `character.groups` part of `context.prompt_excluded_sections` is kept by default and follows NPC, profile and global settings. It applies to a direct typed or push-to-talk player turn when the client advertises a bound read. Old clients continue normal dialogue. Leaving the part out prevents the RPC and keeps any client snapshot out of the provider prompt, history, and storage.

After admitting the same NPC and building the ordinary prompt, the server may issue one `dialogue.factions.get` RPC. The wait is bounded at 150 ms. The result must match the exact session, chain, original input times, runtime actor ID, admitted character and request. Current clients capture at request preparation on the game main thread. The RPC redeems that snapshot once and does not read the actor again. Capture times describe the original request-time observation. Unknown, malformed, expired, disabled or redirected observations are omitted.

Only the final admitted NPC receives its own facts, using the curated Skyrim.esm manifest. Active integer ranks are used as reported, with no inferred title or authority. Private prompt logging is suppressed for calls that include those facts. Faction values are never written to request storage, NPC metadata, ordinary context events or memory, and they are not kept for a later knowledge lookup. A save, load, or playthrough change during the read omits that turn's faction text. Spoken dialogue still follows the existing history policy.

## Nearby actor factions

The `nearby_actors.factions` part of `context.prompt_excluded_sections` is left out
by default and follows NPC, Profile, NPC Defaults and Global resolution. The client can sample up to eight other
present NPCs on the original typed or spoken line. The answering NPC sees only
allowlisted public base-game affiliations, without ranks, plus one description
per shown faction. Context Selections can hide both via Nearby actors or Actor
factions, or leave the names and hide only Actor faction descriptions.

The Factions page applies to this sample too, and the stored public factions of nearby NPCs are
merged into the same rows.

The raw sample is removed from the forwarded body before plugins. The server
uses it only for the original answering NPC during the same turn and load and
keeps it out of stored prompts and full prompt logs. Older clients continue
ordinary dialogue. The listener guild reading and profile group guidance are
independent.
