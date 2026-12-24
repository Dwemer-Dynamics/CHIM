// Hire carriage and hire ferry share this controller. There is not a second state machine.
// A direct line may offer either ride, or both, for one safe managed live NPC. Carriage requires
// the stock carriage quest idle and this connection's hireCarriageGeneration. Ferry requires
// FerrySystemScript idle and hireFerryGeneration. Those gates are independent. One offer stores
// both route lists. A nonempty list is advertised. An empty list is not a ride. The server decides
// which characters are drivers and ferrymen. dialogue.action is accepted only for the matching wire
// name. hire_carriage requires result.carriage_offer and rejects result.ferry_offer. hire_ferry
// requires result.ferry_offer and rejects result.carriage_offer. The offer object is exactly
// chain_id, owner_rid, character_id, cost_gold and destination. result.closing_message_id is that
// reply's id beside the offer. The destination must be one display name captured for the selected
// ride, and that name with spaces and apostrophes removed must be the canonical name captured with
// it. The marker is the one captured for that ride and that sender. Same-world destinations are the
// rule. Giant's Tooth may also be offered from Tamriel. This file does not authorize that crossing.
// CarriageTravel does, from the selected RideKind. The fare is the action's positive cost. A legacy
// ferry price is not substituted. The player is asked once, after that closing reply is spoken or
// after 12 seconds when playback failed without an explicit speech stop. Give Gold uses
// ConfirmationView::openPayment; the qualified message box is the fallback. Yes hands the driver,
// marker, fee, kind and session to CarriageTravel, which checks the engine and reports the outcome.
// A new line, director, rechat, cancel, push-to-talk, disconnect or save drops the proposal and
// cancels CarriageTravel, which voids the fare even after departure. One prompt and one trip.
// Nothing is saved. Handles and ids are kept. Live engine pointers are not.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/trading/CarriageDestinations.h"
#include "features/trading/CarriageTravel.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    // Offers one carriage on the direct line and asks the player once before CarriageTravel runs.
    class HireCarriage {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "hire_carriage";
        // Display names returned for that same request. The server does not edit this list.
        static constexpr auto DESTINATIONS = "carriage_destinations";
        // dialogue.action name. The request flag is the integer 1.
        static constexpr auto ACTION = "hire_carriage";
        // The result object. Exactly chain_id, owner_rid, character_id, cost_gold and destination.
        static constexpr auto RESULT_FIELD = "carriage_offer";
        // Ferry health capability and the integer flag on a direct player line.
        static constexpr auto FERRY_CAPABILITY = "hire_ferry";
        // Ferry dialogue.action name. Separate from ACTION so a carriage result cannot take this path.
        static constexpr auto FERRY_ACTION = "hire_ferry";
        // Display names returned for the ferry half of the same request.
        static constexpr auto FERRY_DESTINATIONS = "ferry_destinations";
        // The ferry result object. Same five fields as carriage_offer, and never both objects at once.
        static constexpr auto FERRY_RESULT_FIELD = "ferry_offer";
        // The reply message whose playback settles the wait. It sits beside the offer, not inside it.
        static constexpr auto CLOSING_FIELD = "closing_message_id";
        // A spoken reply asks sooner. A failed reply with no speech-stop change waits this long, then asks.
        static constexpr auto SPEECH_WAIT = std::chrono::seconds(12);
        // How long the one question stays up. It is not asked a second time.
        static constexpr auto CONFIRM_LIFETIME = std::chrono::seconds(60);
        // Payment tokens start at 1. Room rental uses its own high range. Carriage and ferry share this one.
        static constexpr std::uint64_t UI_TOKEN_BASE = 0x4341525200000000ULL;

        // The one HireCarriage of the plugin.
        static HireCarriage& get();

        // Game thread, for the original direct player line only. A second call for the same chain does
        // not offer again. Each generation is that capability's current connection generation, or
        // nothing when that ride is not enabled. A side is captured only when its generation is the
        // live connection generation, its own quest is idle, the listener is one safe managed NPC, and
        // at least one of its destinations is still worth advertising. Carriage stays on the player's
        // worldspace. Ferry does too, except Giant's Tooth while the player is in Tamriel. Both arrays
        // are always written here. Empty means do not advertise that ride. Returns true when at least
        // one list was captured.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
            std::optional<std::uint64_t> argCarriageGeneration, std::optional<std::uint64_t> argFerryGeneration,
            nlohmann::json& argCarriageDestinations, nlohmann::json& argFerryDestinations);

        // Game thread. A direct line moved on. Drops a captured offer, a wait, or a question that is
        // not this line, and cancels CarriageTravel when that trip belonged to the line that moved on.
        // argConnection is the live connection generation while this line still carries hire_carriage
        // or hire_ferry. Both flags use that same generation. Cancel and push-to-talk call this before
        // they stop speech. An empty chain or a null connection drops the open offer.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        // A trip already handed off for this chain is cancelled too.
        void withdrawOffer(const std::string& argChainId);

        // API worker. The chain's NPC reply was accepted for playback, or refused before it started.
        // Only an accepted reply becomes the closing reply. A refusal leaves no closing reply.
        void noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted);

        // Speaker thread, or the thread that refused the line. argSpoken is true only for a delivered
        // line. A stop-generation change here cancels a waiting question. A failed line without that
        // change stays eligible until the 12 second wait ends.
        void noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken);

        // API worker. A dialogue.action whose result.action is hire_carriage or hire_ferry. The matching
        // offer object has the five fields and no others, and the other ride's offer object is absent.
        // closing_message_id must be the bound closing reply. The destination must be one captured for
        // that ride, from the same sender. argReceipt is set only when that message asked for an
        // outcome. CarriageTravel reports the trip through the completion given to dispatch; this
        // method reports only a refusal or a cancellation that happens before dispatch.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the existing player update. Applies a message-box answer, and withdraws
        // a payment dialog the view no longer owns. Returns at once when nothing is open.
        void onPlayerUpdate();

        // Game thread. The payment dialog answered. A stale token changes nothing.
        static void onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Any thread. Stores one message-box answer. The game thread applies it.
        void queueAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Any thread. Drops the offer, the wait and the question, and calls CarriageTravel::cancel
        // so a fare is void even after departure. argReason is the receipt and log code.
        void cancel(const char* argReason);

        // Any thread. A load or a new game drops the proposal. A receipt for the ended game is not
        // posted. CarriageTravel::cancel still runs so a departure in that game is not paid.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // One destination captured with the line. The handle is not a live pointer.
        struct Stop {
            std::string name;
            std::string canonical;
            RE::FormID markerId = 0;
            RE::FormID worldspaceId = 0;
            RE::NiPoint3 position{};
            RE::ObjectRefHandle marker;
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

        // The direct line that carried the flag, including every marker it offered.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string npcName;
            RE::FormID actorId = 0;
            std::uint32_t actorHandle = 0;
            RE::FormID actorBaseId = 0;
            RE::ObjectRefHandle driver;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            std::uint64_t stopGeneration = 0;
            // Carriage names captured for this line. Empty when that capability was not offered.
            std::vector<Stop> destinations;
            // Ferry names captured for the same listener and line. Independent of destinations.
            std::vector<Stop> ferryStops;
            std::optional<Reply> reply;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied before the question is shown.
        struct Pending {
            std::int64_t messageId = 0;
            std::int64_t closingMessageId = 0;
            LoadSession session;
            std::string chainId;
            std::string requestId;
            std::string ownerRid;
            std::string npcName;
            std::string destination;
            std::string canonical;
            // RideKind::CARRIAGE unless the accepted action was hire_ferry.
            RideKind kind = RideKind::CARRIAGE;
            RE::FormID actorId = 0;
            std::uint32_t actorHandle = 0;
            RE::FormID actorBaseId = 0;
            RE::ObjectRefHandle driver;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            RE::FormID markerId = 0;
            RE::FormID worldspaceId = 0;
            RE::NiPoint3 markerPosition{};
            RE::ObjectRefHandle marker;
            std::int32_t costGold = 0;
            std::uint64_t stopGeneration = 0;
            Clock::time_point deadline;
            std::optional<ActionReceipt> receipt;
        };

        // The one question. settled is set once an answer is being applied.
        struct Prompt {
            Pending pending;
            std::uint64_t uiToken = 0;
            std::uint64_t ticket = 0;
            bool inDialog = false;
            bool shown = false;
            bool settled = false;
            Clock::time_point confirmBy{};
        };

        // One stored answer from the payment dialog or the message box.
        struct Answer {
            std::uint64_t token = 0;
            std::uint64_t epoch = 0;
            bool accepted = false;
        };

        // A trip dispatch has accepted. Cancel still has to reach CarriageTravel.
        struct OpenTrip {
            std::string chainId;
            std::uint64_t connection = 0;
        };

        // What a drop has to finish after the lock is released.
        struct Dropped {
            std::optional<ActionReceipt> receipt;
            const char* reason = "cancelled";
            // Set when a shown question was dropped, so the notice names that ride.
            const char* notice = nullptr;
            std::uint64_t closeToken = 0;
            bool shown = false;
            bool voidFare = false;
        };

        HireCarriage() = default;

        // Starts the single waiter. It sleeps until the speech deadline or the question deadline.
        bool ensureWaiter();

        // Waits out the armed deadline, then asks the game thread to show the question or retire it.
        void runWaiter(std::stop_token argStop);

        // Caller holds mutex. Removes the armed speech wait and advances the ticket.
        std::optional<Pending> takeWaitingLocked();

        // Caller holds mutex. argChain null drops every proposal. Otherwise argDropMatch drops only
        // that chain, and a keep drops everything that is not that chain. argRequireConnection also
        // compares the generation. Sets voidFare when CarriageTravel must cancel.
        Dropped dropLocked(const std::optional<std::string>& argChain, std::uint64_t argConnection, bool argRequireConnection,
            bool argDropMatch, const char* argReason);

        // Queues the one recheck and the question. A missing task interface does not try again.
        void schedule(Pending argPending);

        // Game thread. Rechecks the captured line, then opens the one payment question.
        void present(Pending argPending);

        // Game thread. Applies the stored answer, or returns at once when there is none.
        void applyAnswer();

        // Game thread. Speech has finished or been cut. Yes calls CarriageTravel::dispatch once.
        void accept(Prompt argPrompt);

        // Game thread. Closes the payment dialog for argToken when this thread may touch the view.
        static void closeDialog(std::uint64_t argToken);

        // Shows the qualified Yes/Cancel box. False means no box was queued.
        bool showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argEpoch);

        std::mutex mutex;
        std::condition_variable_any wake;
        std::once_flag waiterStarted;
        std::uint64_t waitTicket = 0;
        std::uint64_t nextUiToken = UI_TOKEN_BASE;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> waiting;
        std::optional<Prompt> prompt;
        std::optional<Answer> answer;
        std::optional<OpenTrip> openTrip;
        bool dispatchingFare = false;
        bool cancelAfterDispatch = false;
        std::string dispatchChain;
        std::uint64_t dispatchConnection = 0;
        std::jthread waiter;
    };
}
