// Explicit party join for the one managed NPC speaking on a direct player line.
// The server agrees with result.make_follower set to the JSON boolean true and names that line's
// closing reply. After that reply is spoken, or after 12 seconds when playback failed without a
// speech stop, one CHIM_Helpers.MakeFollower call may run. The helper calls begin, then the stock
// DialogueFollowerScript.SetFollower, then note. A queued helper is not recruitment. Applied is
// reported only when the stock Follower alias then holds that same actor and the actor is a
// player teammate. Factions are not edited here, and the actor is not moved as a fallback.
// Nothing is saved.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <thread>

namespace chim {
    // Offers make_follower for one speaking actor and recruits that actor once through the stock alias.
    class MakeFollower {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "make_follower";
        // dialogue.action name. The result field is the JSON boolean true.
        static constexpr auto ACTION = "make_follower";
        static constexpr auto RESULT_FIELD = "make_follower";
        // The reply message whose playback settles the wait. It sits beside the boolean, not inside an object.
        static constexpr auto CLOSING_FIELD = "closing_message_id";
        // A spoken reply recruits sooner. A failed reply with no speech-stop change waits this long, then recruits.
        static constexpr auto SPEECH_WAIT = std::chrono::seconds(12);
        // How long the stock alias may take to show the same actor after the helper returns.
        static constexpr auto PROOF_WAIT = std::chrono::seconds(15);

        // The one MakeFollower of the plugin.
        static MakeFollower& get();

        // Game thread, for the original direct player line only. Records that managed actor, chain,
        // load and connection generation. A second call for the same chain does not open a second
        // recruitment. Returns true only when this actor may still be asked. A nonpotential NPC is
        // included. An actor who already follows, or a filled stock slot, is not.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread. A direct line moved on. Drops a captured offer that is not this line, and drops
        // a wait that has not reached the helper. argConnection is set only while this line still
        // carries the flag. An empty connection drops the open offer.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        // A helper that has not yet been allowed to recruit is dropped for this chain too.
        void withdrawOffer(const std::string& argChainId);

        // API worker. The chain's NPC reply was accepted for playback, or refused before it started.
        // Only an accepted reply becomes the closing reply. A refusal leaves no closing reply.
        void noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted);

        // Speaker thread, or the thread that refused the line. argSpoken is true only for a delivered
        // line. A stop-generation change here cancels a waiting recruitment. A failed line without that
        // change stays eligible until the 12 second wait ends.
        void noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken);

        // API worker. A dialogue.action whose result.action is make_follower. result.make_follower must
        // be the JSON boolean true, and closing_message_id must be the bound closing reply. argReceipt
        // is set only when that message asked for an outcome. This method reports a refusal or a
        // cancellation that happens before the helper is queued.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Any thread. Drops the offer and a recruitment that has not been allowed to change the actor.
        // argReason is the receipt and log code. A helper already allowed to call SetFollower is left
        // to its proof, because the stock call may already be on the stack.
        void cancel(const char* argReason);

        // Any thread. A load or a new game drops the offer, the wait and the proof. A receipt for the
        // ended game is not posted. This does not dismiss a follower the stock script already made.
        void clear();

        // Game thread, from the existing player update. Proves or expires the one recruitment after
        // the helper has returned. Returns at once when nothing is open.
        void onPlayerUpdate();

        // Any thread. CHIM_Helpers calls this once, immediately before DialogueFollowerScript.SetFollower.
        // True only for the token just issued for this actor, while that load and connection are still
        // current and the actor is not already following. A false result must not recruit. A second
        // call is not accepted. The empty stock slot was required before the helper was entered.
        // Off the game thread only the state checks and the actor's FormID are compared; the actor was read on
        // the game thread just before the helper was queued.
        bool begin(RE::Actor* argActor, const std::string& argToken);

        // Qualified thread. CHIM_Helpers calls this once, immediately after SetFollower returns. This records
        // that call. It does not by itself report the recruitment. The alias and teammate flag are read
        // after this returns. An unqualified call does not read them. Papyrus queues one proof hop.
        void note(RE::Actor* argActor, const std::string& argToken);

    private:
        using Clock = std::chrono::steady_clock;

        // The actor named by one offer. Handles and form ids only. The live pointer is not kept.
        struct Identity {
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            RE::FormID baseId = 0;
            std::int64_t characterId = 0;
        };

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

        // The direct line that carried the flag.
        struct Offer {
            LoadSession session;
            std::string chainId;
            Identity identity;
            std::uint64_t connection = 0;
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
            Identity identity;
            std::uint64_t connection = 0;
            std::uint64_t stopGeneration = 0;
            Clock::time_point deadline{};
            std::optional<ActionReceipt> receipt;
        };

        // The one recruitment. authorized means begin returned true. noted means SetFollower returned.
        // Neither of those is the applied result.
        struct Attempt {
            Pending pending;
            std::string token;
            Clock::time_point until{};
            bool authorized = false;
            bool noted = false;
        };

        // A receipt taken off the record. discard posts nothing.
        struct Closed {
            std::optional<ActionReceipt> receipt;
            ActionReceipts::Outcome outcome = ActionReceipts::Outcome::CANCELLED;
            const char* reason = "cancelled";
            bool discard = false;
        };

        MakeFollower() = default;

        // Starts the single waiter. It sleeps until the speech deadline.
        bool ensureWaiter();

        // Waits out the armed speech deadline, then asks the game thread to recruit or cancel.
        void runWaiter(std::stop_token argStop);

        // Caller holds mutex. Removes the armed speech wait and advances the ticket.
        std::optional<Pending> takeWaitingLocked();

        // Caller holds mutex. Takes a recruitment that begin has not accepted. An authorized one stays.
        std::optional<Closed> takeUnauthorizedLocked(const char* argReason);

        // Queues the one recheck and the helper. A missing task interface does not try again.
        void schedule(Pending argPending);

        // Game thread. Rechecks the captured actor, then queues the one helper call.
        void request(Pending argPending);

        // Game thread. Reads the stock alias for the noted actor and reports applied once.
        void prove();

        // Posts argClosed when it carries a receipt. A load or an explicit drop is not posted.
        static void post(const Closed& argClosed);

        // True when argActor is still the captured form, handle and base. A null or reused form is not.
        static bool sameActor(RE::Actor* argActor, const Identity& argIdentity);

        std::mutex mutex;
        std::condition_variable_any wake;
        std::once_flag waiterStarted;
        std::uint64_t waitTicket = 0;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> waiting;
        std::optional<Attempt> attempt;
        // Set while a recruitment exists, so the player update can return without taking the lock.
        std::atomic_bool observing{false};
        std::jthread waiter;
    };
}
