// Targeted follow. A direct line may list the actors the giver can follow, and a later dialogue.action
// names one of them by rid. Another actor is followed with the follow-actor package and alias 1.
// An explicit player target uses the existing Follow Player route and keeps the targeted action receipt.
// The order then lives in a companion-order slot.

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
    class FollowActor {
    public:
        // server.capabilities.follow_actor, the integer flag, the target list and the action result.
        static constexpr auto CAPABILITY = "follow_actor";
        static constexpr auto TARGETS = "follow_actor_targets";
        static constexpr auto ACTION = "follow_actor";
        static constexpr auto RESULT_FIELD = "follow_actor";
        // The donor measures this distance from the giver. Nothing farther is listed or bound.
        static constexpr float RANGE = 1024.0f;
        // Loaded high-process actors kept after the player, nearest first. The scan does not walk the cell.
        static constexpr std::size_t MAX_NPC_TARGETS = 32;

        // The one FollowActor of the plugin.
        static FollowActor& get();

        // One actor from the same nearby scan a direct line exposes. distance is the raw game-unit gap.
        struct SceneRow {
            RE::FormID    formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string   rid;
            std::string   name;
            bool          player = false;
            float         distance = 0.0f;
        };

        // Game thread, for a direct line whose listener can already take a companion order. Fills
        // argTargets with {rid, name, player, distance} and keeps the live handles. True when at least
        // one target was listed. argNpcTargets is false when the loaded plugin has no follow-actor package,
        // so only the player can be listed for the existing player-follow route.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            bool argNpcTargets, nlohmann::json& argTargets);

        // Game thread. The same scan as offer(), measured from argActor. Does not replace the direct-line offer.
        // argRows is the player when in range, then other actors nearest first.
        void sceneRows(RE::Actor& argActor, bool argNpcTargets, std::vector<SceneRow>& argRows);

        // Game thread. Loaded adult actors hostile to argActor or to the player, farther than RANGE and within
        // argRange of argActor, nearest first, at most argLimit. Combat attack adds them after sceneRows().
        void hostileRows(RE::Actor& argActor, float argRange, std::size_t argLimit, std::vector<SceneRow>& argRows);

        // Any thread. A new line, a cancel or a dropped request forgets the exposed targets. An order
        // already queued is dropped by CompanionOrders.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // The request of argChainId was not queued, so no action for it can be taken.
        void withdrawOffer(const std::string& argChainId);

        // Any thread. Load and disconnect forget the exposed targets. A queued order is ended separately.
        void clear();

        // API worker. result.follow_actor is exactly {target_rid}. The captured handle is queued for the
        // player update, which checks the turn, the load and the target again before it changes the quest.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

    private:
        // One actor the line exposed. player is true only for the player.
        struct Target {
            RE::FormID formId = 0;
            RE::ObjectRefHandle handle;
            std::string rid;
            std::string name;
            bool player = false;
            float distance = 0.0f;
        };

        // The direct line that carried the flag, and the targets it exposed.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            RE::ObjectRefHandle actor;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::uint64_t fence = 0;
            std::chrono::steady_clock::time_point expiresAt;
            std::vector<Target> targets;
            std::optional<std::int64_t> acceptedMessageId;
        };

        FollowActor() = default;

        // Game thread. Loaded actors within RANGE of argActor. The player is first when in range.
        std::vector<Target> scan(RE::Actor& argActor, bool argNpcTargets);

        std::mutex mutex;
        std::optional<Offer> capturedOffer;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
    };
}
