// Pick up item: on a direct line the plugin lists the loose world objects the answering NPC can see near it
// (pick_up_item_targets) and may be offered pick_up_item. The dialogue.action names one of those references.
// The NPC walks to it (a seated NPC gets up first), plays IdleTake and the reference goes into its inventory.
// The outcome is reported as an action receipt. Nothing is saved. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Offers the loose objects near the answering NPC on a direct line and moves the chosen one into its inventory.
    class PickUpItem {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "pick_up_item";
        // The request list [{rid, name, distance}] naming the offered references.
        static constexpr auto TARGETS = "pick_up_item_targets";
        // dialogue.action name and its result object {item_rid}.
        static constexpr auto ACTION = "pick_up_item";
        static constexpr auto RESULT_FIELD = "pick_up_item";
        // The answering NPC must be this close to the player for the line to offer it, in game units.
        static constexpr float CANDIDATE_RANGE = 2048.0f;
        // The object must still lie this close to the NPC when the walk starts.
        static constexpr float ITEM_RANGE = 1024.0f;
        // The NPC must end this close to the object to pick it up. CHIM_Helpers walks when farther than 128.
        static constexpr float PICK_DISTANCE = 300.0f;
        // The most objects one line lists. The server refuses a longer list.
        static constexpr std::size_t MAX_TARGETS = 12;

        // The one PickUpItem of the plugin.
        static PickUpItem& get();

        // Game thread. True when argActor may pick up at least one loose object near it. On success argTargets
        // is the request list [{rid, name, distance}] and the offer is captured for argChainId.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argTargets);

        // Game thread. A direct line moved on. Drops a captured offer that is not this line, and ends a
        // pick-up from another chain. A connection is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A dialogue.action whose result.pick_up_item is exactly {item_rid}. argReceipt is set only
        // when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread. The helper finished or stopped. "arrived" means the walk ended and the take animation played.
        void onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason);

        // Any thread. True while argToken is the pick-up this action still runs for argActor.
        bool isCurrent(RE::Actor* argActor, const std::string& argToken);

        // Game thread. The NPC died, entered bleedout or entered combat.
        void onActorLost(RE::FormID argActorId);

        // Any thread. A load or a new game drops the offer and a pick-up that has not finished.
        void clear();

    private:
        // One offered reference, as the direct line captured it.
        struct Item {
            RE::FormID itemId = 0;
            std::uint32_t itemHandle = 0;
            RE::FormID baseId = 0;
            std::string rid;
            std::string name;
        };

        // The direct line that carried the flag, and the references it offered.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string npcName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<Item> items;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted pick-up, copied before the game-thread attempt.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string npcName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            Item item;
            std::string token;
            std::optional<ActionReceipt> receipt;
        };

        PickUpItem() = default;

        // Game thread. The managed, awake, living NPC not in combat, or nothing. argCharacterId 0 accepts
        // the registered character. argHandle receives the actor's native handle.
        static std::optional<std::int64_t> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
            std::uint32_t& argHandle);

        // Game thread. The captured reference while it is still that loose object, enabled, loaded, in argNpc's
        // cell and within ITEM_RANGE of argNpc. Null otherwise.
        static RE::TESObjectREFR* liveItem(const Item& argItem, RE::Actor& argNpc);

        // Queues start() on the game thread. Does not touch the game on the API worker.
        void schedule(Pending argPending);

        // Game thread. Rechecks the NPC and the object, then runs the helper (walk if needed, then IdleTake).
        void start(Pending argPending);

        // Game thread. Rechecks everything and moves the reference into the NPC's inventory.
        void pickUp(Pending argPending);

        // Logs the outcome once, posts the receipt and shows a notice when the object moved.
        static void finish(Pending argPending, const char* argReason, bool argApplied);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> running;
    };
}
