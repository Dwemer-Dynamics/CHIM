// Reads a live guard's jurisdiction and player bounty on Skyrim's main thread.
#pragma once

#include <cstdint>
#include <optional>

namespace chim {
    struct GuardBountyReading {
        RE::FormID factionId = 0;
        std::optional<std::int32_t> total;
    };

    // Violent gold, non-violent gold, and their signed sum. Each value fits in int32.
    struct CrimeGoldPools {
        std::int32_t violent = 0;
        std::int32_t nonViolent = 0;
        std::int32_t total = 0;
    };

    class GuardBounty {
    public:
        // The caller must verify the input's session and pass the originally selected actor.
        // An empty result means guard eligibility could not be established. An eligible guard can
        // have an unknown bounty, including when the game reports no crime faction.
        static std::optional<GuardBountyReading> read(RE::Actor* selectedListener, RE::FormID listenerId);

        // Main thread. Nothing when the player or faction cannot be read, either pool is negative,
        // or the signed sum of the two pools is not the faction total. Does not change crime gold.
        static std::optional<CrimeGoldPools> pools(const RE::TESFaction* faction);
    };
}
