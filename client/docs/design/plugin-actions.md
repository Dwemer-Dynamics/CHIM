# Papyrus plugin actions

Mods can register actions for the Interact chooser. Open it from the CHIM Master Menu while aiming
at a nearby reference. The chooser sends one selected action to its registered handler.

The Papyrus names match original CHIM at `3764eea9ecac6b3d98d0173fc80766e33f24608c`
(`CHIMInteractExtensions.psc`, `Plugin/InteractExtensions.*`, and the dispatch and load lifetime in
`Plugin/ItemInteraction.cpp`). The donor built-in effects, item selection, server plan and narration
from that feature are not in this plugin.

A player registration stays on the Interact chooser. `RegisterDialogueAction` uses the same
declaration and opts that id into a direct player line. See [Dialogue plugin actions](#dialogue-plugin-actions).
Inspect, companion orders and sales stay on their own actions. See [Dialogue actions](dialogue-actions.md).

## What a mod registers

`CHIMInteractExtensions` (API version 1) stores declarative effects for the current load:

| Field | Limit |
| --- | --- |
| Id | `namespace:action`. Each part is 1–31 characters, a lowercase letter first, then lowercase letters, digits or underscores. The namespace `chim` is reserved. |
| Description | 1–240 bytes of UTF-8 with no control characters. The player window shows it as data. |
| Targets | Any mix of living actor (1), dead actor (2) and non-actor reference (4). |
| Item | Optional (0), required (1) or forbidden (2). |
| Value | Finite inclusive bounds inside ±1,000,000. `wholeNumber` means the value has to be an integer. |

At most 32 actions are stored, 16 from one handler form. `RegisterAction` returns 1 when it adds
an id and 2 when the same form updates it. The errors are -1 handler, -2 id, -3 description,
-4 targets, -5 item, -6 bounds, -7 another form owns the id, and -8 the registry is full.

The handler has to be a persistent form the Papyrus VM can address. A temporary reference (form
id starting with `FF`) is rejected. Registrations are not written to the save. Loading a save or
starting a new game drops them. `CHIM_InteractActionsReady` is sent once on the game thread when
that load is ready, with the API version in the number argument. A quest `OnInit` can run before
the load begins, so the handler subscribes with `RegisterForModEvent` and registers immediately,
then registers again when the event arrives.

`examples/plugin-actions/` is a source sample of that registration. The CHIM build does not compile
it into the mod and there is no quest for it. Copy it into the mod that owns the action, attach it
to that mod's start-game-enabled quest and player alias, and compile it with this script and the
SKSE sources on the import path.

## Starting one action

`PluginActions::beginPlayerAction` is the game-thread entry. Only the player selecting an offered
action in the Interact chooser calls it.

The call takes an action id, a target reference, an optional item base form, and a value. It
refuses a call from any other thread. It then checks, in order:

1. A load is ready.
2. No attempt is already open. A second call is refused. The first is not replayed.
3. The id is registered for this load and the same form still owns it.
4. The value is inside the declared bounds.
5. The item argument matches the declared item rule. The base form is passed through as read-only
   context. It does not identify an enchanted or tempered copy, and this call does not move inventory.
6. The target is loaded, enabled and 3D-loaded, and its kind matches the declared flags.
7. The handler form can still take a Papyrus event.

When those checks pass, the call keeps a copy of the declaration, sends `OnCHIMInteractAction` to
that form only, and returns `STARTED` with a request id. The step is always 0. The handler has 15
seconds of real time. The clock keeps running while the game is paused, and Papyrus does not run
while a pausing menu is open. The player window must not stay open across a pause after
confirm, or the attempt can time out before the handler event runs. The deadline is one wait on a
timer thread, not a per-frame poll. Shutdown requests that thread to stop, wakes the wait and joins
it; the join does not sit out an open deadline.

`eligible(target, hasItem)` returns at most 16 matching declarations for the player window to show.
Call it when the player picks a target, not every frame.

## One completion

The handler reports `succeeded`, `failed`, `skipped` or `unknown`, with at most 200 bytes of detail,
through `CompleteAction`. Any other word is stored as `unknown`. Exactly one call claims the
attempt. A second call is a replay and returns false.

`IsActionPending` is the live check. It is false after the claim, after the real-time deadline,
after a load, when this form no longer owns the registration, and when the target is no longer
loaded and eligible. `beginPlayerAction` uses that same live target check before it dispatches.

`CompleteAction` does not repeat those live checks. It accepts the form captured when the attempt
was dispatched, and it checks only the captured request id, step, owner, ready load and deadline.
It still returns true after that handler changes or removes the target. There is no cancel call.
False means another form, a stale id or step, a replay, a load that is no longer ready, or a
deadline that has already passed. A load drops the attempt with no report at all.

`UnregisterAction` by the owning form removes the id from later lists and from new begins, and it
makes `IsActionPending` false. It does not cancel an attempt already dispatched to that same form,
and that form may still `CompleteAction`. Another form cannot complete it, even if it registers the
same id afterwards. Unregister before the event is sent is different: the begin call closes the
attempt itself and does not dispatch.

The result is kept in memory for this load and written to `chim.log` as `plugin_action_completed`.
`source=plugin_reported` means the handler said it. `source=native` means the registry closed the
attempt. A native result does not confirm a change in the game. The native texts are:

| When | Outcome | Detail |
| --- | --- | --- |
| The handler form could not be reached and the event was not sent | `failed` | The plugin handler could not be reached; nothing was dispatched. |
| The target or the registration failed the second check and the event was not sent | `skipped` | The captured target no longer matches this plugin action. / The plugin handler is no longer registered; nothing was dispatched. |
| The handler did not report within 15 seconds | `unknown` | The plugin handler did not report within 15 seconds; it will not be repeated. |

`playerCompletion()` returns that one result. The request id ties it to the `beginPlayerAction`
call. Any SaveState epoch move drops an open attempt with `plugin_action_dropped` and stores
nothing. That includes pre-load, new game, revert and a repeated activation of an epoch already
used. The attempt is not sent later and not run again.

This result is not an action receipt. The dialogue receipt post is unchanged.

## Interact chooser

Aim at a reference within the game's activation reach and choose **Interact** from the CHIM
Master Menu. The chooser holds that specific reference and shows eligible plugin actions that
accept zero as their value and do not require an inventory item.

A selection rechecks the current load, game focus, reference, distance and registration before
dispatch. Escape or Cancel cancels a pending choice that has not been sent. If the
action was already sent, closing the window leaves that attempt with its handler. The attempt
stays open until the handler reports or 15 seconds of real time end, including while the game
is paused and including when the target becomes unusable first. Do not leave the window paused
after confirm. The registry has no cancel call. A load, the deadline, or the one accepted
report is what closes the attempt. The matching completion reaches the current window once.
An old load, page or request cannot open the result again.

## Narration

Narration is not in this plugin. `beginPlayerAction` does not speak, subtitle, or post a line.
A later narrator has to:

1. Wait for `playerCompletion()` whose `requestId` is the one `beginPlayerAction` returned.
2. Treat `succeeded` with `source=plugin_reported` as the handler's report of its own effect.
   The plugin did not check the game for that effect.
3. Keep `failed`, `skipped`, `unknown`, and every `native` result out of any sentence that says the
   effect happened.
4. Stay silent when the log says `plugin_action_dropped`. That attempt has no completion.
5. Speak at most once for that request id.

## Dialogue plugin actions

`RegisterDialogueAction` stores the same declaration as `RegisterAction` and marks it for dialogue.
`RegisterAction` from the same owner clears that mark, so the latest call is the one that stands.
Dialogue refuses an item requirement of required (`-5`). Each stored call takes the next revision
for this process. A later update gets a new revision even when the load epoch does not move.
The revision is not written to the save. A new load still drops the registry.

A normal direct player line (`standard` or `voice`) adds `plugin_actions` only while the current
health answer has `server.capabilities.dialogue_plugin_actions` as the JSON boolean `true` and that
answer is still the live generation. The array holds at most 16 rows, in id order:

`{id, description, targets, min, max, whole, rev}`

The field is left off when the list is empty, the load is not ready, the line is rechat, or the
generation changes before the POST (`plugin_actions_dropped reason=server_capability_changed`).
Book, scene and action requests do not send it. The player chooser does not list these rows, and
`beginPlayerAction` does not start them.

The server sends one `dialogue.action` whose `result.action` is `plugin_action` and whose
`result.plugin_action` is exactly `{id, rev, target_rid, value}`. `owner_rid`, `character_id`,
`chain_id`, `session_id` and `origin_request_id` stay on the existing message. The first sample,
`examples/plugin-dialogue/`, is `sample:heal`: a living actor, no item, and a wire value fixed at 0. The handler requests a fixed 10-point heal.
The native check still applies to any dialogue declaration, not only that sample.

Before the handler event, the game thread rechecks the speaking actor, the target reference, the
load, the connection, and the owner and revision stored for that id. One attempt is open at a time.
A player attempt and a dialogue attempt block each other. The owning form receives
`OnCHIMDialogueAction(requestId, step, actionId, actor, target, value)` and reports through the
existing `CompleteAction`. A second report is a replay. The player completion slot is not written.

A handler `succeeded` is posted as outcome `unknown` and reason `plugin_succeeded`. The plugin did
not observe the effect. `failed`, `skipped` and `unknown` are `plugin_failed`, `plugin_skipped` and
`plugin_unknown`. No report within 15 seconds is `expired` / `handler_timeout`. A handler that
cannot be reached is `failed` / `handler_unavailable`. A revision or owner that moved is `refused`
/ `registration_changed`. A line that moved on before the event is `cancelled` / `superseded`.
After the event is sent, a later cancel or a new line posts `cancelled` and does not undo the
handler's work. A disconnect or a load drops the attempt with no post.

`examples/plugin-dialogue/` is source only. The CHIM build does not compile it into the mod.

## Server compositions

A server that sends `interact_compositions` as the JSON boolean `true` can offer living-actor
compositions. The plugin fetches `GET /api/v1/interact/compositions` for that connection. It keeps
the rows whose target is `living`. The chooser reads the rows already stored when it opens and adds
a row for each living composition the aimed actor can accept. That read also asks for the list
again when this connection offers compositions and no list request for it is already outstanding,
so a recipe added after the last stored list can appear the next time the chooser opens. The read
does not start a run. An older server adds none, so the registered actions stay as they were.

A run answer of HTTP 409 is a catalog repair only when it was not withdrawn and its JSON object is
exactly `{"error":"stale_rev"}`, `{"error":"unknown_composition"}` or
`{"error":"target_kind_mismatch"}`. When the same load and connection still own that attempt, and
no effect has been admitted from it, the plugin drops the attempt and fetches the list again
through the same catalog token. That fetch does not review a receipt and does not report connection
status. Any other run answer that is not HTTP 200, including a different 409, still drops the
attempt and leaves the list as it was. The dropped attempt is not posted again.

`InteractCompositions::begin` captures one living actor handle and posts one run. The only effects
it will run are `heal`, `restore_stamina` and `restore_magicka`, values 1 through 100. It checks
the returned steps itself: at most five, in order, depending only on earlier steps. Those steps
must also be the same effects and amounts, in the same order, as the list row chosen for the run.
A different count, order, name or amount is dropped and is not scheduled. Each step is
one game-thread task. The actor value is read, `ModActorValue` on the damage modifier adds that literal amount, and
the value is read again. The actor is the handle captured at the start. A restore runs only when that
handle still resolves to the same form in the current load. Each step runs at most once. The server
expiry is read once at admission. A wall clock up to five minutes behind the server can still admit
that expiry. An expiry further ahead than five steps of 15 seconds plus those five minutes is not
admitted. The steady receipt deadline is the earlier of the server expiry and the validated step
count times 15 seconds. When the time the run request was queued is known, that product is measured
from then. A missing start is measured from the admission sample. The effect cutoff is that receipt
deadline minus one second, so the receipt can be sealed and posted while the expiry is still open.
That second is a bound. It does not make a post arrive while the connection is down. A step is not
given a new 15 seconds of its own. The receipt stays open only while both the wall-clock expiry and
the steady deadline are still open. Setting the wall clock back cannot move the steady deadline
later. Setting it forward ends the receipt early. Those stored instants are not moved later.
An admission that is already past the server expiry, or past that step budget, is dropped, and no
effect starts.
Steps that the cutoff skips or expires are sealed into the one receipt and posted while the expiry
is still open when the load still matches. The expiry is not moved later. A receipt answer that is
already past that expiry, and is not a recorded acceptance, is terminal and is not sent again.
A load change or new game drops the run.
On disconnect, the native peer holds the confirmed results for the original load. It closes any
remaining work and records an unstarted step as `unknown` with reason `interrupted`.

The plugin seals one `POST /api/v1/interact/receipt` body. It can resend that same body after a
transport failure or HTTP 502, 503, or 504 on a compatible connection in the original load before
expiry, and at most once more per connection. Those three proxy statuses are the ones ApiClient
treats as the API being down. A receipt answer with `connected` false, other than a withdrawal,
arms a health recheck on that same stop-aware wait. The waits are one second, then two, then four,
and only while that instant is still strictly before the receipt deadline. Three probes is the cap
for that sealed receipt, including after the connection generation changes. The handshake owns each
probe. A receipt probe from an older generation does not change the current handshake. A failed
receipt probe leaves the API marked down, so the next ordinary request that reaches the server
still asks for health. That failure may arm the next wait until the cap or the deadline. A refusal
while the handshake is still pending does not arm another wait. When that ordinary recovery probe
then fails and the handshake goes from pending to offline, the existing sealed-receipt wait is told
once, after the handshake lock is released. The same cap, open socket and original load still apply.
Requests that are not this receipt are left as they were. When a recovered generation is compatible, that
exact sealed body is posted again and the effects are not applied again. A withdrawn send that is
no longer current does not spend the live generation's retry and does not clear a newer send. A
withdrawn current send gives its attempt back. It is posted again when the connection generation
changed, or when its run gate changed and the stored gate is the live one. The same gate and
generation are not posted from that callback. HTTP 400
and 409 are final. A callback from an older send cannot clear a newer send or report that newer
send's refusal. A recorded or duplicate answer for the original load is still accepted. No
acknowledgement does not restore an effect again. One stop-aware deadline wait bounds the run
answer and the sealed receipt. When that deadline passes, the action slot is released and the
chooser is told once, including when no handshake returns.
An accepted or duplicate response can include narration for the
chooser. `observe()` keeps the step outcomes and receipt status. A plugin
completion is not turned into this receipt, and this receipt is not written into the plugin
completion. While the run is open, a player or dialogue plugin action is refused as busy, and a
plugin attempt that is already open refuses the composition. The plugin completion path itself is
unchanged.

## Free-text plans

A server with `capabilities.interact_plan` (JSON `true`) and `interact.config` `enabled` and `freetext`
adds a **Describe what you do** box to the chooser, above the listed actions. The plan is a third offer
source next to plugin actions and compositions; it uses the same run, binding, gate, deadline and receipt
machinery as a composition (`InteractCompositions`), with `composition_id` `chim:freetext`, revision 1.

**Config and power.** After each compatible health answer that offers `interact_plan`, and on every ready
load, the plugin reads `GET /api/v1/interact/config`. `enabled` adds the CHIM.esp power `CHIM_InteractPower`
to the player and `false` removes it; a compatible server without `interact_plan` also removes it. A pending
or offline connection leaves the power as it is. `freetext` shows the box; `max_range` is the scenery and
execution reach (0 is the activate reach).

**Targets.** Crosshair reference, else the first camera-ray hit on a loaded non-actor reference within
`max_range`, else the player (`target_kind` `self`, rid `00000014`). Plugin actions and compositions are
still offered only for a crosshair reference within activate reach.

**Request.** `POST /api/v1/interact/plan` runs outside the ordered request queue (the planner may take up to
60 s) with the intent (1-1000 bytes), the optional item `{base_rid, base_plugin, name, count, stack_count,
quest, fingerprint}` and magic `{rid, plugin, name, kind}`, the bounded snapshot, `effects_supported` (the
executors whose CHIM.esp records qualify in this load) and `extensions`: the player-only plugin actions that
accept this target and item choice, as `{id, description, targets, item, min, max, whole, rev}` (never for
the player as target, at most 16; descriptors chim would drop are not sent). The step budget is
measured from the admitted plan, not from the request. A refusal (409 codes, 503 `planner_unavailable`)
drops the run before any effect and the box keeps the draft with a message.

**Steps.** Each step carries the server's `min`, `max`, `whole`, `duration`, `direction` and `axis`; the
client keeps no bounds table. A readable step that breaks its bound, names an effect this build does not
run, targets the wrong kind or lacks its item or magic is recorded `refused` without running. Every other
step runs once through `InteractExecutors`, which resolves the captured handle and form id again and never
substitutes. Effects that show a moment later (timed spells, Papyrus helpers, doors) arm the one timer
thread's effect wait and are read when it wakes; they are never started twice.

| Family | Executed by | Evidence |
|---|---|---|
| heal, restore_* | `ModActorValue` (damage modifier) | `actor_value` (increase ≤ value + 0.05) |
| injure | damage modifier, stagger request, alarm | `actor_value` health down |
| 23 timed families (poison … turn_undead, reanimate) | CHIM.esp SPEL via the player's instant caster with a magnitude override; the ActiveEffect duration is then set to `duration` | `active_effect` {effect, duration}; reanimate `state` commanded |
| banish | its SPEL (duration 0, not overridden) | `state` deleted or disabled |
| kill, disable, unlock, open, close, stagger | native (`KillImpl`, `Disable`, `REFR_LOCK`, `SetOpenState`, graph event) | `state` |
| lock | native when lock data exists, else `CHIM_Interact.LockReference` | `state` locked |
| combat, destroy, resize | Papyrus `StartCombat`, `DamageObject`, `SetScale`; destroy on an object without destruction data is a native `Disable` of that reference (no debris) | `state` in_combat / destruction_stage (or disabled) / scale |
| activate | `ActivateRef` | `state` open, locked or disabled (no change allowed) |
| extinguish, neutralize_poison, release_paralysis, dispel | `Dispel` of CHIM family effects or the captured spell; extinguish also stops CHIM's burning shader on an object | `state` has_effect → false |
| disarm, unequip | `ActorEquipManager::UnequipObject` (disarm drops the weapon) | `state` equipped → false |
| give, store, consume, equip, drop, place | `RemoveItem` of the exact captured stack, `DrinkPotion`, `EquipObject` | `inventory` counts |
| magic | one carried scroll from the Magic picker, cast with the instant caster | `inventory` player down |
| pickup, consume_world | `CHIM_Interact.TakeReference` (steal alarm when off limits) | `inventory` player up / world down |
| push, directional_throw | Papyrus `PushActorAway` / `ApplyHavokImpulse` | `position` distance |
| move, rotate | checked `SetPosition`; Papyrus `SetAngle` | `position` distance / angle |
| *_visual, impact_burst | `ApplyEffectShader` with the family shader | `visual` |
| cast_selected_magic | the known spell, power, unlocked shout rank or scroll, cast once with the instant caster | `active_effect` (a new effect of that spell) |
| observe | nothing | `none` |
| `ns:action` (plugin action) | `PluginActions::beginPlanStep`: same owner, target, item and value checks as the chooser, the registration must still be at the step's `plugin_rev`, one `OnCHIMInteractAction` with the run's request id and step index, closed after 15 s (or the run cutoff) | none: `unknown/plugin_succeeded`, `failed/plugin_failed`, `skipped/plugin_skipped`, `unknown/plugin_unknown` (the handler's word), `expired/handler_timeout`, `failed`/`refused` `handler_unavailable`, `refused/registration_changed`; only `plugin_succeeded` satisfies a later `requires` |

A timed step whose duration could not be set is `unknown/duration_unset`, never a silent 30 s. A hostile
applied result on a living non-player actor raises Skyrim's assault alarm once per run; calm, haste,
fortify_*, ethereal and reanimate are not hostile. A plan with a second pickup/consume_world, a second
inventory transfer or a second cast_selected_magic has that later step refused `already_done`. Each recorded
step shows one notice, `CHIM: <action> <target>: <result>.`, with "(reported by plugin)" for a handler's word.

**Cancel.** Esc while the plan is calculating drops the run and stops the request; after a step started the
step in flight finishes and the rest are `unknown/interrupted`, then the receipt is posted once. A load, a
disconnect, a cell change and a newer run cancel the same way. Closing the view for a composition still
does not cancel it.

**Delivery.** The receipt answer's `delivery` is shown as a notification only. The narration arrives as a
`dialogue.result` of kind `interact_narration` with `chain_id` = run id; it is played as the narrator only
for a run this load receipted. The target's reaction arrives as a `companion_comment` with
`interact_run_id`; it is played once, only for that run's target. It is held until that narration's playback
has ended (spoken, skipped or failed), or plays at once when `after_message_id` is null; a held reaction is
dropped after 120 s idle or on a load, disconnect or cell change. When a living NPC target's reaction was
not queued while `npc_reaction` is on, a notice says the NPC is not active in CHIM.

## Not checked in game

A compile of this plugin does not show that the ready event, the handler event or the completion
occur in Skyrim. Those paths have not been run in the game. Neither have the Interact power, the
free-text executors, the cast-time duration override, the Papyrus helpers or the narration playback.
