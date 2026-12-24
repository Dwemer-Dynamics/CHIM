// The chat window's Hypnosis mode, as in the original CHIM chatbox: the player gives the NPC who would answer
// one instruction, and the server rewrites that NPC's profile from it as a new profile revision
// (POST /api/v1/npc/hypnosis). Undo puts back the revision from before while nothing changed since. ChatView
// owns the page and the opening; this class owns only the target, the request and the last Undo.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <functional>
#include <memory>
#include <optional>
#include <stop_token>
#include <string>

namespace chim {
    // Static owner of the Hypnosis state. Every method runs on the game's main thread; the HTTP answer is
    // moved back to it, and an answer for another game or a closed page is only logged.
    class ChatHypnosis {
    public:
        static constexpr auto SET_FUNCTION = "chimChatSetHypnosis";
        // The server's limit on one instruction (NpcHypnosis::MAX_INSTRUCTION_LENGTH), in characters.
        static constexpr std::size_t MAX_INSTRUCTION_LENGTH = 500;
        static constexpr std::size_t MAX_LABEL_LENGTH = 128;

        // Calls a page function with a JSON text; ChatView's own callPage, so the page must be ready.
        using PageCall = std::function<void(const char*, const std::string&)>;

        // The chat opened (opening argOpening of page argPage, game argSession) for argActor, the NPC who
        // would answer, or none when nobody would or the narrator is addressed. Returns what the target
        // tells the page: {"offered", "reason", "listener", "undo", "busy"}.
        static nlohmann::json open(const PageCall& argCall, const std::string& argPage, std::uint64_t argOpening,
            const std::optional<LoadSession>& argSession, RE::FormID argActor, const std::string& argName, bool argNarrator);

        // The chat closed or its page was replaced: an answer still on its way updates no page.
        static void close();

        // {"action":"hypnosis","text"} or {"action":"hypnosisUndo"} of the current opening, for the game of
        // argOriginEpoch. Returns false for any other action, so ChatView can go on looking.
        static bool onCommand(const std::string& argAction, const nlohmann::json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch);

    private:
        // What the server needs to name the NPC: the game, its runtime ID and its record.
        struct Target {
            LoadSession  session;
            std::string  rid;
            std::int64_t characterId = 0;
            std::string  name;
        };
        // The last Hypnosis that changed a profile, kept until it is undone, refused or another game loads.
        struct Undo {
            Target       target;
            std::int64_t revisionId = 0;
            std::int64_t expectedRevision = 0;
            std::string  expectedProfileHash;
        };

        // Sends argBody for the game argSession on a worker thread; argOnAnswer gets the answer on the game thread,
        // unless the request was cancelled because that game is no longer the one played.
        static void send(const LoadSession& argSession, nlohmann::json argBody, std::function<void(int, const nlohmann::json&)> argOnAnswer);
        // Tells the page the state of Hypnosis and, when not empty, the status line to show.
        static void show(const std::string& argMessage = {});
        // The page state for this opening's target.
        static nlohmann::json state();
        // What a refusal reason from the server means to the player.
        static std::string refusal(const nlohmann::json& argBody, int argStatus);
        // True while argUndo belongs to this opening's NPC in the game being played.
        static bool undoFits(const Undo& argUndo);

        static inline PageCall      call;
        static inline std::string   page;
        static inline std::uint64_t opening = 0;
        // This opening's NPC; empty when Hypnosis is not offered, and reason then says why.
        static inline std::optional<Target> target;
        static inline std::string   reason;
        static inline std::optional<Undo> lastUndo;
        // True from a request until its answer, so one Hypnosis or Undo at a time reaches the server.
        static inline bool          busy = false;
        // The request on its way and its game; cancelled once that game is replaced, so it never waits out its timeout.
        static inline std::shared_ptr<std::stop_source> inFlight;
        static inline LoadSession   inFlightSession;
    };
}
