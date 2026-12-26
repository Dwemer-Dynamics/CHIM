// Companion orders. See CompanionOrders.h.

#include "features/orders/CompanionOrders.h"
#include "skyrim/PluginForms.h"
#include "features/orders/SleepOrder.h"
#include "features/orders/SceneSleepGate.h"

#include "features/connection/ServerHandshake.h"
#include "net/ServerSocket.h"
#include "features/orders/FollowActor.h"
#include "features/npcs/NpcControl.h"
#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "features/bgl/BglDrive.h"
#include "features/schedule/ScheduleTask.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DirectorSceneActions.h"
#include "features/references/ReferenceResolver.h"
#include "audio/AudioManager.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"
#include "skyrim/SeatFinder.h"

#include <algorithm>
#include <cmath>
#include <cstring>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        // How far from the player the order's NPC may be when it applies: the talking distance, or a plan's own.
        float reachOf(const CompanionOrderCommand& argCommand) {
            return argCommand.maxDistance > 0.0f ? argCommand.maxDistance : DialogueRequests::MAX_LISTENER_DISTANCE;
        }

        // The verb of a dialogue.result order, or nothing for any other value or type. "sit" and "sleep"
        // count only when that package set is qualified, so neither is taken from a plugin without it.
        std::optional<CompanionOrderCommand::Verb> verbOf(const nlohmann::json& argOrder, bool argSitSupported, bool argSleepSupported) {
            const auto value = argOrder.find("verb");
            if (value == argOrder.end() || !value->is_string()) {
                return std::nullopt;
            }
            const auto& verb = value->get_ref<const std::string&>();
            if (verb == "follow") {
                return CompanionOrderCommand::Verb::FOLLOW;
            }
            if (verb == "wait") {
                return CompanionOrderCommand::Verb::WAIT;
            }
            if (verb == "release") {
                return CompanionOrderCommand::Verb::RELEASE;
            }
            if (verb == "sit") {
                if (!argSitSupported) {
                    spdlog::info("companion_order_rejected reason=sit_unsupported");
                    return std::nullopt;
                }
                return CompanionOrderCommand::Verb::SIT;
            }
            if (verb == "sleep") {
                if (!argSleepSupported) {
                    spdlog::info("companion_order_rejected reason=sleep_unsupported");
                    return std::nullopt;
                }
                return CompanionOrderCommand::Verb::SLEEP;
            }
            return std::nullopt;
        }

        // True when argObject[argKey] is a string equal to argExpected.
        bool hasText(const nlohmann::json& argObject, const char* argKey, const std::string& argExpected) {
            const auto value = argObject.find(argKey);
            return value != argObject.end() && value->is_string() && value->get_ref<const std::string&>() == argExpected;
        }

        // True when argObject[argKey] is an integer equal to argExpected.
        bool hasInteger(const nlohmann::json& argObject, const char* argKey, std::int64_t argExpected) {
            const auto value = argObject.find(argKey);
            return value != argObject.end() && value->is_number_integer() && value->get<std::int64_t>() == argExpected;
        }

        // The verb's name for the log.
        const char* nameOf(CompanionOrderCommand::Verb argVerb) {
            switch (argVerb) {
                case CompanionOrderCommand::Verb::FOLLOW:
                    return "follow";
                case CompanionOrderCommand::Verb::WAIT:
                    return "wait";
                case CompanionOrderCommand::Verb::SIT:
                    return "sit";
                case CompanionOrderCommand::Verb::FOLLOW_ACTOR:
                    return "follow_actor";
                case CompanionOrderCommand::Verb::SLEEP:
                    return "sleep";
                default:
                    return "release";
            }
        }

        // The loaded actor argHandle names, only while it is still argFormId.
        RE::Actor* resolve(const RE::ObjectRefHandle& argHandle, RE::FormID argFormId) {
            const auto reference = argHandle.get();
            auto* actor = reference ? reference->As<RE::Actor>() : nullptr;
            if (!actor || actor->GetFormID() != argFormId || RE::TESForm::LookupByID<RE::Actor>(argFormId) != actor) {
                return nullptr;
            }
            return actor;
        }

        // Check on the game thread both at dispatch and after a previous order finishes releasing.
        bool groupOrderCurrent(const CompanionOrderCommand& argCommand) {
            if (!argCommand.groupMember) {
                return true;
            }
            const auto& handshake = ServerHandshake::get();
            if (handshake.groupOrdersGeneration() != argCommand.groupGeneration ||
                (argCommand.verb == CompanionOrderCommand::Verb::SLEEP && handshake.sleepOrdersGeneration() != argCommand.groupGeneration) ||
                (argCommand.verb == CompanionOrderCommand::Verb::SIT && handshake.seatOutcomesGeneration() != argCommand.groupGeneration)) {
                return false;
            }
            // A new registration or a rejoined member cannot inherit the old order.
            const auto currentMember = [&](const GroupOrderMember& member) {
                auto* live = resolve(member.actor, member.formId);
                const auto agent = AgentRegistry::get().findRequest(member.rid, argCommand.session.sessionId, member.registration);
                return live && agent && agent->active && agent->state == Agent::State::MANAGED && agent->characterId == member.characterId &&
                    (!member.joined || DialogueRequests::isGroupMember(member.rid, member.joined)) &&
                    ((member.joined && !member.requiresFollower) || PlayerFollowers::standingOf(*live) == PlayerFollowers::Standing::ACTIVE);
            };
            return currentMember(*argCommand.groupMember) && (!argCommand.groupTarget || currentMember(*argCommand.groupTarget));
        }

        // A cancellation word that is safe to send as a reason code. Anything else is "cancelled".
        const char* cancelReason(const char* argReason) {
            if (!argReason) {
                return "cancelled";
            }
            if (std::strcmp(argReason, "player_cancel") == 0 || std::strcmp(argReason, "push_to_talk") == 0 ||
                std::strcmp(argReason, "player_reset") == 0 || std::strcmp(argReason, "new_line") == 0) {
                return argReason;
            }
            return "cancelled";
        }

        // True for a drop that must not be posted. The server settles those on its own.
        bool silentDrop(const char* argReason) {
            return argReason && (std::strcmp(argReason, "disconnect") == 0 || std::strcmp(argReason, "game_ending") == 0);
        }

        // Scene sleep only. A direct order, a Rechat sleep and every other verb are not this gate.
        // The handshake locks are released before the scene-ticket mutex is taken, and the companion
        // order mutex is not taken here. Callers must not hold that order mutex.
        const char* sceneSleepRefusal(const CompanionOrderCommand& argCommand) {
            if (!argCommand.sceneSleep || argCommand.verb != CompanionOrderCommand::Verb::SLEEP) {
                return nullptr;
            }
            DirectorSceneActions::SceneTicket ticket;
            ticket.sceneId = argCommand.sceneId;
            ticket.chainId = argCommand.chainId;
            ticket.lineIndex = argCommand.sceneLine;
            ticket.action = CompanionOrders::SLEEP_ACTION;
            ticket.session = argCommand.session;
            ticket.actorId = argCommand.formId;
            ticket.characterId = argCommand.sceneCharacterId;
            ticket.connection = argCommand.sceneConnection;
            ticket.offerGeneration = argCommand.sceneOfferGeneration;
            SceneSleepWitness witness;
            witness.sceneCommand = true;
            witness.socketEpoch = argCommand.sceneConnection;
            witness.liveSocketEpoch = ServerSocket::get().connectionEpoch();
            witness.capabilityGeneration = argCommand.sceneOfferGeneration;
            witness.liveSleepGeneration = ServerHandshake::get().sleepOrdersGeneration();
            witness.liveReceiptGeneration = ServerHandshake::get().actionReceiptsGeneration();
            witness.liveSceneSleepGeneration = ServerHandshake::get().directorSceneSleepGeneration();
            witness.exactTicket = DirectorSceneActions::holdsExact(ticket);
            return sceneSleepAuthorized(witness) ? nullptr : "superseded";
        }

    }

    CompanionOrders& CompanionOrders::get() {
        // One instance for the process, created on first use.
        static CompanionOrders instance;
        return instance;
    }

    bool CompanionOrders::install() {
        // Qualification reads the executable once, here, never on a player update. The first slot uses
        // CHIM_CompanionOrders.esp while it is loaded, so saves made with it keep their records; the
        // other slots exist only in CHIM.esp and are optional.
        auto* data = RE::TESDataHandler::GetSingleton();
        const bool legacy = data && PluginForms::loadedFile(*data, OrderQuest::LEGACY_RECORDS.pluginName);
        if (!slots[0].quest.qualify(OrderQuest::slotRecords(0, legacy), 1)) {
            return false;
        }
        std::size_t usable = 1;
        for (std::size_t index = 1; index < slots.size(); ++index) {
            usable += slots[index].quest.qualify(OrderQuest::slotRecords(index, legacy), static_cast<std::uint32_t>(index + 1)) ? 1 : 0;
        }
        spdlog::info("companion_orders_slots usable={} of={}", usable, slots.size());
        return true;
    }

    bool CompanionOrders::canOfferSleep(RE::Actor& argActor) const {
        // The same actor the request is about, and only while the exact-bed records qualified.
        if (!sleepAvailable.load() || !ActorCondition::onMainThread() || argActor.IsPlayerRef() || argActor.IsDeleted() || argActor.IsDisabled() ||
            argActor.IsDead() || !argActor.Is3DLoaded()) {
            return false;
        }
        const auto* state = argActor.AsActorState();
        if (!state || state->IsUnconscious() || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || argActor.IsInCombat() ||
            state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone) {
            return false;
        }
        switch (state->GetSitSleepState()) {
            case RE::SIT_SLEEP_STATE::kWantToSleep:
            case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
            case RE::SIT_SLEEP_STATE::kIsSleeping:
            case RE::SIT_SLEEP_STATE::kWantToWake:
                return false;
            default:
                return true;
        }
    }

    CompanionOrders::Slot* CompanionOrders::slotOf(const RE::ObjectRefHandle& argActor, RE::FormID argFormId) {
        // An NPC is in at most one slot: start() only binds an NPC no other slot holds.
        for (auto& slot : slots) {
            if ((slot.active && slot.active->actor == argActor && slot.active->formId == argFormId) ||
                (slot.transition && slot.transition->command.actor == argActor && slot.transition->command.formId == argFormId)) {
                return &slot;
            }
        }
        return nullptr;
    }

    std::optional<OrderQuest::Pace> CompanionOrders::followPace(RE::Actor& argActor) {
        // Only an applied order of CHIM's own Follow or Follow Actor package, with nothing pending on its slot.
        for (auto& slot : slots) {
            if (!slot.active || slot.transition || slot.cleanup || slot.blocked || slot.active->formId != argActor.GetFormID() ||
                slot.active->actor.get().get() != &argActor ||
                (slot.active->mode != OrderQuest::Mode::FOLLOW && slot.active->mode != OrderQuest::Mode::FOLLOW_ACTOR)) {
                continue;
            }
            return slot.quest.pace();
        }
        return std::nullopt;
    }

    const char* CompanionOrders::setFollowPace(RE::Actor& argActor, OrderQuest::Pace argPace) {
        for (auto& slot : slots) {
            if (!slot.active || slot.transition || slot.cleanup || slot.blocked || slot.active->formId != argActor.GetFormID() ||
                slot.active->actor.get().get() != &argActor ||
                (slot.active->mode != OrderQuest::Mode::FOLLOW && slot.active->mode != OrderQuest::Mode::FOLLOW_ACTOR)) {
                continue;
            }
            if (slot.quest.pace() == argPace) {
                return "unchanged";
            }
            return slot.quest.setPace(argActor, argPace) ? "pace_set" : "records_missing";
        }
        return "no_follow_order";
    }

    CompanionOrders::Slot* CompanionOrders::freeSlot() {
        // The first free slot, so the order of the slots used is always the same.
        for (auto& slot : slots) {
            if (slot.quest.isQualified() && !slot.busy() && slot.quest.ensureRunning() && slot.quest.isClean()) {
                return &slot;
            }
        }
        return nullptr;
    }

    void CompanionOrders::logBusySlots() const {
        // Why no slot was free: the NPC that has each one, and what it is doing there.
        std::string summary;
        for (const auto& slot : slots) {
            const char* state = "quest_not_ready";
            auto formId = slot.quest.heldActorId();
            if (!slot.quest.isQualified()) {
                state = "unavailable";
            } else if (slot.blocked) {
                state = "blocked";
            } else if (slot.cleanup) {
                state = "cleanup";
            } else if (slot.transition) {
                state = "changing";
            } else if (slot.active) {
                state = "order";
                formId = slot.active->formId;
            }
            summary += fmt::format("{}{}:{}:{:08X}", summary.empty() ? "" : ",", slot.quest.slot(), state, formId);
        }
        spdlog::info("companion_orders_slots_busy slots=[{}]", summary);
    }

    bool CompanionOrders::heldElsewhere(RE::Actor& argActor, const Slot* argExcept) const {
        // Another slot's alias entry or package on the NPC: a released NPC whose cleanup is not finished
        // yet, or a teammate whose other aliases a slot would otherwise accept.
        return std::any_of(slots.begin(), slots.end(), [&](const Slot& argSlot) { return &argSlot != argExcept && argSlot.quest.touches(argActor); });
    }

    bool CompanionOrders::offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        std::optional<std::uint64_t> argSleepGeneration, std::uint64_t* argGroupTicket) {
        // Every new line closes the earlier offer and drops an order not yet applied. The ticket must
        // still be current when the offer is published, so a cancellation in between wins.
        std::vector<CompanionOrderCommand> dropped;
        std::uint64_t ticket = 0;
        {
            std::lock_guard lock(mutex);
            dropped.swap(queued);
            openOffer.reset();
            commandQueued = false;
            ticket = ++fence;
        }
        for (const auto& command : dropped) {
            finishReceipt(command, ActionReceipts::Outcome::CANCELLED, "new_line");
        }
        // Each refusal is logged with its reason, so a line without orders can be explained.
        const auto refuse = [&argListener](const char* argReason) {
            spdlog::info("companion_orders_not_offered npc={:08X} reason={}", argListener.GetFormID(), argReason);
            return false;
        };
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!available.load()) {
            return refuse("unavailable");
        }
        if (!ActorCondition::onMainThread() || !player || !LoadEpoch::matches(argSession) || loading.load() || replaced.load() || retained.load()) {
            return refuse("world_changing");
        }
        if (player->GetPosition().GetDistance(argListener.GetPosition()) > DialogueRequests::MAX_LISTENER_DISTANCE) {
            return refuse("too_far");
        }
        // The speaker can acknowledge other actors' orders even when unable to take one personally.
        if (argGroupTicket) {
            *argGroupTicket = ticket;
        }
        // The NPC's own slot when it holds an order, otherwise the first free slot. Other NPCs' orders
        // do not matter; only a slot that is still changing or cleaning up this NPC's order does.
        const RE::ObjectRefHandle handle(static_cast<RE::TESObjectREFR*>(&argListener));
        auto* slot = slotOf(handle, argListener.GetFormID());
        const bool owner = slot != nullptr;
        if (slot && (slot->transition || slot->cleanup || slot->blocked)) {
            return refuse(slot->blocked ? "blocked_until_load" : "cleanup_pending");
        }
        if (!slot) {
            slot = freeSlot();
            if (!slot) {
                logBusySlots();
                return refuse("no_free_order_slot");
            }
        }
        if (!slot->quest.ensureRunning()) {
            return refuse("quest_not_running");
        }
        if (heldElsewhere(argListener, slot)) {
            return refuse("in_other_order_slot");
        }
        if (const auto* reason = slot->quest.ineligibility(argListener, owner)) {
            return refuse(reason);
        }
        const auto rid = ReferenceResolver::toRid(argListener.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->sessionId != argSession.sessionId || agent->characterId <= 0) {
            return refuse("not_managed");
        }
        std::lock_guard lock(mutex);
        if (fence.load() != ticket || !LoadEpoch::matches(argSession)) {
            return false;
        }
        openOffer = Offer{argChainId, argSession, handle, argListener.GetFormID(), rid, agent->characterId,
            Clock::now() + OFFER_LIFETIME, argSleepGeneration};
        return true;
    }

    bool CompanionOrders::sceneEligible(RE::Actor& argListener, const LoadSession& argSession, float argMaxDistance) {
        // The same world checks as offer(). The fence, the open offer and a queued order are left alone.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!available.load() || !ActorCondition::onMainThread() || !player || !LoadEpoch::matches(argSession) || loading.load() || replaced.load() ||
            retained.load()) {
            return false;
        }
        const float maxDistance = argMaxDistance > 0.0f ? argMaxDistance : DialogueRequests::MAX_LISTENER_DISTANCE;
        if (player->GetPosition().GetDistance(argListener.GetPosition()) > maxDistance) {
            return false;
        }
        const RE::ObjectRefHandle handle(static_cast<RE::TESObjectREFR*>(&argListener));
        auto* slot = slotOf(handle, argListener.GetFormID());
        const bool owner = slot != nullptr;
        if (slot && (slot->transition || slot->cleanup || slot->blocked)) {
            return false;
        }
        if (!slot) {
            slot = freeSlot();
            if (!slot) {
                return false;
            }
        }
        if (!slot->quest.ensureRunning() || heldElsewhere(argListener, slot)) {
            return false;
        }
        if (slot->quest.ineligibility(argListener, owner)) {
            return false;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argListener.GetFormID()));
        return agent && agent->state == Agent::State::MANAGED && agent->sessionId == argSession.sessionId && agent->characterId > 0;
    }

    bool CompanionOrders::runScene(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argSceneId, std::uint32_t argLineIndex, const std::string& argAction, std::optional<ActionReceipt> argReceipt) {
        // One verb for this actor and line. A direct order already waiting is not replaced.
        if (!sceneEligible(argListener, argSession) || argChainId.empty()) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        CompanionOrderCommand::Verb verb = CompanionOrderCommand::Verb::RELEASE;
        if (argAction == "follow_player") {
            verb = CompanionOrderCommand::Verb::FOLLOW;
        } else if (argAction == "wait_here") {
            verb = CompanionOrderCommand::Verb::WAIT;
        } else if (argAction == "end_order") {
            verb = CompanionOrderCommand::Verb::RELEASE;
        } else if (argAction == "take_seat" && supportsSit() && SeatOrder::canStart(argListener)) {
            verb = CompanionOrderCommand::Verb::SIT;
        } else {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argListener.GetFormID()));
        if (!agent) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.sceneId = argSceneId;
        ticket.chainId = argChainId;
        ticket.lineIndex = argLineIndex;
        ticket.action = argAction;
        ticket.session = argSession;
        ticket.actorId = argListener.GetFormID();
        ticket.characterId = agent->characterId;
        DirectorSceneActions::remember(ticket);
        CompanionOrderCommand command;
        command.verb = verb;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argListener));
        command.formId = argListener.GetFormID();
        command.chainId = argChainId;
        command.requestId = argReceipt ? argReceipt->originRequestId : argChainId;
        command.receipt = std::move(argReceipt);
        command.fence = fence.load();
        return queueIfIdle(std::move(command));
    }

    bool CompanionOrders::runSceneSleep(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argSceneId, std::uint32_t argLineIndex, std::uint64_t argConnection, std::uint64_t argGeneration,
        std::optional<ActionReceipt> argReceipt) {
        // The frozen generation is the one captured with this actor's scene offer. Ordinary sleep,
        // receipts and scene sleep must each still be that generation. A direct or Rechat offer is
        // not read or closed here. SleepOrder still chooses the bed when the order is applied.
        if (!argReceipt) {
            return false;
        }
        const auto refuse = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            return false;
        };
        const auto sleepGeneration = ServerHandshake::get().sleepOrdersGeneration();
        const auto receiptGeneration = ServerHandshake::get().actionReceiptsGeneration();
        const auto sceneSleepGeneration = ServerHandshake::get().directorSceneSleepGeneration();
        const bool generationLive = argGeneration != 0 && sleepAvailable.load() && sleepGeneration && receiptGeneration &&
            sceneSleepGeneration && *sleepGeneration == argGeneration && *receiptGeneration == argGeneration &&
            *sceneSleepGeneration == argGeneration;
        if (!generationLive) {
            return refuse(ActionReceipts::Outcome::CANCELLED, "superseded");
        }
        if (!canOfferSleep(argListener) || !sceneEligible(argListener, argSession) || argChainId.empty() || argListener.GetFormID() == 0) {
            const auto* reason = !sleepAvailable.load() ? "sleep_unsupported" : "actor_not_eligible";
            if (!sceneEligible(argListener, argSession)) {
                reason = "actors_unavailable";
            }
            return refuse(ActionReceipts::Outcome::REFUSED, reason);
        }
        const auto rid = ReferenceResolver::toRid(argListener.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->characterId <= 0 || argReceipt->action != SLEEP_ACTION || argReceipt->chainId != argChainId ||
            argReceipt->ownerRid != rid || argReceipt->characterId != agent->characterId) {
            return refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.sceneId = argSceneId;
        ticket.chainId = argChainId;
        ticket.lineIndex = argLineIndex;
        ticket.action = SLEEP_ACTION;
        ticket.session = argSession;
        ticket.actorId = argListener.GetFormID();
        ticket.characterId = agent->characterId;
        ticket.connection = argConnection;
        ticket.offerGeneration = argGeneration;
        DirectorSceneActions::remember(ticket);
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::SLEEP;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argListener));
        command.formId = argListener.GetFormID();
        command.chainId = argChainId;
        command.requestId = argReceipt->originRequestId.empty() ? argChainId : argReceipt->originRequestId;
        command.receipt = std::move(argReceipt);
        command.fence = fence.load();
        command.sceneSleep = true;
        command.sceneId = argSceneId;
        command.sceneLine = argLineIndex;
        command.sceneCharacterId = agent->characterId;
        command.sceneConnection = argConnection;
        command.sceneOfferGeneration = argGeneration;
        return queueIfIdle(std::move(command));
    }

    bool CompanionOrders::runSceneFollow(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argSceneId, std::uint32_t argLineIndex, std::uint64_t argConnection, std::uint64_t argFollowConnection, RE::Actor& argTarget,
        bool argPlayerTarget, std::optional<ActionReceipt> argReceipt) {
        // The target was frozen on this actor's roster. The direct-line follow offer is not read or replaced.
        const auto generation = ServerHandshake::get().followActorGeneration();
        if (argFollowConnection == 0 || !generation || *generation != argFollowConnection) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return true;
        }
        if (!sceneEligible(argListener, argSession) || argChainId.empty() || &argTarget == &argListener || argTarget.IsPlayerRef() != argPlayerTarget) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return true;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argListener.GetFormID()));
        if (!agent) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return true;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.sceneId = argSceneId;
        ticket.chainId = argChainId;
        ticket.lineIndex = argLineIndex;
        ticket.action = "follow_actor";
        ticket.session = argSession;
        ticket.actorId = argListener.GetFormID();
        ticket.characterId = agent->characterId;
        ticket.connection = argConnection;
        DirectorSceneActions::remember(ticket);
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::FOLLOW_ACTOR;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argListener));
        command.formId = argListener.GetFormID();
        command.chainId = argChainId;
        command.requestId = argReceipt ? argReceipt->originRequestId : argChainId;
        command.receipt = std::move(argReceipt);
        command.target = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argTarget));
        command.targetFormId = argTarget.GetFormID();
        command.playerTarget = argPlayerTarget;
        command.connection = argFollowConnection;
        command.fence = fence.load();
        (void)queueIfIdle(std::move(command));
        return true;
    }

    bool CompanionOrders::withdrawOffer(const std::string& argChainId) {
        // Only the offer of that line; a newer line already replaced an older one.
        std::lock_guard lock(mutex);
        if (openOffer && openOffer->chainId == argChainId) {
            openOffer.reset();
            return true;
        }
        return false;
    }

    bool CompanionOrders::canOfferRechatSeat(RE::Actor& argActor) const {
        // The Sit package must be in the records. Sleeping, sitting and fighting actors are not offered a seat.
        if (!sitAvailable.load() || !ActorCondition::onMainThread() || argActor.IsPlayerRef() || argActor.IsDeleted() || argActor.IsDisabled() ||
            argActor.IsDead() || !argActor.Is3DLoaded()) {
            return false;
        }
        const auto* state = argActor.AsActorState();
        if (!state || state->IsUnconscious() || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || argActor.IsInCombat() ||
            state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone) {
            return false;
        }
        return state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kNormal;
    }

    bool CompanionOrders::offerRechatSleep(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration) {
        return offerRechatOrder(argResponder, argSession, argChainId, argParentRequestId, argCharacterId, argGeneration, false);
    }

    bool CompanionOrders::offerRechatSeat(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration) {
        return offerRechatOrder(argResponder, argSession, argChainId, argParentRequestId, argCharacterId, argGeneration, true);
    }

    bool CompanionOrders::offerRechatOrder(RE::Actor& argResponder, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration, bool argSeat) {
        // The continuation already admitted this responder. This parent is stored beside any direct offer
        // and beside any earlier parent of the same chain. ticket is captured before the slot checks and
        // stored on the offer, so a line that starts during this call cannot lend the offer its new fence.
        const auto ticket = fence.load();
        if (argChainId.empty() || argParentRequestId.empty() || argCharacterId <= 0 || argGeneration == 0 ||
            !(argSeat ? canOfferRechatSeat(argResponder) : canOfferSleep(argResponder))) {
            return false;
        }
        if (!available.load() || !LoadEpoch::matches(argSession) || loading.load() || replaced.load() || retained.load()) {
            return false;
        }
        const auto formId = argResponder.GetFormID();
        const auto rid = ReferenceResolver::toRid(formId);
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->sessionId != argSession.sessionId || agent->characterId != argCharacterId) {
            return false;
        }
        // The same distance, slot and quest checks as offer(). A continuation that would be refused at
        // apply is not advertised. offer() itself is unchanged.
        const auto refuse = [&argResponder, argSeat](const char* argReason) {
            spdlog::info("{} npc={:08X} reason={}", argSeat ? "rechat_seat_not_offered" : "rechat_sleep_not_offered", argResponder.GetFormID(),
                argReason);
            return false;
        };
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || player->GetPosition().GetDistance(argResponder.GetPosition()) > DialogueRequests::MAX_LISTENER_DISTANCE) {
            return refuse("too_far");
        }
        const RE::ObjectRefHandle handle(static_cast<RE::TESObjectREFR*>(&argResponder));
        auto* slot = slotOf(handle, formId);
        const bool owner = slot != nullptr;
        if (slot && (slot->transition || slot->cleanup || slot->blocked)) {
            return refuse(slot->blocked ? "blocked_until_load" : "cleanup_pending");
        }
        if (!slot) {
            slot = freeSlot();
            if (!slot) {
                logBusySlots();
                return refuse("no_free_order_slot");
            }
        }
        if (!slot->quest.ensureRunning()) {
            return refuse("quest_not_running");
        }
        if (heldElsewhere(argResponder, slot)) {
            return refuse("in_other_order_slot");
        }
        if (const auto* reason = slot->quest.ineligibility(argResponder, owner)) {
            return refuse(reason);
        }
        std::lock_guard lock(mutex);
        if (fence.load() != ticket || !LoadEpoch::matches(argSession)) {
            return false;
        }
        const auto now = Clock::now();
        std::erase_if(rechatSleepOffers, [&](const RechatSleepOffer& argOffer) { return now >= argOffer.expires; });
        const auto sameParent = std::find_if(rechatSleepOffers.begin(), rechatSleepOffers.end(), [&](const RechatSleepOffer& argOffer) {
            return argOffer.chainId == argChainId && argOffer.parentRequestId == argParentRequestId && argOffer.seat == argSeat;
        });
        // A parent that is already waiting keeps the fence it was offered under. A later call must not
        // rewrite it, or an action already in flight would inherit the newer ticket.
        if (sameParent != rechatSleepOffers.end()) {
            return sameParent->fence == ticket && sameParent->generation == argGeneration && sameParent->characterId == argCharacterId &&
                sameParent->rid == rid;
        }
        if (rechatSleepOffers.size() >= RECHAT_SLEEP_OFFER_LIMIT) {
            spdlog::info("rechat_sleep_not_offered npc={:08X} reason=offer_limit", formId);
            return false;
        }
        rechatSleepOffers.push_back(RechatSleepOffer{argChainId, argParentRequestId, argSession, handle, formId, rid, argCharacterId,
            argGeneration, ticket, now + OFFER_LIFETIME, argSeat});
        return true;
    }

    bool CompanionOrders::withdrawRechatSleep(const std::string& argChainId, const std::string& argParentRequestId) {
        // An empty parent drops every offer on that chain. A named parent drops only that continuation,
        // which is how an unsent or rejected continuation leaves earlier admitted offers stored.
        std::lock_guard lock(mutex);
        if (argParentRequestId.empty()) {
            ++rechatSleepFence;
        }
        const auto before = rechatSleepOffers.size();
        std::erase_if(rechatSleepOffers, [&](const RechatSleepOffer& argOffer) {
            if (argOffer.chainId != argChainId) {
                return false;
            }
            return argParentRequestId.empty() || argOffer.parentRequestId == argParentRequestId;
        });
        return rechatSleepOffers.size() != before;
    }

    void CompanionOrders::clearRechatSleepOffers() {
        // The exchange may already be gone. Reset, new input and a new root still drop what it left.
        std::lock_guard lock(mutex);
        ++rechatSleepFence;
        rechatSleepOffers.clear();
    }

    bool CompanionOrders::rechatSleepPending(const std::string& argChainId, const std::string& argParentRequestId,
        std::uint64_t argGeneration, bool argSeat) {
        // The queued continuation may send the flags only while this exact offer is still current,
        // including the fence captured when it was stored.
        std::lock_guard lock(mutex);
        const auto now = Clock::now();
        const auto ticket = fence.load();
        return std::any_of(rechatSleepOffers.begin(), rechatSleepOffers.end(), [&](const RechatSleepOffer& argOffer) {
            return argOffer.chainId == argChainId && argOffer.parentRequestId == argParentRequestId && argOffer.seat == argSeat &&
                argOffer.generation == argGeneration && argOffer.fence == ticket && LoadEpoch::matches(argOffer.session) &&
                now < argOffer.expires;
        });
    }

    ActionOrderResult CompanionOrders::takeRechatSleep(const nlohmann::json& argResult, const std::string& argChainId,
        const std::string& argRequestId, const std::string& argSessionId) {
        // The parent is checked before any offer is taken. A mismatch leaves every stored parent in place.
        // A matching parent with the wrong action, or a verb other than sleep, is refused the same way:
        // that offer stays for a later exact go_to_sleep. Follow, Wait, Sit, Release and targeted follow
        // are never returned from this path.
        ActionOrderResult taken;
        const auto parentField = argResult.find("rechat_parent_request_id");
        if (parentField == argResult.end() || !parentField->is_string() || parentField->get_ref<const std::string&>().empty()) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argChainId);
            taken.refusal = "binding_mismatch";
            return taken;
        }
        const auto& parentId = parentField->get_ref<const std::string&>();
        const auto order = argResult.find(RESULT_FIELD);
        // take_seat with verb sit takes the Sit offer of that parent; go_to_sleep with verb sleep its Sleep offer.
        const bool seat = hasText(argResult, "action", "take_seat");
        const bool sleepAction = seat || hasText(argResult, "action", "go_to_sleep");
        const bool sleepVerb = order != argResult.end() && order->is_object() && hasText(*order, "verb", seat ? "sit" : "sleep");
        const auto sleepGeneration = seat ? ServerHandshake::get().actionReceiptsGeneration() : ServerHandshake::get().sleepOrdersGeneration();
        const auto receiptGeneration = ServerHandshake::get().actionReceiptsGeneration();
        std::lock_guard lock(mutex);
        const auto found = std::find_if(rechatSleepOffers.begin(), rechatSleepOffers.end(), [&](const RechatSleepOffer& argOffer) {
            return argOffer.chainId == argChainId && argOffer.parentRequestId == parentId && argOffer.seat == seat;
        });
        if (found == rechatSleepOffers.end()) {
            spdlog::info("companion_order_rejected reason=no_matching_offer chain_id={}", argChainId);
            taken.refusal = "no_matching_offer";
            return taken;
        }
        if (!sleepAction || !sleepVerb) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argChainId);
            taken.refusal = "binding_mismatch";
            return taken;
        }
        const auto offered = std::move(*found);
        rechatSleepOffers.erase(found);
        const bool generationLive = (seat ? sitAvailable.load() : sleepAvailable.load()) && sleepGeneration && receiptGeneration &&
            *sleepGeneration == offered.generation && *receiptGeneration == offered.generation;
        if (!generationLive) {
            spdlog::info("companion_order_rejected reason={} chain_id={}", seat ? "sit_unsupported" : "sleep_unsupported", argChainId);
            taken.refusal = seat ? "sit_unsupported" : "sleep_unsupported";
            return taken;
        }
        if (!hasText(*order, "chain_id", offered.chainId) || !hasText(*order, "owner_rid", offered.rid) ||
            !hasText(argResult, "owner_rid", offered.rid) || !hasInteger(*order, "character_id", offered.characterId) ||
            !hasInteger(argResult, "character_id", offered.characterId) || argSessionId != offered.session.sessionId ||
            !LoadEpoch::matches(offered.session) || Clock::now() >= offered.expires) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argChainId);
            taken.refusal = "binding_mismatch";
            return taken;
        }
        taken.command = CompanionOrderCommand{seat ? CompanionOrderCommand::Verb::SIT : CompanionOrderCommand::Verb::SLEEP, offered.session,
            offered.actor, offered.formId, offered.chainId, argRequestId, offered.fence};
        taken.command->rechatParent = true;
        taken.command->rechatFence = rechatSleepFence.load();
        return taken;
    }

    // Only the caller that still owns this direct line may attach a roster.
    bool CompanionOrders::bindGroup(RE::Actor& argSpeaker, const LoadSession& argSession, const std::string& argChain,
        std::vector<GroupOrderMember> argMembers, std::uint64_t argGeneration, std::uint64_t argTicket) {
        const auto rid = ReferenceResolver::toRid(argSpeaker.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || !agent->active || agent->state != Agent::State::MANAGED || agent->sessionId != argSession.sessionId ||
            agent->characterId <= 0 || argMembers.size() < 2 || argMembers.size() > OrderQuest::GROUP_LIMIT) {
            return false;
        }
        std::lock_guard lock(mutex);
        if (!argTicket || fence.load() != argTicket || !LoadEpoch::matches(argSession) || (openOffer && openOffer->chainId != argChain)) {
            return false;
        }
        if (!openOffer) {
            openOffer = Offer{argChain, argSession, {}, argSpeaker.GetFormID(), rid, agent->characterId,
                Clock::now() + OFFER_LIFETIME, std::nullopt, true};
        }
        openOffer->members = std::move(argMembers);
        openOffer->generation = argGeneration;
        return true;
    }

    // Redeem the roster once. This thread checks only captured values, never live actors.
    std::vector<CompanionOrderCommand> CompanionOrders::takeGroup(const nlohmann::json& argResult, const SpeechLine& argLine,
        const std::string& argSession) {
        const auto batch = argResult.find("group_orders");
        if (batch == argResult.end()) {
            return {};
        }
        std::lock_guard lock(mutex);
        if (!openOffer || openOffer->chainId != argLine.chainId || openOffer->members.empty()) {
            return {};
        }
        const auto offer = std::move(*openOffer);
        openOffer.reset();
        if (!batch->is_array() || batch->size() > offer.members.size() || argResult.contains(RESULT_FIELD) ||
            !argResult.contains("segment") || !hasInteger(argResult.at("segment"), "index", 0) ||
            argLine.speakerId != offer.formId || !hasInteger(argResult, "speaker_character_id", offer.characterId) ||
            argSession != offer.session.sessionId || Clock::now() >= offer.expires || !LoadEpoch::matches(offer.session)) {
            return {};
        }
        std::vector<CompanionOrderCommand> commands;
        for (const auto& row : *batch) {
            const auto id = row.find("message_id");
            const auto payload = row.find("payload");
            if (id == row.end() || !id->is_number_integer() || payload == row.end() || !hasText(*payload, "type", "dialogue.action") ||
                !payload->contains("result") || !payload->at("result").is_object()) {
                return {};
            }
            auto receipt = ActionReceipts::prepare(id->get<std::int64_t>(), *payload, offer.session);
            const auto& result = payload->at("result");
            if (!receipt || receipt->chainId != offer.chainId || receipt->originRequestId != argLine.requestId ||
                !hasText(result, "kind", "npc_action")) {
                return {};
            }
            const auto member = std::ranges::find(offer.members, receipt->ownerRid, &GroupOrderMember::rid);
            if (member == offer.members.end() || !member->orders || member->characterId != receipt->characterId ||
                std::ranges::any_of(commands, [&](const auto& prior) {
                    return prior.formId == member->formId || prior.receipt->messageId == receipt->messageId;
                })) {
                return {};
            }
            CompanionOrderCommand command;
            command.actor = member->actor;
            command.formId = member->formId;
            command.session = offer.session;
            command.chainId = offer.chainId;
            command.requestId = argLine.requestId;
            command.groupMember = *member;
            command.groupGeneration = offer.generation;
            command.fence = fence.load();
            if (receipt->action == "follow_actor" && member->follow && result.contains("follow_actor")) {
                const auto target = std::ranges::find_if(offer.members, [&](const auto& candidate) {
                    return hasText(result.at("follow_actor"), "target_rid", candidate.rid);
                });
                if (target == offer.members.end() || target == member || result.contains(RESULT_FIELD)) {
                    return {};
                }
                command.verb = CompanionOrderCommand::Verb::FOLLOW_ACTOR;
                command.target = target->actor;
                command.targetFormId = target->formId;
                command.groupTarget = *target;
                command.connection = offer.generation;
            } else {
                const auto order = result.find(RESULT_FIELD);
                if (order == result.end() || !hasText(*order, "chain_id", offer.chainId) || !hasText(*order, "owner_rid", member->rid) ||
                    !hasInteger(*order, "character_id", member->characterId)) {
                    return {};
                }
                const auto verb = verbOf(*order, member->seat, member->sleep);
                using Verb = CompanionOrderCommand::Verb;
                if (!verb || !((*verb == Verb::FOLLOW && receipt->action == "follow_player") ||
                    (*verb == Verb::WAIT && receipt->action == "wait_here") || (*verb == Verb::RELEASE && receipt->action == "end_order") ||
                    (*verb == Verb::SIT && receipt->action == "take_seat") || (*verb == Verb::SLEEP && receipt->action == SLEEP_ACTION))) {
                    return {};
                }
                command.verb = *verb;
            }
            // The recipient comes from the redeemed roster, never from the audio metadata.
            const auto clip = row.find("acknowledgement");
            if (ConversationRegistry::enabled() && SpeakerManager::extraVoiceAvailable() &&
                member->formId != offer.formId && clip != row.end() && clip->is_object() &&
                clip->contains("file") && clip->at("file").is_string() && clip->contains("text") && clip->at("text").is_string()) {
                const auto& file = clip->at("file").get_ref<const std::string&>();
                const auto& text = clip->at("text").get_ref<const std::string&>();
                if (file.size() == 68 && file.ends_with(".wav") && file.find_first_not_of("0123456789abcdef") == 64 &&
                    !text.empty() && text.size() <= 64 && text.find_first_of("\r\n") == std::string::npos) {
                    SpeechLine voice;
                    voice.speakerId = member->formId;
                    voice.listenerId = SpeechLine::PLAYER_ID;
                    voice.hideSubtitle = true;
                    voice.beforePresentation = [this, saved = command]() {
                        // Recheck the redeemed joining on the game thread and rate-limit each recipient independently.
                        const auto now = Clock::now();
                        std::erase_if(nextReply, [now](const auto& entry) { return entry.second <= now; });
                        return groupOrderCurrent(saved) && nextReply.emplace(saved.groupMember->formId, now + std::chrono::seconds(8)).second;
                    };
                    voice.originEpoch = offer.session.localEpoch;
                    voice.microphoneEpoch = argLine.microphoneEpoch;
                    voice.chainId = offer.chainId;
                    voice.requestId = argLine.requestId;
                    voice.utteranceId = "order-" + std::to_string(receipt->messageId);
                    voice.text = text;
                    voice.audioPath = file;
                    voice.rechatTurnCurrent = argLine.rechatTurnCurrent;
                    voice.playbackCurrent = [this, session = offer.session, generation = offer.generation, ticket = command.fence,
                        turn = argLine.rechatTurnCurrent]() {
                        return fence.load() == ticket && (!turn || turn()) && LoadEpoch::matches(session) &&
                            ServerHandshake::get().groupOrdersGeneration() == generation;
                    };
                    // Reject late order outcomes at admission. Waiting for a line gap must not expire a queued reply.
                    receipt->onGroupApplied = [voice = std::move(voice), used = std::make_shared<std::atomic_bool>(false),
                        until = Clock::now() + std::chrono::seconds(6)]() mutable {
                        if (!used->exchange(true) && Clock::now() < until && voice.playbackCurrent()) {
                            SpeakerManager::get(AudioManager::EXTRA_VOICE).say(std::move(voice));
                        }
                    };
                }
            }
            command.receipt = std::move(receipt);
            commands.push_back(std::move(command));
        }
        return commands;
    }

    // Accept one bounded batch after playback admission. Never replace an unrelated pending command.
    void CompanionOrders::queueGroup(std::vector<CompanionOrderCommand> argCommands, bool argAccepted) {
        if (argCommands.empty()) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (argAccepted && queued.empty() && argCommands.size() <= OrderQuest::GROUP_LIMIT && argCommands.front().fence == fence.load()) {
                queued = std::move(argCommands);
                commandQueued = true;
                return;
            }
        }
        for (const auto& command : argCommands) {
            finishReceipt(command, ActionReceipts::Outcome::CANCELLED, argAccepted ? "superseded" : "cancelled");
        }
    }

    std::optional<CompanionOrderCommand> CompanionOrders::takeReplyOrder(const nlohmann::json& argResult, const SpeechLine& argLine,
        const std::string& argSessionId) {
        // Every field must name the offered line, NPC, character and session, with its JSON type; the
        // verb is the only thing the server chooses. A reply of the offered line closes the offer even
        // when it fails, so an order is taken at most once; a reply of another line leaves it open.
        const auto order = argResult.find(RESULT_FIELD);
        if (order == argResult.end()) {
            return std::nullopt;
        }
        std::lock_guard lock(mutex);
        if (!openOffer || openOffer->groupOnly || !order->is_object() || argLine.chainId != openOffer->chainId || !hasText(*order, "chain_id", openOffer->chainId)) {
            spdlog::info("companion_order_rejected reason=no_matching_offer chain_id={}", argLine.chainId);
            return std::nullopt;
        }
        if (hasText(*order, "verb", "sleep")) {
            spdlog::info("companion_order_rejected reason=receipt_required chain_id={}", argLine.chainId);
            return std::nullopt;
        }
        const auto offered = std::move(*openOffer);
        openOffer.reset();
        const auto verb = verbOf(*order, sitAvailable.load(), false);
        // Every NPC reply line carries its segment; the order belongs to the first one only.
        const auto segment = argResult.find("segment");
        const bool firstSegment = segment != argResult.end() && segment->is_object() && hasInteger(*segment, "index", 0);
        if (!verb || !firstSegment || !hasText(*order, "owner_rid", offered.rid) || ReferenceResolver::toRid(argLine.speakerId) != offered.rid ||
            argLine.speakerId != offered.formId || !hasInteger(*order, "character_id", offered.characterId) ||
            !hasInteger(argResult, "speaker_character_id", offered.characterId) || argSessionId != offered.session.sessionId ||
            !LoadEpoch::matches(offered.session) || Clock::now() >= offered.expires) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argLine.chainId);
            return std::nullopt;
        }
        return CompanionOrderCommand{*verb, offered.session, offered.actor, offered.formId, offered.chainId, argLine.requestId, fence.load()};
    }

    ActionOrderResult CompanionOrders::takeActionOrder(const nlohmann::json& argResult, const std::string& argChainId,
        const std::string& argRequestId, const std::string& argSessionId) {
        // The same binding as takeReplyOrder(), with the message's owner_rid and character_id in place of
        // the reply line's speaker; there are no segments, the message carries one action.
        ActionOrderResult taken;
        const auto order = argResult.find(RESULT_FIELD);
        if (order == argResult.end()) {
            return taken;
        }
        const auto sleepGeneration = ServerHandshake::get().sleepOrdersGeneration();
        // A Rechat parent belongs to takeRechatSleep(). Another companion action that carries one is
        // refused here, so neither the direct offer nor the stored sleep offer is consumed.
        if (argResult.contains("rechat_parent_request_id")) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argChainId);
            taken.refusal = "binding_mismatch";
            return taken;
        }
        std::lock_guard lock(mutex);
        if (!openOffer || openOffer->groupOnly || !order->is_object() || argChainId != openOffer->chainId || !hasText(*order, "chain_id", openOffer->chainId)) {
            spdlog::info("companion_order_rejected reason=no_matching_offer chain_id={}", argChainId);
            taken.refusal = "no_matching_offer";
            return taken;
        }
        const auto offered = std::move(*openOffer);
        openOffer.reset();
        const bool sleepAction = hasText(argResult, "action", "go_to_sleep");
        const bool sleepOffered = sleepAction && offered.sleepGeneration && sleepAvailable.load() &&
            sleepGeneration == offered.sleepGeneration;
        const auto verb = verbOf(*order, sitAvailable.load(), sleepOffered);
        const bool sitUnsupported = !verb && hasText(*order, "verb", "sit") && !sitAvailable.load();
        const bool sleepUnsupported = !verb && hasText(*order, "verb", "sleep") && !sleepOffered;
        if (!verb || (sleepAction && *verb != CompanionOrderCommand::Verb::SLEEP) ||
            !hasText(*order, "owner_rid", offered.rid) || !hasText(argResult, "owner_rid", offered.rid) ||
            !hasInteger(*order, "character_id", offered.characterId) || !hasInteger(argResult, "character_id", offered.characterId) ||
            argSessionId != offered.session.sessionId || !LoadEpoch::matches(offered.session) || Clock::now() >= offered.expires) {
            spdlog::info("companion_order_rejected reason=binding_mismatch chain_id={}", argChainId);
            taken.refusal = sleepUnsupported ? "sleep_unsupported" : (sitUnsupported ? "sit_unsupported" : "binding_mismatch");
            return taken;
        }
        taken.command = CompanionOrderCommand{*verb, offered.session, offered.actor, offered.formId, offered.chainId, argRequestId, fence.load()};
        return taken;
    }

    void CompanionOrders::queue(CompanionOrderCommand argCommand) {
        // A cancellation since the order was taken already dropped it. Receipts are posted after the
        // lock: the report queues a request, and it must not run while this mutex is held.
        std::optional<CompanionOrderCommand> reportCommand;
        ActionReceipts::Outcome reportOutcome = ActionReceipts::Outcome::CANCELLED;
        const char* reportReason = nullptr;
        std::optional<ActionReceipt> replacedReceipt;
        {
            std::lock_guard lock(mutex);
            if (argCommand.fence != fence.load() ||
                (argCommand.rechatParent && argCommand.rechatFence != rechatSleepFence.load())) {
                spdlog::info("companion_order_rejected reason=cancelled chain_id={}", argCommand.chainId);
                reportCommand = std::move(argCommand);
                reportReason = "cancelled";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SLEEP && !argCommand.receipt) {
                spdlog::info("companion_order_rejected reason=receipt_required chain_id={}", argCommand.chainId);
            } else if (!queued.empty() && (argCommand.rechatParent || queued.front().groupMember)) {
                // The Rechat sleep order waits behind a direct order that was already taken.
                spdlog::info("companion_order_rejected reason=direct_pending chain_id={}", argCommand.chainId);
                reportCommand = std::move(argCommand);
                reportOutcome = ActionReceipts::Outcome::REFUSED;
                reportReason = "no_free_order_slot";
            } else {
                // A direct order is applied ahead of a Rechat sleep that is already waiting. The sleep
                // receipt is kept and reported; it is not dropped with the command.
                if (!queued.empty() && queued.front().rechatParent && queued.front().receipt) {
                    spdlog::info("companion_order_cancelled reason=superseded chain_id={}", queued.front().chainId);
                    replacedReceipt = std::move(*queued.front().receipt);
                }
                spdlog::info("companion_order_taken verb={} chain_id={} request_id={}", nameOf(argCommand.verb), argCommand.chainId, argCommand.requestId);
                // NPC plans' orders wait side by side, one per NPC (two sits in one frame both apply); any other order
                // replaces everything waiting.
                const bool planOnly = argCommand.planOwned &&
                    std::all_of(queued.begin(), queued.end(), [](const CompanionOrderCommand& argQueued) { return argQueued.planOwned; });
                if (planOnly) {
                    std::erase_if(queued, [&](const CompanionOrderCommand& argQueued) { return argQueued.formId == argCommand.formId; });
                    if (!queued.empty()) {
                        spdlog::info("companion_order_queued_beside npc={:08X} waiting={}", argCommand.formId, queued.size());
                    }
                } else {
                    queued.clear();
                }
                queued.push_back(std::move(argCommand));
                commandQueued = true;
            }
        }
        if (reportCommand) {
            finishReceipt(*reportCommand, reportOutcome, reportReason);
        }
        if (replacedReceipt) {
            ActionReceipts::get().report(*replacedReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
        }
    }

    bool CompanionOrders::queueIfIdle(CompanionOrderCommand argCommand) {
        // A waiting direct order keeps its place. A fence change since the command was built drops this one.
        std::lock_guard lock(mutex);
        if (!queued.empty() || commandQueued || argCommand.fence != fence.load()) {
            spdlog::info("companion_order_rejected reason=order_pending chain_id={}", argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::CANCELLED, "order_pending");
            return false;
        }
        spdlog::info("companion_order_taken verb={} chain_id={} request_id={} source=director_scene", nameOf(argCommand.verb), argCommand.chainId,
            argCommand.requestId);
        queued.push_back(std::move(argCommand));
        commandQueued = true;
        return true;
    }

    void CompanionOrders::cancelPending(const char* argReason) {
        // Raising the fence also refuses an order taken earlier but not yet queued or applied.
        // A disconnect or a load invalidates reports first, so the dropped order is not posted.
        const bool silence = silentDrop(argReason);
        if (silence) {
            ActionReceipts::get().invalidate();
        }
        std::vector<CompanionOrderCommand> dropped;
        {
            std::lock_guard lock(mutex);
            if (openOffer || !queued.empty() || !rechatSleepOffers.empty()) {
                spdlog::info("companion_order_cancelled reason={}", argReason);
            }
            dropped.swap(queued);
            openOffer.reset();
            rechatSleepOffers.clear();
            commandQueued = false;
            ++fence;
            if (argReason && std::strcmp(argReason, "player_cancel") == 0) {
                unprovenSleepCancelThrough = appliedGeneration.load();
            }
        }
        for (const auto& command : dropped) {
            if (silence && command.receipt) {
                ActionReceipts::get().discard(*command.receipt);
            } else {
                finishReceipt(command, ActionReceipts::Outcome::CANCELLED, cancelReason(argReason));
            }
        }
    }

    void CompanionOrders::onDisconnected() {
        // The player can no longer end the orders by voice, so every order applied until now ends.
        // Reports not yet sent are dropped with it, including an inspect that was still walking.
        ActionReceipts::get().invalidate();
        cancelPending("disconnect");
        disconnectRelease = appliedGeneration.load();
    }

    void CompanionOrders::onGameEnding() {
        // Only fences change here; the game thread keeps the ledger until it knows whether the world
        // was replaced or kept.
        cancelPending("game_ending");
        loading = true;
    }

    void CompanionOrders::onGameStarted(bool argReplaced) {
        // The flag is set before loading ends, so the player update never sees neither.
        (argReplaced ? replaced : retained) = true;
        loading = false;
        // On the game thread the saved or kept modes are turned off at once, also on an unqualified runtime.
        // A slot whose order the loaded co-save holds keeps the save's mode, so its NPC does not get up
        // before the player update takes the order back; restoreSaved() turns it off if it cannot.
        if (ActorCondition::onMainThread()) {
            for (std::size_t index = 0; index < slots.size(); ++index) {
                const bool kept = argReplaced && slots[index].quest.isQualified() &&
                    std::any_of(savedOrders.begin(), savedOrders.end(), [index](const SavedOrder& argOrder) { return argOrder.slot == index; });
                if (!kept) {
                    slots[index].quest.disableMode();
                }
            }
        }
    }

    void CompanionOrders::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // Idle cost: a few atomic reads. Game work happens only for a world change, a queued order, an
        // active order or a cleanup, and never while a load is under way.
        if (!available.load() || loading.load()) {
            return;
        }
        if (replaced.exchange(false)) {
            // A new world: nothing of the old one is kept, and every slot's saved aliases are scrubbed first.
            retained = false;
            nextReply.clear();
            for (auto& slot : slots) {
                slot.quest.disableMode();
                slot.quest.onWorldReplaced();
                closeSeatReceipt(slot, "load_failed");
                closeSleepReceipt(slot, "load_failed");
                slot.sleepProven = false;
                slot.sleepGeneration = 0;
                slot.active.reset();
                dropTransition(slot, ActionReceipts::Outcome::CANCELLED, "cancelled", false);
                if (slot.releaseReceipt) {
                    ActionReceipts::get().discard(*slot.releaseReceipt);
                    slot.releaseReceipt.reset();
                }
                slot.blocked = false;
                slot.cleanup = slot.quest.isQualified();
                slot.cleanupHold = "";
                slot.followerHeld = false;
                slot.heldActor = {};
                slot.heldFormId = 0;
            }
            restoreSaved();
            nextCheck = Clock::now();
        } else if (retained.exchange(false)) {
            // A failed load kept this world: its orders end and the ledgers are cleaned up as usual. A
            // release that already failed is not tried again.
            savedOrders.clear();
            for (auto& slot : slots) {
                closeSeatReceipt(slot, "load_failed");
                closeSleepReceipt(slot, "load_failed");
                slot.sleepProven = false;
                slot.sleepGeneration = 0;
                dropTransition(slot, ActionReceipts::Outcome::CANCELLED, "cancelled", false);
                if (slot.releaseReceipt) {
                    ActionReceipts::get().discard(*slot.releaseReceipt);
                    slot.releaseReceipt.reset();
                }
                if (!slot.quest.isQualified()) {
                    continue;
                }
                if (slot.blocked) {
                    slot.quest.disableMode();
                } else {
                    quarantine(slot, "load_failed");
                }
            }
            nextCheck = Clock::now();
        }
        takeUnprovenSleepCancellation();
        if (resetQueued.load()) {
            std::optional<ResetRequest> request;
            std::vector<ResetRequest> releases;
            {
                std::lock_guard lock(mutex);
                request = std::move(resetRequest);
                resetRequest.reset();
                releases.swap(releaseRequests);
                resetQueued = false;
            }
            if (request) {
                reset(request->actor, request->formId, request->otherReleased);
            }
            // A release a load or ResumeActor already ended changes nothing.
            for (const auto& release : releases) {
                if (NpcControl::get().isReleased(release.formId)) {
                    reset(release.actor, release.formId, false, true);
                }
            }
        }
        if (haltQueued.exchange(false)) {
            halt();
        }
        if (commandQueued.load()) {
            std::optional<CompanionOrderCommand> command;
            {
                std::lock_guard lock(mutex);
                if (!queued.empty()) {
                    command = std::move(queued.front());
                    queued.erase(queued.begin());
                }
                commandQueued = !queued.empty();
            }
            if (command) {
                apply(*command, argPlayer);
            }
        }
        if (std::none_of(slots.begin(), slots.end(), [](const Slot& argSlot) { return argSlot.active || argSlot.cleanup; })) {
            return;
        }
        const auto now = Clock::now();
        if (now < nextCheck) {
            return;
        }
        nextCheck = now + SUPERVISE_INTERVAL;
        for (auto& slot : slots) {
            if (slot.active || slot.cleanup) {
                supervise(slot, argPlayer);
            }
        }
    }

    bool CompanionOrders::requestReset(RE::Actor& argActor, bool argOtherReleased) {
        // Whatever the conversation was about to order is dropped first, so nothing CHIM was told
        // before the key press can bind the NPC again after the reset.
        if (!available.load()) {
            return false;
        }
        cancelPending("player_reset");
        std::lock_guard lock(mutex);
        resetRequest = ResetRequest{RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor)), argActor.GetFormID(), argOtherReleased};
        resetQueued = true;
        return true;
    }

    bool CompanionOrders::requestRelease(RE::Actor& argActor) {
        // Unlike the reset key, other NPCs' offers stay: apply() refuses only this NPC while it is released.
        if (!available.load()) {
            return false;
        }
        std::lock_guard lock(mutex);
        if (releaseRequests.size() >= NpcControl::MAX_RELEASED) {
            spdlog::warn("companion_orders_release_dropped actor={:08X} reason=full", argActor.GetFormID());
            return false;
        }
        releaseRequests.push_back(ResetRequest{RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor)), argActor.GetFormID(), false});
        resetQueued = true;
        return true;
    }

    void CompanionOrders::reset(const RE::ObjectRefHandle& argActor, RE::FormID argFormId, bool argOtherReleased, bool argQuiet) {
        // A slot counts when its order or pending change names the NPC, or its alias or package is
        // still on it (an order quarantined or released but not cleaned up yet). Each one is ended
        // through the usual release; what cannot finish now is left to that slot's cleanup.
        auto* actor = resolve(argActor, argFormId);
        std::size_t touched = 0;
        for (auto& slot : slots) {
            if (!slot.quest.isQualified()) {
                continue;
            }
            const bool named = (slot.active && slot.active->formId == argFormId) || (slot.transition && slot.transition->command.formId == argFormId);
            if (!named && !(actor && slot.quest.touches(*actor))) {
                continue;
            }
            ++touched;
            endSlotForPlayer(slot, argQuiet ? "plugin_release" : "player_reset", argFormId);
        }
        if (actor && actor->Is3DLoaded() && actor->GetActorRuntimeData().currentProcess) {
            actor->EvaluatePackage(true, false);
        }
        spdlog::info("companion_orders_reset actor={:08X} slots={} other_released={} quiet={}", argFormId, touched, argOtherReleased, argQuiet);
        if (argQuiet) {
            return;
        }
        const std::string name = actor ? actor->GetDisplayFullName() : "The NPC";
        const auto notice = touched > 0 || argOtherReleased ? "CHIM: " + name + " is back to its own behaviour."
                                                            : "CHIM: " + name + " had no CHIM packages.";
        RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
    }

    void CompanionOrders::endSlotForPlayer(Slot& argSlot, const char* argReason, RE::FormID argFormId) {
        // The usual release, so what cannot finish now is left to the slot's cleanup. A pending change
        // is dropped first, so it cannot bind the NPC again afterwards.
        dropTransition(argSlot, ActionReceipts::Outcome::CANCELLED, argReason, true);
        argSlot.sitResumesFollow = false;
        if (argSlot.blocked) {
            // State CHIM did not write: only the mode goes off, as for any blocked slot.
            releaseFollower(argSlot);
            argSlot.quest.disableMode();
            spdlog::warn("companion_order_reset_blocked slot={} actor={:08X} reason={}", argSlot.quest.slot(), argFormId, argReason);
        } else if (argSlot.active) {
            endOrder(argSlot, argReason);
        } else {
            quarantine(argSlot, argReason);
        }
    }

    bool CompanionOrders::queuePlayerOrder(RE::Actor& argActor, CompanionOrderCommand::Verb argVerb, const LoadSession& argSession) {
        // Only Wait and Follow are offered as buttons. The checks are those of a Director scene order;
        // apply() checks everything again on the player update before any alias changes.
        if (argVerb != CompanionOrderCommand::Verb::WAIT && argVerb != CompanionOrderCommand::Verb::FOLLOW) {
            return false;
        }
        if (!sceneEligible(argActor, argSession)) {
            spdlog::info("companion_order_not_queued source=player npc={:08X} reason=not_eligible", argActor.GetFormID());
            return false;
        }
        CompanionOrderCommand command;
        command.verb = argVerb;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.fence = fence.load();
        command.playerOrder = true;
        // queue() lets this replace an order still waiting, as a newer line's order would.
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::queueApproach(RE::Actor& argActor, const LoadSession& argSession) {
        // queuePlayerOrder's Follow, marked so apply() uses the CHIM package for a follower as well.
        if (!sceneEligible(argActor, argSession)) {
            spdlog::info("companion_order_not_queued source=come_closer npc={:08X} reason=not_eligible", argActor.GetFormID());
            return false;
        }
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::FOLLOW;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.fence = fence.load();
        command.playerOrder = true;
        command.approach = true;
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::isApproaching(RE::Actor& argActor) {
        // A queued order of the same NPC comes first: it replaces whatever the slot holds.
        const auto formId = argActor.GetFormID();
        {
            std::lock_guard lock(mutex);
            for (const auto& command : queued) {
                if (command.formId == formId) {
                    return command.approach;
                }
            }
        }
        const auto* slot = slotOf(RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor)), formId);
        if (!slot) {
            return false;
        }
        return slot->transition ? slot->transition->command.approach : slot->active->approach;
    }

    bool CompanionOrders::queuePlanFollow(RE::Actor& argActor, const LoadSession& argSession, bool argWalk) {
        // queuePlayerOrder's Follow at the plan's distance; apply() checks everything again before any alias changes.
        if (!sceneEligible(argActor, argSession, PLAN_FOLLOW_DISTANCE)) {
            spdlog::info("companion_order_not_queued source=npc_plan npc={:08X} walk={} reason=not_eligible", argActor.GetFormID(), argWalk);
            return false;
        }
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::FOLLOW;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.fence = fence.load();
        command.playerOrder = !argWalk;
        command.planOwned = argWalk;
        command.maxDistance = PLAN_FOLLOW_DISTANCE;
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::queuePlanFollowActor(RE::Actor& argActor, RE::Actor& argTarget, const LoadSession& argSession) {
        // The same checks as queuePlanFollow; apply() checks the target again (followTargetRefusal) before any alias changes.
        const auto connection = ServerHandshake::get().followActorGeneration();
        if (argTarget.IsPlayerRef() || !connection || !sceneEligible(argActor, argSession, PLAN_FOLLOW_DISTANCE)) {
            spdlog::info("companion_order_not_queued source=npc_plan verb=follow_actor npc={:08X} reason=not_eligible", argActor.GetFormID());
            return false;
        }
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::FOLLOW_ACTOR;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.target = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argTarget));
        command.targetFormId = argTarget.GetFormID();
        command.connection = *connection;
        command.fence = fence.load();
        command.maxDistance = PLAN_FOLLOW_DISTANCE;
        command.planOwned = true;
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::queuePlanSit(RE::Actor& argActor, RE::TESObjectREFR& argSeat, const LoadSession& argSession) {
        // queuePlanFollow's checks; apply() and start() check the Sit package, the NPC and the seat again.
        if (!sitAvailable.load() || !sceneEligible(argActor, argSession, PLAN_FOLLOW_DISTANCE)) {
            spdlog::info("companion_order_not_queued source=npc_plan verb=sit npc={:08X} reason=not_eligible", argActor.GetFormID());
            return false;
        }
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::SIT;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.fence = fence.load();
        command.maxDistance = PLAN_FOLLOW_DISTANCE;
        command.planOwned = true;
        command.seat = RE::ObjectRefHandle(&argSeat);
        command.seatFormId = argSeat.GetFormID();
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::queuePlanWalkTo(RE::Actor& argActor, RE::TESObjectREFR& argObject, const LoadSession& argSession) {
        // queuePlanFollow's checks, and the exact Sleep package that carries the walk; start() checks the object again
        // before the point is placed.
        if (!sleepAvailable.load() || !sceneEligible(argActor, argSession, PLAN_FOLLOW_DISTANCE)) {
            spdlog::info("companion_order_not_queued source=npc_plan verb=walk_to npc={:08X} reason=not_eligible", argActor.GetFormID());
            return false;
        }
        CompanionOrderCommand command;
        command.verb = CompanionOrderCommand::Verb::WAIT;
        command.session = argSession;
        command.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        command.formId = argActor.GetFormID();
        command.chainId = "player";
        command.fence = fence.load();
        command.maxDistance = PLAN_FOLLOW_DISTANCE;
        command.planOwned = true;
        command.walkTo = RE::ObjectRefHandle(&argObject);
        command.walkToFormId = argObject.GetFormID();
        queue(std::move(command));
        return true;
    }

    bool CompanionOrders::holdsPlanWalk(RE::Actor& argActor, RE::FormID argObjectId) const {
        // Only an applied order counts; one still queued or changing is not walking the NPC yet.
        const auto formId = argActor.GetFormID();
        return std::any_of(slots.begin(), slots.end(), [&](const Slot& argSlot) {
            return !argSlot.transition && argSlot.active && argSlot.active->planOwned && argSlot.active->formId == formId &&
                   argSlot.active->walkToFormId == argObjectId;
        });
    }

    CompanionOrders::PlanSeat CompanionOrders::planSeat(RE::Actor& argActor, RE::FormID argSeatId) {
        // Queued or waiting on a release counts as pending; a held order is seated once SeatOrder sees the NPC on that seat.
        const auto formId = argActor.GetFormID();
        const auto matches = [&](const CompanionOrderCommand& argCommand) {
            return argCommand.planOwned && argCommand.formId == formId && argCommand.seatFormId == argSeatId;
        };
        {
            std::lock_guard lock(mutex);
            if (std::any_of(queued.begin(), queued.end(), matches)) {
                return PlanSeat::PENDING;
            }
        }
        for (auto& slot : slots) {
            if (slot.transition && matches(slot.transition->command)) {
                return PlanSeat::PENDING;
            }
            const auto seat = slot.seatOrder.seat().get();
            if (slot.active && slot.active->planOwned && slot.active->seat && slot.active->formId == formId && slot.seatOrder.pinned() && seat &&
                seat->GetFormID() == argSeatId) {
                return slot.seatOrder.currentlySeated(argActor) ? PlanSeat::SEATED : PlanSeat::PENDING;
            }
        }
        return PlanSeat::NONE;
    }

    void CompanionOrders::endPlanOrder(const RE::ObjectRefHandle& argActor, RE::FormID argFormId) {
        // A queued plan order would bind the NPC again after this, so it goes first. A pending change to an order
        // the player gave is left to run; that order replaces the plan's anyway.
        if (!available.load() || !ActorCondition::onMainThread() || loading.load() || replaced.load() || retained.load()) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            const auto removed = std::erase_if(queued, [&](const CompanionOrderCommand& argCommand) {
                return argCommand.planOwned && argCommand.formId == argFormId && argCommand.actor == argActor;
            });
            commandQueued = !queued.empty();
            if (removed > 0) {
                spdlog::info("companion_order_cancelled reason=npc_plan_release npc={:08X} queued={}", argFormId, removed);
            }
        }
        for (auto& slot : slots) {
            if (slot.transition && slot.transition->command.formId == argFormId && slot.transition->command.actor == argActor) {
                if (slot.transition->command.planOwned) {
                    dropTransition(slot, ActionReceipts::Outcome::CANCELLED, "npc_plan_release", false);
                }
            } else if (slot.active && slot.active->planOwned && slot.active->formId == argFormId && slot.active->actor == argActor) {
                endOrder(slot, "npc_plan_release");
            }
        }
    }

    void CompanionOrders::endForTravel(RE::Actor& argActor) {
        if (!available.load() || !ActorCondition::onMainThread() || loading.load() || replaced.load() || retained.load()) {
            return;
        }
        const auto formId = argActor.GetFormID();
        for (auto& slot : slots) {
            if (!slot.quest.isQualified()) {
                continue;
            }
            const bool named = (slot.active && slot.active->formId == formId) || (slot.transition && slot.transition->command.formId == formId);
            if (named || slot.quest.touches(argActor)) {
                endSlotForPlayer(slot, "replaced", formId);
            }
        }
    }

    bool CompanionOrders::holdsOtherOrder(RE::Actor& argActor, bool argFollowAllowed) const {
        // An applied order, or the change a slot is waiting to make, that came from the player, a reply or a scene.
        const auto formId = argActor.GetFormID();
        return std::any_of(slots.begin(), slots.end(), [&](const Slot& argSlot) {
            if (argSlot.transition && argSlot.transition->command.formId == formId) {
                return !argSlot.transition->command.planOwned;
            }
            if (!argSlot.active || argSlot.active->formId != formId || argSlot.active->planOwned) {
                return false;
            }
            return !(argFollowAllowed && argSlot.active->mode == OrderQuest::Mode::FOLLOW);
        });
    }

    bool CompanionOrders::requestHalt() {
        // Like the reset key, whatever the conversation was about to order is dropped first.
        if (!available.load()) {
            return false;
        }
        cancelPending("player_halt");
        haltQueued = true;
        return true;
    }

    void CompanionOrders::halt() {
        // Every slot holding an order or a change of order is ended, then each of those NPCs chooses
        // its own package again. One notice says how many were released.
        std::vector<RE::Actor*> released;
        std::size_t touched = 0;
        for (auto& slot : slots) {
            if (!slot.quest.isQualified() || !(slot.active || slot.transition)) {
                continue;
            }
            const auto& handle = slot.active ? slot.active->actor : slot.transition->command.actor;
            const auto formId = slot.active ? slot.active->formId : slot.transition->command.formId;
            if (auto* actor = resolve(handle, formId)) {
                released.push_back(actor);
            }
            ++touched;
            endSlotForPlayer(slot, "player_halt", formId);
        }
        for (auto* actor : released) {
            if (actor->Is3DLoaded() && actor->GetActorRuntimeData().currentProcess) {
                actor->EvaluatePackage(true, false);
            }
        }
        spdlog::info("companion_orders_halted slots={}", touched);
        std::string notice;
        if (touched == 0) {
            notice = "CHIM: no NPC held a CHIM order.";
        } else if (touched == 1) {
            notice = "CHIM: 1 NPC is back to its own behaviour.";
        } else {
            notice = "CHIM: " + std::to_string(touched) + " NPCs are back to their own behaviour.";
        }
        RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
    }

    void CompanionOrders::apply(const CompanionOrderCommand& argCommand, RE::PlayerCharacter& argPlayer) {
        // Everything is checked again here, on the game thread, right before the aliases change. The
        // NPC's own slot takes the order when it has one; otherwise the first free slot does.
        const auto verb = nameOf(argCommand.verb);
        auto* actor = resolve(argCommand.actor, argCommand.formId);
        auto* slot = slotOf(argCommand.actor, argCommand.formId);
        const bool owner = slot != nullptr;
        // Follow is left to the follower system for a follower: an active one keeps its own follow
        // package. Only the explicit Make Follower action can recruit a new party member.
        const bool targeted = argCommand.verb == CompanionOrderCommand::Verb::FOLLOW_ACTOR;
        const bool followsPlayer = argCommand.verb == CompanionOrderCommand::Verb::FOLLOW || (targeted && argCommand.playerTarget);
        const auto route = followsPlayer && actor && !argCommand.approach ? followRoute(*actor) : FollowRoute::CHIM;
        if (!slot && argCommand.verb != CompanionOrderCommand::Verb::RELEASE && route == FollowRoute::CHIM) {
            slot = freeSlot();
        }
        const auto revokedScene = [&]() {
            // Reported here, before any alias change. Another actor's order is not touched.
            const char* sceneRefusal = sceneSleepRefusal(argCommand);
            if (!sceneRefusal) {
                return false;
            }
            spdlog::info("companion_order_refused verb={} reason={} chain_id={}", verb, sceneRefusal, argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::CANCELLED, sceneRefusal);
            return true;
        };
        const char* refusal = nullptr;
        if (argCommand.fence != fence.load() ||
            (argCommand.rechatParent && argCommand.rechatFence != rechatSleepFence.load()) || !LoadEpoch::matches(argCommand.session)) {
            refusal = "stale";
        } else if (!groupOrderCurrent(argCommand)) {
            refusal = "actor_unavailable";
        } else if (revokedScene()) {
            return;
        } else if (argCommand.verb != CompanionOrderCommand::Verb::RELEASE && NpcControl::get().isReleased(argCommand.formId)) {
            // A plugin holds this NPC for a scene (CHIM_API.ReleaseActor) until it resumes it.
            refusal = "plugin_released";
        } else if (slot && (slot->cleanup || slot->blocked || slot->transition)) {
            refusal = "cleanup_pending";
        } else if (!actor || argPlayer.GetPosition().GetDistance(actor->GetPosition()) > reachOf(argCommand)) {
            refusal = "actor_unavailable";
        } else if (route != FollowRoute::CHIM && (actor->IsDead() || actor->IsInCombat() || actor->IsCommandedActor())) {
            refusal = "actor_not_eligible";
        } else if (argCommand.verb != CompanionOrderCommand::Verb::RELEASE && route == FollowRoute::CHIM) {
            // Release needs no slot to bind in; every other verb does.
            if (!slot) {
                refusal = "no_free_order_slot";
            } else if (heldElsewhere(*actor, slot)) {
                refusal = "in_other_order_slot";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SIT && !slot->quest.hasSit()) {
                refusal = "sit_unsupported";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SIT && !SeatOrder::canStart(*actor)) {
                refusal = "actor_not_eligible";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SLEEP && !slot->quest.hasExactSleep()) {
                refusal = "sleep_unsupported";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SLEEP && !argCommand.receipt) {
                refusal = "receipt_required";
            } else if (argCommand.verb == CompanionOrderCommand::Verb::SLEEP && !canOfferSleep(*actor)) {
                refusal = "actor_not_eligible";
            } else if (!slot->quest.isEligible(*actor, owner)) {
                refusal = "actor_not_eligible";
            } else if (targeted && !argCommand.playerTarget && !slot->quest.hasFollowActor()) {
                refusal = "follow_actor_unsupported";
            }
        }
        if (!refusal && targeted) {
            refusal = followTargetRefusal(argCommand, *actor);
        }
        if (refusal) {
            spdlog::info("companion_order_refused verb={} reason={} chain_id={}", verb, refusal, argCommand.chainId);
            // A button press has no reply line to explain it, so the player is told here. A load that
            // made it stale says nothing, as for every other order.
            if (argCommand.playerOrder && LoadEpoch::matches(argCommand.session)) {
                const std::string name = actor ? actor->GetDisplayFullName() : "The NPC";
                const auto notice = "CHIM: " + name + " can't take that order right now.";
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            }
            if (std::strcmp(refusal, "stale") == 0 && !LoadEpoch::matches(argCommand.session)) {
                if (argCommand.receipt) {
                    ActionReceipts::get().discard(*argCommand.receipt);
                }
            } else if (std::strcmp(refusal, "stale") == 0 || std::strcmp(refusal, "superseded") == 0) {
                finishReceipt(argCommand, ActionReceipts::Outcome::CANCELLED, refusal);
            } else {
                finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, refusal);
            }
            return;
        }

        if (argCommand.verb == CompanionOrderCommand::Verb::RELEASE) {
            if (!slot || !slot->active) {
                spdlog::info("companion_order_unchanged verb=release reason=no_order chain_id={}", argCommand.chainId);
                finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, "no_order");
                return;
            }
            endOrder(*slot, "player_release");
            if (slot->blocked) {
                finishReceipt(argCommand, ActionReceipts::Outcome::FAILED, "release_refused");
            } else if (slot->cleanup) {
                slot->releaseReceipt = argCommand.receipt;
            } else {
                finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "released");
            }
            return;
        }
        if (route != FollowRoute::CHIM) {
            followAsFollower(slot, *actor, argCommand);
            return;
        }
        auto& target = *slot;
        if (argCommand.verb == CompanionOrderCommand::Verb::FOLLOW_ACTOR && argCommand.playerTarget && target.active &&
            target.active->mode == OrderQuest::Mode::FOLLOW) {
            // A targeted player order keeps its own receipt when the CHIM Follow package is already active.
            spdlog::info("companion_order_unchanged verb=follow_actor reason=already_following chain_id={}", argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "already_following");
            return;
        }
        if (argCommand.verb == CompanionOrderCommand::Verb::FOLLOW_ACTOR && !argCommand.playerTarget && target.active &&
            target.active->mode == OrderQuest::Mode::FOLLOW_ACTOR && target.active->targetFormId == argCommand.targetFormId &&
            target.active->target == argCommand.target) {
            spdlog::info("companion_order_unchanged verb=follow_actor reason=already_following chain_id={}", argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "already_following");
            return;
        }
        if (target.active && target.active->mode == OrderQuest::Mode::FOLLOW && argCommand.verb == CompanionOrderCommand::Verb::FOLLOW) {
            // The same Follow given by the player or a reply is theirs from now on, so a plan no longer ends it.
            target.active->planOwned = target.active->planOwned && argCommand.planOwned;
            // come_closer ends this Follow when the NPC arrives; a Follow asked for afterwards keeps it going.
            target.active->approach = argCommand.approach;
            spdlog::info("companion_order_unchanged verb=follow reason=already_following chain_id={}", argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "already_following");
            return;
        }
        // A Sit order that fell back to Wait is not sitting: asking again searches for a seat once more.
        // A walk that has not sat down yet is left running. Already sitting is the native proof, or a seat
        // reached before, since an NPC stands for a moment to talk and its package seats it again. It
        // changes seat when a free one is nearer to the player; the order then starts again below.
        if (target.active && target.active->seat && target.active->mode == OrderQuest::Mode::SIT &&
            argCommand.verb == CompanionOrderCommand::Verb::SIT && argCommand.seatFormId == 0) {
            if (!target.seatOrder.currentlySeated(*actor) && (target.seatReceipt || !target.seatOrder.reachedSeat())) {
                const auto* reason = target.seatReceipt ? "pending" : "not_seated";
                spdlog::info("companion_order_unchanged verb=sit reason={} chain_id={}", reason, argCommand.chainId);
                finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, reason);
                return;
            }
            if (!closerSeatFree(target, *actor, argPlayer)) {
                // The player's Sit on a script's seat is theirs from now on: the script no longer stands the NPC up.
                if (target.active->planOwned && !argCommand.planOwned) {
                    target.active->planOwned = false;
                    holdFollower(target, *actor);
                }
                spdlog::info("companion_order_unchanged verb=sit reason=already_sitting chain_id={}", argCommand.chainId);
                finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "already_sitting");
                return;
            }
        }
        // A sleep that is already proved stays asleep. One still travelling is left running.
        if (target.active && target.active->sleep && argCommand.verb == CompanionOrderCommand::Verb::SLEEP) {
            if (revokedScene()) {
                return;
            }
            if (target.sleepProven && ownsCurrentSleep(target, *actor) && sleepProofConfirms(target, *actor)) {
                spdlog::info("companion_order_unchanged verb=sleep reason=already_asleep chain_id={}", argCommand.chainId);
                finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "already_asleep");
                return;
            }
            if (target.sleepReceipt) {
                spdlog::info("companion_order_unchanged verb=sleep reason=pending chain_id={}", argCommand.chainId);
                finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, "pending");
                return;
            }
        }
        // Sitting down interrupts a Follow order; it resumes when the NPC stands up again. The Follow of a
        // come_closer still on its way does not: it was only meant to bring the NPC here. A Sit that
        // replaces another Sit keeps what that one was going to resume. A script's sit resumes nothing: it never
        // replaces an order the player gave, and a plan walk it replaces is over.
        target.sitResumesFollow = argCommand.verb == CompanionOrderCommand::Verb::SIT && !argCommand.planOwned && target.active &&
            ((target.active->mode == OrderQuest::Mode::FOLLOW && !target.active->approach) || (target.active->seat && target.seatOrder.resumesFollow()));
        if (revokedScene()) {
            return;
        }
        const auto generation = ++lastGeneration;
        if (!target.active) {
            start(target, argCommand, *actor, generation);
            return;
        }
        if (revokedScene()) {
            return;
        }
        // A change of order releases the old one completely, then binds the same NPC again in the same
        // slot; it is never changed in place. When the release needs more frames the new order waits.
        // A Sit that had not been proven yet is cancelled here; the new order carries its own receipt.
        closeSeatReceipt(target, "replaced");
        closeSleepReceipt(target, "replaced");
        target.sleepProven = false;
        target.sleepGeneration = 0;
        appliedGeneration = generation;
        releaseFollower(target);
        const auto outcome = target.quest.release();
        target.active.reset();
        if (outcome == OrderQuest::Release::DONE) {
            start(target, argCommand, *actor, generation);
            return;
        }
        target.cleanup = outcome == OrderQuest::Release::PENDING;
        target.blocked = outcome == OrderQuest::Release::FAILED;
        if (target.blocked) {
            spdlog::warn("companion_order_failed verb={} reason=release_refused slot={} chain_id={}", verb, target.quest.slot(), argCommand.chainId);
            finishReceipt(argCommand, ActionReceipts::Outcome::FAILED, "release_refused");
            return;
        }
        target.transition = Transition{argCommand, generation, Clock::now() + TRANSITION_LIMIT};
        spdlog::info("companion_order_transition_pending verb={} slot={} generation={} chain_id={}", verb, target.quest.slot(), generation,
            argCommand.chainId);
    }

    const char* CompanionOrders::followTargetRefusal(const CompanionOrderCommand& argCommand, RE::Actor& argGiver) const {
        // The captured handle has to still be that actor in the same loaded interior or exterior worldspace, inside the donor range.
        const auto generation = ServerHandshake::get().followActorGeneration();
        if (!generation || *generation != argCommand.connection || !LoadEpoch::matches(argCommand.session)) {
            return "superseded";
        }
        auto* target = resolve(argCommand.target, argCommand.targetFormId);
        if (!target || target == &argGiver || target->IsPlayerRef() != argCommand.playerTarget || target->IsDead() || target->IsDisabled() ||
            target->IsDeleted() || !target->Is3DLoaded()) {
            return target && target == &argGiver ? "self_target" : "target_unavailable";
        }
        const auto* giverCell = argGiver.GetParentCell();
        const auto* targetCell = target->GetParentCell();
        if (!giverCell || !targetCell || !giverCell->IsAttached() || !targetCell->IsAttached() ||
            (!argCommand.playerTarget && !target->GetActorRuntimeData().currentProcess)) {
            return "target_unavailable";
        }
        const float gap = ActorApproach::distance(&argGiver, target);
        if (!std::isfinite(gap) || gap < 0.0f || gap > FollowActor::RANGE) {
            return "target_unavailable";
        }
        return nullptr;
    }

    CompanionOrders::FollowRoute CompanionOrders::followRoute(RE::Actor& argActor) {
        // Active followers use their own follow package. CHIM only lends other actors a temporary order.
        return PlayerFollowers::standingOf(argActor) == PlayerFollowers::Standing::ACTIVE ? FollowRoute::OWN_PACKAGE : FollowRoute::CHIM;
    }

    void CompanionOrders::followAsFollower(Slot* argSlot, RE::Actor& argActor, const CompanionOrderCommand& argCommand) {
        // CHIM's own order on this NPC (Wait, Sit or an earlier Follow) is released first, so the
        // follower system's package is the only one left to run.
        if (argSlot && argSlot->active) {
            endOrder(*argSlot, "follower_package");
        }
        // The follower's own package was chosen, so a travel, a go_through and a schedule task on this NPC give way.
        BglDrive::get().releaseFor(argActor, "companion_follow");
        ScheduleTask::get().releaseFor(argActor, "companion_follow");
        PlayerFollowers::resumeFollowing(argActor);
        spdlog::info("companion_order_applied verb=follow actor={:08X} route=own_follower_package chain_id={}", argActor.GetFormID(), argCommand.chainId);
        finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "own_follower_package");
    }

    void CompanionOrders::start(Slot& argSlot, const CompanionOrderCommand& argCommand, RE::Actor& argActor, std::uint64_t argGeneration) {
        // The last gate before the aliases change, for an order applied at once and for one that
        // waited on a cleanup alike: its ticket, session, actor and generation must still be current,
        // or the order is dropped. Scene sleep is refused before that generation is published when
        // its own ticket or captured generations are gone. The generation is published before the
        // fence is read, so a disconnect that raises the fence after this check still finds the order and ends it.
        const auto verb = nameOf(argCommand.verb);
        if (const char* sceneRefusal = sceneSleepRefusal(argCommand)) {
            // The aliases have not changed. A scene that ended normally still has its ticket.
            spdlog::info("companion_order_refused verb={} reason={} chain_id={}", verb, sceneRefusal, argCommand.chainId);
            if (LoadEpoch::matches(argCommand.session)) {
                finishReceipt(argCommand, ActionReceipts::Outcome::CANCELLED, sceneRefusal);
            } else if (argCommand.receipt) {
                ActionReceipts::get().discard(*argCommand.receipt);
            }
            return;
        }
        // Slots can finish cleanup out of order. Only the game thread publishes generations for disconnect cleanup.
        if (argGeneration > appliedGeneration.load()) {
            appliedGeneration = argGeneration;
        }
        if (argCommand.fence != fence.load() ||
            (argCommand.rechatParent && argCommand.rechatFence != rechatSleepFence.load()) || !LoadEpoch::matches(argCommand.session) || argSlot.busy() ||
            resolve(argCommand.actor, argCommand.formId) != &argActor) {
            spdlog::info("companion_order_refused verb={} reason=cancelled chain_id={}", verb, argCommand.chainId);
            if (LoadEpoch::matches(argCommand.session)) {
                finishReceipt(argCommand, ActionReceipts::Outcome::CANCELLED, "cancelled");
            } else if (argCommand.receipt) {
                ActionReceipts::get().discard(*argCommand.receipt);
            }
            return;
        }
        // From here the aliases change; any failure turns the mode off and leaves the ledger to the cleanup.
        // A Sit order picks its seat now, on the same update, so it sees the furniture as it is.
        if (argCommand.verb == CompanionOrderCommand::Verb::FOLLOW_ACTOR) {
            // The target can leave, die or change cell while a release is still finishing.
            const auto* why = !argCommand.playerTarget && !argSlot.quest.hasFollowActor()
                ? "follow_actor_unsupported" : followTargetRefusal(argCommand, argActor);
            if (why) {
                spdlog::info("companion_order_refused verb=follow_actor reason={} chain_id={}", why, argCommand.chainId);
                if (std::strcmp(why, "superseded") == 0 && !LoadEpoch::matches(argCommand.session)) {
                    if (argCommand.receipt) {
                        ActionReceipts::get().discard(*argCommand.receipt);
                    }
                } else {
                    const auto outcome = std::strcmp(why, "superseded") == 0 ? ActionReceipts::Outcome::CANCELLED : ActionReceipts::Outcome::REFUSED;
                    finishReceipt(argCommand, outcome, why);
                }
                return;
            }
        }
        const bool sit = argCommand.verb == CompanionOrderCommand::Verb::SIT;
        const bool sleep = argCommand.verb == CompanionOrderCommand::Verb::SLEEP;
        bool sleepExact = false;
        RE::ObjectRefHandle sleepBed;
        RE::FormID sleepBedId = 0;
        if (sit && !SeatOrder::canStart(argActor)) {
            finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        if (sleep && (!argCommand.receipt || !argSlot.quest.hasExactSleep() || !canOfferSleep(argActor))) {
            const auto* reason = !argCommand.receipt ? "receipt_required" : (!argSlot.quest.hasExactSleep() ? "sleep_unsupported" : "actor_not_eligible");
            finishReceipt(argCommand, ActionReceipts::Outcome::REFUSED, reason);
            return;
        }
        const bool followActor = argCommand.verb == CompanionOrderCommand::Verb::FOLLOW_ACTOR;
        const bool followPlayer = argCommand.verb == CompanionOrderCommand::Verb::FOLLOW || (followActor && argCommand.playerTarget);
        auto wanted = followPlayer ? OrderQuest::Mode::FOLLOW : OrderQuest::Mode::WAIT;
        if (followActor && !argCommand.playerTarget) {
            wanted = OrderQuest::Mode::FOLLOW_ACTOR;
        }
        // Companion orders win over Background Life and a schedule task. Both release only after
        // this order passed its last check, and neither is touched when the order was refused.
        BglDrive::get().releaseFor(argActor, "companion_order");
        ScheduleTask::get().releaseFor(argActor, "companion_order");
        bool applied = argSlot.quest.bind(argActor);
        if (applied && followActor && !argCommand.playerTarget) {
            auto* targetActor = resolve(argCommand.target, argCommand.targetFormId);
            applied = targetActor && argSlot.quest.followActor(argActor, *targetActor);
        } else if (applied && sit && argCommand.seatFormId != 0) {
            // A script's sit uses its own seat only; it may have gone since it was queued.
            argSlot.seatOrder.begin(argSlot.sitResumesFollow);
            const auto seat = argCommand.seat.get();
            applied = seat && seat->GetFormID() == argCommand.seatFormId && !seat->IsDisabled() && !seat->IsDeleted() && argSlot.quest.sit(argActor, *seat);
            wanted = OrderQuest::Mode::SIT;
            if (applied) {
                argSlot.seatOrder.target(SeatOrder::Kind::FURNITURE, argCommand.seat, argCommand.seatFormId, argActor);
                argSlot.seatOrder.pin();
            }
        } else if (applied && argCommand.walkToFormId != 0) {
            // A script's walk to an object: a point goes beside it and the exact Sleep package's Travel walks the NPC there,
            // standing it up first as the Sit package does. The object may have gone since it was queued.
            const auto object = argCommand.walkTo.get();
            applied = object && object->GetFormID() == argCommand.walkToFormId && !object->IsDisabled() && !object->IsDeleted() &&
                      argSlot.quest.walkBeside(argActor, *object);
            wanted = OrderQuest::Mode::SLEEP;
        } else if (applied && sit) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            argSlot.seatOrder.begin(argSlot.sitResumesFollow);
            applied = player && seatNext(argSlot, argActor, *player);
            wanted = argSlot.seatOrder.kind() == SeatOrder::Kind::WAIT ? OrderQuest::Mode::WAIT : OrderQuest::Mode::SIT;
        } else if (applied && sleep) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            const char* sleepReason = "apply_failed";
            OrderQuest::Mode sleepMode = OrderQuest::Mode::SLEEP;
            applied = player && assignSleep(argSlot, argActor, *player, sleepMode, sleepExact, sleepBed, sleepBedId, sleepReason);
            wanted = sleepMode;
            if (!applied) {
                spdlog::warn("companion_order_failed verb={} slot={} chain_id={} reason={}", verb, argSlot.quest.slot(), argCommand.chainId, sleepReason);
                quarantine(argSlot, "apply_failed");
                finishReceipt(argCommand, ActionReceipts::Outcome::FAILED, sleepReason);
                return;
            }
        } else if (applied) {
            // Explicit player targets and Follow Player both use the same package when CHIM owns the order.
            applied = wanted == OrderQuest::Mode::FOLLOW ? argSlot.quest.follow(argActor) : argSlot.quest.wait(argActor);
        }
        argSlot.sitResumesFollow = false;
        if (!applied) {
            spdlog::warn("companion_order_failed verb={} slot={} chain_id={}", verb, argSlot.quest.slot(), argCommand.chainId);
            quarantine(argSlot, "apply_failed");
            finishReceipt(argCommand, ActionReceipts::Outcome::FAILED, "apply_failed");
            return;
        }
        argSlot.active = ActiveOrder{argCommand.actor, argCommand.formId, wanted, argGeneration, sit};
        argSlot.active->sleep = sleep;
        argSlot.active->planOwned = argCommand.planOwned;
        argSlot.active->approach = argCommand.approach;
        argSlot.active->walkToFormId = argCommand.walkToFormId;
        // A script's sit does not hold a follower: a save does not keep plan orders, so a load could not let it go again.
        if (staysInPlace(*argSlot.active) && !argCommand.planOwned) {
            holdFollower(argSlot, argActor);
        }
        if (wanted == OrderQuest::Mode::FOLLOW_ACTOR) {
            argSlot.active->target = argCommand.target;
            argSlot.active->targetFormId = argCommand.targetFormId;
        }
        if (sit) {
            // Binding the package is not seating. The receipt stays with the slot until SeatOrder
            // proves this actor on this target, or the order reaches Wait, cancellation or expiry.
            argSlot.seatReceipt = argCommand.receipt;
        } else if (sleep) {
            // Binding the package is not sleep. The receipt stays pending through the walk and the settle.
            argSlot.active->sleep = true;
            argSlot.active->sleepExact = sleepExact;
            argSlot.active->sleepFallback = !sleepExact;
            argSlot.active->bed = sleepBed;
            argSlot.active->bedFormId = sleepBedId;
            argSlot.sleepReceipt = argCommand.receipt;
            argSlot.sleepGeneration = argGeneration;
            argSlot.sleepProven = false;
            argSlot.sleepProofDeadline = Clock::now() + SLEEP_PROOF_LIMIT;
        } else {
            finishReceipt(argCommand, ActionReceipts::Outcome::APPLIED, "order_bound");
        }
        const auto* package = argActor.GetCurrentPackage();
        spdlog::info("companion_order_applied verb={} slot={} actor={:08X} generation={} chain_id={} selected_package={:08X}", verb, argSlot.quest.slot(),
            argCommand.formId, argGeneration, argCommand.chainId, package ? package->GetFormID() : 0);
        if (sit && argSlot.seatOrder.kind() == SeatOrder::Kind::WAIT) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_seated", true);
        }
    }

    bool CompanionOrders::staysInPlace(const ActiveOrder& argOrder) {
        return argOrder.seat || argOrder.sleep || argOrder.mode == OrderQuest::Mode::WAIT;
    }

    void CompanionOrders::holdFollower(Slot& argSlot, RE::Actor& argActor) {
        // Only an active follower, and only when nothing else had it waiting, so releaseFollower() never
        // undoes a wait the player or another mod gave.
        if (argSlot.followerHeld || PlayerFollowers::standingOf(argActor) != PlayerFollowers::Standing::ACTIVE) {
            return;
        }
        auto* values = argActor.AsActorValueOwner();
        if (!values || values->GetActorValue(RE::ActorValue::kWaitingForPlayer) != 0.0f) {
            return;
        }
        values->SetActorValue(RE::ActorValue::kWaitingForPlayer, 1.0f);
        argSlot.followerHeld = true;
        argSlot.heldActor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        argSlot.heldFormId = argActor.GetFormID();
        spdlog::info("companion_order_follower_held slot={} npc={:08X}", argSlot.quest.slot(), argSlot.heldFormId);
    }

    void CompanionOrders::releaseFollower(Slot& argSlot) {
        // A value someone changed meanwhile is left as it is.
        if (!argSlot.followerHeld) {
            return;
        }
        argSlot.followerHeld = false;
        auto* actor = resolve(argSlot.heldActor, argSlot.heldFormId);
        auto* values = actor ? actor->AsActorValueOwner() : nullptr;
        const bool cleared = values && values->GetActorValue(RE::ActorValue::kWaitingForPlayer) == 1.0f;
        if (cleared) {
            values->SetActorValue(RE::ActorValue::kWaitingForPlayer, 0.0f);
        }
        spdlog::info("companion_order_follower_released slot={} npc={:08X} cleared={}", argSlot.quest.slot(), argSlot.heldFormId, cleared);
        argSlot.heldActor = {};
        argSlot.heldFormId = 0;
    }

    void CompanionOrders::write(SKSE::SerializationInterface& argInterface) {
        // Only settled orders: a cleanup, a pending change or a blocked slot is left to the load's scrub.
        if (!available.load() || loading.load()) {
            return;
        }
        std::vector<SavedOrder> saved;
        for (std::size_t index = 0; index < slots.size(); ++index) {
            const auto& slot = slots[index];
            if (!slot.active || slot.active->planOwned || slot.active->approach || slot.cleanup || slot.blocked || slot.transition || !slot.quest.isQualified()) {
                continue;
            }
            const auto& active = *slot.active;
            const auto point = slot.quest.point();
            const auto reference = point.get();
            SavedOrder order;
            order.slot = static_cast<std::uint32_t>(index);
            order.actor = active.formId;
            order.point = reference ? reference->GetFormID() : 0;
            order.createdPoint = slot.quest.createdPointId();
            order.mode = static_cast<std::uint8_t>(active.mode);
            if (active.seat) {
                order.flags |= SAVED_SEAT;
                order.seatKind = static_cast<std::uint8_t>(slot.seatOrder.kind());
                order.seatStartHours = slot.seatOrder.startHours();
                if (slot.seatOrder.resumesFollow()) {
                    order.flags |= SAVED_RESUME_FOLLOW;
                }
                if (slot.seatOrder.isSeated()) {
                    order.flags |= SAVED_SEATED;
                }
            }
            if (slot.followerHeld && slot.heldFormId == active.formId) {
                order.flags |= SAVED_FOLLOWER_HELD;
            }
            if (active.sleep) {
                order.flags |= SAVED_SLEEP;
                if (active.sleepExact) {
                    order.flags |= SAVED_SLEEP_EXACT;
                }
                if (active.sleepFallback) {
                    order.flags |= SAVED_SLEEP_FALLBACK;
                }
                if (slot.sleepProven) {
                    order.flags |= SAVED_SLEEP_PROVEN;
                }
            }
            saved.push_back(order);
        }
        if (saved.empty()) {
            return;
        }
        const auto count = static_cast<std::uint32_t>(saved.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&count, sizeof(count)) ||
            !argInterface.WriteRecordData(saved.data(), static_cast<std::uint32_t>(saved.size() * sizeof(SavedOrder)))) {
            spdlog::error("companion_orders_save_failed count={}", count);
            return;
        }
        spdlog::info("companion_orders_saved count={}", count);
    }

    void CompanionOrders::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // An order whose actor or point no longer resolves (its plugin was removed) is dropped; the
        // load's scrub then cleans its slot up.
        savedOrders.clear();
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            count > OrderQuest::SLOTS || argLength != sizeof(count) + count * sizeof(SavedOrder)) {
            spdlog::warn("companion_orders_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        const auto resolveId = [&argInterface](RE::FormID& argId) { return argId == 0 || argInterface.ResolveFormID(argId, argId); };
        for (std::uint32_t index = 0; index < count; ++index) {
            SavedOrder order;
            if (argInterface.ReadRecordData(&order, sizeof(order)) != sizeof(order)) {
                spdlog::error("companion_orders_read_failed index={}", index);
                break;
            }
            if (order.slot >= OrderQuest::SLOTS || order.actor == 0 || !resolveId(order.actor) || !resolveId(order.point) ||
                !resolveId(order.createdPoint)) {
                continue;
            }
            savedOrders.push_back(order);
        }
        spdlog::info("companion_orders_loaded count={} resolved={}", count, savedOrders.size());
    }

    void CompanionOrders::resetSaved() {
        savedOrders.clear();
    }

    void CompanionOrders::restoreSaved() {
        // Each saved order is checked against the loaded aliases; adopt() changes nothing unless they
        // hold exactly that order. A refused one has its mode turned off and stays in the scrub.
        const auto saved = std::move(savedOrders);
        savedOrders.clear();
        for (const auto& order : saved) {
            auto& slot = slots[order.slot];
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(order.actor);
            const auto mode = static_cast<OrderQuest::Mode>(order.mode);
            const bool created = order.createdPoint != 0 && order.createdPoint == order.point;
            const char* refusal = nullptr;
            if (!slot.quest.isQualified()) {
                refusal = "not_qualified";
            } else if (!actor || actor->IsDead() || actor->IsDisabled() || actor->IsDeleted()) {
                refusal = "actor_unavailable";
            } else if (slot.active || slot.transition) {
                refusal = "slot_busy";
            } else if (order.createdPoint != 0 && !created) {
                refusal = "point_changed";
            } else if (!slot.quest.adopt(*actor, mode, order.point, created)) {
                refusal = "aliases_changed";
            }
            if (refusal) {
                slot.quest.disableMode();
                spdlog::info("companion_order_restore_refused slot={} actor={:08X} mode={} reason={}", slot.quest.slot(), order.actor, order.mode,
                    refusal);
                continue;
            }
            slot.cleanup = false;
            const auto generation = ++lastGeneration;
            appliedGeneration = generation;
            const auto point = slot.quest.point();
            ActiveOrder active;
            active.actor = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(actor));
            active.formId = actor->GetFormID();
            active.mode = mode;
            active.generation = generation;
            active.seat = (order.flags & SAVED_SEAT) != 0;
            if (mode == OrderQuest::Mode::FOLLOW_ACTOR) {
                active.target = point;
                active.targetFormId = order.point;
            }
            if ((order.flags & SAVED_SLEEP) != 0) {
                active.sleep = true;
                active.sleepExact = (order.flags & SAVED_SLEEP_EXACT) != 0;
                active.sleepFallback = (order.flags & SAVED_SLEEP_FALLBACK) != 0;
                active.bed = point;
                active.bedFormId = order.point;
            }
            slot.active = active;
            if ((order.flags & SAVED_FOLLOWER_HELD) != 0) {
                // WaitingForPlayer is part of the save, so only the note that CHIM set it comes back.
                slot.followerHeld = true;
                slot.heldActor = active.actor;
                slot.heldFormId = active.formId;
            } else if (staysInPlace(active)) {
                // A save made before followers were held: hold it now, as a new order would.
                holdFollower(slot, *actor);
            }
            if (active.sleep) {
                // A sleep proven before the save stays proven; one still on its way gets a new proof time.
                slot.sleepGeneration = generation;
                slot.sleepProven = (order.flags & SAVED_SLEEP_PROVEN) != 0;
                slot.sleepProofDeadline = Clock::now() + SLEEP_PROOF_LIMIT;
            }
            if (active.seat) {
                const auto kind = order.seatKind <= static_cast<std::uint8_t>(SeatOrder::Kind::WAIT) ? static_cast<SeatOrder::Kind>(order.seatKind)
                                                                                                    : SeatOrder::Kind::WAIT;
                slot.seatOrder.restore((order.flags & SAVED_RESUME_FOLLOW) != 0, order.seatStartHours, kind, point, order.point,
                    (order.flags & SAVED_SEATED) != 0, *actor);
            }
            spdlog::info("companion_order_restored slot={} actor={:08X} mode={} point={:08X} generation={} seat={} sleep={} loaded={}", slot.quest.slot(),
                active.formId, order.mode, order.point, generation, active.seat, active.sleep, actor->Is3DLoaded());
        }
    }

    void CompanionOrders::releaseForRecruitment(RE::Actor& argActor) {
        // Once the stock alias holds this actor, stop only the movement CHIM owns for that actor.
        if (!PlayerFollowers::isExactStockMember(argActor)) {
            return;
        }
        const auto formId = argActor.GetFormID();
        for (auto& slot : slots) {
            if (slot.transition && slot.transition->command.formId == formId &&
                resolve(slot.transition->command.actor, formId) == &argActor) {
                dropTransition(slot, ActionReceipts::Outcome::CANCELLED, "replaced", true);
            }
            if (slot.active && slot.active->formId == formId && resolve(slot.active->actor, formId) == &argActor) {
                slot.sitResumesFollow = false;
                endOrder(slot, "follower_package");
            }
        }
        BglDrive::get().releaseFor(argActor, "follower_package");
        // The recruit already joined the stock faction. A schedule task gives way only then.
        ScheduleTask::get().releaseFor(argActor, "companion_follow");
    }

    void CompanionOrders::endOrder(Slot& argSlot, const char* argReason) {
        // DONE removes everything now; PENDING keeps the mode off and finishes in the cleanup.
        // The Sit and sleep receipts are settled before the order is dropped, so a later slot cannot report them.
        closeSeatReceipt(argSlot, argReason);
        closeSleepReceipt(argSlot, argReason);
        releaseFollower(argSlot);
        const auto outcome = argSlot.quest.release();
        spdlog::info("companion_order_released slot={} reason={} outcome={}", argSlot.quest.slot(), argReason,
            outcome == OrderQuest::Release::DONE ? "done" : (outcome == OrderQuest::Release::PENDING ? "pending" : "failed"));
        argSlot.active.reset();
        argSlot.sleepProven = false;
        argSlot.sleepGeneration = 0;
        argSlot.cleanup = outcome == OrderQuest::Release::PENDING;
        argSlot.blocked = outcome == OrderQuest::Release::FAILED;
    }

    void CompanionOrders::quarantine(Slot& argSlot, const char* argReason) {
        // The packages stop at once; supervise() then empties the ledger and both aliases.
        // The sleep receipt is dropped before the mode goes off, so cleanup cannot complete it later.
        closeSeatReceipt(argSlot, argReason);
        closeSleepReceipt(argSlot, argReason);
        releaseFollower(argSlot);
        argSlot.quest.disableMode();
        spdlog::info("companion_order_quarantined slot={} reason={}", argSlot.quest.slot(), argReason);
        argSlot.active.reset();
        argSlot.sleepProven = false;
        argSlot.sleepGeneration = 0;
        argSlot.cleanup = true;
    }

    void CompanionOrders::supervise(Slot& argSlot, RE::PlayerCharacter& argPlayer) {
        // Cleanup first: the slot takes no new NPC until its ledger and both aliases are empty again. It
        // needs no ready session, so a world kept by a failed load is cleaned up too.
        auto& quest = argSlot.quest;
        if (argSlot.cleanup) {
            // Each reason a cleanup is still waiting is logged once, not on every check.
            const auto waiting = [&argSlot, &quest](const char* argReason) {
                if (std::strcmp(argSlot.cleanupHold, argReason) != 0) {
                    argSlot.cleanupHold = argReason;
                    spdlog::info("companion_orders_cleanup_pending slot={} npc={:08X} reason={}", quest.slot(), quest.heldActorId(), argReason);
                }
            };
            if (!argPlayer.GetParentCell()) {
                return;
            }
            if (!quest.ensureRunning()) {
                waiting("quest_not_running");
                return;
            }
            const auto outcome = quest.release();
            if (outcome == OrderQuest::Release::PENDING) {
                waiting(quest.releaseHold());
                if (argSlot.transition && Clock::now() >= argSlot.transition->deadline) {
                    spdlog::info("companion_order_refused verb={} reason=transition_timeout chain_id={}", nameOf(argSlot.transition->command.verb),
                        argSlot.transition->command.chainId);
                    dropTransition(argSlot, ActionReceipts::Outcome::EXPIRED, "transition_timeout", true);
                }
                return;
            }
            argSlot.cleanup = false;
            argSlot.cleanupHold = "";
            argSlot.blocked = outcome == OrderQuest::Release::FAILED;
            spdlog::info("companion_orders_cleanup slot={} outcome={} reason={}", quest.slot(), argSlot.blocked ? "failed" : "done", quest.releaseHold());
            finishReleaseReceipt(argSlot);
            if (!argSlot.transition) {
                return;
            }
            const auto staged = std::move(*argSlot.transition);
            argSlot.transition.reset();
            // The change goes on only for the same NPC, session and generation, and not after a disconnect;
            // start() then checks the ticket, so a cancellation since the order was taken drops it.
            auto* actor = resolve(staged.command.actor, staged.command.formId);
            const bool disconnected = staged.generation <= disconnectRelease.load();
            if (argSlot.blocked || disconnected || !LoadEpoch::matches(staged.command.session) || !actor ||
                argPlayer.GetPosition().GetDistance(actor->GetPosition()) > reachOf(staged.command) || heldElsewhere(*actor, &argSlot) ||
                !quest.isEligible(*actor, false)) {
                spdlog::info("companion_order_refused verb={} reason=transition_ended chain_id={}", nameOf(staged.command.verb), staged.command.chainId);
                if (!LoadEpoch::matches(staged.command.session) || disconnected) {
                    if (staged.command.receipt) {
                        ActionReceipts::get().discard(*staged.command.receipt);
                    }
                } else if (argSlot.blocked) {
                    finishReceipt(staged.command, ActionReceipts::Outcome::FAILED, "release_refused");
                } else if (!actor || argPlayer.GetPosition().GetDistance(actor->GetPosition()) > reachOf(staged.command)) {
                    finishReceipt(staged.command, ActionReceipts::Outcome::REFUSED, "actor_unavailable");
                } else if (heldElsewhere(*actor, &argSlot)) {
                    finishReceipt(staged.command, ActionReceipts::Outcome::REFUSED, "in_other_order_slot");
                } else {
                    finishReceipt(staged.command, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
                }
                return;
            }
            if (!groupOrderCurrent(staged.command)) {
                finishReceipt(staged.command, ActionReceipts::Outcome::REFUSED, "actor_unavailable");
                return;
            }
            start(argSlot, staged.command, *actor, staged.generation);
            return;
        }
        if (!argSlot.active) {
            return;
        }
        if (argSlot.active->generation <= disconnectRelease.load()) {
            endOrder(argSlot, "disconnect");
            return;
        }
        auto* actor = resolve(argSlot.active->actor, argSlot.active->formId);
        if (!actor || !actor->Is3DLoaded() || actor->IsDisabled() || actor->IsDeleted()) {
            // An NPC left behind sitting, sleeping or waiting when the player changes cell keeps its order:
            // the alias and mode stay, so its own follower package cannot take over. Only a Sit order's
            // time is watched; when it runs out the order is released, the release finishing once the
            // NPC is loaded again (until then the mode is off so its own AI chooses). A Sit still walking
            // to its seat is not kept.
            const bool keeps = argSlot.active->seat ? argSlot.seatOrder.holdsWithoutPlayer() : staysInPlace(*argSlot.active);
            if (actor && !actor->IsDisabled() && !actor->IsDeleted() && keeps && quest.holdsOrder(*actor)) {
                if (argSlot.active->seat && argSlot.seatOrder.expired()) {
                    spdlog::info("seat_end slot={} npc={:08X} reason=duration resume_follow={} unloaded=true", quest.slot(), actor->GetFormID(),
                        argSlot.seatOrder.resumesFollow());
                    endOrder(argSlot, "duration");
                }
                return;
            }
            // The cleanup empties the slot on its next pass, whether or not the NPC loads again.
            quarantine(argSlot, "actor_unloaded");
            return;
        }
        if (!quest.holdsOrder(*actor)) {
            quarantine(argSlot, "alias_changed");
            return;
        }
        // Combat, a scene or another quest now has the NPC: CHIM's order ends (mode off first), and only
        // CHIM's own alias is removed. Under a priority-100 quest, becoming or being a player teammate
        // does not end it: CHIM's packages outrank the follower system's, which takes over again after
        // the release. Under an earlier priority-10 set, becoming a player teammate ends it even with
        // no other quest's alias, and any other quest's alias ends it. The log names which one took the NPC.
        const char* takenBy = nullptr;
        if (actor->IsDead()) {
            takenBy = "dead";
        } else if (actor->IsCommandedActor()) {
            takenBy = "commanded";
        } else if (actor->IsInCombat()) {
            takenBy = "combat";
        } else if (actor->GetCurrentScene()) {
            takenBy = "scene";
        } else if (actor->IsPlayerTeammate() && !quest.admitsTeammate(*actor)) {
            takenBy = "teammate";
        } else if (quest.isShared(*actor)) {
            takenBy = "other_quest_alias";
        }
        if (takenBy) {
            const auto* scene = actor->GetCurrentScene();
            const auto* sceneQuest = scene ? scene->parentQuest : nullptr;
            spdlog::info("companion_order_taken_over slot={} npc={:08X} by={} scene={:08X} scene_quest={:08X}", quest.slot(), actor->GetFormID(), takenBy,
                scene ? scene->GetFormID() : 0, sceneQuest ? sceneQuest->GetFormID() : 0);
            endOrder(argSlot, "actor_taken_over");
            return;
        }
        if (argSlot.active->mode == OrderQuest::Mode::FOLLOW_ACTOR) {
            auto* target = resolve(argSlot.active->target, argSlot.active->targetFormId);
            const auto point = quest.point();
            const auto targetHandle = target ? RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(target)) : RE::ObjectRefHandle();
            if (!target || target->IsDead() || target->IsDisabled() || target->IsDeleted() || !target->Is3DLoaded() || point != targetHandle) {
                endOrder(argSlot, "target_lost");
                return;
            }
        }
        quest.keepFirst(*actor);
        if (argSlot.active->sleep && !argSlot.sleepProven) {
            const auto* state = actor->AsActorState();
            if (state && state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone) {
                endOrder(argSlot, "actor_taken_over");
                return;
            }
            superviseSleep(argSlot, *actor);
        }
        if (argSlot.active && argSlot.active->seat) {
            superviseSeat(argSlot, *actor, argPlayer);
        }
    }

    bool CompanionOrders::closerSeatFree(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer) {
        // The NPC's own seat is in this slot's alias, so the search leaves it out and only others compare.
        // It is read from the order: the NPC may be on its feet for a moment.
        const auto seat = argSlot.seatOrder.seat().get();
        if (!seat) {
            return false;
        }
        const auto& settings = Config::get().seat;
        const SeatFinder::Options options{settings.searchRadius, settings.maxHeightDifference, settings.respectOwnership, 5, settings.excludeKeywords};
        const auto scan = SeatFinder::find(argPlayer, argActor, argSlot.seatOrder.recentlyUnreachable(), options);
        const bool closer = SeatFinder::hasCloserSeat(scan, argPlayer, *seat);
        spdlog::info("seat_compare slot={} npc={:08X} seat={:08X} player_distance={:.0f} best={:08X} best_distance={:.0f} closer={}", argSlot.quest.slot(),
            argActor.GetFormID(), seat->GetFormID(), argPlayer.GetPosition().GetDistance(seat->GetPosition()), scan.seats.empty() ? 0 : scan.seats.front().formId,
            scan.seats.empty() ? 0.0f : scan.seats.front().playerDistance, closer);
        return closer;
    }

    bool CompanionOrders::seatNext(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer) {
        // Furniture first, nearest to the player, while attempts remain and the ground was not tried.
        // Furniture another slot holds is in that slot's alias, so SeatFinder already leaves it out.
        const auto& settings = Config::get().seat;
        auto& quest = argSlot.quest;
        auto& seatOrder = argSlot.seatOrder;
        const SeatFinder::Options options{settings.searchRadius, settings.maxHeightDifference, settings.respectOwnership, 5, settings.excludeKeywords};
        // An NPC that is already sitting when the order arrives (seated by the player, or by its own AI)
        // keeps its seat: the order takes that furniture, so the NPC is not made to stand up and walk away.
        // Only a free seat nearer to the player makes it move.
        if (seatOrder.attempts() == 0 && !seatOrder.groundTried()) {
            const auto current = SeatFinder::currentSeat(argPlayer, argActor, options);
            RE::NiPointer<RE::TESObjectREFR> seat;
            if (current) {
                seat = current->handle.get();
            }
            if (seat && seat->GetFormID() == current->formId &&
                !SeatFinder::hasCloserSeat(SeatFinder::find(argPlayer, argActor, seatOrder.skipped(), options), argPlayer, *seat)) {
                if (!quest.sit(argActor, *seat)) {
                    return false;
                }
                seatOrder.target(SeatOrder::Kind::FURNITURE, current->handle, current->formId, argActor);
                spdlog::info("seat_keep slot={} npc={:08X} seat={:08X} name=\"{}\" player_distance={:.0f}", quest.slot(), argActor.GetFormID(),
                    current->formId, current->name, current->playerDistance);
                return true;
            }
        }
        if (!seatOrder.groundTried() && seatOrder.attempts() < static_cast<std::uint32_t>(settings.maxAttempts)) {
            const auto scan = SeatFinder::find(argPlayer, argActor, seatOrder.skipped(), options);
            SeatFinder::log(scan, argActor.GetFormID());
            for (const auto& candidate : scan.seats) {
                const auto seat = candidate.handle.get();
                if (!seat || seat->GetFormID() != candidate.formId) {
                    continue;
                }
                if (!quest.sit(argActor, *seat)) {
                    return false;
                }
                seatOrder.target(SeatOrder::Kind::FURNITURE, candidate.handle, candidate.formId, argActor);
                spdlog::info("seat_pick slot={} npc={:08X} seat={:08X} name=\"{}\" player_distance={:.0f} attempt={}", quest.slot(), argActor.GetFormID(),
                    candidate.formId, candidate.name, candidate.playerDistance, seatOrder.attempts());
                return true;
            }
        }
        // No seat left to try: sit on the ground where the NPC stands, which it can always reach.
        if (settings.groundFallback && quest.hasGroundSeat() && !seatOrder.groundTried()) {
            if (!quest.sitOnGround(argActor)) {
                return false;
            }
            const auto point = quest.point();
            const auto reference = point.get();
            seatOrder.target(SeatOrder::Kind::GROUND, point, reference ? reference->GetFormID() : 0, argActor);
            spdlog::info("seat_fallback_ground slot={} npc={:08X}", quest.slot(), argActor.GetFormID());
            return true;
        }
        // Last: wait where it stands until the order's time is up.
        if (!quest.wait(argActor)) {
            return false;
        }
        const auto point = quest.point();
        const auto reference = point.get();
        seatOrder.target(SeatOrder::Kind::WAIT, point, reference ? reference->GetFormID() : 0, argActor);
        spdlog::info("seat_fallback_wait slot={} npc={:08X}", quest.slot(), argActor.GetFormID());
        return true;
    }

    void CompanionOrders::superviseSeat(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer) {
        // KEEP costs one check; RETRY and FINISH change alias 1 through OrderQuest, never alias 0.
        auto& seatOrder = argSlot.seatOrder;
        const char* reason = "";
        auto step = seatOrder.check(argActor, argPlayer, reason);
        // A script's seat is the only one it may use: a seat that failed ends the order, and the script's step fails.
        if (step == SeatOrder::Step::RETRY && seatOrder.pinned()) {
            step = SeatOrder::Step::FINISH;
        }
        if (step == SeatOrder::Step::KEEP) {
            // Wait is the exhausted fallback, never a successful seat. Proof is the occupied target only.
            if (seatOrder.kind() == SeatOrder::Kind::WAIT) {
                settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_seated", true);
            } else if (argSlot.seatReceipt && seatOrder.currentlySeated(argActor)) {
                settleSeatReceipt(argSlot, ActionReceipts::Outcome::APPLIED, "seated", true);
            }
            return;
        }
        if (step == SeatOrder::Step::FINISH) {
            closeSeatReceipt(argSlot, reason);
            spdlog::info("seat_end slot={} npc={:08X} reason={} resume_follow={}", argSlot.quest.slot(), argActor.GetFormID(), reason,
                seatOrder.resumesFollow());
            if (!seatOrder.resumesFollow()) {
                endOrder(argSlot, "seat_finished");
                return;
            }
            if (argSlot.quest.clearPoint() != OrderQuest::Release::DONE || !argSlot.quest.follow(argActor)) {
                quarantine(argSlot, "seat_resume_follow_failed");
                return;
            }
            argSlot.active->mode = OrderQuest::Mode::FOLLOW;
            argSlot.active->seat = false;
            releaseFollower(argSlot);
            spdlog::info("companion_order_applied verb=follow slot={} actor={:08X} generation={} reason=seat_finished", argSlot.quest.slot(),
                argSlot.active->formId, argSlot.active->generation);
            return;
        }
        spdlog::info("seat_retry slot={} npc={:08X} reason={} attempts={}", argSlot.quest.slot(), argActor.GetFormID(), reason, seatOrder.attempts());
        seatOrder.markFailed(reason);
        if (argSlot.quest.clearPoint() != OrderQuest::Release::DONE || !seatNext(argSlot, argActor, argPlayer)) {
            quarantine(argSlot, "seat_change_failed");
            return;
        }
        argSlot.active->mode = seatOrder.kind() == SeatOrder::Kind::WAIT ? OrderQuest::Mode::WAIT : OrderQuest::Mode::SIT;
        if (seatOrder.kind() == SeatOrder::Kind::WAIT) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_seated", true);
        }
    }

    void CompanionOrders::finishReceipt(const CompanionOrderCommand& argCommand, ActionReceipts::Outcome argOutcome, const char* argReason) {
        // Reply-line orders carry no receipt. A stale report is dropped inside ActionReceipts.
        if (!argCommand.receipt) {
            return;
        }
        ActionReceipts::get().report(*argCommand.receipt, argOutcome, argReason);
    }

    void CompanionOrders::settleSeatReceipt(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost) {
        // One report. applied/seated is the only seating success this slot posts; Wait never uses it.
        if (!argSlot.seatReceipt) {
            return;
        }
        if (argPost && argOutcome == ActionReceipts::Outcome::APPLIED && argSlot.seatOrder.kind() == SeatOrder::Kind::WAIT) {
            argOutcome = ActionReceipts::Outcome::FAILED;
            argReason = "not_seated";
        }
        const auto receipt = std::move(*argSlot.seatReceipt);
        argSlot.seatReceipt.reset();
        if (!argPost) {
            ActionReceipts::get().discard(receipt);
            return;
        }
        ActionReceipts::get().report(receipt, argOutcome, argReason);
    }

    void CompanionOrders::closeSeatReceipt(Slot& argSlot, const char* argReason) {
        // Maps an order ending onto a receipt code. A load or disconnect is not posted.
        if (!argSlot.seatReceipt) {
            return;
        }
        if (!argReason || std::strcmp(argReason, "disconnect") == 0 || std::strcmp(argReason, "game_ending") == 0 ||
            std::strcmp(argReason, "load_failed") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "cancelled", false);
            return;
        }
        if (std::strcmp(argReason, "player_reset") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "player_reset", true);
        } else if (std::strcmp(argReason, "replaced") == 0 || std::strcmp(argReason, "follower_package") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "replaced", true);
        } else if (std::strcmp(argReason, "player_release") == 0 || std::strcmp(argReason, "player_left") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "cancelled", true);
        } else if (std::strcmp(argReason, "actor_taken_over") == 0 || std::strcmp(argReason, "target_lost") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "interrupted", true);
        } else if (std::strcmp(argReason, "actor_unloaded") == 0 || std::strcmp(argReason, "alias_changed") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "actor_lost", true);
        } else if (std::strcmp(argReason, "duration") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::EXPIRED, "lifetime", true);
        } else if (std::strcmp(argReason, "apply_failed") == 0 || std::strcmp(argReason, "seat_change_failed") == 0 ||
            std::strcmp(argReason, "seat_resume_follow_failed") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "apply_failed", true);
        } else if (std::strcmp(argReason, "not_seated") == 0) {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_seated", true);
        } else {
            settleSeatReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_observed", true);
        }
    }

    void CompanionOrders::settleSleepReceipt(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost) {
        // One report. applied/asleep is posted only while this attempt still owns the actor, package and bed.
        if (!argSlot.sleepReceipt) {
            return;
        }
        if (argSlot.active && argSlot.sleepGeneration != 0 && argSlot.active->generation != argSlot.sleepGeneration) {
            const auto stale = std::move(*argSlot.sleepReceipt);
            argSlot.sleepReceipt.reset();
            ActionReceipts::get().discard(stale);
            return;
        }
        if (argPost && argOutcome == ActionReceipts::Outcome::APPLIED) {
            auto* actor = argSlot.active ? resolve(argSlot.active->actor, argSlot.active->formId) : nullptr;
            if (!actor || !ownsCurrentSleep(argSlot, *actor) || !sleepProofConfirms(argSlot, *actor)) {
                return;
            }
            std::lock_guard lock(mutex);
            if (argSlot.active->generation <= unprovenSleepCancelThrough || !LoadEpoch::matches(argSlot.sleepReceipt->session)) {
                return;
            }
            argSlot.sleepProven = true;
        }
        const auto receipt = std::move(*argSlot.sleepReceipt);
        argSlot.sleepReceipt.reset();
        if (!argPost) {
            ActionReceipts::get().discard(receipt);
            return;
        }
        ActionReceipts::get().report(receipt, argOutcome, argReason);
    }

    void CompanionOrders::closeSleepReceipt(Slot& argSlot, const char* argReason) {
        // Maps an ending onto a receipt code. A proved sleep has no receipt left to post.
        if (!argSlot.sleepReceipt) {
            return;
        }
        if (!argReason || std::strcmp(argReason, "disconnect") == 0 || std::strcmp(argReason, "game_ending") == 0 ||
            std::strcmp(argReason, "load_failed") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "cancelled", false);
            return;
        }
        if (std::strcmp(argReason, "player_reset") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "player_reset", true);
        } else if (std::strcmp(argReason, "replaced") == 0 || std::strcmp(argReason, "follower_package") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "replaced", true);
        } else if (std::strcmp(argReason, "player_cancel") == 0 || std::strcmp(argReason, "push_to_talk") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, argReason, true);
        } else if (std::strcmp(argReason, "player_release") == 0 || std::strcmp(argReason, "new_line") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::CANCELLED, "cancelled", true);
        } else if (std::strcmp(argReason, "actor_taken_over") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::FAILED, "interrupted", true);
        } else if (std::strcmp(argReason, "actor_unloaded") == 0 || std::strcmp(argReason, "alias_changed") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::FAILED, "actor_lost", true);
        } else if (std::strcmp(argReason, "not_observed") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::EXPIRED, "not_observed", true);
        } else if (std::strcmp(argReason, "bed_lost") == 0 || std::strcmp(argReason, "no_bed") == 0 || std::strcmp(argReason, "apply_failed") == 0) {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::FAILED, "apply_failed", true);
        } else {
            settleSleepReceipt(argSlot, ActionReceipts::Outcome::FAILED, "not_observed", true);
        }
    }

    void CompanionOrders::abandonUnprovenSleep(Slot& argSlot, const char* argReason) {
        // The receipt is closed before release, and release runs only if this attempt still owns the slot.
        if (!argSlot.active || !argSlot.active->sleep || argSlot.sleepProven) {
            return;
        }
        const auto generation = argSlot.active->generation;
        const auto formId = argSlot.active->formId;
        closeSleepReceipt(argSlot, argReason);
        if (!argSlot.active || !argSlot.active->sleep || argSlot.sleepProven || argSlot.active->generation != generation ||
            argSlot.active->formId != formId) {
            return;
        }
        endOrder(argSlot, argReason);
    }

    void CompanionOrders::takeUnprovenSleepCancellation() {
        // Explicit player cancel can stop an unproven attempt. Starting a new voice turn cannot.
        std::uint64_t through;
        {
            std::lock_guard lock(mutex);
            through = std::exchange(unprovenSleepCancelThrough, 0);
        }
        if (through == 0) {
            return;
        }
        for (auto& slot : slots) {
            if (slot.active && slot.active->sleep && !slot.sleepProven && slot.active->generation <= through) {
                abandonUnprovenSleep(slot, "player_cancel");
            }
        }
    }

    bool CompanionOrders::ownsCurrentSleep(const Slot& argSlot, RE::Actor& argActor) const {
        // The attempt still owns its actor, mode and package, plus its exact bed or fallback anchor.
        if (!argSlot.active || !argSlot.active->sleep || argSlot.active->formId != argActor.GetFormID() ||
            argSlot.active->generation <= disconnectRelease.load() || !argSlot.quest.holdsOrder(argActor) ||
            !argSlot.quest.hasMode(argSlot.active->mode)) {
            return false;
        }
        const auto* package = argSlot.active->sleepFallback ? argSlot.quest.fallbackSleepPackage() : argSlot.quest.exactSleepPackage();
        const auto* running = argActor.GetCurrentPackage();
        if (!package || !running || running->GetFormID() != package->GetFormID() || running->ownerQuest != package->ownerQuest) {
            return false;
        }
        const auto point = argSlot.quest.point();
        const auto target = point.get();
        return target && point == argSlot.active->bed && target->GetFormID() == argSlot.active->bedFormId &&
            !target->IsDisabled() && !target->IsDeleted();
    }

    bool CompanionOrders::sleepProofConfirms(const Slot& argSlot, RE::Actor& argActor) const {
        if (!argSlot.active) {
            return false;
        }
        if (argSlot.active->sleepExact) {
            return SleepOrder::asleepInSelected(argActor, {argSlot.active->bed, argSlot.active->bedFormId});
        }
        return argSlot.active->sleepFallback && SleepOrder::occupiedBed(argActor).has_value();
    }

    bool CompanionOrders::assignSleep(Slot& argSlot, RE::Actor& argActor, RE::PlayerCharacter& argPlayer, OrderQuest::Mode& argMode, bool& argExact,
        RE::ObjectRefHandle& argBed, RE::FormID& argBedId, const char*& argReason) {
        // Exact bed first. The fallback is a different package and is used only when that record qualified.
        // Wait is never assigned here.
        argMode = OrderQuest::Mode::SLEEP;
        argExact = false;
        argBed = {};
        argBedId = 0;
        std::vector<RE::FormID> skip;
        for (const auto& slot : slots) {
            if (slot.active && slot.active->bedFormId != 0) {
                skip.push_back(slot.active->bedFormId);
            }
            const auto point = slot.quest.point();
            const auto reference = point.get();
            if (reference && reference->GetFormID() != 0) {
                skip.push_back(reference->GetFormID());
            }
        }
        const auto selection = SleepOrder::select(argPlayer, argActor, skip);
        const auto& found = selection.bed;
        if (found) {
            const auto bed = found->handle.get();
            if (!bed || bed->GetFormID() != found->formId || !argSlot.quest.sleepOnBed(argActor, *bed)) {
                argReason = "apply_failed";
                return false;
            }
            argExact = true;
            argBed = found->handle;
            argBedId = found->formId;
            spdlog::info("companion_sleep_assigned slot={} actor={:08X} bed={:08X} fallback=false", argSlot.quest.slot(),
                argActor.GetFormID(), found->formId);
            return true;
        }
        if (selection.partial) {
            argReason = "bed_search_incomplete";
            return false;
        }
        if (!argSlot.quest.hasSleepFallback()) {
            argReason = "no_bed";
            return false;
        }
        if (!argSlot.quest.sleepAtPlace(argActor)) {
            argReason = "apply_failed";
            return false;
        }
        argMode = OrderQuest::Mode::SLEEP_FALLBACK;
        const auto point = argSlot.quest.point();
        const auto anchor = point.get();
        argBed = point;
        argBedId = anchor ? anchor->GetFormID() : 0;
        spdlog::info("companion_sleep_assigned slot={} actor={:08X} bed=0 fallback=true", argSlot.quest.slot(), argActor.GetFormID());
        return true;
    }

    void CompanionOrders::superviseSleep(Slot& argSlot, RE::Actor& argActor) {
        // Travel and settle keep the receipt. Proof completes it. Expiry and a lost bed end only this attempt.
        if (!argSlot.active || !argSlot.active->sleep || argSlot.sleepProven) {
            return;
        }
        const auto generation = argSlot.active->generation;
        const auto formId = argSlot.active->formId;
        const auto stillOwned = [&]() {
            return argSlot.active && argSlot.active->sleep && !argSlot.sleepProven && argSlot.active->generation == generation &&
                argSlot.active->formId == formId;
        };
        if (Clock::now() >= argSlot.sleepProofDeadline) {
            closeSleepReceipt(argSlot, "not_observed");
            if (stillOwned()) {
                endOrder(argSlot, "not_observed");
            }
            return;
        }
        if (argSlot.active->sleepExact) {
            const auto point = argSlot.quest.point();
            const auto bed = point.get();
            if (!bed || point != argSlot.active->bed || bed->GetFormID() != argSlot.active->bedFormId || bed->IsDisabled() || bed->IsDeleted()) {
                closeSleepReceipt(argSlot, "bed_lost");
                if (stillOwned()) {
                    endOrder(argSlot, "bed_lost");
                }
                return;
            }
        }
        if (!ownsCurrentSleep(argSlot, argActor) || !sleepProofConfirms(argSlot, argActor) || !stillOwned() || !ownsCurrentSleep(argSlot, argActor)) {
            return;
        }
        settleSleepReceipt(argSlot, ActionReceipts::Outcome::APPLIED, "asleep", true);
    }

    void CompanionOrders::dropTransition(Slot& argSlot, ActionReceipts::Outcome argOutcome, const char* argReason, bool argPost) {
        // The new order will not be bound. The old order's cleanup is separate and keeps running.
        if (!argSlot.transition) {
            return;
        }
        const auto command = std::move(argSlot.transition->command);
        argSlot.transition.reset();
        if (!command.receipt) {
            return;
        }
        if (!argPost) {
            ActionReceipts::get().discard(*command.receipt);
            return;
        }
        finishReceipt(command, argOutcome, argReason);
    }

    void CompanionOrders::finishReleaseReceipt(Slot& argSlot) {
        // The explicit release asked for this cleanup. Applied only when that cleanup finished cleanly.
        if (!argSlot.releaseReceipt) {
            return;
        }
        const auto receipt = std::move(*argSlot.releaseReceipt);
        argSlot.releaseReceipt.reset();
        if (argSlot.blocked) {
            ActionReceipts::get().report(receipt, ActionReceipts::Outcome::FAILED, "release_refused");
            return;
        }
        ActionReceipts::get().report(receipt, ActionReceipts::Outcome::APPLIED, "released");
    }
}
