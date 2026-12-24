// The game side of NPC scripts: generic Papyrus calls, console lines, live signature lookups, in-game condition
// watches and checks of spawned references, for the server's script interpreter
// (server/managers/NpcPlanManager/NpcScriptInterpreter.php).
// script.call.apply checks a static or method call against the function's signature in the Papyrus virtual machine,
// turns the JSON arguments into typed Papyrus values (Int, Float, Bool, String, forms and arrays of them), and
// dispatches it. The return value is read on the virtual machine's thread when the call returns, latent calls
// included, and handed to the game thread; the server polls script.call.status for it. script.watch.start evaluates a
// condition (Papyrus calls compared with values, joined by all/any/not) every poll interval until it holds or times
// out, so the server, which ticks every few seconds, does not miss a short moment. A watch with timeout_s 0 evaluates
// once: "met", or "failed" with reason "timeout" when the condition is false. Calls and watches live only in
// memory, are keyed by the server's ids, and a load drops them all. Everything except the return of a call runs on
// the game thread. See server/managers/NpcPlanManager/README.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // Answers the script.* calls of the server's NPC script interpreter.
    class ScriptRpc {
    public:
        static constexpr auto CALL_APPLY_METHOD = "script.call.apply";
        static constexpr auto CALL_STATUS_METHOD = "script.call.status";
        static constexpr auto CALL_RELEASE_METHOD = "script.call.release";
        static constexpr auto CONSOLE_METHOD = "script.console";
        static constexpr auto DESCRIBE_METHOD = "script.describe";
        static constexpr auto WATCH_START_METHOD = "script.watch.start";
        static constexpr auto WATCH_STATUS_METHOD = "script.watch.status";
        static constexpr auto WATCH_RELEASE_METHOD = "script.watch.release";
        static constexpr auto REFS_CHECK_METHOD = "script.refs.check";
        // Calls held at once by the whole client, running or answered and not yet released.
        static constexpr std::size_t MAX_CALLS = 32;
        // Watches held at once by the whole client.
        static constexpr std::size_t MAX_WATCHES = 16;
        // The most arguments a call may pass, and elements an array argument or result may hold.
        static constexpr std::size_t MAX_ARGS = 16;
        static constexpr std::size_t MAX_ARRAY = 128;
        // A watch is checked at most this often, and gives up after at most this long.
        static constexpr std::chrono::milliseconds MIN_POLL{250};
        static constexpr std::chrono::seconds MAX_WATCH{7200};

        // The one instance for the process.
        static ScriptRpc& get();

        // Registers the script.* calls as bound game-thread tasks. Called once from the plugin entry point.
        static void installRpc();

        // Game thread, kNewGame and kPostLoadGame: forgets every call and watch of the old load.
        void onGameStarted();

        // Game thread: the form a JSON form value names, {"plugin": file, "id": local id} or {"plugin": "", "id": full
        // runtime id}, or nullptr when it is malformed or not loaded. NPC plan steps read object targets with it too.
        static RE::TESForm* formOf(const nlohmann::json& argValue);

    private:
        enum class State : std::uint8_t { RUNNING, DONE, FAILED };

        // One dispatched Papyrus call: its id, load, state and, once returned, its value.
        struct Call {
            LoadSession session;
            State state = State::RUNNING;
            nlohmann::json result;
            std::string reason;
            std::chrono::steady_clock::time_point started;
            std::string label;
        };

        // One condition the game checks every poll interval. Its Papyrus calls are dispatched together; once all
        // returned the condition is evaluated, and the next round starts poll after the last one started.
        struct Watch {
            LoadSession session;
            nlohmann::json condition;
            std::chrono::milliseconds poll{MIN_POLL};
            std::chrono::steady_clock::time_point deadline;
            State state = State::RUNNING;
            std::string reason;
            // The values the calls of the current round returned, by their place in the condition.
            std::vector<nlohmann::json> values;
            std::size_t pending = 0;
            std::uint64_t round = 0;
            std::uint32_t rounds = 0;
            // The poll time came while calls of the round were still running.
            bool due = false;
            nlohmann::json last;
        };

        ScriptRpc() = default;

        // params: playthrough_id, session_id, call_id, script, function, self (null for a static call), args.
        // Checks the call and dispatches it; the same id in the same load answers the call as it stands.
        static RpcOutcome applyCall(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, call_id. Answers the call's state, and its result once returned.
        static RpcOutcome callStatus(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, call_id. Forgets the call; a later return is dropped.
        static RpcOutcome releaseCall(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, call_id, command, self (a reference to select, or null). Runs one
        // console line at once.
        static RpcOutcome runConsole(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, script, function (or null for the whole script). Answers the live
        // signatures of the Papyrus script loaded in this game.
        static RpcOutcome describe(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, watch_id, condition, poll_ms, timeout_s.
        static RpcOutcome startWatch(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, watch_id. Answers running, met or failed (timeout or a bad call).
        static RpcOutcome watchStatus(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, watch_id. Stops and forgets the watch.
        static RpcOutcome releaseWatch(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, refs (forms, each with the base it was placed from when known). Answers each
        // one's state: ok, missing, deleted, disabled, or replaced (no longer a reference of that base).
        static RpcOutcome checkRefs(const nlohmann::json& argParams);

        // Game thread: records a returned call's value.
        void finishCall(const std::string& argId, nlohmann::json argValue);

        // Game thread: starts the next round of a watch's calls, or settles it once its time is up.
        void pollWatch(const std::string& argId, std::uint64_t argRound);

        // Game thread: records one returned watch call and evaluates the condition once the round is complete.
        void finishWatchValue(const std::string& argId, std::uint64_t argRound, std::size_t argIndex, nlohmann::json argValue);

        // Game thread only.
        std::unordered_map<std::string, Call> calls;
        std::unordered_map<std::string, Watch> watches;
        std::uint64_t watchRounds = 0;
    };
}
