// Reads the gear that can be seen on an actor, the player included: the worn armor of the vanilla clothing slots
// and the weapon, shield or torch in each hand, as plain values that can leave the game thread. It reports equipped
// state only; it never says what is covered, and a missing item never means the actor lacks it.

#pragma once

#include <cstddef>
#include <string>
#include <vector>

namespace chim {
    // One visible item. slot is head, body, hands, feet, shield, circlet, amulet, ring, right_hand or left_hand.
    struct VisibleItem {
        std::string name;
        const char* slot = "";
    };

    // Reads visible gear.
    class VisibleGear {
    public:
        static constexpr std::size_t MAX_ITEMS = 8;
        static constexpr std::size_t MAX_NAME_BYTES = 80;

        // At most MAX_ITEMS items, hands first, then body outward; each base form once. Empty off the engine's
        // main thread or when the actor is not loaded. Spells in a hand are not gear and are left out.
        static std::vector<VisibleItem> read(RE::Actor* argActor);
    };
}
