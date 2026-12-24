// Reads a bounded sample of loose world references from one loaded NPC's cell.
#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct NearbyLooseItem {
        std::uint32_t refId;
        std::uint32_t baseId;
        std::string name;
        std::string type;
        float distance;
        // The player would commit theft by taking it, as the game's own Steal prompt decides.
        bool stealing = false;
        // It is the player's crosshair target at the time of the scan.
        bool lookingAt = false;
    };

    struct NearbyLooseItemsReading {
        std::uint32_t cellId;
        bool partial = false;
        // Every reference of the cell the walk looked at.
        std::size_t visited = 0;
        // Loose, loaded references within range that the sight checks could consider.
        std::size_t candidates = 0;
        std::size_t sightChecks = 0;
        // Wall time of the whole read, in microseconds.
        std::int64_t elapsedMicros = 0;
        // The player's last dropped object was added without a sight check.
        bool droppedIncluded = false;
        std::vector<NearbyLooseItem> items;
    };

    class NearbyLooseItems {
    public:
        // Returns only plain data. Call with the current listener on the Skyrim main thread.
        static std::optional<NearbyLooseItemsReading> read(RE::Actor* listener, std::uint32_t expectedRef);

        // Any thread. Remembers the reference the player just dropped into the world (its native handle).
        static void noteDropped(std::uint32_t argHandle);

    private:
        // The native handle of the player's most recent drop, or 0.
        static inline std::atomic<std::uint32_t> lastDropped{0};
    };
}
