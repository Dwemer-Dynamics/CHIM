// Adds an NPC's point-of-view scan (PerceptionScan) to a request that asks the server for that NPC's reply, so the
// reply knows what the NPC can see (chim NpcPerception). Scans happen only then: a player line or other
// dialogue.request to the NPC, a Rechat follow-up it answers, and its companion, bored or event comment. Only while
// the server advertises npc_perception and [Perception] Enabled is on. A scan of the same NPC taken a moment ago
// (REUSE_SECONDS, same cell, moved less than REUSE_DISTANCE) is reused instead of scanning again.
#pragma once

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <unordered_map>

namespace chim {
    class NpcPerception {
    public:
        static constexpr auto  REUSE_SECONDS = std::chrono::seconds(5);
        static constexpr float REUSE_DISTANCE = 64.0f;

        static NpcPerception& get();

        // Game thread, while building a request for argNpc's reply: the npc_perception value to add, or nothing when
        // the feature is off, the server does not read it, or the NPC cannot be scanned.
        std::optional<nlohmann::json> forReply(RE::Actor* argNpc);

    private:
        NpcPerception() = default;

        struct Recent {
            std::uint32_t cellId = 0;
            RE::NiPoint3  position;
            std::chrono::steady_clock::time_point at;
            nlohmann::json scan;
        };

        std::mutex                                mutex;
        std::unordered_map<std::uint32_t, Recent> recent;
    };
}
