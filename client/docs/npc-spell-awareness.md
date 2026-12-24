# NPC spell awareness

Direct typed and push-to-talk lines can carry the chosen NPC's current ordinary
spells. The reader samples the same loaded actor, load session and game times as
the request. Only the resulting values go to the transport.

On Skyrim AE 1.6.1170 the engine's spell visitor includes runtime additions,
resolved base spells (including inherited template spells), and race spells.
The reader keeps unique castable ordinary spell IDs and their names. Powers,
abilities and constant effects are excluded. Witnessed casts continue through
the existing event path.

The reader checks the game thread and the loaded actor. It examines up to 1,024
callbacks and 128 named spells. The request allows 24 KiB for the complete
observation, with a 160-byte name limit. An unresolved name, an unqualified leveled list, or an exceeded
limit marks the list incomplete. Unsupported runtimes and unavailable actors
omit the observation. An observed empty list has an explicit completeness flag.

The server must understand and strip `listener_spells` before this client is
deployed. Deploy the server first and roll back the client first. An older
server can store an unknown field in its normal request history.

A server that answers `capabilities.cast_spell` with JSON true may also receive
`cast_spell` as the integer 1 and `cast_spell_offer` on a direct typed or spoken
line. The offer names that listener, playthrough, session, chain and both game
clocks. It is built from the same spell reading as the prompt list, then bounded
on its own. A missing capability, false, a number, or a string leaves both
fields off, and `listener_spells` is still sent. Rechat, including the player
line that starts it, and a Director scene roster do not capture this offer yet.
Nothing in this capture casts a spell or picks one by its display name.

A direct typed or spoken line that already carries `cast_spell_offer` and
`action_receipts` also sends `cast_spell_executor` as the integer 1.
`DialogueActions` hands `cast_known_spell` to `CastSpellExecute`. That call
checks the captured owner, the published target, the load and the `cast_spell`
connection again before `CHIM_Helpers.CastOwnedSpell`. The helper accepts one
token, then calls `Spell.Cast` with the captured caster and target. Self and a
location anchored at the caster pass the caster. No coordinates are sent, and
a display name is not looked up.

The receipt repeats that published selection. `cast_witnessed` is posted only
when the spell-cast event names this caster and this spell after the token was
accepted. If that event does not arrive, the receipt stays `unknown` with
`dispatch_confirmed`. `effect_witnessed` is posted only for an actor target
when the effect list before `Spell.Cast` was a confirmed empty list, or a
complete reading that omitted this spell, and a later reading in the local
window lists it. The player, a missing effect list, an incomplete list that
does not show the spell, an instant effect the reader does not keep, and an
effect already present at the start of this cast stay `unknown` with
`dispatch_confirmed`. A location cast stays `unknown` with
`dispatch_confirmed` as well. A cast that did not run is `failed` with
`dispatch_not_run`. Combat, bleedout, an unknown spell, the wrong delivery and
an unreachable target are refused with those reasons.

The server accepts `cancelled` with `superseded` and `expired` with `lifetime`
for this action. This client does not send either outcome. After the helper has
run, the end of the four second window is `unknown` with `dispatch_confirmed`.
A cast that never started is `failed` with `dispatch_not_run`. A load or a
disconnect drops an unsent receipt. A later line does not clear a claim already
taken.

Rechat, including the player line that starts it, and a Director scene roster
do not send `cast_spell_executor` and do not run this cast. Concentration,
constant-effect and the donor's other cast modes are not executed here.
