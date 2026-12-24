// Load doors: references that lead to another cell (house doors, trapdoors, cave mouths, city gates, interior exits).

#pragma once

#include <optional>

namespace chim {
    // Stateless; game thread only.
    class LoadDoors {
    public:
        // Where somebody standing in an interior comes out.
        struct Outside {
            RE::TESWorldSpace* world = nullptr;
            RE::NiPoint3 position;
        };

        // The other side of argDoor, or null when it is no load door or the other side is not in memory.
        static RE::NiPointer<RE::TESObjectREFR> linkedDoor(const RE::TESObjectREFR& argDoor);

        // The cell a reference is in, also while that cell is not loaded.
        static RE::TESObjectCELL* cellOf(const RE::TESObjectREFR& argReference);

        // The worldspace and position argActor is at, or comes out at through the fewest doors when it is indoors.
        // Falls back to the map marker of its location. Nothing when neither is known.
        static std::optional<Outside> outsideOf(RE::Actor& argActor);
    };
}
