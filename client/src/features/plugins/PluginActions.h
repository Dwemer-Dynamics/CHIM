// Plugin actions that run in game (docs/plugins/game-api.md, "Actions run in game"). The server sends RPC
// plugin.action after its handler ran. With confirmation "ask" the player sees Allow and
// Cancel first; Cancel ends the request as skipped. Then chim.dll calls the global <script>.OnChimAction(requestId, action, actor, target,
// value, argsJson) the manifest names, or, while an SKSE plugin of that CHIM plugin listens through ChimApiV1, hands the
// action to that listener instead. The target is the server's, or else the loaded actor near the player that args_json
// names as "target" (PluginApi::nearbyActorNamed), or None. The script or plugin answers with CompleteRequest within
// timeout_seconds of real time, or the request expires. Either way the result goes to the server once:
// POST /api/v1/plugins/action-result {playthrough_id, session_id, request_id, status, detail}, where the
// plugin.action.completed hook runs.

#pragma once

#include "core/LoadEpoch.h"
#include "features/plugins/PluginRpc.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    struct RpcOutcome;

    // The open plugin action requests of chim.dll. Public methods are safe from any thread unless noted.
    class PluginActions {
    public:
        static constexpr auto RESULT_PATH = "/api/v1/plugins/action-result";
        static constexpr auto HANDLER_FUNCTION = "OnChimAction";
        // The "confirmation" value that asks the player first; the other is "none".
        static constexpr auto CONFIRMATION_ASK = "ask";
        // The server sends timeout_seconds (15 today); values outside this range are refused.
        static constexpr int MIN_TIMEOUT_SECONDS = 1;
        static constexpr int MAX_TIMEOUT_SECONDS = 300;
        static constexpr std::size_t MAX_OPEN = 32;
        static constexpr std::size_t MAX_DETAIL_BYTES = 200;
        static constexpr std::size_t MAX_ARGS_JSON_BYTES = 4096;
        static constexpr std::size_t MAX_REQUEST_ID_BYTES = 64;
        // Without a target from the server, the actor args_json names as "target" is looked for this far from the player.
        static constexpr float NAMED_TARGET_RADIUS = 4096.0f;

        // Returns the shared instance. It lives for the whole process; its timer starts on first use.
        static PluginActions& get();

        // Game thread, from RPC plugin.action: checks argParams, opens the request and asks the player or calls the
        // script. A refusal of the call is an RPC error; anything that goes wrong later is the request's result.
        RpcOutcome dispatch(const nlohmann::json& argParams, const PluginRpc::Push& argPush);

        // CHIM_API.CompleteRequest: reports the open request argRequestId once. False for an unknown, finished,
        // unconfirmed or expired request, or a bad status.
        bool complete(const std::string& argRequestId, const std::string& argStatus, const std::string& argDetail);

        // Any thread, when a load begins: open requests of the old load are reported as expired.
        void onGameEnding();

    private:
        // One request waiting for the player's answer or for CompleteRequest.
        struct Request {
            std::string                           requestId;
            std::string                           plugin;
            std::string                           action;
            std::string                           script;
            std::uint32_t                         actorId = 0;
            std::uint32_t                         targetId = 0;
            float                                 value = 0.0f;
            std::string                           argsJson;
            LoadSession                           session;
            std::chrono::seconds                  timeout{0};
            // True while the Allow and Cancel question is open; the script has not been called yet.
            bool                                  confirming = false;
            std::chrono::steady_clock::time_point deadline;
        };

        PluginActions() = default;

        // Game thread: calls the script of argRequestId once it is allowed, or reports why it could not.
        void runScript(const std::string& argRequestId);

        // Game thread: the player answered the question of argRequestId (1 allowed, 0 cancelled, -1 no answer).
        void onAnswer(const std::string& argRequestId, int argAnswer);

        // Removes and returns the open request argRequestId, or nothing. Locks mutex itself.
        std::optional<Request> take(const std::string& argRequestId);

        // Timer thread: reports each request whose deadline passed as expired.
        void runTimer(std::stop_token argStop);

        // Posts one result. Any thread.
        static void postResult(const Request& argRequest, const std::string& argStatus, const std::string& argDetail);

        std::mutex                  mutex;
        std::condition_variable_any wakeUp;
        std::vector<Request>        open;
        std::jthread                timer;
    };
}
