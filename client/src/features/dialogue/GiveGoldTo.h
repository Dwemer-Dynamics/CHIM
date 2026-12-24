// Give gold: a direct line may offer give_gold_to when that line's listener inventory already
// knows a positive Gold001 total. The same line names the player and each unique nearby NPC
// inside 2048 units. The dialogue.action may name only one of those actors and the captured
// amount. An NPC within 512 receives it once, with no prompt. A farther NPC walks on the shared
// approach slot, and only when that slot is free. The player is asked with the game's Yes/No
// box. Gold moves once, and only a matching drop and rise is reported. Nothing is saved.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Offers the direct-line flag and gives one captured amount of Gold001 to one captured actor.
    class GiveGoldTo {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "give_gold_to";
        // dialogue.action name and the result object. The request flag is the integer 1.
        static constexpr auto ACTION = "give_gold_to";
        static constexpr auto RESULT_FIELD = "give_gold_to";
        // The actors this line exposed. The action may name only one rid from this array.
        static constexpr auto RECIPIENTS = "give_gold_recipients";
        // Donor search radius, in game units, measured from the giving NPC.
        static constexpr float CANDIDATE_RANGE = 2048.0f;
        // Close enough for one transfer. A farther NPC uses the shared approach slot.
        static constexpr float TRANSFER_DISTANCE = 512.0f;
        // How long the Yes/No box may wait for a free screen, then for an answer.
        static constexpr auto CONFIRM_WAIT = std::chrono::seconds(60);

        // The one GiveGoldTo of the plugin.
        static GiveGoldTo& get();

        // Game thread. True when argActor may offer the flag. argInventory is that line's listener
        // inventory. On success argRecipients is the exposure array and the frozen recipient set.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            const nlohmann::json& argInventory, nlohmann::json& argRecipients);

        // Game thread. A direct line moved on. Drops a captured offer that is not this line, and ends
        // a walk or a box from another chain. A connection is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A dialogue.action whose result.give_gold_to is exactly recipient_rid and amount.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread. The approach helper finished or stopped. A token that is not the live walk is ignored.
        void onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason);

        // Game thread. True while this walk still owns argActor and argToken.
        bool isCurrent(RE::Actor* argActor, const std::string& argToken);

        // Game thread. The giving actor or the recipient died, entered bleedout or entered combat.
        void onActorLost(RE::FormID argActorId);

        // Game thread, from the player update. Shows a waiting box when the screen is free, expires it,
        // and applies one matching answer. Returns at once when nothing is waiting.
        void onPlayerUpdate();

        // UI thread. Stores one button index for the game thread. A second answer is ignored.
        void queueAnswer(std::uint64_t argToken, std::uint64_t argBoxEpoch, std::int32_t argButton);

        // Any thread. A load or a new game drops the offer, a walk and a box that has not reported yet.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // One actor the line exposed. player is true only for the player.
        struct Recipient {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
            std::string name;
            bool player = false;
            float distance = 0.0f;
        };

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag, including the gold and recipients it exposed.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string giverName;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::int32_t knownGold = 0;
            std::vector<Recipient> recipients;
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
            std::int32_t knownGold = 0;
            std::int32_t amount = 0;
            Recipient recipient;
            std::string token;
            std::optional<ActionReceipt> receipt;
        };

        // A distant NPC gift that has taken the approach slot, or is about to.
        struct Walk {
            Pending pending;
        };

        // The player's Yes/No box for one captured amount.
        struct Prompt {
            Pending pending;
            std::uint64_t token = 0;
            std::uint64_t boxEpoch = 0;
            bool shown = false;
            Clock::time_point deadline;
        };

        // One button press copied off the menu thread.
        struct Answer {
            std::uint64_t token = 0;
            std::uint64_t boxEpoch = 0;
            std::int32_t button = 0;
        };

        GiveGoldTo() = default;

        enum class Block : std::uint8_t { Unavailable, Ineligible };

        // Game thread. nullopt is Unavailable when the actor cannot be used, Ineligible when the actor
        // is loaded but asleep, dead or in combat. argCharacterId 0 accepts the registered character.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Queues the recheck. Does not move gold on the API worker.
        void schedule(Pending argPending);

        // Game thread. Rechecks the captured actors, then transfers, asks the player, or starts the walk.
        void start(Pending argPending);

        // Game thread. Queues the shared Yes/No path for a bound gift.
        void confirm(Pending argPending);

        // Game thread. One RemoveItem, then a fresh read of both totals. Reports gold_transferred only
        // when both sides moved by argPending.amount. Does not move gold a second time.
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
        std::optional<Prompt> prompt;
        std::optional<Answer> answer;
        std::uint64_t nextToken = 0;
    };
}
