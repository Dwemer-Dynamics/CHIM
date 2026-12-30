// Shared reads and conditional writes for the eight NPC switches in chat and the wheel.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <functional>
#include <string>

namespace chim {
    class NpcSettings {
    public:
        // The caller resolves the actor and checks its session. An empty key reads all switches.
        // Reply on the game thread with the confirmed snapshot, or null on failure.
        static void request(const LoadSession& argSession, std::int64_t argCharacter, const std::string& key,
            const nlohmann::json& argCommand, const std::function<void(const nlohmann::json&)>& reply);
    };
}
