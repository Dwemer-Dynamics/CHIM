// Game method "game.state": tells the server whether the game is running or paused, so background
// work that needs the game (Background Life runs, inventory and merchant reads, transfers) can wait
// instead of failing. It runs on the game thread on purpose: while the game is paused by the system
// (the window lost focus) game-thread calls are not run at all, so the call times out, which the
// server also reads as paused.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

namespace chim {
    // Registers and answers game.state.
    class GameStateRpc {
    public:
        static constexpr auto METHOD = "game.state";

        // Registers the method with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. Answers {"paused": bool, "menus": n}: paused is true while a menu that pauses
        // the game is open (the journal, the inventory, a dialogue with a pausing menu, the console).
        static RpcOutcome getState(const nlohmann::json& argParams);
    };
}
