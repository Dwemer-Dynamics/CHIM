# Guard bounty awareness

A direct typed line to a live guard can include the player's current total
bounty for that guard's crime faction. The client reads the selected actor
once while preparing the line on Skyrim's main thread. Non-guards and
unavailable actor reads produce no observation. A guard whose bounty cannot
be verified can report that the amount is unknown. A known zero comes from
a successful engine read.

The paired chim server matches the observation to the player, original
listener, current session and turn. It adds the fact to the guard's private
dialogue prompt. Ordinary replies keep their usual history. The bounty
total gives no information about particular crimes, witnesses, guilt or
intent to arrest.

The draft supports capture for typed dialogue. Push-to-talk still sends
ordinary dialogue without this fact while safe capture after transcription
remains unresolved. Soulgaze does not send the observation.

An applied Add Bounty comment can send one new `guard_bounty` read with that
comment. It is the same object, read again for that guard. The comment also
sends `dialogue_actions` as the integer `1`, and it can carry the existing
forgive, add, pay and arrest flags when each offer still accepts the new read.
A Pay Bounty comment does not send `guard_bounty`, `dialogue_actions`, or those
flags.
See [Bounty follow-up](design/dialogue-actions.md#bounty-follow-up).

Stage the paired server before the client so the server strips the private
field at intake. Roll back the client first. Older clients can continue
using the paired server.
