// Plugin turns and plugin Director scenes. The server never starts speech itself: for game()->startTurn, a followUp() or
// a requested turn the owner made full it sends RPC plugin.turn, and for game()->director() plugin.director. The game
// asks once nobody else holds the floor: a short NPC turn as dialogue.plugin_turn, a full NPC turn (length full) as the
// player's typed line to that NPC with plugin_turn, a narrator turn as a narrator generate with trigger kind "plugin",
// and a Director scene as dialogue.director.scene with its moment_id. The server hands a turn out once, for the same
// load and speaker, within 120 seconds; a "busy" skip leaves it alive, so the game asks again. With as_player, the
// player's line is shown in CHIM's chat with the first request.
//
// Every turn ends once. What the game decides itself goes to POST plugins/turn-result (skipped or failed), so the
// owner's plugin.turn.completed comes at once instead of at the server's 120-second expiry: a turn the game dropped,
// a request the server refused, a line that never played, and a full turn whose reply was cancelled before it
// arrived. A turn the game asked for (CHIM_API.RequestTurn) also tells its caller: the mod event CHIM_PluginTurnResult
// and, from C++, its callback.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/plugins/PluginRpc.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct RpcOutcome;

    // The waiting plugin turns of chim.dll. Public methods are safe from any thread unless noted.
    class PluginTurns {
    public:
        // The server keeps a turn for 120 seconds from its push; the game stops asking a little earlier.
        static constexpr auto LIFETIME = std::chrono::seconds(115);
        // How long the game waits before it asks again after a refusal (its own or the server's "busy").
        static constexpr auto RETRY_DELAY = std::chrono::seconds(3);
        static constexpr std::size_t MAX_WAITING = 16;
        // Full turns whose reply has not arrived yet, and requested turns waiting for their plugin.turn push.
        static constexpr std::size_t MAX_LIVE = 16;
        // as_player and a full turn's line, in Unicode characters as the server counts them (not bytes).
        static constexpr std::size_t MAX_AS_PLAYER_CHARACTERS = 1000;
        static constexpr auto RESULT_PATH = "/api/v1/plugins/turn-result";

        // What the game tells the server about a turn it ended itself.
        enum class Report {
            // Nothing: the server ended the turn, or no load is left to name.
            NONE,
            // status and reason for a turn the server knows.
            SERVER,
            // A requested turn refused before the server was asked: also its event and speaker_character_id.
            BEFORE_ASKING,
        };

        // The caller of a turn the game asked for (CHIM_API.RequestTurn), who hears how it ended.
        struct Requested {
            std::string       event;
            std::int64_t      characterId = 0;
            RE::FormID        speakerId = 0;
            PluginTurnOptions options;
        };

        // Returns the shared instance. It lives for the whole process.
        static PluginTurns& get();

        // Game thread, from RPC plugin.turn: checks argParams and keeps the turn.
        RpcOutcome accept(const nlohmann::json& argParams, const PluginRpc::Push& argPush);

        // Game thread, from RPC plugin.director: checks argParams (moment_id, roster, expires_in_seconds) and keeps the
        // scene until the floor is free.
        RpcOutcome acceptDirector(const nlohmann::json& argParams, const PluginRpc::Push& argPush);

        // Game thread, after each player update: asks for every due turn whose floor is free and drops the turns and
        // waits that ran out. Returns at once when nothing waits.
        void poll();

        // API worker: the owner made the requested turn argTurnId a full turn. Its plugin.turn push (which may already
        // have arrived) is asked for as usual, and argRequested hears how it ended.
        void awaitFull(const LoadSession& argSession, const std::string& argTurnId, Requested argRequested);

        // Speaker worker (DialogueResults::reportSpoken): a reply of argChainId ended, played (argSpoken) or not. A full
        // turn that waited for it ends here; the server already recorded it as spoken when it wrote the reply.
        void onReplyEnded(const std::string& argChainId, bool argSpoken);

        // Any thread: the game cancelled the player replies the server had not delivered yet (argReason). Every full
        // turn still waiting for its reply ends as failed at once.
        void onRepliesCancelled(const char* argReason);

        // Any thread: ends turn argTurnId of argSession once. argResult is 1 spoken, 0 skipped or -1 failed; argReason
        // is a snake_case word or "". argReport says what the server hears (never "spoken": the server decides that);
        // argRequested, when set, hears the result as the mod event CHIM_PluginTurnResult (sender = the speaker) and
        // its done callback on the game thread.
        static void finish(const LoadSession& argSession, const std::string& argTurnId, const Requested* argRequested, int argResult,
            std::string argReason, Report argReport);

    private:
        // One turn waiting for the floor or for the server's answer.
        struct Turn {
            std::string                           turnId;
            std::string                           pluginId;
            LoadSession                           session;
            bool                                  narrator = false;
            std::uint32_t                         actorId = 0;
            std::int64_t                          characterId = 0;
            std::string                           asPlayer;
            bool                                  shown = false;
            // Full turn only: the line to send as dialogue.text and whether it may open Rechat.
            bool                                  full = false;
            std::string                           line;
            bool                                  rechat = true;
            // Director scene only: the server's moment and its cast in speaking order.
            std::string                           momentId;
            std::vector<DirectorSceneRequest::MomentActor> cast;
            // The RequestTurn caller of a full turn the owner started from it.
            std::optional<Requested>              requested;
            // True from the request until the server answered it; why the last try had to wait.
            bool                                  asked = false;
            std::string                           waitReason;
            std::chrono::steady_clock::time_point nextTry;
            std::chrono::steady_clock::time_point deadline;
        };

        // A full turn the server accepted, waiting for its reply (argChainId), or a requested turn the owner made full
        // whose plugin.turn has not arrived yet (chainId empty).
        struct Live {
            std::string                           turnId;
            std::string                           chainId;
            LoadSession                           session;
            std::optional<Requested>              requested;
            std::chrono::steady_clock::time_point deadline;
        };

        PluginTurns() = default;

        // Keeps argTurn unless it is already waiting or too many are; the refusal otherwise.
        std::optional<RpcOutcome> keep(Turn argTurn);

        // API worker: the server answered the short or narrator request for argTurnId. argStatus 202 is final; 200 with
        // argReason "busy" (or no answer) asks again later; anything else ends the turn.
        void onAnswer(const std::string& argTurnId, int argStatus, const std::string& argReason);

        // API worker: the server answered the full turn argTurnId sent under argChainId. An accepted turn waits for its
        // reply; an ignored, refused or unanswered one ends here.
        void onFullAnswer(const std::string& argTurnId, const ApiResponse& argResponse, const std::string& argChainId);

        std::mutex        mutex;
        std::vector<Turn> waiting;
        std::vector<Live> live;
    };
}
