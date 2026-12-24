// Pay bounty: a direct line may offer pay_bounty when that line captured a known, positive guard
// bounty and the player already holds at least that much Gold001. The dialogue.action names that
// same faction and the same amount. The nested object is only faction_rid, faction_plugin and
// amount. closing_message_id sits beside it and must be the last NPC reply bound for that line.
// One main-thread attempt calls TESFaction::PlayerPayCrimeGold(true, false) after that reply has
// been spoken, or after 12 seconds when playback failed without an explicit speech stop. Applied
// is reported only when both crime-gold pools then read zero and the player's gold fell by the
// quoted amount. Stolen-item removal is requested by the call and is not read back. A mismatch is
// not corrected and is not tried again. Nothing is saved.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <thread>

namespace chim {
    // Offers the direct-line flag and pays one captured jurisdiction's crime gold once.
    class PayBounty {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "pay_bounty";
        // dialogue.action name and the result object. The request flag is the integer 1.
        static constexpr auto ACTION = "pay_bounty";
        static constexpr auto RESULT_FIELD = "pay_bounty";
        // The reply message whose playback settles the wait. It is a sibling of the result object.
        static constexpr auto CLOSING_FIELD = "closing_message_id";
        // Donor ceiling. A spoken reply pays sooner. A failed reply with no speech-stop bump waits this long.
        static constexpr auto SPEECH_WAIT = std::chrono::seconds(12);

        // The one PayBounty of the plugin.
        static PayBounty& get();

        // Game thread: records the actor, player, faction, total and SpeakerManager stop generation this
        // line captured. Returns true only when that guard is still the managed actor, the bounty is still
        // the same positive total, and the player's Gold001 count is at least that total.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line, and drops a
        // payment still waiting on the previous line. argConnection is set only while this line still
        // carries the flag. Player cancel and push-to-talk call this before they stop speech.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: the chain's NPC reply was accepted for playback, or refused before it started.
        // Only an accepted reply becomes the last bound reply. A refusal leaves no bound reply.
        void noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted);

        // Speaker thread, or the thread that refused the line: the same completion EndConversation records.
        // argSpoken is true only for a delivered line. A stop-generation change here cancels a waiting payment.
        // A failed or skipped line without that change stays eligible for the 12 second wait.
        void noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken);

        // API worker: a dialogue.action whose result.action is pay_bounty. The nested object is exactly
        // faction_rid, faction_plugin and amount. closing_message_id must be the bound last reply.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Any thread: a load or a new game drops the offer and a payment that has not been handed to the
        // game thread. A payment already handed still checks the load before it pays.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // The last NPC reply accepted for the direct line that carries the flag.
        struct Reply {
            std::int64_t messageId = 0;
            std::string requestId;
            std::string sessionId;
            std::uint64_t originEpoch = 0;
            RE::FormID speakerId = 0;
            bool played = false;
            bool spoken = false;
            bool speechStopped = false;
        };

        // The direct line that carried the flag, including the bounty and speech generation it captured.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            RE::FormID factionId = 0;
            std::string factionPlugin;
            std::int32_t total = 0;
            std::uint64_t stopGeneration = 0;
            std::optional<Reply> reply;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied before the game-thread attempt.
        struct Pending {
            std::int64_t messageId = 0;
            std::int64_t closingMessageId = 0;
            LoadSession session;
            std::string chainId;
            std::string requestId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            RE::FormID factionId = 0;
            std::string factionPlugin;
            std::int32_t total = 0;
            std::int32_t amount = 0;
            std::uint64_t stopGeneration = 0;
            Clock::time_point deadline;
            std::optional<ActionReceipt> receipt;
        };

        PayBounty() = default;

        // Starts the single waiter that sleeps until the one payment's deadline. Not a scheduler.
        bool ensureWaiter();

        // Waits out SPEECH_WAIT for the one armed payment, then hands it to the game thread.
        void runWaiter(std::stop_token argStop);

        // Caller holds mutex. Removes the armed payment and advances the wait so the old deadline cannot fire.
        std::optional<Pending> takeWaitingLocked();

        // Queues the one recheck and the single PlayerPayCrimeGold. A missing task interface does not try again.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured guard, player, debt, gold and speech generation, then pays once.
        void request(const Pending& argPending);

        std::mutex mutex;
        std::condition_variable_any wake;
        std::once_flag waiterStarted;
        std::uint64_t waitTicket = 0;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> waiting;
        std::jthread waiter;
    };
}
