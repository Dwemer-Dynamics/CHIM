# NPC active effects reader

`ActorEffects` observes up to 256 native list nodes on Skyrim's verified
main thread. The caller must hold the current load and revalidate the exact
selected listener before passing its actor and RefID. The result holds no
game pointers. An unreadable or empty native list is unavailable until its
empty semantics are established. A non-empty list can yield zero eligible
entries after exclusions.

The reader ignores hidden, inactive, dispelled, failed-condition and expired
effects. It skips indeterminate conditions and timing, marks lost records
partial, and keeps constant effects without a countdown. Native disease
type and `MagicItem::IsPoison()` classify positive observations. It groups
identical source and effect FormIDs, orders disease, poison, then other
effects, and retains up to eight entries. None of the facts imply a cure,
knowledge of a spell, ownership of an item, or an action.

## Dialogue integration

The plugin captures at direct typed send using the selected actor and the
current load. If the reading is unavailable, the line proceeds without a
snapshot. Push-to-talk and Soulgaze omit it. Push-to-talk callbacks have
been observed on worker threads, and safe capture for that path has not
been established.

Serialize only the listener's result as `listener_effects`. The server
contract requires `owner_rid`, `session_id`, `chain_id`, `gamets`,
`gametm`, `complete`, and a list `effects` with `source_rid`,
`effect_rid`, `kind` (disease, poison, or effect), and `name`. Use the
request's already sampled binding and mark partial when an entry cannot
be serialized safely. No other route should send it.

Deploy the compatible server first. Roll back the client first. The
plugin build does not establish native effects semantics,
typed/PTT coverage, or voiced replies. Skyrim acceptance was waived
for the draft review.
