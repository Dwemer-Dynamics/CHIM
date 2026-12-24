// Game method "actor.inventory.get": finds the actor the server names and returns its inventory.
// The reading itself is ActorInventory's; this file only turns the call into it and back into JSON.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

namespace chim {
    // Registers and answers actor.inventory.get.
    class InventoryRpc {
    public:
        static constexpr auto METHOD = "actor.inventory.get";

        // Registers the method with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. params is {"plugin", "refid"} (refid local to the plugin, as the server stores
        // actors) or {"rid"} for a runtime FF reference. Answers bad_params or actor_not_found, or
        // the actor with its items, gold and truncated.
        static RpcOutcome getInventory(const nlohmann::json& argParams);

        // Read only the loaded player whose playthrough and session match the call.
        static RpcOutcome getPlayerSummary(const nlohmann::json& argParams);
    };
}
