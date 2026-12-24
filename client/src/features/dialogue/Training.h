// Training: a direct line may offer training when the managed listener's class trains a skill.
// The dialogue.action asks that same actor to open the stock training menu. The helper is
// CHIM_Helpers.ShowTrainingMenu. It calls beginTraining and, only when that returns true,
// Game.ShowTrainingMenu(actor). Applied is one fresh Training Menu open whose trainer resolves
// to the captured FormID and handle. The game owns the skill change and the fee. Nothing is saved.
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

namespace chim {
    // Offers the direct-line flag and opens the stock training menu for the captured trainer.
    class Training {
    public:
        // Health capability and the integer flag on a direct player line. Each is read on its own.
        static constexpr auto CAPABILITY = "training";
        // dialogue.action name and the result field. The field is JSON true; the request flag is integer 1.
        static constexpr auto ACTION = "training";
        static constexpr auto RESULT_FIELD = "training";
        // How long a matching menu open may still belong to the request. This is the wait used by the
        // other stock menu witness. It is not a cooldown between requests.
        static constexpr auto OBSERVATION_WINDOW = std::chrono::seconds(15);

        // The one Training of the plugin.
        static Training& get();

        // Game thread: true when argActor may be offered the flag on this direct line. Records the actor,
        // chain, load and capability generation a later action has to match. The class must train a skill.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread. The same eligibility as offer(), without replacing the direct-line offer.
        bool sceneEligible(RE::Actor& argActor, const LoadSession& argSession);

        // Game thread. Opens training for a scene line. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line. A menu already
        // requested keeps waiting for its open. A connection is set only while that line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result field is JSON true and whose result has no other field.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Menu thread or game thread. Copies the menu name. The trainer is read only on the game thread,
        // and only for an open that arrived after the claim.
        void onMenu(std::string argMenuName, bool argOpening);

        // Game thread, from the existing player update. Expires a watch whose window ended even when no
        // menu event and no later line arrived. Returns at once when nothing is waiting.
        void onPlayerUpdate();

        // Game thread: the watched actor died or entered bleedout before the menu was witnessed.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and a menu still waiting, and releases the
        // stock-menu slot.
        void clear();

        // Any thread. CHIM_Helpers calls this once, immediately before Game.ShowTrainingMenu.
        // True only for the token just issued for argNpc. A false result must not open a menu.
        // Off the game thread only the state checks and the trainer's FormID are compared; request() read the
        // trainer and the open menus on the game thread just before it queued the helper.
        bool begin(RE::Actor* argNpc, const std::string& argToken);

    private:
        using Clock = std::chrono::steady_clock;

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag.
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

        // One accepted action, copied onto the game thread before the helper is queued.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<ActionReceipt> receipt;
        };

        // A menu already requested, waiting for one matching open or a cancel.
        struct Watch {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string menuName;
            std::string token;
            std::optional<ActionReceipt> receipt;
            Clock::time_point until;
            bool issued = false;
            bool opened = false;
            std::uint8_t witnessPasses = 0;
        };

        // A watch the caller took off the record. applied is true only for a witnessed menu.
        struct Ended {
            bool taken = false;
            bool applied = false;
            std::int64_t messageId = 0;
            RE::FormID actorId = 0;
            const char* reason = nullptr;
            std::optional<ActionReceipt> receipt;
        };

        Training() = default;

        // Game thread. Returns nullopt when the actor is not this load's managed living trainer.
        // An argCharacterId of 0 accepts the character in the registry. Distance is not read.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId);

        // Caller holds mutex. Takes a watch whose window or load has already ended.
        Ended expireLocked(Clock::time_point argNow);

        // Caller holds mutex. argEnded receives the watch when it is still recorded.
        void takeLocked(Ended& argEnded, const char* argReason);

        // Queues the recheck and the helper. Does not open a menu on the API worker.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured trainer, then queues the one helper call.
        void request(Pending argPending);

        // Game thread. Reads the trainer on the live Training Menu. One matching trainer applies once.
        void witness();

        // Posts argReceipt when it is set. A load uses discard instead. Releases the stock-menu slot
        // when the watch was taken.
        void finish(Ended argEnded);

        // Drops the stock-menu hold when this action still has it.
        void releaseHold();

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Watch> watch;
        // Set while a watch exists, so the player update can return without taking the lock.
        std::atomic_bool observing{false};
        // Set after the stock-menu slot is reserved, until the witness ends or the request is refused.
        bool holdingSlot = false;
    };
}
