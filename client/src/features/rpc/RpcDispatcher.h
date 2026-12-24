// Answers the game calls the server sends over the WebSocket ("rpc.request"). Each call names a
// method; the dispatcher checks it, runs the method's handler (on the game's main thread when the
// method reads the game) and sends "rpc.response" with the same id. Features register their methods
// while the plugin loads.

#pragma once

#include <nlohmann/json.hpp>

#include <atomic>
#include <deque>
#include <mutex>
#include <chrono>
#include <cstddef>
#include <functional>
#include <string>
#include <unordered_map>
#include <utility>

namespace chim {
    // What a method handler returns: a result, or an error code the server passes on to its caller.
    struct RpcOutcome {
        bool           ok = true;
        nlohmann::json result;
        std::string    errorCode;
        std::string    errorMessage;
        std::function<bool()> canSend; // Optional lock-free check immediately before the socket write.

        // A successful call with argResult as its result.
        static RpcOutcome success(nlohmann::json argResult) {
            RpcOutcome outcome;
            outcome.result = std::move(argResult);
            return outcome;
        }

        // A failed call; argCode is one of the documented codes, such as actor_not_found.
        static RpcOutcome failure(std::string argCode, std::string argMessage) {
            RpcOutcome outcome;
            outcome.ok = false;
            outcome.errorCode = std::move(argCode);
            outcome.errorMessage = std::move(argMessage);
            return outcome;
        }
    };

    // Single shared dispatcher. The method table is written only while the plugin loads, before the
    // socket starts, and only read afterwards, so it needs no lock.
    class RpcDispatcher {
    public:
        static constexpr auto REQUEST_TYPE = "rpc.request";
        static constexpr auto RESPONSE_TYPE = "rpc.response";
        // Game-thread calls queued or running at once; more are answered "busy" (bounded queue).
        static constexpr std::size_t MAX_IN_FLIGHT = 16;
        // Used when the request has no usable timeout_ms; the server always sends one.
        static constexpr int DEFAULT_TIMEOUT_MS = 3000;
        static constexpr int MAX_TIMEOUT_MS = 10000;

        // Socket handlers must not touch game objects. BoundGame uses the player update queue.
        // BoundTask uses the SKSE task queue and keeps the original connection and reply guard.
        enum class Thread { Socket, Game, BoundSocket, BoundGame, BoundTask };

        // Runs one call with its params object and returns the outcome.
        using Handler = std::function<RpcOutcome(const nlohmann::json& argParams)>;

        // Returns the shared dispatcher, with the built-in "ping" method registered. It lives for the
        // whole process, like the socket it answers through.
        static RpcDispatcher& get();

        // Registers argMethod. Call only while the plugin loads; a second registration of the same
        // name replaces the first and is logged.
        void add(const std::string& argMethod, Thread argThread, Handler argHandler);

        // Handles one rpc.request (socket thread): checks it, answers errors at once, and hands game
        // calls to the game thread. Never throws.
        void onRequest(const nlohmann::json& argMessage);
        // Publishes whether the player update hook installed. Called during data load.
        void setBoundGameAvailable(bool argAvailable);

        // A qualified update serves one queued call. A rejected update fails it without reading the game.
        void pollBoundGameCall(bool argCanRun);

    private:
        struct Method {
            Thread  thread = Thread::Socket;
            Handler handler;
        };

        RpcDispatcher();

        // Runs a game call on the main thread unless its time ran out, no game is loaded or another
        // load began since it arrived (argOriginEpoch), and sends its answer. A call with
        // argTaskSlot returns the in-flight slot it acquired in onRequest.
        void runGameCall(const std::string& argId, const std::string& argMethod, const Handler& argHandler, const nlohmann::json& argParams,
            std::chrono::steady_clock::time_point argDeadline, std::uint64_t argOriginEpoch, std::uint64_t argConnection, bool argTaskSlot);

        // True while a game is loaded and running: the player exists and no main or loading menu is
        // open. Call on the game's main thread.
        static bool isGameReady();

        // Runs argHandler, turning an exception into an internal_error outcome.
        static RpcOutcome invoke(const Handler& argHandler, const nlohmann::json& argParams);

        // Queues the rpc.response for argId on the server socket.
        static void respond(const std::string& argId, const std::string& argMethod, const RpcOutcome& argOutcome,
            std::uint64_t argConnectionEpoch = 0, std::chrono::steady_clock::time_point argDeadline = {});

        std::unordered_map<std::string, Method> methods;
        std::atomic<std::size_t>                inFlight = 0;
        static constexpr auto BOUND_GAME_UNAVAILABLE = "The player update service is unavailable.";
        std::mutex boundCallsMutex;
        bool boundGameAvailable = false; // Guarded by boundCallsMutex.
        std::deque<std::function<void(bool)>> boundCalls;
    };
}
