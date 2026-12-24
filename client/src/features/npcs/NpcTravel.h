// Moves the player to an NPC (Visit), an NPC to the player (Teleport), and an NPC back to where it
// stood before its last Teleport (Return), for the Settings NPC editor. The place to return to is kept
// per save in the SKSE co-save, so loading another save never sends an NPC to a spot of another game.

#pragma once

#include <cstddef>
#include <cstdint>
#include <unordered_map>

namespace chim {
    // Game thread only: every method moves or reads game references, and the return spots are only
    // touched from the game thread and the co-save callbacks, which also run there.
    class NpcTravel {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'NTRV';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // Most NPCs with a return spot kept at a time; a Teleport beyond this is refused.
        static constexpr std::size_t MAX_SPOTS = 128;

        // How a move ended.
        enum class Outcome { DONE, BLOCKED, NO_RETURN, FULL };

        // Moves the player to argNpc. Refused while the NPC is disabled or not in a cell.
        static Outcome visit(RE::Actor& argNpc);

        // True when visit() would move the player now, so the window is closed only for a real move.
        static bool canVisit(const RE::Actor& argNpc);

        // Keeps argNpc's place to return to, unless one is kept already, and moves it to the player.
        static Outcome teleport(RE::Actor& argNpc);

        // Moves argNpc back to the place kept by its first Teleport and forgets that place.
        static Outcome returnBack(RE::Actor& argNpc);

        // True when a place to return to is kept for argNpcId.
        static bool hasReturn(RE::FormID argNpcId);

        // Co-save: writes every kept place.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: reads the places of the save being loaded, resolving FormIDs against its load order.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Forgets every kept place: another game is about to load or start.
        static void reset();

    private:
        // One kept place: the cell and worldspace (0 for an interior), the position and the angle.
        struct Spot {
            RE::FormID cellId = 0;
            RE::FormID worldspaceId = 0;
            float      position[3] = {};
            float      angle[3] = {};
        };

        // One co-save entry: the NPC and its place.
        struct SavedSpot {
            RE::FormID npcId = 0;
            Spot       spot;
        };

        // True while argReference can be moved or moved to: placed in a cell, enabled and not deleted.
        static bool isPlaced(const RE::TESObjectREFR& argReference);

        static inline std::unordered_map<RE::FormID, Spot> spots;
    };
}
