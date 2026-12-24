// Give item: a direct line may offer give_item_to when the giver has at least one plain
// non-gold stack and at least one exposed recipient. The recipient rows match give gold.
// The stacks are base_rid, name and count from the same plain-stack read a purchase uses.
// The dialogue.action names one exposed recipient, one exposed base and a count no higher
// than that stack. The player and a nearby NPC receive it once, with no prompt. A farther
// NPC walks on the shared approach slot, and only when that slot is free, then the same
// transfer runs. Nothing is saved. See docs/design/dialogue-actions.md.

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
    // Offers the direct-line flag and gives one captured plain stack to one captured actor.
    class GiveItemTo {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "give_item_to";
        // dialogue.action name and the result object. The request flag is the integer 1.
        static constexpr auto ACTION = "give_item_to";
        static constexpr auto RESULT_FIELD = "give_item_to";
        // The actors this line exposed. The action may name only one rid from this array.
        static constexpr auto RECIPIENTS = "give_item_recipients";
        // The plain stacks this line exposed. The action may name only one base_rid from this array.
        static constexpr auto STACKS = "give_item_stacks";
        // Donor search radius, in game units, measured from the giving NPC.
        static constexpr float CANDIDATE_RANGE = 2048.0f;
        // Close enough for one transfer. A farther NPC uses the shared approach slot.
        static constexpr float TRANSFER_DISTANCE = 512.0f;
        // How many plain stacks one line may name. Later names are left out.
        static constexpr std::size_t MAX_STACKS = 64;

        // The one GiveItemTo of the plugin.
        static GiveItemTo& get();

        // Game thread. True when argActor may offer the flag. argInventory is that line's listener
        // inventory, used for the owner rid. On success argRecipients and argStacks are the exposure arrays.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            const nlohmann::json& argInventory, nlohmann::json& argRecipients, nlohmann::json& argStacks);

        // Game thread. A direct line moved on. Drops a captured offer that is not this line, and ends
        // a walk from another chain. A connection is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A dialogue.action whose result.give_item_to is exactly recipient_rid, base_rid and amount.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread. The approach helper finished or stopped. A token that is not the live walk is ignored.
        void onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason);

        // Game thread. True while this walk still owns argActor and argToken.
        bool isCurrent(RE::Actor* argActor, const std::string& argToken);

        // Game thread. True while argToken is the walk this action still holds, whatever the actor pointer is.
        bool ownsWalk(const std::string& argToken);

        // Game thread. The giving actor or the recipient died, entered bleedout or entered combat.
        void onActorLost(RE::FormID argActorId);

        // Any thread. A load or a new game drops the offer and a walk that has not reported yet.
        void clear();

    private:
        // One actor the line exposed. player is true only for the player.
        struct Recipient {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
            std::string name;
            bool player = false;
            float distance = 0.0f;
        };

        // One plain stack the line exposed. Gold is never stored here.
        struct Stack {
            RE::FormID formId = 0;
            std::string baseRid;
            std::string name;
            std::int32_t count = 0;
        };

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag, including the stacks and recipients it exposed.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string giverName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<Recipient> recipients;
            std::vector<Stack> stacks;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied before the game-thread attempt.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string giverName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::int32_t amount = 0;
            Recipient recipient;
            Stack stack;
            std::string token;
            std::optional<ActionReceipt> receipt;
        };

        // A distant NPC gift that has taken the approach slot, or is about to.
        struct Walk {
            Pending pending;
        };

        GiveItemTo() = default;

        enum class Block : std::uint8_t { Unavailable, Ineligible };

        // Game thread. nullopt is Unavailable when the actor cannot be used, Ineligible when the actor
        // is loaded but asleep, dead or in combat. argCharacterId 0 accepts the registered character.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Game thread. The player and the unique nearby NPCs, in the same shape as a gold gift.
        bool collectRecipients(RE::Actor& argActor, std::vector<Recipient>& argRecipients, nlohmann::json& argExposure);

        // Game thread. Plain non-gold stacks, at most MAX_STACKS, each proved before it is listed.
        bool collectStacks(RE::Actor& argActor, std::vector<Stack>& argStacks, nlohmann::json& argExposure);

        // Queues the recheck. Does not move an item on the API worker.
        void schedule(Pending argPending);

        // Game thread. Rechecks the captured actors, then transfers or starts the walk.
        void start(Pending argPending);

        // Game thread. Rechecks both handles, the form and the plain stacks, then one RemoveItem.
        // Reports item_transferred only when both sides moved by exactly argPending.amount.
        void transfer(Pending argPending);

        // Posts or drops argPending's receipt once.
        static void finish(Pending argPending, ActionReceipts::Outcome argOutcome, const char* argReason, bool argApplied);

        // Game thread. Queues a clear when argToken still owns an offset.
        static void releaseToken(RE::FormID argActorId, const std::string& argToken);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Walk> walk;
    };
}
