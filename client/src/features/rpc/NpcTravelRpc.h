// Game method "npc.travel": Visit, Teleport or Return for one NPC, asked by the server's NPC editor.
// The moves themselves are NpcTravel's, the same ones the in-game Settings window uses.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

namespace chim {
    // Registers and answers npc.travel.
    class NpcTravelRpc {
    public:
        static constexpr auto METHOD = "npc.travel";

        // Registers the method with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. params is exactly {"playthrough_id", "session_id", "request_id", "plugin", "refid",
        // "action"}, with action "visit", "teleport" or "return". Answers bad_params, not_in_game,
        // session_mismatch or actor_not_found, or those six fields echoed with "outcome" ("done", "blocked",
        // "no_return" or "full") and "can_return".
        static RpcOutcome travel(const nlohmann::json& argParams);
    };
}
