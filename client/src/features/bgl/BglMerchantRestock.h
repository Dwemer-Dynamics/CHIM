// Restocks merchant containers for Background Life trades. Skyrim refills a merchant's container (its
// goods and its gold) every iDaysToRespawnVendor game days, but only when the container's cell loads, so
// a merchant the player never visits keeps what the last Background Life deal left, for weeks. Before
// the server reads a merchant, restockIfDue() resets the container the way the game would, once that
// many game days have passed since it was last refilled or last seen loaded. The time of each refill is
// kept per save in the SKSE co-save, so loading another save never carries another game's refills.

#pragma once

#include <cstddef>
#include <cstdint>
#include <unordered_map>

namespace chim {
    // Game thread only: the containers are game references, and the refill times are touched only from
    // the game thread and the co-save callbacks, which also run there.
    class BglMerchantRestock {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'BGLM';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // Most containers whose refill time is kept; the oldest is forgotten past this.
        static constexpr std::size_t MAX_CONTAINERS = 512;
        // Game days between refills when the game setting cannot be read, as vanilla iDaysToRespawnVendor.
        static constexpr float FALLBACK_DAYS = 2.0f;

        // What restockIfDue() did, for the log and the bgl.merchant.get answer.
        enum class Outcome { RESTOCKED, NOT_DUE, LOADED, MENU_OPEN, NO_RESPAWN };

        // Resets argContainer's inventory when the game refills it (Respawn flag), its refill is due and
        // nobody can see it: its cell is not loaded and no inventory menu is open. A loaded cell counts as a
        // refill by the game itself, and the first read only starts the count.
        static Outcome restockIfDue(RE::TESObjectREFR& argContainer);

        // The name of an outcome as the answer and the log write it.
        static const char* name(Outcome argOutcome);

        // Co-save: writes the refill time of every kept container.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: reads the refill times of the save being loaded, resolving FormIDs against its load order.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Forgets every refill time: another game is about to load or start.
        static void reset();

    private:
        // One co-save entry: the container and the game day of its last refill.
        struct SavedRefill {
            RE::FormID containerId = 0;
            float      day = 0.0f;
        };

        // Game day (Calendar::GetDaysPassed) of each container's last refill, by container FormID.
        static inline std::unordered_map<RE::FormID, float> refills;
    };
}
