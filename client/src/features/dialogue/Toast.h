// Toast: a direct line may offer toast when the managed listener is loaded and not seated.
// dialogue.action then plays the donor ScriptProxy idles on that exact actor: 0x0010528A, then
// 0x00103656. The plugin requests both on the game thread, without a Papyrus script, on SE/AE and
// VR alike. The second idle is requested only while this action still owns the gap. PlayIdle's
// answer is recorded as a dispatch. It is not treated as the animation finishing. Nothing is saved.
// A direct toast the server marked posts one action receipt from the native result. A Rechat
// continuation stores its own offer and posts one the same way. A Director scene posts none.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace chim {
    // Offers the direct-line flag and requests the two toast idles for the captured actor.
    class Toast {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "toast";
        // dialogue.action name and the result field. The field is JSON true; the request flag is integer 1.
        static constexpr auto ACTION = "toast";
        static constexpr auto RESULT_FIELD = "toast";
        // HerikaServer 015c076e ScriptProxy PlayIdle pair: IdleMQ201ToastStart, then IdleMQ201Drink,
        // the drink that releases the raised glass.
        static constexpr RE::FormID START_IDLE = 0x0010528A;
        static constexpr RE::FormID RELEASE_IDLE = 0x00103656;
        // Longest gap between the two requests. Matches the speech estimate ceiling so a line cannot
        // leave the first pose in place forever. Reaching it is not animation completion.
        static constexpr auto MAX_RELEASE_WAIT = std::chrono::seconds(45);
        // How often a toast waiting for its release idle is checked. Two quiet checks end the line.
        static constexpr auto POLL_INTERVAL = std::chrono::milliseconds(500);
        // The most follow-ups one exchange can name. Pending Rechat toast offers stop at this bound.
        static constexpr std::size_t RECHAT_OFFER_LIMIT = 1000;
        // How long one continuation's toast offer waits for its action.
        static constexpr auto RECHAT_OFFER_LIFETIME = std::chrono::minutes(2);

        // The one Toast of the plugin.
        static Toast& get();

        // Game thread: true when argActor may be offered the flag on this direct line. Records the actor,
        // chain, load and capability generation a later action has to match. A seated actor is refused.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread. The same eligibility as offer(), without replacing the direct-line offer.
        bool sceneEligible(RE::Actor& argActor, const LoadSession& argSession);

        // Game thread. Starts the toast idles for a scene line. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line, and marks a
        // toast from another chain so its second idle is not requested as a finished toast.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // Game thread, from the admitted Rechat continuation. Stores toast for this actor, load, chain
        // and exact parent request. Does not replace the direct-line offer or a toast that has
        // already started. argGeneration is the live generation shared by toast and action receipts.
        bool offerRechat(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
            const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration);

        // Drops Rechat toast offers for argChainId. A named parent drops only that continuation and
        // leaves a toast already scheduled. An empty parent also drops scheduled work that has not
        // started, and moves the fence so that work cannot start.
        bool withdrawRechat(const std::string& argChainId, const std::string& argParentRequestId = {});

        // Drops every stored Rechat toast offer and every scheduled toast that has not started.
        // A direct offer and a toast that has already started stay.
        void clearRechatOffers();

        // API worker, immediately before the continuation body is written. True only while that parent,
        // chain, generation and offer-time fence are still current on this load.
        bool rechatPending(const std::string& argChainId, const std::string& argParentRequestId, std::uint64_t argGeneration);

        // API worker: a dialogue.action whose result carries rechat_parent_request_id. The parent-bearing
        // payload does not use the direct-line offer. A matching toast is taken once. The receipt is
        // posted from the native result, or refused here when the payload does not match.
        void onRechatAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // API worker: a dialogue.action whose result.action is toast and whose result field is JSON true.
        // A parent-bearing payload is rejected here. argReceipt is set only when the server marked this message;
        // it is posted once, from the refusal here or from the native result.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread: the actor died or entered bleedout. No other idle is requested for them.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and a toast that has not finished its requests.
        void clear();

        // Game thread, from the player update. Checks each toast waiting for its release idle. Returns at once
        // when none has started.
        void onPlayerUpdate();

    private:
        enum class Block : std::uint8_t { Unavailable, Ineligible, Seated };

        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<std::int64_t> acceptedMessageId;
        };

        struct Pose {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string token;
            bool running = false;
            std::string stopReason;
            RE::FormID currentIdle = 0;
            std::chrono::steady_clock::time_point notedAt{};
            std::chrono::steady_clock::time_point nextPoll{};
            std::uint8_t quietPolls = 0;
            // Set only for a continuation. The direct line and a Director scene leave these empty.
            bool rechat = false;
            std::string parentRequestId;
            std::uint64_t rechatFence = 0;
            // A continuation, or a direct toast the server marked. A Director scene pose has none.
            std::optional<ActionReceipt> receipt;
        };

        // Toast for one admitted continuation. It is not the direct-line offer.
        struct RechatOffer {
            std::string chainId;
            std::string parentRequestId;
            LoadSession session;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::string ownerRid;
            std::int64_t characterId = 0;
            std::uint64_t generation = 0;
            std::uint64_t fence = 0;
            std::chrono::steady_clock::time_point expires{};
        };

        Toast() = default;

        // Game thread. nullopt is Unavailable when the actor cannot be used, Seated when they are in a
        // seat, and Ineligible when they are loaded but not alive. argCharacterId 0 accepts the registered character.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Queues the recheck and the start idle. Does not call PlayIdle on this thread.
        void schedule(Pose argPose);

        // Game thread: rechecks the actor, then requests the start idle. A refusal settles the toast.
        void start(const Pose& argPose);

        // Game thread. One check of a toast between its two idles. argPose is a copy taken under the mutex.
        // Requests the release idle, settles a cancelled toast, or leaves it for the next check.
        void poll(const Pose& argPose);

        // Game thread. Drinks one carried drink after the toast's drink idle and reports it as the NPC's
        // consume_item. Logs and does nothing else when the NPC carries none.
        void drinkCarried(RE::Actor& argActor, std::int64_t argMessageId);

        // Game thread. The toast may keep waiting only for this token, handle, load, chain and start idle.
        bool isCurrent(RE::Actor* actor, const std::string& token);

        // Game thread. True once the speaking window has left this actor, or the gap has reached its cap.
        // Two quiet reads are required so a short pause between sentences is not the end of the line.
        bool mayRelease(RE::Actor* actor, const std::string& token);

        // Game thread. True when a cancelled toast may still request the release idle on this standing actor.
        // A seated, dead or unloaded actor does not get that request.
        bool stopOwned(RE::Actor* actor, const std::string& token);

        // Game thread. Records the idle just passed to PlayIdle. accepted is that call's return value.
        // Neither value means the idle finished or even started on screen.
        bool noteIdle(RE::Actor* actor, const std::string& token, RE::FormID idleId, bool accepted);

        // Game thread. Ends this toast once and posts its receipt, if it has one. reason is "dispatched",
        // "cancelled" or "idle_missing". actor is null when the toast's actor is gone or was replaced.
        void settle(RE::Actor* actor, const std::string& token, std::string_view reason);

        // Rechat ownership remains valid while the same fence and capabilities survive.
        bool rechatPoseCurrent(const Pose& argPose) const;

        // Posts the pose's receipt once, when it has one. Do not call under mutex.
        // reason "load" is discarded locally and is not posted.
        void finishReceipt(Pose& argPose, ActionReceipts::Outcome argOutcome, const char* argReason);

        // Caller holds mutex. Removes continuation poses that have not started.
        // An empty chain removes every chain. A toast that has started stays in the map.
        std::vector<Pose> takeUnappliedRechat(const std::string& argChainId);

        // True while a started toast may need onPlayerUpdate. Written under mutex.
        std::atomic_bool observing{false};
        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::unordered_map<RE::FormID, Pose> poses;
        std::vector<RechatOffer> rechatOffers;
        // Moves when a chain or a reset drops continuation offers, so scheduled work can still be refused.
        std::atomic<std::uint64_t> rechatFence{0};
    };
}
