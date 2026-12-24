// The bed named by the vanilla RentRoomScript on one innkeeper, and the owner that bed has now.
// A current innkeeper has rank 0 or more in Skyrim.esm JobInnkeeperFaction 0005091B.
// Skyrim.esm has 27 of those script rows and they name 17 beds. Nine rows are owned by an NPC base
// and 18 by a faction. Some innkeepers share a bed, so the owner is whatever that bed records and
// is never taken from the speaker. The donor's expiry writes the speaking innkeeper's actor base
// back onto the bed. An immediate rollback has to restore the owner captured here, with the same
// form id and the same NPC-base or faction type. This reader changes nothing: no owner, no
// Variable09, no gold and no script call. The rental coordinator handles epoch checks, exact
// actor and bed matching, and payment. Call this reader on the game thread.

#pragma once

#include <cstdint>
#include <optional>

namespace chim {
    // Reads one innkeeper's RentRoomScript bed. It keeps no state of its own.
    class RoomRentalBed {
    public:
        // The form type of the bed's current owner. NPC is an actor base. FACTION is a faction.
        enum class OwnerKind : std::uint8_t {
            NPC,
            FACTION,
        };

        // The furniture reference the script's Bed property resolved to.
        struct BoundBed {
            RE::ObjectRefHandle bed;
            RE::FormID bedId = 0;
        };

        // One bed that can be rented now. innkeeperBaseId is the speaking actor's base, for the
        // donor expiry. ownerKind and ownerId are the bed's current owner, for an immediate rollback.
        struct Eligibility {
            RE::ObjectRefHandle innkeeper;
            RE::FormID innkeeperId = 0;
            RE::FormID innkeeperBaseId = 0;
            BoundBed bed;
            OwnerKind ownerKind = OwnerKind::NPC;
            RE::FormID ownerId = 0;
        };

        // Game thread. The attached bed while argInnkeeper is the live exact innkeeper, Variable09
        // is 0, and the bed's owner is a resolvable NPC base or faction that is not the player.
        // Nothing when any of those is missing.
        static std::optional<Eligibility> read(RE::Actor& argInnkeeper);

        // Game thread. The same attached bed as read(), for a check after the rental has been granted.
        // The original owner and Variable09 are not required, because the grant has already changed both.
        static std::optional<BoundBed> resolveBoundBed(RE::Actor& argInnkeeper);
    };
}
