// End conversation: after the bound reply's closing line has been spoken, that NPC ends its part of the
// conversation. Its remaining lines stop, it gets no Rechat turn, its reply wait, listener hold and head
// turn end, and it leaves a group conversation, which goes on without it. Alone, the exchange ends on the
// server too. Its own AI chooses its package again, so it may walk away; no walk is ordered, and a scene,
// combat or quest package is left untouched. It then stays out of listener selection for HOLD. The hold
// is actor-specific and dies with the load. Nothing is saved. Companion orders and Background Life keep
// their own AI packages; this feature never clears or replaces a package. A skipped, interrupted or
// replayed closing line does not start a second hold. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // Joins a dialogue.action end_conversation to the SpeakerManager completion of its closing message.
    class EndConversation {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "end_conversation";
        // dialogue.action name and the result field. The field is JSON true; the request flag is integer 1.
        static constexpr auto ACTION = "end_conversation";
        static constexpr auto RESULT_FIELD = "end_conversation";
        // The reply message whose SpeakerManager completion settles the action.
        static constexpr auto CLOSING_FIELD = "closing_message_id";
        // How long the named actor is left out of listener selection after a spoken close.
        static constexpr auto HOLD = std::chrono::seconds(60);
        // How long a closing outcome or a waiting action is remembered. A later action cannot prove the line.
        static constexpr auto MEMORY = std::chrono::minutes(2);

        // The one EndConversation of the plugin.
        static EndConversation& get();

        // API worker: a dialogue.action whose result.action is end_conversation and whose result field is JSON true.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Speaker thread, or the thread that refused the line: SpeakerManager finished message argMessageId.
        // The first report is kept. A later report of the same message is a replay and changes nothing.
        // argSpoken is true only when the line was delivered (spoken, audio or subtitle), not when it was
        // skipped or interrupted.
        void noteClosingSpeech(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken);

        // Replace the current eligible turn while leaving existing actor holds intact.
        void trackTurn(std::string argChainId, std::optional<std::uint64_t> argConnection);

        // Game thread: offers end_conversation to a Rechat continuation's responder on argChainId. Tracks that chain
        // with argGeneration, as a direct line that offered it does. False when the responder cannot be offered it.
        bool offerRechat(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argGeneration);

        // Any thread: true while argChainId is still tracked with argGeneration, so a queued continuation keeps its flag.
        bool rechatLive(const std::string& argChainId, std::uint64_t argGeneration);

        // Game thread: true while argActor is the actor a spoken close is holding in this load.
        bool unavailable(RE::Actor* argActor);

        // Any thread: a load or a new game drops every hold and every closing line still waiting.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;
        // A bounded record of completion outcomes from the current turn.
        static constexpr std::size_t MAX_CLOSING_NOTES = 64;

        // One dialogue.action waiting for its closing message, or ready to apply.
        struct Pending {
            std::int64_t actionMessageId = 0;
            std::int64_t closingMessageId = 0;
            LoadSession session;
            std::string requestId;
            std::string chainId;
            std::string ownerRid;
            RE::FormID speakerId = 0;
            std::int64_t characterId = 0;
            std::optional<ActionReceipt> receipt;
            Clock::time_point at;
        };

        // The first SpeakerManager outcome recorded for a reply message.
        struct Closing {
            std::string requestId;
            std::string chainId;
            std::string sessionId;
            std::uint64_t originEpoch = 0;
            RE::FormID speakerId = 0;
            bool spoken = false;
            Clock::time_point at;
        };

        // The actor left out of selection until `until`, in one load only.
        struct Hold {
            LoadSession session;
            std::string rid;
            std::int64_t characterId = 0;
            Clock::time_point until;
        };

        EndConversation() = default;

        // Receipts a sweep took out of the waiting list. expired is still in this load; dropped is not.
        struct Sweep {
            std::vector<ActionReceipt> expired;
            std::vector<ActionReceipt> dropped;
        };

        // Caller holds mutex. Drops expired notes. A waiting action that aged out in this load is expired.
        // One whose load was replaced is dropped and not reported.
        Sweep sweepLocked(Clock::time_point argNow);

        // Finalize expired and stale receipts without holding the state lock.
        static void finishSweep(const Sweep& argSweep);

        // Queues the ending, or the refusal, on the game thread. Does not touch an AI package.
        void schedule(Pending argPending, bool argSpoken);

        // Game thread: starts the hold and ends the conversation when argSpoken and the named agent is still
        // that character. The receipt reason says whether its AI was left to a scene, combat or quest package.
        void apply(const Pending& argPending, bool argSpoken);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::unordered_map<std::int64_t, Pending> waiting;
        std::unordered_map<std::int64_t, Closing> closing;
        std::unordered_map<RE::FormID, Hold> holds;
        // The accepted close of each NPC on the active chain. A replay of the same message changes nothing.
        std::unordered_map<RE::FormID, std::int64_t> terminalMessages;
    };
}
