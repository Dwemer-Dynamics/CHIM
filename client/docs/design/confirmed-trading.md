# Confirmed purchases and gold requests

The player asks the NPC answering a typed or spoken line to sell them something. The NPC
answers in its own words and may offer one unit of one item it carries for a price. The game
then shows a Yes/Cancel box, and only Yes moves the item and the gold. The player selling to an
NPC is not supported yet.

Code: `src/features/trading/ConfirmedTrading` (offer, binding, box, lifecycle) and
`src/features/trading/TradeTransfer` (the only code that reads stack shapes or moves items).
Server side: chim `managers/ActionsManager/README.md`, section "Confirmed trading".

## When trading is offered

At `kDataLoaded`, `ConfirmedTrading::install()` requires Skyrim SE 1.6.1170 (where the box
answers and the transfer were qualified) or SE 1.5.97, the game's `MessageBoxData` factory and the gold form
(`0xF`, a misc item). `enable()` follows once the player update hook is installed; every game
step runs on that update.

A typed (`standard`) or spoken (`voice`) line carries `"confirmed_trading": 1` only when trading
is enabled and not stopped, the session is current, the NPC is a managed agent of this session
with a character ID, both actors are alive and out of combat, and the NPC is loaded and within
`DialogueRequests::MAX_LISTENER_DISTANCE`. When that line also carries `"dialogue_actions": 1`,
it carries `"confirmed_trading_two_step": 1` beside it. No inventory is read for the offer; the
line already carries `listener_inventory`. Every new line (including a private narrator or object
line, typed, spoken or manual commentary, even when it is then refused), Cancel reply (also while
the narrator is the target), accepted push-to-talk press (also when no listener is found or the
narrator refuses the take), Soulgaze or scene line, load and disconnect drops the open offer and
withdraws a purchase that is waiting for an answer, including a two-step sale still waiting on its
reply. A line that could not be queued withdraws its own offer.

## The reply

The first line of the NPC's reply may carry:

```json
"trade_offer": {"chain_id": "...", "owner_rid": "...", "character_id": 42, "item_name": "Red Apple", "count": 1, "price": 3}
```

It is taken at most once, on the API worker, only when it names the offered line, NPC, character
and session, is segment 0, arrives within two minutes of the line, has `count` 1, an integer
`price` from 1 to 100000 and an `item_name` of 1 to 160 bytes. Rechat follow-up lines, player
lines, companion comments and journal replies never carry it. The offer is handed to the game
thread only once `SpeakerManager` accepted the line for playback.

## Take Gold From Player

A compatible server advertises JSON boolean `server.capabilities.take_gold_from_player`.
A direct player line can carry integer `"take_gold_from_player": 1` when the client creates
a current confirmation offer. The server action is disabled by default. When enabled, it
can request one bounded whole amount for the NPC answering the line.

```json
"gold_request": {"chain_id": "...", "owner_rid": "...", "character_id": 42, "amount": 25}
```

The first NPC reply segment carries the request in single-step mode. In two-step mode,
`dialogue.action` carries `result.action = "take_gold_from_player"` and the same bound
`gold_request`. Confirmation waits for the corresponding reply to be accepted for playback.
The proposal uses the same cancellation, load, expiry and one-answer checks as purchases.

**Give Gold** displays the recipient and exact amount captured for the proposal. The client
checks both Gold001 stacks before enabling the transfer, again when the player accepts, and
after a single engine transfer call. Success requires the exact player decrease and NPC
increase. Partial or unverifiable movement blocks further confirmed transfers. A declined,
expired or superseded proposal moves nothing. This operation has no item leg.

Unlike a purchase, a gold request accepts player gold that carries tagged units: gold picked up from the world keeps one unowned
extra-data list per pickup that holds only the reference handle (type `0x1C`), optionally with a count. Those lists are accepted while
the unlisted plain units cover the amount and the entry has no owner and no quest, worn or enchanted flag. The transfer passes no list,
and it counts as done only when every list, flag and owner is unchanged afterwards. Any other list shape is still refused with "This
payment can't be made safely right now." A purchase still requires gold with no list at all.


## Two-step sale

A server that was told `"confirmed_trading_two_step": 1` may leave the sale off the spoken lines
and send the same `trade_offer` on `dialogue.action` (see [Dialogue actions](dialogue-actions.md)).
The message still has to name the original request, chain, actor and character: `origin_request_id`,
`chain_id`, `session_id`, and `result.owner_rid` / `result.character_id` matching the offer. There
is no segment on that message, and the plugin does not invent a speech line for it. The count,
name and price checks are the same ones a reply offer uses. The offer is still taken at most once;
a reply that also carries `trade_offer` does not take it again.

The action can be fetched before that reply has been accepted. The ordered request queue may still
be working through the reply, and earlier lines may still be playing. The plugin keeps the two
facts apart: the sale, once it matches, and whether the NPC's first segment (not a Rechat
follow-up, and for a grouped reply only a group that includes the NPC's own words) was accepted
by `SpeakerManager`. The purchase is queued only when both name that same request, actor and
session and the cancellation fence has not moved. A pending offer cannot be queued after its
two-minute deadline. A cancel, new line, disconnect or load clears it. A server version that
ignores the new flag can still deliver a sale in whichever format it already supports.

## On the player update

1. The item is looked up once by its exact name in one read of the NPC's inventory (more than
   `ActorInventory::DEFAULT_LIMIT` stacks refuses). No match, more than one item of that name,
   a renamed, unplayable or leveled-list entry refuses. A refused item is never replaced by
   another one.
2. Four stacks are read by value: the item and the gold (form `0xF`, never
   `Actor::GetGoldAmount`, which crashes on 1.6.1170) of the player and the NPC. Each stack keeps
   its total, flags, entry owner and every extra-data list (count, owner, sorted types and the
   leveled-item entry), with bounded list and type counts.
3. The purchase may start only when the player has enough plain gold, the NPC's item and the
   player's gold have an unowned entry with no extra-data list and no quest, worn or enchanted
   flag, the player's item stack has none either, and the NPC's gold is plain or the one
   receive-only shape qualified on a real merchant (one unowned list with only a count and a
   present leveled-item entry). Totals are checked in 64 bits. Natural NPC stock usually carries
   a leveled-item tag and is refused with "Hulda's Red Apple can't be sold this way yet."; a
   player stack that does not qualify gets "Your existing Red Apple stack cannot accept this
   purchase. Nothing changed."
4. The box waits while the chat is open (the chat gets one line, "Hulda offers 1 Red Apple for
   3 gold. Close the chat to answer."), while the Utilities view is open, while the game is
   paused and while a message box, dialogue, barter, container, gift, console or loading menu
   is open, within the two minutes.
5. The box reads: "Hulda offers to sell you 1 Red Apple for 3 gold. You have 140 gold. Buy 1
   Red Apple from Hulda for 3 gold?" with the buttons Yes and Cancel, in that order. The stacks
   are read again just before it is shown and kept as the state the player saw. The player has
   60 seconds to answer.

## The answer

The box callback only queues the button index with the box's token and load. On the next
update the purchase is taken out before anything else, so a repeated or late answer finds
nothing. Any answer other than Yes (index 0) declines: "You declined. Nothing changed." No NPC
reply or server request follows any answer.

Yes is refused with a notice when the purchase was withdrawn or expired, trading is stopped,
either actor can no longer trade, or the four stacks differ in any way from what the box
described ("Things changed; nothing was bought."). Then `TradeTransfer::buy()`:

1. moves one item from the NPC to the player with the game's own transfer
   (`RemoveItem(..., kStoreInContainer, nullptr, player)`) and requires exactly one plain unit
   moved and both gold stacks unchanged;
2. moves the price from the player's gold to the NPC the same way, and reads what was paid from
   the player's actual decrease.

Before and after each call the player, the NPC, the item, the gold, their loaded state, range,
combat and the session are resolved again; nothing is trusted if they changed. Only a balanced
result with the full price paid completes: "Bought 1 Red Apple from Hulda for 3 gold." When no
gold moved at all, the item goes back once by the mirror call and must restore all four stacks
exactly; that undo stops trading with "The sale could not be finished and was undone. Trading is
stopped until you restart the game." A partial payment, a failed undo and any other result that
cannot be proven also stop trading for the rest of the game session, with "Trading stopped: the
last sale could not be verified. Check your inventory." Nothing is retried, no gold is moved
back or created, and a later load does not clear the stop. A cancellation that arrives once the
first item moved does not interrupt the purchase; it only refuses one that has not started.

## Keyboard and limits

Yes has the focus first. Arrows move between the buttons and Enter or Activate presses one.
Escape only moves the focus to Cancel; it does not close the box, so Escape then Enter cancels.
A box already on screen cannot be closed by CHIM: when its purchase is withdrawn or expires,
Yes gets "That offer was withdrawn. Nothing changed." (or the expiry notice) and nothing moves.
Every outcome is shown on the HUD and as a chat line.

Not verified in game: the product path as a whole, a gamepad, and whether the NPC's memory
learns about the purchase (no follow-up request is sent). The transfer and the box answers were
checked by a native probe on 1.6.1170 with prepared plain stock.
