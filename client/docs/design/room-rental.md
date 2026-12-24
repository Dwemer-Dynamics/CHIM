# Confirmed room rental

The innkeeper answering a direct player line can offer a room. The server proposes a fixed
fee from Action Catalog. The client asks the player to confirm that fee after the innkeeper's
reply is accepted for playback.

## What identifies a room

The client reads the Bed property from the live innkeeper's bound vanilla RentRoomScript.
A rental offer captures the innkeeper and the placed bed, each as an exact reference. It
also captures the bed's current actor-base or faction owner. Some stock innkeepers share
one bed. The current bed owner and the pending operation gate prevent a second rental
from using the same bed while it belongs to the player. A completed rental leaves other
inns available.

A confirmed request remains bound to the originating request, speaker, save session and
connection. Playback acceptance opens the confirmation path. The action receipt reports
the terminal native outcome.

A Director scene can capture the same innkeeper and bed while building its roster.
That capture does not replace the direct-line offer. The scene asks the player only
after the innkeeper's scene line has been spoken and the fetched `room_offer` matches
the plan fee, the actor and the scene chain. Confirmation, cancellation, the bed grant
and the receipt are the same path a direct line uses. One room request is confirmed at
a time.

## Grant, payment and rollback

1. Check the current innkeeper, exact bed, owner, rental state and Gold001 stacks.
2. Arm the stock 24-hour expiry and grant ownership to the player, then verify the exact bed
   and rental state.
3. Attempt one Gold001 transfer and verify the corresponding player decrease and innkeeper
   increase. Both a verified grant and exact payment are required for success.

If nothing moved and the same operation still controls the bed, undo the grant and restore its
captured owner type and ID. If payment was partial or its result cannot be verified, retain
the granted room and stop retries. Opening a stock dialogue during the grant withdraws authority
to charge or restore the bed because another innkeeper may have rented the same reference.
Before each ownership, flag or timer write, the Papyrus helper checks its token against the
current save and operation. A helper that misses its proof deadline leaves an unknown result.

A completed rental uses the same expiry and death cleanup as the donor. The Papyrus target needs
the game's `RentRoomScript.psc` on `CHIM_PAPYRUS_IMPORT_DIRS`. Compiler and fixture
checks establish interfaces and control flow. They leave timer delivery, save persistence and
actual engine transfer behavior unverified in game.
