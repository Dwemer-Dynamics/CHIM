// Take held item: while the player holds a world object (the grab key on SE/AE, a hand through HIGGS on
// VR), a direct line tells the server what it is and may offer take_held_item. The dialogue.action names
// only the captured reference. The NPC walks to the player if needed (the shared approach slot), plays
// IdleTake and the reference goes into its inventory. On VR an object still in the player's hand is
// not pulled out of it: the NPC waits a few seconds for the hand to let go. A receipt-marked action
// reports one outcome: applied item_transferred once the item is seen in the NPC's inventory. Nothing is
// saved. See docs/design/dialogue-actions.md and docs/design/vr.md.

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
    // Offers the held reference on a direct line and moves that one reference to the answering NPC.
    class TakeHeldItem {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "take_held_item";
        // The request object {rid, name} naming the held reference.
        static constexpr auto FIELD = "held_item";
        // dialogue.action name and its result object {item_rid}.
        static constexpr auto ACTION = "take_held_item";
        static constexpr auto RESULT_FIELD = "take_held_item";
        // The answering NPC must be this close to the player for the line to offer it, in game units.
        static constexpr float CANDIDATE_RANGE = 2048.0f;
        // Farther than this the helper walks the NPC toward the player first. It stops at 160.
        static constexpr float WALK_DISTANCE = 200.0f;
        // The NPC must end this close to the player to take the item.
        static constexpr float TAKE_DISTANCE = 300.0f;
        // A dropped item still counts while it lies this close to the player.
        static constexpr float ITEM_RANGE = 512.0f;
        // On VR, how long the NPC waits for the player's hand to let go of the item.
        static constexpr auto RELEASE_WAIT = std::chrono::seconds(8);

        // The one TakeHeldItem of the plugin.
        static TakeHeldItem& get();

        // Only the handle crosses the voice worker. A hand swap can retain the same object.
        static RE::ObjectRefHandle captureHeldItem();

        // Game thread. True when the player holds a takeable object and argActor may take it. On success
        // argHeld is the request object {rid, name} and the offer is captured for argChainId.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            const std::optional<RE::ObjectRefHandle>& argHeldAtStart,
            nlohmann::json& argHeld);

        // Game thread. A direct line moved on. Drops a captured offer that is not this line, and ends a
        // take from another chain. A connection is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A dialogue.action whose result.take_held_item is exactly {item_rid}. argReceipt is set
        // only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread. The helper finished or stopped. "arrived" means the take animation played.
        void onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason);

        // Any thread. True while argToken is the take this action still runs for argActor.
        bool isCurrent(RE::Actor* argActor, const std::string& argToken);

        // Game thread, from the player update. A VR take waiting for the hand to let go is taken once it has,
        // and ends as still_held when RELEASE_WAIT runs out. Returns at once when none waits.
        void onPlayerUpdate();

        // Game thread. The taking NPC died, entered bleedout or entered combat.
        void onActorLost(RE::FormID argActorId);

        // Game thread, once per direct line to argActorId. True when that NPC took the held item since the last line
        // to it, within JUST_TOOK: thanking the player for it must not open the gift menu. Asking clears it.
        bool consumeJustTook(RE::FormID argActorId);

        // Any thread. A load or a new game drops the offer and a take that has not finished.
        void clear();

    private:
        // How long after a take the next line still counts as talking about that item.
        static constexpr std::chrono::seconds JUST_TOOK{120};

        // The direct line that carried the flag, and the reference it exposed.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string npcName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID itemId = 0;
            std::uint32_t itemHandle = 0;
            RE::FormID baseId = 0;
            std::string itemRid;
            std::string itemName;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted take, copied before the game-thread attempt.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string npcName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID itemId = 0;
            std::uint32_t itemHandle = 0;
            RE::FormID baseId = 0;
            std::string itemName;
            std::string token;
            std::optional<ActionReceipt> receipt;
        };

        TakeHeldItem() = default;

        // Game thread. The managed, awake, living NPC not in combat, or nothing. argCharacterId 0 accepts
        // the registered character. argHandle receives the actor's native handle.
        static std::optional<std::int64_t> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
            std::uint32_t& argHandle);

        // Game thread. The captured reference while it is still that object, enabled, in the player's cell
        // and within ITEM_RANGE of the player. Null otherwise.
        static RE::TESObjectREFR* liveItem(RE::FormID argItemId, std::uint32_t argHandle, RE::FormID argBaseId);

        // Queues start() on the game thread. Does not touch the game on the API worker.
        void schedule(Pending argPending);

        // Game thread. Rechecks the NPC and the item, then runs the helper (walk if needed, then IdleTake).
        void start(Pending argPending);

        // Game thread. Rechecks everything, releases the player's grab and moves the reference. On VR an item
        // still in the player's hand is parked in releaseWait instead, unless argAfterRelease says the wait is over.
        void take(Pending argPending, bool argAfterRelease = false);

        // Logs the outcome once, shows a notice when the item moved and posts the take's receipt, if it has one.
        static void finish(const Pending& argPending, const char* argReason, bool argApplied);

        // Game thread. Queues a clear when argToken still owns an approach offset.
        static void releaseToken(RE::FormID argActorId, const std::string& argToken);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        // The NPC that last took a held item, until the next line to it, and when. 0 for none.
        RE::FormID justTookActor = 0;
        std::chrono::steady_clock::time_point justTookAt{};
        std::optional<Pending> running;
        // VR only: a take whose NPC has arrived while the item was still in the player's hand, and its deadline.
        std::optional<Pending> releaseWait;
        std::chrono::steady_clock::time_point releaseDeadline;
        // Set while releaseWait holds a take, so the player update returns at once otherwise.
        std::atomic_bool waitingForRelease{false};
    };
}
