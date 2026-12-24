// Game method "bgl.position.get": reads the raw positions of the Background Life NPCs the server
// names. The server's bgl-track worker calls it for NPCs whose newest position is too old. The
// reading itself is ActorPosition's; this file only turns the call into it and back into JSON.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

namespace chim {
    // Registers and answers bgl.position.get.
    class BglPositionRpc {
    public:
        static constexpr auto METHOD = "bgl.position.get";
        // Actors per call; the server asks for at most 20.
        static constexpr std::size_t MAX_ACTORS = 20;

        // Registers the method with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. params is {"actors": [{"plugin", "refid"} or {"rid"}, ...]}. Answers
        // bad_params, or {"samples": [...], "missing": [index, ...]} where missing lists the actors
        // that were not found in this game.
        static RpcOutcome getPositions(const nlohmann::json& argParams);
    };
}
