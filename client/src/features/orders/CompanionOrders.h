// Follow, Wait, Sit, Go To Sleep and Release orders the player gives, in a typed or spoken line, to the NPC
// answering that line. A request offers orders only while that NPC may take one (companion_orders: 1), and the
// server may then return one allowlisted verb with the reply. Sleep is also offered only while the
// exact-bed records qualified and this actor can be sent to bed (sleep_orders: 1). The order is bound to
// that exact line (chain_id), session, NPC and character, taken at most once, and applied on the player
// update through OrderQuest. A Rechat continuation stores a separate sleep offer for its pinned responder,
// chain, load and parent request. Later turns of that chain keep their own offers. None of them replaces
// a direct offer or advertises other verbs.
// A Director scene sleep keeps that actor's frozen socket epoch and handshake generation, and the
// exact scene ticket remembered for that action. Apply refuses that one command before any alias
// change when the ticket is gone or those generations are no longer current. It does not replace
// another offer, and a finished scene leaves the ticket in place.
// A sleep order keeps its receipt until SleepOrder proves the bed, and the
// package stays after that proof until a normal release. Each NPC holds at most one order, in one of the
// order slots (one OrderQuest each), so up to OrderQuest::SLOTS NPCs hold orders at once; nothing of them
// is saved or restored by CHIM.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/orders/OrderQuest.h"
#include "features/orders/SeatOrder.h"

#include <nlohmann/json.hpp>

#include <array>
#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>

namespace chim {
    struct SpeechLine;

    // Identity and capabilities captured on the game thread for one direct line.
    struct GroupOrderMember {
        RE::ObjectRefHandle actor;
        RE::FormID formId;
        std::string rid;
        std::int64_t characterId;
        std::string registration;
        std::uint64_t joined;
        bool orders;
        bool seat;
        bool sleep;
        bool follow;
        bool requiresFollower = false;
    };

    // The order a reply carried, already matched to its offer; see CompanionOrders::takeReplyOrder().
    struct CompanionOrderCommand {
        enum class Verb : std::uint8_t { FOLLOW, WAIT, RELEASE, SIT, FOLLOW_ACTOR, SLEEP };

        Verb verb = Verb::RELEASE;
        LoadSession session;
        RE::ObjectRefHandle actor;
        RE::FormID formId = 0;
        std::string chainId;
        std::string requestId;
        // The cancellation count when it was taken; any later cancellation drops it.
        std::uint64_t fence = 0;
        // Set only for a dialogue.action the server marked with action_receipt 1. Reply lines leave it empty.
        std::optional<ActionReceipt> receipt;
        // Set only for FOLLOW_ACTOR: the actor named by the line, checked again before any alias changes.
        // playerTarget uses the existing follower route or the CHIM Follow package.
        RE::ObjectRefHandle target;
        RE::FormID targetFormId = 0;
        bool playerTarget = false;
        // The health generation that exposed follow_actor. A later answer refuses the order.
        std::uint64_t connection = 0;
        // Set only for Go To Sleep taken from a Rechat continuation. queue() will not replace a direct
        // order that is already waiting. A direct order that arrives while this one is waiting replaces
        // it and reports its receipt.
        bool rechatParent = false;
        std::optional<GroupOrderMember> groupMember;
        std::optional<GroupOrderMember> groupTarget;
        std::uint64_t groupGeneration = 0;
        std::uint64_t rechatFence = 0;
        // Set only for go_to_sleep queued from a Director scene. The scene id, line, character, socket
        // epoch and capability generation are the ticket remembered before queueIfIdle. Direct sleep
        // and Rechat sleep leave them unset. Apply refuses only this command when they are no longer current.
        bool sceneSleep = false;
        std::string sceneId;
        std::uint32_t sceneLine = 0;
        std::int64_t sceneCharacterId = 0;
        std::uint64_t sceneConnection = 0;
        std::uint64_t sceneOfferGeneration = 0;
        // Set only for Wait or Follow pressed in a CHIM window (queuePlayerOrder) and an NPC plan's one-shot
        // follow_player step (queuePlanFollow without argWalk): no server reply and no receipt stand behind it,
        // so a refusal at apply time is told to the player instead.
        bool playerOrder = false;
        // Above zero for an NPC plan's Follow (queuePlanFollow): the farthest the NPC may be from the player
        // when the order applies, in place of the talking distance.
        float maxDistance = 0.0f;
        // Set only for an NPC plan's walk order (queuePlanFollow with argWalk, queuePlanFollowActor) and an NPC
        // script's sit (queuePlanSit): the plan ends it (endPlanOrder), a refusal is not told to the player, and a save
        // does not keep it.
        bool planOwned = false;
        // Set only for come_closer's Follow (queueApproach): an active follower also gets the CHIM Follow package,
        // since its own package may keep it where it is. ComeCloser ends it with Wait; a save does not keep it.
        bool approach = false;
        // Set only for an NPC script's sit (queuePlanSit): the furniture the NPC must use. No other seat is tried.
        RE::ObjectRefHandle seat;
        RE::FormID seatFormId = 0;
        // Set only for an NPC script's walk to an object (queuePlanWalkTo, a Wait verb): the object the walk point is
        // placed beside (OrderQuest::walkBeside), so the exact Sleep package's Travel walks the NPC there.
        RE::ObjectRefHandle walkTo;
        RE::FormID walkToFormId = 0;
    };

    // takeActionOrder(): the order when it matched, or the refusal word when a companion_order was present
    // and did not match. Both empty when the result has no companion_order.
    struct ActionOrderResult {
        std::optional<CompanionOrderCommand> command;
        const char* refusal = nullptr;
    };

    // Offers, takes and applies companion orders, and ends the active orders, one per slot.
    class CompanionOrders {
    public:
        // The dialogue.request flag and the dialogue.result field.
        static constexpr auto CAPABILITY = "companion_orders";
        static constexpr auto RESULT_FIELD = "companion_order";
        // Sent next to CAPABILITY: this game also carries out the "sit" verb.
        static constexpr auto SEAT_CAPABILITY = "seat_orders";
        // Sent next to CAPABILITY: this game also carries out the "sleep" verb for this actor.
        static constexpr auto SLEEP_CAPABILITY = "sleep_orders";
        static constexpr auto SLEEP_ACTION = "go_to_sleep";
        // How long a bound sleep may travel and settle before the unproven receipt expires.
        static constexpr auto SLEEP_PROOF_LIMIT = std::chrono::minutes(3);
        // The co-save record of the orders held when the game was saved, so a load keeps them.
        static constexpr std::uint32_t RECORD_TYPE = 'CORD';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // How long an offer waits for its reply.
        static constexpr auto OFFER_LIFETIME = std::chrono::minutes(2);
        // The most follow-ups one exchange can name. RechatMaxTurns is clamped to this, and the server
        // rejects a larger rechat_max_turns. Pending Rechat sleep offers stop at the same bound.
        static constexpr std::size_t RECHAT_SLEEP_OFFER_LIMIT = 1000;

        // The one CompanionOrders of the plugin.
        static CompanionOrders& get();

        // kDataLoaded (game thread): qualifies the runtime and each slot's records once. Returns true
        // when the first slot can work; orders are offered only after enable(), once the player update
        // hook is installed.
        bool install();

        // kDataLoaded, after the player update hook was installed: orders may be offered from now on,
        // and Sit too when the first slot's record set has its package.
        void enable() {
            sitAvailable = slots[0].quest.hasSit();
            followActorAvailable = slots[0].quest.hasFollowActor();
            sleepAvailable = slots[0].quest.hasExactSleep();
            available = slots[0].quest.isQualified();
        }

        // Any thread: true when a request that carries CAPABILITY may also carry SEAT_CAPABILITY, because
        // the selected record set has the Sit package.
        bool supportsSit() const { return sitAvailable.load(); }

        // Any thread: true once orders can be offered in this game (records qualified, player update hooked).
        bool isAvailable() const { return available.load(); }

        // Any thread: true when the selected record set has the follow-actor package. Older plugins leave
        // this false; Follow, Wait, Sit and targeted player follow still work.
        bool supportsFollowActor() const { return followActorAvailable.load(); }

        // Game thread: true when argActor may be offered sleep now. Dead, unconscious, sleeping, combat
        // and attacking actors are refused. Record qualification is required as well.
        bool canOfferSleep(RE::Actor& argActor) const;

        // Game thread: true when argActor may be offered Sit on a Rechat continuation: the Sit package is there and
        // the actor is alive, awake, standing, out of combat and not attacking.
        bool canOfferRechatSeat(RE::Actor& argActor) const;

        // Any thread: the cancellation count an order taken now must carry. queue() drops it if a cancel
        // landed after this read.
        std::uint64_t cancellationFence() const { return fence.load(); }

        // Game thread, for each typed or spoken line to argListener. Replaces any earlier offer and drops
        // an order not yet applied. Returns true when the request may carry CAPABILITY.
        bool offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
            std::optional<std::uint64_t> argSleepGeneration = std::nullopt, std::uint64_t* argGroupTicket = nullptr);

        // Game thread. The same eligibility as offer(), without closing an offer or dropping a queued order.
        // argMaxDistance replaces the talking distance to the player when it is above zero.
        bool sceneEligible(RE::Actor& argListener, const LoadSession& argSession, float argMaxDistance = 0.0f);

        // Keep a bounded roster on the direct offer and redeem it only on the first accepted reply.
        bool bindGroup(RE::Actor& argSpeaker, const LoadSession& argSession, const std::string& argChain,
            std::vector<GroupOrderMember> argMembers, std::uint64_t argGeneration, std::uint64_t argTicket);
        std::vector<CompanionOrderCommand> takeGroup(const nlohmann::json& argResult, const SpeechLine& argLine, const std::string& argSession);
        void queueGroup(std::vector<CompanionOrderCommand> argCommands, bool argAccepted);

        // Game thread. Queues one scene order when no order is already waiting. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, const std::string& argSceneId,
            std::uint32_t argLineIndex, const std::string& argAction, std::optional<ActionReceipt> argReceipt);

        // Game thread. Queues go_to_sleep for this scene speaker when the frozen handshake generation is still
        // the live sleep and receipt generation, the actor can still be sent to bed, and argReceipt is present.
        // The command keeps that scene ticket and those socket and capability generations. Uses queueIfIdle.
        // A direct offer, a Rechat offer and another actor's waiting order are left in place.
        bool runSceneSleep(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, const std::string& argSceneId,
            std::uint32_t argLineIndex, std::uint64_t argConnection, std::uint64_t argGeneration, std::optional<ActionReceipt> argReceipt);

        // Game thread. Queues follow_actor for one actor frozen on the scene roster. The direct-line offer is left as it is.
        // argFollowConnection is the health generation captured with that roster. True once this call owns argReceipt.
        bool runSceneFollow(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, const std::string& argSceneId,
            std::uint32_t argLineIndex, std::uint64_t argConnection, std::uint64_t argFollowConnection, RE::Actor& argTarget, bool argPlayerTarget,
            std::optional<ActionReceipt> argReceipt);

        // The request of argChainId was not queued, so no reply can bring its order.
        bool withdrawOffer(const std::string& argChainId);

        // Game thread, from the admitted Rechat continuation. Stores sleep for argResponder, this load,
        // argChainId and the exact parent request, with the cancellation fence at this moment. Does not
        // replace a direct offer, drop a queued order, or remove another parent's offer on this chain.
        // Does not advertise Follow, Wait, Sit, Release or targeted follow. argGeneration is the live
        // generation shared by action receipts and sleep orders. False when this actor would not be
        // offered a direct order now, or when RECHAT_SLEEP_OFFER_LIMIT offers are already waiting.
        bool offerRechatSleep(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
            const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration);

        // Game thread: the same continuation offer for Sit (take_seat), stored beside a sleep offer of that parent.
        // argGeneration is the live action receipts generation. False when the Sit package is missing or the actor
        // would not be offered a direct Sit now.
        bool offerRechatSeat(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
            const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration);

        // Drops Rechat sleep offers for argChainId. When argParentRequestId is set, only that parent
        // is dropped, so other continuations on the same chain stay stored. An empty parent drops the
        // whole chain. Speech that ends normally does not call this.
        bool withdrawRechatSleep(const std::string& argChainId, const std::string& argParentRequestId = {});

        // Drops every stored Rechat sleep offer. Reset uses this after a normal end, when the exchange
        // is already gone and there is no chain left to name. A direct companion offer is left stored.
        void clearRechatSleepOffers();

        // API worker, immediately before the continuation body is written. True only while that parent,
        // chain, generation and offer-time fence are still current on this load.
        bool rechatSleepPending(const std::string& argChainId, const std::string& argParentRequestId, std::uint64_t argGeneration,
            bool argSeat = false);

        // API worker: a receipt-bearing go_to_sleep result that carries result.rechat_parent_request_id.
        // The parent, actor, chain and session must match the stored continuation. The command keeps
        // the fence from when that parent was offered. A wrong action or a verb other than sleep is
        // refused and the offer stays. A direct offer is left in place.
        ActionOrderResult takeRechatSleep(const nlohmann::json& argResult, const std::string& argChainId,
            const std::string& argRequestId, const std::string& argSessionId);

        // API worker: takes the order of an NPC reply when it matches the open offer exactly, and closes
        // that offer. Nothing when the reply has no order, or it does not match. Never throws on a
        // malformed field; a field of the wrong JSON type refuses the order.
        std::optional<CompanionOrderCommand> takeReplyOrder(const nlohmann::json& argResult, const SpeechLine& argLine, const std::string& argSessionId);

        // API worker: takes the order of a dialogue.action message (two-step action resolution, where the
        // order leaves after the reply's lines instead of with the first one). Every field must name the
        // open offer's line, NPC, character and session, as takeReplyOrder() checks; the offer is closed
        // either way. argResult is the message's result object.
        ActionOrderResult takeActionOrder(const nlohmann::json& argResult, const std::string& argChainId,
            const std::string& argRequestId, const std::string& argSessionId);

        // API worker: hands a taken order to the game thread, once its reply line was accepted for playback.
        // A direct order replaces a waiting Rechat sleep and reports that sleep's receipt after the lock.
        void queue(CompanionOrderCommand argCommand);

        // API worker or game thread. Queues argCommand only when nothing is already waiting and the fence still matches.
        bool queueIfIdle(CompanionOrderCommand argCommand);

        // Any thread: Cancel reply, push-to-talk or a new line drops an offer and an order not yet
        // applied, also one waiting on the release of the previous order. An applied order stays.
        void cancelPending(const char* argReason);

        // Socket thread: the server link dropped. Pending work is dropped and every order applied before
        // the drop is ended on the game thread; an order applied later is kept.
        void onDisconnected();

        // Any thread (kPreLoadGame may arrive off the game thread): drops pending work and holds every
        // game change until onGameStarted() says which world the game is in.
        void onGameEnding();

        // Any thread, kNewGame and kPostLoadGame: argReplaced is true when a new world was set up (new
        // game, successful load) and false when a failed load kept the old one. The player update then
        // scrubs the new world, or quarantines the order of the kept one, before any order is offered.
        void onGameStarted(bool argReplaced);

        // Game thread, from the reset key: asks the next player update to end every order and cleanup
        // CHIM holds on argActor, so only its own AI packages run again. Pending offers and orders not
        // yet applied are dropped too. argOtherReleased is true when the caller already released other
        // CHIM state on the NPC (a Background Life slot), so the notice says the NPC was reset even when
        // no order held it. False when orders are not available in this game.
        bool requestReset(RE::Actor& argActor, bool argOtherReleased);

        // Game thread, from NpcControl when a plugin releases argActor: the next player update ends every order CHIM
        // holds on it, like the reset key but without a notice and without dropping other NPCs' offers. apply() also
        // refuses new orders for it while NpcControl says it is released. False when orders are not available.
        bool requestRelease(RE::Actor& argActor);

        // Game thread, from a CHIM window button: queues Wait or Follow (argVerb) for argActor as the
        // player's own order, as the original's buttons gave it, without asking the server. The actor
        // must pass the same checks as a Director scene order (managed in argSession, near, eligible,
        // a slot free). Like any order it is dropped by a later line, Cancel or load before it applies.
        // Returns false, with nothing queued, when the actor does not qualify; the reason is logged.
        bool queuePlayerOrder(RE::Actor& argActor, CompanionOrderCommand::Verb argVerb, const LoadSession& argSession);

        // Game thread, from come_closer: queues the CHIM Follow order that brings argActor to the player, with the
        // checks of queuePlayerOrder. An active follower gets it too, in place of its own follow package.
        bool queueApproach(RE::Actor& argActor, const LoadSession& argSession);

        // Game thread: true while argActor's order, waiting, changing or applied, is that approach. False once the
        // player gave it another order or the approach ended.
        bool isApproaching(RE::Actor& argActor);

        // Game thread, from an NPC plan: queues Follow for an NPC up to PLAN_FOLLOW_DISTANCE from the player instead of
        // talking distance. Without argWalk (the follow_player step) it is the player's own order, like queuePlayerOrder:
        // a refusal is told to the player once and a save keeps it. With argWalk (an approach or give walk, a stand-up)
        // it is plan-owned: nothing is told to the player when it is refused, the plan asks again and ends it with
        // endPlanOrder(), and a save does not keep it.
        bool queuePlanFollow(RE::Actor& argActor, const LoadSession& argSession, bool argWalk);

        // Game thread, from an NPC plan approach or give: queues a plan-owned Follow Actor for argActor toward argTarget
        // (not the player), so its package stands argActor up and walks it over. Nothing is told to the player when the
        // order is refused; the plan asks again. False when argActor does not qualify or follow_actor is not offered.
        bool queuePlanFollowActor(RE::Actor& argActor, RE::Actor& argTarget, const LoadSession& argSession);

        // Game thread, from an NPC script's sit step: queues a plan-owned Sit order on argSeat for argActor, a follower
        // too (it waits there, and follows again once the order ends). Only that seat is tried; a seat it cannot reach
        // or that is taken ends the order. endPlanOrder() ends it and the NPC gets up. False when argActor does not
        // qualify or this game has no Sit package.
        bool queuePlanSit(RE::Actor& argActor, RE::TESObjectREFR& argSeat, const LoadSession& argSession);

        // Game thread, from an NPC script's approach to a world object: queues a plan-owned order whose point is placed
        // beside argObject (OrderQuest::walkBeside), a follower too. Its package (the exact Sleep package, which starts with
        // Travel to that point) outranks a follower's own follow package and walks argActor there; the player's
        // WaitingForPlayer is not touched. endPlanOrder() ends it, and a
        // follower then follows again. Nothing is told to the player when it is refused; the plan asks again. False
        // when argActor does not qualify or this game has no exact Sleep package.
        bool queuePlanWalkTo(RE::Actor& argActor, RE::TESObjectREFR& argObject, const LoadSession& argSession);

        // Game thread: true while argActor holds its applied plan-owned walk to argObjectId (queuePlanWalkTo).
        bool holdsPlanWalk(RE::Actor& argActor, RE::FormID argObjectId) const;

        // How far a plan-owned Sit order on one seat has got: none (refused, ended or never queued), pending (queued,
        // changing or walking) or seated.
        enum class PlanSeat : std::uint8_t { NONE, PENDING, SEATED };

        // Game thread: where argActor's plan-owned Sit order on argSeatId stands now.
        PlanSeat planSeat(RE::Actor& argActor, RE::FormID argSeatId);

        // Game thread, from an NPC plan walk that ends: drops a plan-owned order of argActor not yet applied and ends
        // its applied or pending plan-owned order at once, whatever the player's distance; what cannot finish now is
        // left to the slot's cleanup. An order the player or a reply gave is left alone. Nothing while a load runs:
        // the load scrubs plan-owned orders, since a save does not keep them.
        void endPlanOrder(const RE::ObjectRefHandle& argActor, RE::FormID argFormId);

        // Game thread, from a travel_to, return_back_home or go_through the NPC agreed to: ends every order CHIM holds on
        // argActor at once, without a notice, so the new movement replaces it. Nothing while a load runs.
        void endForTravel(RE::Actor& argActor);

        // Game thread: true when argActor holds, or is changing to, a CHIM order an NPC plan did not give. With
        // argFollowAllowed an applied Follow order toward the player does not count (a plan walk to the player uses it).
        bool holdsOtherOrder(RE::Actor& argActor, bool argFollowAllowed) const;

        // How far from the player, in game units, an NPC plan may start a Follow order: about a loaded town street.
        static constexpr float PLAN_FOLLOW_DISTANCE = 4096.0f;

        // Game thread, from Halt AI Actions: drops offers and orders not yet applied, as Cancel does, and
        // asks the next player update to end every order CHIM holds, with one notice for all of them.
        // False when orders are not available in this game.
        bool requestHalt();

        // Game thread, after each player update: settles a world change, applies a queued order and, at
        // most every SUPERVISE_INTERVAL, cleans up each slot or ends its order when its NPC can no
        // longer hold it.
        void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

        // Hands a proven party member back to the stock follower package.
        void releaseForRecruitment(RE::Actor& argActor);

        // Game thread: the pace of argActor's applied CHIM Follow or Follow Actor order, or nothing when it holds
        // neither (an active follower on its own package holds no CHIM order). set_pace is offered only then.
        std::optional<OrderQuest::Pace> followPace(RE::Actor& argActor);

        // Game thread: sets the pace of that order's own slot packages. Returns the receipt reason: pace_set,
        // unchanged (already that pace) or no_follow_order (the order ended or changed meanwhile).
        const char* setFollowPace(RE::Actor& argActor, OrderQuest::Pace argPace);

        // Game thread, SKSE save callback: writes one entry per slot holding a settled order (no
        // cleanup, change or block pending), so loading this save keeps those NPCs sitting, sleeping,
        // waiting or following. A plan-owned order is left out, so the load scrubs it. Nothing is written
        // when no slot holds one.
        void write(SKSE::SerializationInterface& argInterface);

        // Game thread, SKSE load callback: reads the saved orders. They are taken back by the first
        // player update after the load, once the world is replaced; any that no longer match the saved
        // aliases are cleaned up as before.
        void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Game thread, SKSE revert callback: drops the saved orders of the previous game.
        void resetSaved();

    private:
        using Clock = std::chrono::steady_clock;
        static constexpr auto SUPERVISE_INTERVAL = std::chrono::milliseconds(250);
        // How long a change of order may wait for the old one to be released.
        static constexpr auto TRANSITION_LIMIT = std::chrono::seconds(5);

        // A request that may bring an order back.
        struct Offer {
            std::string chainId;
            LoadSession session;
            RE::ObjectRefHandle actor;
            RE::FormID formId = 0;
            std::string rid;
            std::int64_t characterId = 0;
            Clock::time_point expires;
            std::optional<std::uint64_t> sleepGeneration;
            bool groupOnly = false;
            std::vector<GroupOrderMember> members;
            std::uint64_t generation = 0;
        };

        // Sleep for one admitted Rechat continuation. It is not a general companion offer.
        // fence is the cancellation count when the offer was stored. A later line must not replace it.
        struct RechatSleepOffer {
            std::string chainId;
            std::string parentRequestId;
            LoadSession session;
            RE::ObjectRefHandle actor;
            RE::FormID formId = 0;
            std::string rid;
            std::int64_t characterId = 0;
            std::uint64_t generation = 0;
            std::uint64_t fence = 0;
            Clock::time_point expires;
            // Sit (take_seat) instead of Go To Sleep.
            bool seat = false;
        };

        // Game thread: stores one continuation offer of Sleep or, with argSeat, Sit. See offerRechatSleep().
        bool offerRechatOrder(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
            const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration, bool argSeat);

        // The applied order of one slot; game thread only.
        struct ActiveOrder {
            RE::ObjectRefHandle actor;
            RE::FormID formId = 0;
            OrderQuest::Mode mode = OrderQuest::Mode::NONE;
            std::uint64_t generation = 0;
            // A Sit order, also while it waits in place as its last fallback; SeatOrder watches it.
            bool seat = false;
            // The actor alias 1 follows while mode is FOLLOW_ACTOR. Empty for every other mode.
            RE::ObjectRefHandle target;
            RE::FormID targetFormId = 0;
            // A sleep order, exact bed or no-local-bed fallback. Stays set after the receipt is proved.
            bool sleep = false;
            bool sleepExact = false;
            bool sleepFallback = false;
            RE::ObjectRefHandle bed;
            RE::FormID bedFormId = 0;
            // Given by an NPC plan walk (CompanionOrderCommand::planOwned); write() leaves it out of the save.
            bool planOwned = false;
            // Given by come_closer (CompanionOrderCommand::approach); write() leaves it out of the save.
            bool approach = false;
            // The object a plan-owned walk point was placed beside (queuePlanWalkTo), or 0.
            RE::FormID walkToFormId = 0;
        };

        // One order as the co-save holds it. FormIDs are load-order IDs; the point is alias 1's reference.
        struct SavedOrder {
            std::uint32_t slot = 0;
            RE::FormID actor = 0;
            RE::FormID point = 0;
            // The point CHIM placed itself (Wait marker, ground seat, sleep anchor), or 0.
            RE::FormID createdPoint = 0;
            std::uint8_t mode = 0;
            std::uint8_t flags = 0;
            std::uint8_t seatKind = 0;
            std::uint8_t reserved = 0;
            float seatStartHours = -1.0f;
        };
        static_assert(sizeof(SavedOrder) == 24);
        static constexpr std::uint8_t SAVED_SEAT = 1u << 0;
        static constexpr std::uint8_t SAVED_SLEEP = 1u << 1;
        static constexpr std::uint8_t SAVED_SLEEP_EXACT = 1u << 2;
        static constexpr std::uint8_t SAVED_SLEEP_FALLBACK = 1u << 3;
        static constexpr std::uint8_t SAVED_SLEEP_PROVEN = 1u << 4;
        static constexpr std::uint8_t SAVED_RESUME_FOLLOW = 1u << 5;
        static constexpr std::uint8_t SAVED_SEATED = 1u << 6;
        static constexpr std::uint8_t SAVED_FOLLOWER_HELD = 1u << 7;

        // True for an order that keeps its NPC where it is: Sit (also its Wait fallback), Sleep and Wait.
        static bool staysInPlace(const ActiveOrder& argOrder);

        // Game thread, in the first player update after a load replaced the world: takes back each
        // saved order whose slot's aliases still hold it (OrderQuest::adopt()). The rest stay in cleanup.
        void restoreSaved();

        // A change of order whose old order is still being released; game thread only.
        struct Transition {
            CompanionOrderCommand command;
            std::uint64_t generation = 0;
            Clock::time_point deadline;
        };

        // One order slot: its records, its Sit supervision and its order; game thread only.
        struct Slot {
            OrderQuest quest;
            SeatOrder seatOrder;
            std::optional<ActiveOrder> active;
            std::optional<Transition> transition;
            // A release could not finish yet; the slot takes no new NPC until it does.
            bool cleanup = false;
            // A release found state CHIM did not write; the slot stays unused until the next load.
            bool blocked = false;
            // The Sit order being applied replaces a Follow order, or a Sit that did, so the NPC follows again
            // when it stands up.
            bool sitResumesFollow = false;
            // An explicit release that turned the mode off and still has cleanup left. Settled when that cleanup ends.
            std::optional<ActionReceipt> releaseReceipt;
            // A Sit receipt held until SeatOrder proves this actor on its target, the order falls back to
            // Wait, or an existing cancellation or expiry ends it. Empty for other verbs and reply lines.
            std::optional<ActionReceipt> seatReceipt;
            // A sleep receipt held while this attempt travels and settles. Cleared before any release of
            // the attempt, and empty once SleepOrder has proved it. A later order must not report it.
            std::optional<ActionReceipt> sleepReceipt;
            std::uint64_t sleepGeneration = 0;
            bool sleepProven = false;
            Clock::time_point sleepProofDeadline{};
            // CHIM set WaitingForPlayer on this follower for a stay-in-place order (Sit, Sleep, Wait), so
            // follower frameworks (Nether's Follower Framework, the stock follower) neither warp it to the
            // player nor pull it along. Cleared again when the order ends or turns into Follow.
            bool followerHeld = false;
            RE::ObjectRefHandle heldActor;
            RE::FormID heldFormId = 0;
            // The last reason supervise() logged for a cleanup that is not finished; a string literal.
            const char* cleanupHold = "";

            // True while the slot holds, changes or cleans up an order, or cannot be used.
            bool busy() const { return active || transition || cleanup || blocked; }
        };

        // A follower (player teammate or current follower) given a stay-in-place order is marked as
        // waiting (WaitingForPlayer 1) when it was not already, so follower frameworks leave it there.
        void holdFollower(Slot& argSlot, RE::Actor& argActor);

        // Undoes holdFollower(): WaitingForPlayer goes back to 0 when CHIM set it and it is still 1.
        void releaseFollower(Slot& argSlot);

        // The slot whose order or pending change names argActor (argFormId), or nullptr.
        Slot* slotOf(const RE::ObjectRefHandle& argActor, RE::FormID argFormId);

        // A qualified slot with no order and nothing left to clean up, or nullptr.
        Slot* freeSlot();

        // True when a slot other than argExcept has argActor in its alias or running its package.
        bool heldElsewhere(RE::Actor& argActor, const Slot* argExcept) const;

        // Logs what every slot is doing, for a line that found none free.
        void logBusySlots() const;

        // Applies one taken order after checking it is still current and the NPC may take it now.
        void apply(const CompanionOrderCommand& argCommand, RE::PlayerCharacter& argPlayer);

        // How a Follow order reaches its NPC: CHIM's own Follow package, the follower's own follow
        // package (an active follower).
        enum class FollowRoute : std::uint8_t { CHIM, OWN_PACKAGE };

        // The route of a Follow order for argActor, read from the follower system now.
        static FollowRoute followRoute(RE::Actor& argActor);

        // Why a targeted follow must not change the quest yet, or nullptr when the captured target is
        // still the same live actor within range in the same interior cell or exterior worldspace.
        const char* followTargetRefusal(const CompanionOrderCommand& argCommand, RE::Actor& argGiver) const;

        // Carries out a Follow order on a follower: releases CHIM's order on argActor (argSlot, which
        // may be nullptr), then lets its own follow package run again.
        void followAsFollower(Slot* argSlot, RE::Actor& argActor, const CompanionOrderCommand& argCommand);

        // Posts the command's receipt once, when it has one. A load or disconnect makes the post a local drop.
        void finishReceipt(const CompanionOrderCommand& argCommand, ActionReceipts::Outcome argOutcome, const char* argReason);

        // Posts argSlot's held Sit receipt once, or only drops it when argPost is false. A Wait fallback
        // and a package assignment never use applied for seating.
        void settleSeatReceipt(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost);

        // Posts or drops argSlot's sleep receipt once. applied is posted only when this attempt still
        // owns the actor and package and SleepOrder confirms the bed. The receipt is cleared here,
        // before any alias cleanup of the attempt.
        void settleSleepReceipt(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost);

        // Settles a held sleep receipt from the reason the attempt ended. Load and disconnect are local drops.
        void closeSleepReceipt(Slot& argSlot, const char* argReason);

        // Ends one unproven sleep attempt: the receipt is settled before release, and only while that
        // attempt still owns the slot.
        void abandonUnprovenSleep(Slot& argSlot, const char* argReason);

        // Game thread: player cancel and push-to-talk mark unproven sleep attempts. This ends those
        // attempts before a later cleanup or a newer order can share their receipt.
        void takeUnprovenSleepCancellation();

        // True while argSlot's active sleep attempt still owns argActor, the sleep package and, for an
        // exact bed, that bed. A proven attempt is included so a repeat sleep can see it.
        bool ownsCurrentSleep(const Slot& argSlot, RE::Actor& argActor) const;

        // The game-thread occupied-bed proof for this attempt.
        bool sleepProofConfirms(const Slot& argSlot, RE::Actor& argActor) const;

        // Binds the nearest exact bed, or the qualified no-local-bed fallback. Does not assign Wait.
        // False leaves argReason set. On success argMode is SLEEP or SLEEP_FALLBACK. The actor is already bound.
        bool assignSleep(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer, OrderQuest::Mode& argMode, bool& argExact,
            RE::ObjectRefHandle& argBed, RE::FormID& argBedId, const char*& argReason);

        // One check of an unproven sleep attempt: expire it, drop a lost bed, or complete it on proof.
        void superviseSleep(Slot& argSlot, RE::Actor& argActor);

        // Settles a held Sit receipt from the reason the order ended. Load and disconnect are local drops.
        void closeSeatReceipt(Slot& argSlot, const char* argReason);

        // Drops a transition that will not be bound. argPost reports argOutcome; a load or disconnect passes
        // false and the report is only dropped locally.
        void dropTransition(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost);

        // Posts the explicit release held on argSlot, applied when the cleanup finished and failed when it did not.
        void finishReleaseReceipt(Slot& argSlot);

        // Ends every order, pending change and alias CHIM holds on the NPC argActor (argFormId) names,
        // and lets its AI choose its own package again; the reset key's work on the player update.
        // argOtherReleased counts for the notice (see requestReset). argQuiet (a plugin's release) shows none.
        void reset(const RE::ObjectRefHandle& argActor, RE::FormID argFormId, bool argOtherReleased, bool argQuiet = false);
        // Halt AI Actions' work on the player update: ends the order or pending change of every slot and
        // shows one notice with how many NPCs were released.
        void halt();
        // Ends argSlot's order for the player (reset key or Halt) through the usual release; argReason
        // goes to the logs and receipts, argFormId names the NPC in the log.
        void endSlotForPlayer(Slot& argSlot, const char* argReason, RE::FormID argFormId);

        // Binds argActor in argSlot and sets the order's mode as order argGeneration, unless a
        // cancellation, load or newer order made argCommand stale; quarantines the slot on any failure
        // after the bind started.
        void start(Slot& argSlot, const CompanionOrderCommand& argCommand, RE::Actor& argActor, std::uint64_t argGeneration);

        // Ends argSlot's order through OrderQuest::release(); a release that cannot finish now is left
        // to the slot's cleanup.
        void endOrder(Slot& argSlot, const char* argReason);

        // Turns argSlot's mode off and leaves its ledger to the cleanup, without touching the actor now.
        void quarantine(Slot& argSlot, const char* argReason);

        // Cleanup of a load, an unloaded NPC or an unfinished release, then checks of the active order,
        // for one slot.
        void supervise(Slot& argSlot, RE::PlayerCharacter& argPlayer);

        // Sends the bound argActor of argSlot to its next place to sit, in order: the seat it already sits
        // on unless a free one is nearer to the player, the nearest free seat to the player not tried yet
        // (up to [Seat] MaxAttempts), a ground seat where it stands, then waiting there. Alias 1 must be
        // empty. False when OrderQuest refused every step it tried.
        bool seatNext(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer);

        // True when argActor, seated by argSlot's Sit order, could take a free seat nearer to argPlayer.
        // Seats that could not be reached lately do not count.
        bool closerSeatFree(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer);

        // One check of argSlot's active Sit order: keeps it, moves the NPC to its next seat, or ends it
        // (and goes back to Follow when the NPC was following before it sat down).
        void superviseSeat(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer);

        std::array<Slot, OrderQuest::SLOTS> slots;
        std::atomic_bool available{false};
        // Set with available; a "sit" verb is refused while it is false.
        std::atomic_bool sitAvailable{false};
        // Set with available. Targeted follow of another actor is refused while it is false.
        std::atomic_bool followActorAvailable{false};
        // Set with available. The "sleep" verb is refused while it is false.
        std::atomic_bool sleepAvailable{false};
        // Offer and taken order, shared by the game thread, the API worker and the socket thread.
        std::mutex mutex;
        // Protected by mutex. Cutoff for unproven attempts cancelled by the explicit player action.
        std::uint64_t unprovenSleepCancelThrough = 0;
        std::optional<Offer> openOffer;
        // One exact parent at a time, up to RECHAT_SLEEP_OFFER_LIMIT. A later turn does not erase an earlier one.
        std::vector<RechatSleepOffer> rechatSleepOffers;
        std::vector<CompanionOrderCommand> queued;
        std::atomic_bool commandQueued{false};
        std::atomic<std::uint64_t> fence{0};
        std::atomic<std::uint64_t> rechatSleepFence{0};
        // The NPC the reset key asked to reset, until the player update does it.
        struct ResetRequest {
            RE::ObjectRefHandle actor;
            RE::FormID formId = 0;
            bool otherReleased = false;
        };
        std::optional<ResetRequest> resetRequest;
        // NPCs a plugin released (requestRelease), until the player update ends their orders without a notice.
        // Bounded by NpcControl::MAX_RELEASED.
        std::vector<ResetRequest> releaseRequests;
        std::atomic_bool resetQueued{false};
        // Halt AI Actions asked to end every order; the player update does it with halt().
        std::atomic_bool haltQueued{false};
        // The newest generation start() or a change of order published, and the newest one a disconnect
        // asked to end: every order of that generation or older ends. Generations only grow.
        std::atomic<std::uint64_t> appliedGeneration{0};
        std::atomic<std::uint64_t> disconnectRelease{0};
        // World changes, set from any thread and settled by the player update.
        std::atomic_bool loading{false};
        std::atomic_bool replaced{false};
        std::atomic_bool retained{false};

        // Game thread only.
        std::uint64_t lastGeneration = 0;
        // The orders the loaded save's co-save holds, until the first player update takes them back.
        std::vector<SavedOrder> savedOrders;
        Clock::time_point nextCheck;
        // Per-recipient acknowledgement cooldowns, accessed only during game-thread presentation.
        std::unordered_map<RE::FormID, Clock::time_point> nextReply;
    };
}
