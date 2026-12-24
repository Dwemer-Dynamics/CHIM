// The game side of NPC plan steps that the schedule slot cannot carry: follow_player, approach and give.
// The server's npc-plan worker sends npc_plan.step.apply with a step's operation token, then polls
// npc_plan.step.status until it answers "done" or "failed", and ends it with npc_plan.step.release.
// approach and give walk the NPC to a named actor near it (or the player) with a plan-owned CHIM order package: Follow
// for the player, Follow Actor for an actor within FollowActor::RANGE. The package stands a seated NPC up and walks it
// over; arrival is measured here on each status call. An NPC still seated GET_UP_AFTER into the walk gets the game's
// get-up package. A farther actor is refused at apply (target_too_far), and an NPC and target on two sides of a load
// door fail the step at once (target_other_cell). A walk
// whose order could not be queued or
// did not take effect within ORDER_LIMIT, is walked on the shared approach offset (ActorApproach, purpose Plan) by
// CHIM_Helpers.PlanApproach, after a seated NPC was stood up by a plan-owned Follow order. give then hands over an
// item the NPC carries, or a written note named with its title (BglLetterNotes keeps its text), and is
// done once the recipient holds it. follow_player queues the CHIM Follow order as the player's own
// (CompanionOrders::queuePlanFollow) and is done once that order has held for FOLLOW_SETTLE; it stays after the plan.
// An order ended within that time (an ambient scene, combat or the player took the NPC: actor_taken_over, as for a
// Follow given in dialogue) fails the step with follow_not_held, so the server's on_fail decides.
// Plan-owned orders are quiet when refused, left out of saves, and ended directly (CompanionOrders::endPlanOrder)
// on arrival, failure and release, whatever the player's distance. An NPC holding an order the player or a reply
// gave (Wait, Sit, Sleep, Follow Actor, or Follow when the walk is not to the player) is not walked: approach and give
// are refused, or fail, with player_order_held, so the server's on_fail decides and the order is kept. The player's
// Follow carries a walk to the player as it is.
// Limit: a PathToReference that PlanApproach already started (to the marker beside the target, or to the target)
// cannot be stopped; release clears the offset, and the path runs until it arrives or fails.
// An NPC script's approach may name a world object instead (target_ref, a form): the NPC is stood up as above and
// walked there by CHIM_Helpers.PlanWalkTo (PathToReference), done within APPROACH_DISTANCE; that path cannot be stopped
// either. A follower's own follow package outranks PathToReference, so a follower is walked there by a plan-owned order
// whose point is placed beside the object (CompanionOrders::queuePlanWalkTo); its package starts with Travel to that
// point, which stands a seated follower up and walks it as the Sit package does. It takes a script's Sit over, leaves
// a wait the player gave (WaitingForPlayer) alone, and ends on arrival or release, so the follower follows again. A
// follower whose order could not be queued, did not take effect within ORDER_LIMIT, or did not bring it PROGRESS_DISTANCE
// nearer within PROGRESS_LIMIT is only got up (InitiateGetUpPackage) and walked by PlanWalkTo, never given the Follow
// order, so a wait the player gave stays; when that does not bring it nearer either, the step fails (no_progress). An NPC script's sit (target_ref, furniture with a free sitting marker) queues a plan-owned Sit order on that
// one seat (CompanionOrders::queuePlanSit) and is done once the NPC sits there; it fails when the order was refused or
// ended first (not_seated). The NPC stays seated after done, until the server releases the step: the order ends and
// the NPC gets up. A newer sit of the same NPC takes the order over, so releasing the older one changes nothing.
// A player follower is refused (player_teammate), except for a sit, an approach to an object, and an approach to the
// player, which its own follow package carries out: no walk is issued, and it is done once near. Steps live only in
// memory, one per token, and a load drops them all. Everything runs on the game thread.
// See server/managers/NpcPlanManager/README.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <unordered_map>

namespace chim {
    // Answers npc_plan.step.apply, npc_plan.step.status and npc_plan.step.release.
    class NpcPlanRpc {
    public:
        static constexpr auto APPLY_METHOD = "npc_plan.step.apply";
        static constexpr auto STATUS_METHOD = "npc_plan.step.status";
        static constexpr auto RELEASE_METHOD = "npc_plan.step.release";
        // The most steps held at once; a plan runs one step at a time, so this covers many NPCs.
        static constexpr std::size_t MAX_STEPS = 32;
        // How far from the NPC, in game units, a named target is looked for.
        static constexpr float TARGET_RANGE = 4096.0f;
        // approach is done this close to its target; give hands over this close.
        static constexpr float APPROACH_DISTANCE = 300.0f;
        static constexpr float GIVE_DISTANCE = 350.0f;
        // The action id CHIM_Helpers.PlanApproach passes to beginApproachIssue.
        static constexpr auto WALK_ACTION = "npc_plan";
        // A walk whose slot was lost is asked for again after this long, once its helper returned. The walk and
        // stand-up orders are asked for again at the same pace.
        static constexpr std::chrono::seconds REISSUE_INTERVAL{3};
        // A walk order not in effect this long after it was first queued gives way to the PlanApproach route.
        static constexpr std::chrono::seconds ORDER_LIMIT{2 * REISSUE_INTERVAL.count()};
        // A walking NPC still seated this long is asked to get up by the game's own get-up package (getUp).
        static constexpr std::chrono::seconds GET_UP_AFTER{2 * REISSUE_INTERVAL.count()};
        // A follower's walk to an object that has not come PROGRESS_DISTANCE nearer within PROGRESS_LIMIT moves on to the
        // next walk route, or fails after the last one. The Sit order brought a follower 448 units in 7 to 8 seconds.
        static constexpr std::chrono::seconds PROGRESS_LIMIT{15};
        static constexpr float PROGRESS_DISTANCE = 64.0f;
        // The longest a note or item hand-over may take to show in the recipient's inventory.
        static constexpr std::chrono::seconds HANDOVER_LIMIT{10};
        // How long a follow_player Follow order must hold before the step is done.
        static constexpr std::chrono::seconds FOLLOW_SETTLE{12};

        // The one instance for the process.
        static NpcPlanRpc& get();

        // Registers the three calls as bound game-thread tasks. Called once from the plugin entry point.
        static void installRpc();

        // Game thread, kNewGame and kPostLoadGame: drops every step of the old load and lets their walks go.
        void onGameStarted();

    private:
        enum class Kind : std::uint8_t { FOLLOW_PLAYER, APPROACH, GIVE, SIT };
        enum class State : std::uint8_t { WALKING, HANDING_OVER, QUEUED, DONE, FAILED, FOLLOWING };

        // One step the server applied: its token, load, NPC, target and what it hands over.
        struct Step {
            std::string token;
            LoadSession session;
            Kind kind = Kind::APPROACH;
            RE::ObjectRefHandle actor;
            RE::FormID actorId = 0;
            RE::ObjectRefHandle target;
            RE::FormID targetId = 0;
            // The target is a world object (an approach to an object, or a sit's seat), not an actor.
            bool object = false;
            // A follower's approach to the player: its own follow package walks it, so no walk is issued.
            bool ownFollow = false;
            std::string itemName;
            RE::FormID itemId = 0;
            std::int32_t count = 0;
            std::string noteTitle;
            std::string noteBody;
            State state = State::WALKING;
            std::string reason;
            std::chrono::steady_clock::time_point lastIssue;
            std::chrono::steady_clock::time_point handedAt;
            // The recipient's count of the item before the hand-over, to see it arrive.
            std::int32_t recipientBefore = 0;
            // True from the plan-owned Follow, Follow Actor, Sit or walk-to-object order being queued until the plan ends it, or until a
            // newer step of the same NPC queues its own (ownOrder).
            bool walkOrder = false;
            std::chrono::steady_clock::time_point lastOrder;
            // When the walk order was first queued, for ORDER_LIMIT.
            std::chrono::steady_clock::time_point orderSince;
            // follow_player: when its Follow order was first seen in effect (state FOLLOWING).
            std::chrono::steady_clock::time_point followSince;
            // The walk order could not be queued or did not take effect; the step walks by PlanApproach (PlanWalkTo for an
            // object) instead.
            bool orderFailed = false;
            // True while the last PlanApproach helper has not returned; helperIssue names that helper.
            bool helperRunning = false;
            std::uint64_t helperIssue = 0;
            // When the walking NPC was first seen seated, while it still is, and the last getUp request.
            std::optional<std::chrono::steady_clock::time_point> seatedSince;
            std::chrono::steady_clock::time_point lastGetUp;
            // A follower's walk to an object: when the NPC last came PROGRESS_DISTANCE nearer on the current route, and the
            // nearest distance then.
            std::optional<std::chrono::steady_clock::time_point> progressSince;
            float progressBest = 0.0f;
        };

        NpcPlanRpc() = default;

        // params: playthrough_id, session_id, operation_token, actor, kind, and for approach and give target_name (or for
        // approach target_ref, a form), for sit target_ref, for give item {name, count} or note {title, body}. The same
        // token answers its step unchanged.
        static RpcOutcome apply(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, operation_token. Moves the step on and answers its state.
        static RpcOutcome status(const nlohmann::json& argParams);

        // params: playthrough_id, session_id, operation_token. Lets the step's walk go and forgets it.
        static RpcOutcome release(const nlohmann::json& argParams);

        // Checks the NPC, the target and the walk once, and moves the step on: walking, handing over, done or failed.
        void advance(Step& argStep);

        // Walks the NPC to the player or a near actor with the plan-owned Follow or Follow Actor order, or a follower to an
        // object with a plan-owned walk order to a point beside it, asked for again every REISSUE_INTERVAL until it holds. Its package
        // stands a seated NPC up; advance() ends it on arrival. False, with the order ended, once it could not be queued
        // or was not in effect after ORDER_LIMIT.
        bool walkByOrder(Step& argStep, RE::Actor& argActor, RE::TESObjectREFR& argTarget);

        // For the PlanApproach route: true once the NPC stands with no stand-up order left. A seated NPC gets a
        // plan-owned CHIM Follow order, which stands it up with its animation; once it stands the order is ended.
        // PathToReference never returns for a seated NPC and KeepOffsetFromActor slides it out of the seat, so the walk
        // waits for this.
        bool standUp(Step& argStep, RE::Actor& argActor);

        // A walking NPC still seated GET_UP_AFTER after it was first seen so gets the game's get-up package, whatever
        // walk route the step takes: on the rig a seated NPC kept its seat under the plan's Follow order.
        void getUp(Step& argStep, RE::Actor& argActor);

        // Asks for the approach offset and queues the walk, at most once per REISSUE_INTERVAL and never while the
        // previous helper is still running.
        void issueWalk(Step& argStep, RE::Actor& argActor, RE::Actor& argTarget);

        // advance() for an approach to a world object: stands the NPC up, walks it there with PlanWalkTo (again once
        // the helper returned short), a follower by walkByOrder first, and is done within APPROACH_DISTANCE. Returns why
        // the step fails, or nullptr.
        const char* advanceToObject(Step& argStep, RE::Actor& argActor);

        // True once argDistance has not dropped PROGRESS_DISTANCE below the step's best for PROGRESS_LIMIT; each such drop
        // starts the time again.
        static bool stalled(Step& argStep, float argDistance);

        // advance() for a sit: done once the plan-owned Sit order holds the NPC on its seat, failed once that order is gone.
        void advanceSit(Step& argStep, RE::Actor& argActor);

        // Hands the item or note over; the step is done once the recipient holds it.
        void handOver(Step& argStep, RE::Actor& argActor, RE::Actor& argTarget);

        // Lets the step's offset go when it still owns one, and ends the plan-owned order it gave.
        static void releaseWalk(Step& argStep);

        // The step just queued a plan-owned order for its NPC: it owns that order now, and an older step of the same NPC
        // no longer does, so releasing the older step does not end the newer order.
        void ownOrder(Step& argStep);

        // A follower's PlanWalkTo walk: the plan-owned Sit of an earlier sit step of the same NPC would seat it again,
        // and no walk order replaced it, so that Sit ends here and the sit step no longer owns it.
        void endSitOrder(const Step& argStep);

        // The answer every call shares: the load, the token, the state and the reason of a failure.
        static nlohmann::json answer(const nlohmann::json& argParams, const Step& argStep);

        // Game thread only.
        std::unordered_map<std::string, Step> steps;
        // Numbers each PlanApproach helper so a late return cannot clear a newer one.
        std::uint64_t helperIssues = 0;
    };
}
