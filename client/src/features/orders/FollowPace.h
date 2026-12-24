// Set pace: while the managed listener holds a CHIM Follow or Follow Actor order, a direct line may offer
// set_pace with the paces it may switch to now (set_pace_options: walk, jog, run, default; never the current
// one). A later dialogue.action names one of them as result.set_pace {pace}. The game thread then changes the
// preferred speed of that order slot's own follow packages only (OrderQuest::setPace), never a shared or vanilla
// package and never an alias, and the order quest puts the speed back when the order ends or the game loads.
// A new line, a cancel or a dropped request forgets the offer (noteDirectLine); an action for an older line is
// cancelled with reason superseded. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/orders/OrderQuest.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    class FollowPace {
    public:
        // server.capabilities.set_pace, the integer flag, the option list and the action result.
        static constexpr auto CAPABILITY = "set_pace";
        static constexpr auto OPTIONS = "set_pace_options";
        static constexpr auto ACTION = "set_pace";
        static constexpr auto RESULT_FIELD = "set_pace";

        // The one FollowPace of the plugin.
        static FollowPace& get();

        // Game thread, for a direct line to argActor. True when the actor is managed and holds a CHIM follow
        // order; fills argOptions with the paces other than the current one and records the offer.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argOptions);

        // Any thread. A new line, a cancel or a dropped request forgets an offer that is not this line.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // The request of argChainId was not queued, so no action for it can be taken.
        void withdrawOffer(const std::string& argChainId);

        // Any thread. Load and disconnect forget the offer.
        void clear();

        // API worker. result.set_pace is exactly {pace}, one of the offered paces. The game thread checks the line,
        // the load and the order again before it changes the package.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // The wire word of a pace, and the pace of a wire word.
        static const char* word(OrderQuest::Pace argPace);
        static std::optional<OrderQuest::Pace> parse(const std::string& argWord);

    private:
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<OrderQuest::Pace> paces;
            std::optional<std::int64_t> acceptedMessageId;
        };

        FollowPace() = default;

        // Game thread: rechecks the line and the actor, then sets the pace and posts the receipt.
        void apply(std::int64_t argMessageId, const Offer& argOffer, OrderQuest::Pace argPace, std::optional<ActionReceipt> argReceipt);

        std::mutex mutex;
        std::optional<Offer> capturedOffer;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
    };
}
