// Open inventory and accept gift: a direct line may offer open_inventory and accept_gift for the
// managed listener. The dialogue.action asks that same actor to open one donor menu. accept_gift
// calls ShowGiftMenu(true, None, false, false). open_inventory calls OpenInventory(true) only when
// the actor is a player teammate and CurrentFollowerFaction 0005C84E rank is at least 0; otherwise
// it calls ShowBarterMenu(). Success is one fresh game-thread witness of that menu on the same
// handle, FormID and load, and NPC mode for ContainerMenu. Item transfers stay with ItemEvents.
// Nothing is saved. See docs/design/dialogue-actions.md.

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
#include <unordered_map>

namespace chim {
    // Offers the two direct-line flags and opens one donor menu for the captured actor.
    class OpenInventory {
    public:
        // Health capabilities and the integer flags on a direct player line. Each is read on its own.
        static constexpr auto OPEN_CAPABILITY = "open_inventory";
        static constexpr auto GIFT_CAPABILITY = "accept_gift";
        // dialogue.action names and the result fields. Each field is JSON true; each request flag is integer 1.
        static constexpr auto OPEN_ACTION = "open_inventory";
        static constexpr auto GIFT_ACTION = "accept_gift";
        static constexpr auto OPEN_RESULT = "open_inventory";
        static constexpr auto GIFT_RESULT = "accept_gift";
        // Straight position distance. Greater than this returns before Papyrus and does not stamp the throttle.
        static constexpr float REACH = 1000.0f;
        // Shared by both actions, per actor, for this load only. A refusal inside the window does not move it.
        static constexpr auto THROTTLE = std::chrono::milliseconds(2500);
        // How long a matching menu open may still belong to the request. Checked from the menu event,
        // the player update and a later direct line, so a missing open still expires.
        static constexpr auto OBSERVATION_WINDOW = std::chrono::seconds(15);
        // Papyrus kind values. The helper performs only the kind the claim accepts.
        static constexpr std::int32_t KIND_BARTER = 0;
        static constexpr std::int32_t KIND_CONTAINER = 1;
        static constexpr std::int32_t KIND_GIFT = 2;

        // The one OpenInventory of the plugin.
        static OpenInventory& get();

        // Game thread: true when argActor may be offered that flag on this direct line. Records the actor,
        // chain, load and capability generation a later action has to match. argGift selects accept_gift.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            bool argGift);

        // Game thread. The same eligibility as offer(), without replacing the direct-line offer.
        bool sceneEligible(RE::Actor& argActor, const LoadSession& argSession, bool argGift);

        // Game thread. Opens the inventory or gift menu for a scene line. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, bool argGift, std::optional<ActionReceipt> argReceipt);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line. A menu already
        // requested keeps waiting for its open. A connection is set only while that line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argOpenConnection,
            std::optional<std::uint64_t> argGiftConnection);

        // Any thread: the direct line was not queued, so its offers must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result field for argGift is JSON true.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt, bool argGift);

        // Menu thread or game thread. Copies the menu name. The handle, FormID and container mode are
        // read only on the game thread, and only for an open that arrived after the claim.
        void onMenu(std::string argMenuName, bool argOpening);

        // Game thread, from the existing player update. Expires a watch whose window ended even when no
        // menu event and no later line arrived. Returns at once when nothing is waiting.
        void onPlayerUpdate();

        // Game thread: the watched actor died or entered bleedout before the menu was witnessed.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offers, the throttle and a menu still waiting.
        void clear();

        // Any thread. CHIM_Helpers calls this once, immediately before the donor menu call.
        // True only for the token just issued for argNpc and argKind. A false result must not open a menu.
        // Off the game thread only the state checks and the actor's FormID are compared; request() read the
        // actor, reach and busy menus on the game thread just before it queued the helper.
        bool begin(RE::Actor* argNpc, std::int32_t argKind, const std::string& argToken);

        // Game thread. True when an item menu, the console or a load already owns the screen.
        // The training menu is not one of these, so an open gift or inventory check is unchanged.
        static bool menuBusy();

        // Reserves the single stock-menu open for a caller other than inventory or gift.
        // False when a watch is recorded or the slot is already held. An expired watch is closed
        // first, and that closure is reported. The caller releases a true result with releaseMenuSlot.
        bool tryClaimMenuSlot();

        // Drops a hold from tryClaimMenuSlot. An inventory or gift watch is left as it is.
        void releaseMenuSlot();

    private:
        using Clock = std::chrono::steady_clock;

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried one of the flags.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            bool gift = false;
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
            bool gift = false;
            const char* action = nullptr;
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
            bool gift = false;
            const char* action = nullptr;
            std::int32_t kind = KIND_BARTER;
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
            const char* action = nullptr;
            const char* reason = nullptr;
            std::optional<ActionReceipt> receipt;
        };

        OpenInventory() = default;

        // Game thread. Returns nullopt when the managed actor is unavailable or out of reach.
        // An argCharacterId of 0 accepts the character in the registry.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId);

        // Game thread. True when the actor is within REACH of the player. A missing player is not in reach.
        static bool withinReach(const RE::Actor& argActor);

        // Caller holds mutex. True when argActorId was stamped inside THROTTLE. Does not move the stamp.
        bool throttledLocked(RE::FormID argActorId, Clock::time_point argNow) const;

        // Caller holds mutex. Records argNow for argActorId. Drops the oldest stamp past the retained bound.
        void stampLocked(RE::FormID argActorId, Clock::time_point argNow);

        // Caller holds mutex. Takes a watch whose window or load has already ended.
        Ended expireLocked(Clock::time_point argNow);

        // Caller holds mutex. argEnded receives the watch when it is still this message and not yet applied.
        void takeLocked(Ended& argEnded, const char* argReason);

        // Queues the recheck and the helper. Does not open a menu on the API worker.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured actor, then queues the one helper call.
        void request(Pending argPending);

        // Game thread. Reads the menu named by the open event. One matching target applies once.
        void witness();

        // Posts argReceipt when it is set. A load uses discard instead.
        static void finish(Ended argEnded);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeOpenConnection;
        std::optional<std::uint64_t> activeGiftConnection;
        std::optional<Offer> openOffer;
        std::optional<Offer> giftOffer;
        std::optional<Watch> watch;
        std::unordered_map<RE::FormID, Clock::time_point> stamps;
        // Set while a watch exists, so the player update can return without taking the lock.
        std::atomic_bool observing{false};
        // Set while another stock menu action holds the open. Inventory and gift do not set it.
        bool slotHeld = false;
    };
}
