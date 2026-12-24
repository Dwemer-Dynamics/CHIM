// Selects the closest free sleep-capable bed near the player and proves that one NPC is fully asleep
// in that exact bed. It only reads the game: it does not fill an alias, start a package or send anything.
// The caller validates the slot, order, package and load before calling. Game thread only.

#pragma once

#include <cstdint>
#include <optional>
#include <span>

namespace chim {
    // The one bed a sleep order may bind. handle is the engine reference handle and formId is that
    // reference's form id, both taken together so a later proof can require the same object.
    struct SelectedBed {
        RE::ObjectRefHandle handle;
        RE::FormID formId = 0;
    };

    // The closest bed found by one search. bed is empty when none qualified. partial is true when the
    // visit stopped early, so bed is only the closest bed among the references that were reached.
    struct BedSelection {
        std::optional<SelectedBed> bed;
        bool partial = false;
    };

    // Bed selection and exact sleep proof for an explicit sleep order. Stateless.
    class SleepOrder {
    public:
        // Game thread. The closest enabled, loaded, sleep-capable bed within 1500 units of argPlayer that
        // argNpc may use. A bed is kept only when it shares the player's world or cell, is within 256 units
        // of the player's height, is not already in a quest alias, and is not occupied or reserved by anyone
        // else. The result binds that bed's handle and form id. Nothing is changed.
        static BedSelection select(RE::PlayerCharacter& argPlayer, RE::Actor& argNpc, std::span<const RE::FormID> argSkip);

        // Game thread. Returns the exact qualifying bed the NPC is fully asleep in, if it can be observed.
        static std::optional<SelectedBed> occupiedBed(RE::Actor& argNpc);

        // Game thread. True only when argNpc is fully asleep and argBed is the bed they occupy. Fully
        // asleep is the completed sleep posture. An empty handle or a zero form id means no bed was
        // selected, and that is not proof. The selected handle must resolve to the occupied furniture.
        static bool asleepInSelected(RE::Actor& argNpc, const SelectedBed& argBed);
    };
}
