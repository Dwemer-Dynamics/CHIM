# Confirmed carriage travel

On a direct player turn, the client can offer the destinations it resolves from the live `CarriageSystemScript` on `Skyrim.esm` quest `00017F01`. The stock quest identifies the placed markers. The Action Catalog supplies the editable driver roster and fare. The fare defaults to 20 gold.

Both dialogue decision modes send one `dialogue.action` with `result.action = "hire_carriage"`. Its `carriage_offer` contains the chain, driver reference, character, fare and canonical destination. `closing_message_id` identifies the driver's closing line. The game binds confirmation to the offered driver and marker from the same turn.

## Travel and payment

1. After confirmation, check the current save and connection, driver, marker, player eligibility, gold and stock carriage state.
2. Give the Papyrus helper one authorization for `Game.FastTravel` to that exact marker. The helper reports that it called the engine.
3. Wait for the fast-travel-end event and for the loading menu to close. On the player update, check that the player moved from outside the destination radius to the expected worldspace and marker area. Compare the reported travel time with the elapsed game time.
4. Attempt a single exact Gold001 transfer to the original driver. A successful receipt requires both arrival and payment evidence.

Cancellation and a save or connection change prevent later charging. A trip that was already issued may still arrive. An unproved trip or an unreadable driver inventory leaves the fare untaken. The stock travel path continues to own its ordinary loading and autosave behavior.

Compiler, fixture and source review cover the interfaces and control flow. Delivery of the actual travel event, timing of the travel autosave and an unloaded driver's inventory behavior remain unverified in game.
