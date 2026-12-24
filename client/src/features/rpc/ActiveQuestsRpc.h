// Game method "quests.active.get": the displayed objectives of the quests the player tracks in the
// Skyrim journal, read on demand for the exact playthrough and load session the call names. This file
// only checks the call, binds it to the load, names each quest by its plugin and plugin-local FormID
// and turns the QuestJournal reading into JSON; it never writes to the game and keeps nothing.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <cstddef>

namespace chim {
    // Registers and answers the active quests method.
    class ActiveQuestsRpc {
    public:
        static constexpr auto METHOD = "quests.active.get";
        // Bytes of a plugin file name in the answer.
        static constexpr std::size_t MAX_PLUGIN_BYTES = 256;

        // Registers the method with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. params is exactly {playthrough_id, session_id, request_id}, all lowercase UUIDs.
        // Answers them with complete and quests [{plugin, form_id, name, objectives}], or an error.
        static RpcOutcome getActiveQuests(const nlohmann::json& argParams);
    };
}
