// Come closer: a direct line may offer come_closer for the managed listener when that actor is loaded,
// awake and out of combat. The dialogue.action walks that NPC toward the player with the same bounded
// KeepOffsetFromActor Inspect uses, or, when an order slot takes it, with the CHIM Follow order. The slot is actor-scoped and shared; this action does not clear
// an offset Inspect still owns, and it does not add, remove or evaluate a package itself. Arrival is
// reported only after a fresh distance read. Nothing is saved.
// Move to (move_to) is the same walk toward one other nearby actor the line froze (move_to_targets): the
// same helper, slot and arrival check, with that actor as the target. A new line, a cancel or push-to-talk
// ends either walk through noteDirectLine().
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <chrono>
#include <vector>

namespace chim {
    // Offers the direct-line flag and runs one approach of the captured actor toward the player.
    class ComeCloser {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "come_closer";
        // dialogue.action name and the result field. The field is JSON true; the request flag is integer 1.
        static constexpr auto ACTION = "come_closer";
        static constexpr auto RESULT_FIELD = "come_closer";
        // move_to: health capability, integer flag, frozen target list, dialogue.action name and result field.
        static constexpr auto MOVE_CAPABILITY = "move_to";
        static constexpr auto MOVE_TARGETS = "move_to_targets";
        static constexpr auto MOVE_ACTION = "move_to";
        static constexpr auto MOVE_RESULT_FIELD = "move_to";
        // Farther than this the NPC walks. CHIM_Helpers.ComeCloser uses the same number. Once the NPC
        // is close (arrived), it gets a CHIM Wait order where it stands.
        static constexpr float WALK_DISTANCE = 250.0f;
        // An NPC on the Follow route gets the Wait order once it stands this close.
        static constexpr float WAIT_DISTANCE = 220.0f;
        // The longest an NPC follows before it is told to wait wherever it is.
        static constexpr auto FOLLOW_LIMIT = std::chrono::seconds(30);

        // The one ComeCloser of the plugin.
        static ComeCloser& get();

        // Game thread: true when argActor may be offered the flag on this direct line. Records the actor,
        // chain, load and capability generation a later action has to match.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread: the same actor gate, plus the nearby actors (not the player) argActor may walk to, from the
        // follow scan. Fills argTargets with {rid, name, player, distance} and records them for a later move_to.
        bool offerMove(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argTargets);

        // Game thread. The same eligibility as offer(), without replacing the direct-line offer.
        bool sceneEligible(RE::Actor& argActor, const LoadSession& argSession);

        // Game thread. Starts the approach for a scene line. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line, and releases
        // a walk from another chain when this action still owns that movement.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection,
            std::optional<std::uint64_t> argMoveConnection = std::nullopt);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result.action is come_closer and whose result field is JSON true.
        // argReceipt is set only when that message asked for an outcome report. The player is the target.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // API worker: a dialogue.action whose result.move_to is exactly {target_rid}, one actor this line froze.
        void onMoveAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread (CHIM_Functions.notifyComeCloser): the helper finished or stopped. Arrival is
        // measured here. A token that is not the live walk is ignored.
        void onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason);

        // Game thread: the actor died, entered bleedout or entered combat. Ends a walk for them.
        // The caller releases the offset only when this plugin still owns it.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and a walk that has not reported yet.
        void clear();

        // Game thread. Checks the exact walk after a Papyrus wait and before it issues movement.
        bool isCurrent(RE::Actor* actor, const std::string& token);

        // Game thread, every player update: an NPC that was given the CHIM Follow order to come
        // is switched to the Wait order once it stands within WAIT_DISTANCE, or after
        // FOLLOW_LIMIT. Returns at once when no NPC is on that route.
        void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

    private:
        enum class Block : std::uint8_t { Unavailable, Ineligible };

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

        // One actor a move_to line froze.
        struct MoveTarget {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
        };

        // The move_to offer: the come-closer offer fields plus the frozen targets.
        struct MoveOffer {
            Offer base;
            std::vector<MoveTarget> targets;
        };

        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string token;
            std::optional<ActionReceipt> receipt;
            // move_to: the frozen target and its handle. Zero for come_closer, whose target is the player.
            RE::FormID targetId = 0;
            std::uint32_t targetHandle = 0;
        };

        struct Walk {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::string token;
            std::optional<ActionReceipt> receipt;
            // move_to: the frozen target and its handle. Zero for come_closer, whose target is the player.
            RE::FormID targetId = 0;
            std::uint32_t targetHandle = 0;
        };

        ComeCloser() = default;

        // Game thread. nullopt is Block::Unavailable when the actor is not usable, Ineligible when the
        // actor is loaded but asleep, dead or in combat. argCharacterId 0 accepts the registered character.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Queues the recheck and the walk. Does not touch a package.
        void schedule(Pending argPending);

        // Game thread: rechecks the actor, then either measures a short gap or starts the bounded walk.
        void start(const Pending& argPending);

        // The capability generation a walk was started under: move_to or come_closer.
        static std::optional<std::uint64_t> generationOf(bool argMove);

        // Game thread: the live target of a walk, the player for come_closer. Null when it cannot be used now.
        static RE::Actor* targetOf(RE::FormID argTargetId, std::uint32_t argTargetHandle);

        // Posts or drops argWalk's receipt once. reason arrived is applied only when argArrived is set.
        static void finish(Walk argWalk, const char* argReason, bool argArrived);

        // Game thread, caller does not hold mutex. Queues a clear when argToken still owns an offset.
        static void releaseToken(RE::FormID argActorId, const std::string& argToken);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<std::uint64_t> activeMoveConnection;
        std::optional<MoveOffer> capturedMoveOffer;
        std::unordered_map<RE::FormID, Walk> walks;

        // An NPC given the Follow order. A new line does not end it: the NPC still has to stop. Another
        // order given to that NPC does.
        struct FollowRoute {
            Walk walk;
            std::chrono::steady_clock::time_point deadline;
        };
        std::vector<FollowRoute> follows;

        // Game thread. True when argActor is in or entering or leaving furniture (not sleeping).
        static bool seated(RE::Actor& argActor);
    };
}
