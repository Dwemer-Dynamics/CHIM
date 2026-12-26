// Toast. The plugin requests idle 0x0010528A (IdleMQ201ToastStart) on the game thread and then
// idle 0x00103656 (IdleMQ201Drink), the drink that ends the toast. A timed IdleStop follows, and the
// NPC drinks one carried drink when it has one. The gap is polled from the player update. It follows the existing speaking
// window and can be cancelled. No Papyrus script takes part, so the thread Papyrus runs on does not matter.
// PlayIdle's return is logged as accepted or refused. It is never logged as the animation finishing.
// A Rechat continuation keeps its own offer and posts its receipt from that same native result.

#include "features/dialogue/Toast.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/ConsumeItem.h"
#include "features/dialogue/DirectorSceneActions.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ActionEvents.h"
#include "features/plugins/ActorLocks.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/DrinkAnimation.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        enum class IdleState { Unknown, Replaced, Current, LastPlayed };

        // The current slot can clear while the pose persists. As with the lute, consult the
        // last played idle only when there is no current idle and no scene has taken over.
        IdleState toastIdle(RE::Actor& actor) {
            const auto* process = actor.GetActorRuntimeData().currentProcess;
            if (actor.GetCurrentScene()) {
                return IdleState::Replaced;
            }
            if (!process || !process->high || !process->middleHigh) {
                return IdleState::Unknown;
            }
            if (const auto* idle = process->high->currentProcessIdle) {
                return idle->GetFormID() == Toast::START_IDLE ? IdleState::Current : IdleState::Replaced;
            }
            const auto* last = process->middleHigh->lastIdlePlayed;
            if (!last) {
                return IdleState::Unknown;
            }
            return last->GetFormID() == Toast::START_IDLE ? IdleState::LastPlayed : IdleState::Replaced;
        }

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        // True when argActor is in a seat or moving into or out of one. Sleeping is not seated.
        // The donor activity gate hides Toast when the current action is sitting.
        bool seated(const RE::Actor& argActor) {
            const auto* state = argActor.AsActorState();
            if (!state) {
                return false;
            }
            switch (state->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSit:
                case RE::SIT_SLEEP_STATE::kWaitingForSitAnim:
                case RE::SIT_SLEEP_STATE::kIsSitting:
                case RE::SIT_SLEEP_STATE::kWantToStand:
                    return true;
                default:
                    return false;
            }
        }

        // Game thread. The stock idle form argIdleId, or null when it is missing or not an idle.
        RE::TESIdleForm* findIdle(RE::FormID argIdleId) {
            return RE::TESForm::LookupByID<RE::TESIdleForm>(argIdleId);
        }

        // Game thread. Asks the engine to play argIdleId on argActor with no target, like NamedGesture does.
        // The return value is the engine's answer to the request. It is not proof the idle started or finished.
        bool playIdle(RE::Actor& argActor, RE::FormID argIdleId) {
            auto* idle = findIdle(argIdleId);
            auto* process = argActor.GetActorRuntimeData().currentProcess;
            return idle && process && process->middleHigh && process->high && process->PlayIdle(&argActor, idle, nullptr);
        }
    }

    Toast& Toast::get() {
        // One instance for the process. The offer and the pose are not saved.
        static Toast instance;
        return instance;
    }

    std::optional<Toast::Gate> Toast::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock) {
        // Game thread. Ordinary NPCs and followers both qualify. The player does not. A package is not read.
        // VR is allowed: the idle calls have VR addresses (docs/design/vr.md).
        argBlock = Block::Unavailable;
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || !argActor.GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        if (seated(argActor)) {
            argBlock = Block::Seated;
            return std::nullopt;
        }
        argBlock = Block::Ineligible;
        const auto* state = argActor.AsActorState();
        if (!state || argActor.IsInCombat() || state->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive ||
            ActorLocks::isLocked(ActorLocks::Kind::Animation, argActor.GetFormID())) {
            return std::nullopt;
        }
        switch (state->GetSitSleepState()) {
            case RE::SIT_SLEEP_STATE::kWantToSleep:
            case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
            case RE::SIT_SLEEP_STATE::kIsSleeping:
            case RE::SIT_SLEEP_STATE::kWantToWake:
                return std::nullopt;
            default:
                break;
        }
        return Gate{agent->characterId, handle};
    }

    bool Toast::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection) {
        // The flag is recorded only for the actor this line is speaking to. A later line replaces it.
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        std::lock_guard lock(mutex);
        const auto active = poses.find(argActor.GetFormID());
        if (active != poses.end() && active->second.running && active->second.session == argSession &&
            active->second.nativeHandle == opened->nativeHandle) {
            return false;
        }
        capturedOffer = Offer{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection, std::nullopt};
        return true;
    }

    bool Toast::sceneEligible(RE::Actor& argActor, const LoadSession& argSession) {
        // Same gate as a direct offer, including a toast that is already playing. Nothing is recorded.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession)) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        std::lock_guard lock(mutex);
        const auto active = poses.find(argActor.GetFormID());
        return active == poses.end() || !active->second.running || active->second.session != argSession || active->second.nativeHandle != opened->nativeHandle;
    }

    bool Toast::runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId) {
        // The scene ticket keeps the idles bound to this actor after the line, without the direct-line offer.
        if (!sceneEligible(argActor, argSession) || argChainId.empty() || argConnection == 0 || argMessageId <= 0 ||
            ServerHandshake::get().toastGeneration() != argConnection) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        DirectorSceneActions::SceneTicket ticket;
        ticket.chainId = argChainId;
        ticket.action = ACTION;
        ticket.session = argSession;
        ticket.actorId = argActor.GetFormID();
        ticket.characterId = opened->characterId;
        ticket.connection = argConnection;
        DirectorSceneActions::remember(ticket);
        Pose pose;
        pose.messageId = argMessageId;
        pose.session = argSession;
        pose.chainId = argChainId;
        pose.ownerRid = ReferenceResolver::toRid(argActor.GetFormID());
        pose.actorId = argActor.GetFormID();
        pose.nativeHandle = opened->nativeHandle;
        pose.characterId = opened->characterId;
        pose.connection = argConnection;
        pose.token = Uuid::random();
        schedule(std::move(pose));
        return true;
    }

    void Toast::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A new line marks a toast that belongs to another chain. The next poll requests the release idle
        // only when that actor is still standing. No idle is claimed to have finished.
        std::vector<Pose> dropped;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            const char* stop = argChainId.empty() ? "cancelled" : "superseded";
            for (auto entry = poses.begin(); entry != poses.end();) {
                if (entry->second.chainId == argChainId && argConnection && entry->second.connection == *argConnection) {
                    ++entry;
                    continue;
                }
                if (!entry->second.running) {
                    dropped.push_back(std::move(entry->second));
                    entry = poses.erase(entry);
                    continue;
                }
                if (entry->second.stopReason.empty()) {
                    entry->second.stopReason = stop;
                }
                ++entry;
            }
        }
        for (auto& pose : dropped) {
            const char* reason = "cancelled";
            if (!LoadEpoch::matches(pose.session)) {
                reason = "load";
            } else if (!argChainId.empty()) {
                reason = "superseded";
            }
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason={}", pose.messageId, pose.actorId, reason);
            finishReceipt(pose, ActionReceipts::Outcome::CANCELLED, reason);
        }
    }

    void Toast::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    bool Toast::offerRechat(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        const std::string& argParentRequestId, std::int64_t argCharacterId, std::uint64_t argGeneration) {
        // The continuation already chose this responder. The fence is read before the gate so a reset
        // during the checks cannot stamp this offer with the newer fence.
        const auto ticket = rechatFence.load();
        if (argChainId.empty() || argParentRequestId.empty() || argCharacterId <= 0 || argGeneration == 0) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, argCharacterId, block);
        if (!opened) {
            const char* reason = "unavailable";
            if (block == Block::Seated) {
                reason = "seated";
            } else if (block == Block::Ineligible) {
                reason = "actor_not_eligible";
            }
            spdlog::info("rechat_toast_not_offered npc={:08X} reason={}", argActor.GetFormID(), reason);
            return false;
        }
        const auto formId = argActor.GetFormID();
        const auto rid = ReferenceResolver::toRid(formId);
        std::lock_guard lock(mutex);
        if (rechatFence.load() != ticket || !LoadEpoch::matches(argSession)) {
            return false;
        }
        const auto running = poses.find(formId);
        if (running != poses.end() && running->second.running && running->second.session == argSession &&
            running->second.nativeHandle == opened->nativeHandle) {
            spdlog::info("rechat_toast_not_offered npc={:08X} reason=toast_already_running", formId);
            return false;
        }
        const auto now = std::chrono::steady_clock::now();
        std::erase_if(rechatOffers, [&](const RechatOffer& argOffer) { return now >= argOffer.expires; });
        const auto sameParent = std::find_if(rechatOffers.begin(), rechatOffers.end(), [&](const RechatOffer& argOffer) {
            return argOffer.chainId == argChainId && argOffer.parentRequestId == argParentRequestId;
        });
        // A parent that is already waiting keeps the fence it was stored with.
        if (sameParent != rechatOffers.end()) {
            return sameParent->fence == ticket && sameParent->generation == argGeneration && sameParent->characterId == argCharacterId &&
                sameParent->ownerRid == rid && sameParent->nativeHandle == opened->nativeHandle;
        }
        if (rechatOffers.size() >= RECHAT_OFFER_LIMIT) {
            spdlog::info("rechat_toast_not_offered npc={:08X} reason=offer_limit", formId);
            return false;
        }
        rechatOffers.push_back(RechatOffer{argChainId, argParentRequestId, argSession, formId, opened->nativeHandle, rid, opened->characterId,
            argGeneration, ticket, now + RECHAT_OFFER_LIFETIME});
        return true;
    }

    bool Toast::withdrawRechat(const std::string& argChainId, const std::string& argParentRequestId) {
        // A named parent drops only that offer. An empty parent also stops a toast that was scheduled
        // for this chain and has not started.
        std::vector<Pose> dropped;
        bool removed = false;
        {
            std::lock_guard lock(mutex);
            if (argParentRequestId.empty()) {
                ++rechatFence;
                dropped = takeUnappliedRechat(argChainId);
            }
            const auto before = rechatOffers.size();
            std::erase_if(rechatOffers, [&](const RechatOffer& argOffer) {
                if (argOffer.chainId != argChainId) {
                    return false;
                }
                return argParentRequestId.empty() || argOffer.parentRequestId == argParentRequestId;
            });
            removed = rechatOffers.size() != before || !dropped.empty();
        }
        for (auto& pose : dropped) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=cancelled", pose.messageId, pose.actorId);
            finishReceipt(pose, ActionReceipts::Outcome::CANCELLED, "cancelled");
        }
        return removed;
    }

    void Toast::clearRechatOffers() {
        // The exchange may already be gone. A toast that has started is left to its own result.
        std::vector<Pose> dropped;
        {
            std::lock_guard lock(mutex);
            ++rechatFence;
            rechatOffers.clear();
            dropped = takeUnappliedRechat({});
        }
        for (auto& pose : dropped) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=cancelled", pose.messageId, pose.actorId);
            finishReceipt(pose, ActionReceipts::Outcome::CANCELLED, "cancelled");
        }
    }

    bool Toast::rechatPending(const std::string& argChainId, const std::string& argParentRequestId, std::uint64_t argGeneration) {
        // The queued continuation may send toast only while this exact offer is still current.
        std::lock_guard lock(mutex);
        const auto now = std::chrono::steady_clock::now();
        const auto ticket = rechatFence.load();
        return std::any_of(rechatOffers.begin(), rechatOffers.end(), [&](const RechatOffer& argOffer) {
            return argOffer.chainId == argChainId && argOffer.parentRequestId == argParentRequestId && argOffer.generation == argGeneration &&
                argOffer.fence == ticket && LoadEpoch::matches(argOffer.session) && now < argOffer.expires;
        });
    }

    void Toast::onRechatAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The parent selects the continuation offer. This path does not read or close the direct-line offer.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto parentField = result.find("rechat_parent_request_id");
        const auto flag = result.find(RESULT_FIELD);
        const bool toastTrue = flag != result.end() && flag->is_boolean() && flag->get<bool>() && !result.contains("companion_order");
        const auto parent = parentField != result.end() && parentField->is_string() ? parentField->get<std::string>() : std::string();
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto toastNow = ServerHandshake::get().toastGeneration();
        const auto receiptsNow = ServerHandshake::get().actionReceiptsGeneration();
        if (parent.empty() || !toastTrue) {
            spdlog::info("toast_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pose> ready;
        const char* refusal = nullptr;
        auto refusalOutcome = ActionReceipts::Outcome::REFUSED;
        bool replay = false;
        {
            std::lock_guard lock(mutex);
            for (const auto& entry : poses) {
                if (entry.second.rechat && entry.second.messageId == argMessageId) {
                    replay = true;
                    break;
                }
            }
            if (!replay) {
                const auto found = std::find_if(rechatOffers.begin(), rechatOffers.end(), [&](const RechatOffer& argOffer) {
                    return argOffer.chainId == chainId && argOffer.parentRequestId == parent;
                });
                if (found == rechatOffers.end()) {
                    refusal = "no_matching_offer";
                } else {
                    const auto& offered = *found;
                    const bool generationLive = toastNow && receiptsNow && *toastNow == offered.generation && *receiptsNow == offered.generation;
                    const bool identity = !requestId.empty() && actorId && *actorId == offered.actorId && owner == offered.ownerRid &&
                        ReferenceResolver::toRid(*actorId) == owner && characterId && *characterId == offered.characterId &&
                        argSession == offered.session && LoadEpoch::matches(offered.session);
                    if (!generationLive || offered.fence != rechatFence.load()) {
                        rechatOffers.erase(found);
                        refusal = "superseded";
                        refusalOutcome = ActionReceipts::Outcome::CANCELLED;
                    } else if (!identity) {
                        refusal = "binding_mismatch";
                    } else if (std::chrono::steady_clock::now() >= offered.expires) {
                        rechatOffers.erase(found);
                        refusal = "lifetime";
                        refusalOutcome = ActionReceipts::Outcome::EXPIRED;
                    } else if (!argReceipt) {
                        refusal = "receipt_required";
                    } else {
                        ready = Pose{};
                        ready->messageId = argMessageId;
                        ready->session = offered.session;
                        ready->chainId = offered.chainId;
                        ready->ownerRid = offered.ownerRid;
                        ready->actorId = offered.actorId;
                        ready->nativeHandle = offered.nativeHandle;
                        ready->characterId = offered.characterId;
                        ready->connection = offered.generation;
                        ready->token = Uuid::random();
                        ready->rechat = true;
                        ready->parentRequestId = offered.parentRequestId;
                        ready->rechatFence = offered.fence;
                        ready->receipt = std::move(argReceipt);
                        rechatOffers.erase(found);
                    }
                }
            }
        }
        if (replay) {
            spdlog::info("toast_replay message_id={}", argMessageId);
            return;
        }
        if (!ready) {
            spdlog::info("toast_rejected message_id={} reason={}", argMessageId, refusal ? refusal : "binding_mismatch");
            if (argReceipt && refusal && std::string_view(refusal) != "receipt_required") {
                ActionReceipts::get().report(*argReceipt, refusalOutcome, refusal);
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void Toast::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor and the chain the direct line captured. It names no target.
        // A parent-bearing payload belongs to onRechatAction. A refusal here is reported at once.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto refuse = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            spdlog::info("toast_rejected message_id={} reason={}", argMessageId, argReason);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        };
        if (result.contains("rechat_parent_request_id")) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().toastGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0;
        if (!bound) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        std::optional<Pose> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pose{};
                ready->messageId = argMessageId;
                ready->session = argSession;
                ready->chainId = chainId;
                ready->ownerRid = owner;
                ready->actorId = capturedOffer->actorId;
                ready->nativeHandle = capturedOffer->nativeHandle;
                ready->characterId = capturedOffer->characterId;
                ready->connection = capturedOffer->connection;
                ready->token = Uuid::random();
                ready->receipt = std::move(argReceipt);
            }
        }
        if (replay) {
            spdlog::info("toast_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            refuse(ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (mismatch || !ready) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        schedule(std::move(*ready));
    }

    void Toast::schedule(Pose argPose) {
        // The API worker must not touch the actor. The task rechecks the captured chain before either idle.
        // A continuation does not use the direct line's active chain, and it does not replace a pose already stored.
        const auto actorId = argPose.actorId;
        const auto token = argPose.token;
        const auto messageId = argPose.messageId;
        const bool rechat = argPose.rechat;
        const auto toastNow = rechat ? ServerHandshake::get().toastGeneration() : std::nullopt;
        const auto receiptsNow = rechat ? ServerHandshake::get().actionReceiptsGeneration() : std::nullopt;
        std::optional<Pose> replaced;
        bool superseded = false;
        bool rechatStale = false;
        bool busy = false;
        {
            std::lock_guard lock(mutex);
            if (rechat) {
                const bool generationLive = toastNow && receiptsNow && *toastNow == argPose.connection && *receiptsNow == argPose.connection;
                rechatStale = argPose.rechatFence != rechatFence.load();
                superseded = !rechatStale && !generationLive;
                if (!rechatStale && !superseded) {
                    busy = poses.contains(actorId);
                    if (!busy) {
                        poses.insert_or_assign(actorId, std::move(argPose));
                    }
                }
            } else {
                const bool scene = DirectorSceneActions::holds(argPose.chainId, argPose.connection, argPose.actorId, argPose.characterId, argPose.session);
                superseded = !scene && (activeChain != argPose.chainId || activeConnection != argPose.connection);
                if (!superseded) {
                    const auto found = poses.find(actorId);
                    busy = found != poses.end() && found->second.running && found->second.session == argPose.session &&
                        found->second.nativeHandle == argPose.nativeHandle;
                    if (!busy && found != poses.end()) {
                        replaced = std::move(found->second);
                    }
                    if (!busy) {
                        poses.insert_or_assign(actorId, std::move(argPose));
                    }
                }
            }
        }
        if (rechatStale) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=stale", messageId, actorId);
            finishReceipt(argPose, ActionReceipts::Outcome::CANCELLED, "stale");
            return;
        }
        if (superseded) {
            spdlog::info("toast_rejected message_id={} reason=superseded", messageId);
            finishReceipt(argPose, ActionReceipts::Outcome::REFUSED, "superseded");
            return;
        }
        if (busy) {
            spdlog::info("toast_rejected message_id={} reason=toast_already_running", messageId);
            finishReceipt(argPose, ActionReceipts::Outcome::REFUSED, "busy");
            return;
        }
        if (replaced) {
            // The new pose is the one in the map. The earlier one never started on this load and actor.
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=replaced", replaced->messageId, replaced->actorId);
            finishReceipt(*replaced, ActionReceipts::Outcome::CANCELLED, "replaced");
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            std::optional<Pose> dropped;
            {
                std::lock_guard lock(mutex);
                const auto found = poses.find(actorId);
                if (found != poses.end() && found->second.token == token) {
                    dropped = std::move(found->second);
                    poses.erase(found);
                }
            }
            spdlog::info("toast_rejected message_id={} reason=helper_unavailable", messageId);
            if (dropped) {
                finishReceipt(*dropped, ActionReceipts::Outcome::REFUSED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, actorId, token]() {
            Pose pending;
            {
                std::lock_guard lock(mutex);
                const auto found = poses.find(actorId);
                if (found == poses.end() || found->second.token != token) {
                    return;
                }
                pending = found->second;
            }
            start(pending);
        });
    }

    void Toast::start(const Pose& argPending) {
        // Game thread. Requests the start idle. onPlayerUpdate requests the release idle later.
        // PlayIdle's answer is not completion.
        Pose mine;
        bool superseded = false;
        bool fenceLost = false;
        const auto connection = ServerHandshake::get().toastGeneration();
        const auto receiptsNow = ServerHandshake::get().actionReceiptsGeneration();
        {
            std::lock_guard lock(mutex);
            const auto found = poses.find(argPending.actorId);
            if (found == poses.end() || found->second.token != argPending.token) {
                return;
            }
            if (found->second.rechat) {
                fenceLost = found->second.rechatFence != rechatFence.load();
                const bool generationLive = connection && receiptsNow && *connection == found->second.connection && *receiptsNow == found->second.connection;
                superseded = !found->second.stopReason.empty() || fenceLost || !generationLive;
            } else {
                const bool scene = connection && connection == argPending.connection &&
                    DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
                superseded = !found->second.stopReason.empty() || (!scene && (activeChain != argPending.chainId || activeConnection != argPending.connection ||
                    connection != argPending.connection));
            }
            if (superseded) {
                mine = std::move(found->second);
                poses.erase(found);
            } else {
                mine = found->second;
            }
        }
        if (superseded) {
            const char* reason = !mine.stopReason.empty() ? mine.stopReason.c_str() : (fenceLost ? "stale" : "superseded");
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason={}", mine.messageId, mine.actorId, reason);
            finishReceipt(mine, ActionReceipts::Outcome::CANCELLED, reason);
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            std::optional<Pose> dropped;
            {
                std::lock_guard lock(mutex);
                const auto found = poses.find(argPending.actorId);
                if (found != poses.end() && found->second.token == argPending.token) {
                    dropped = std::move(found->second);
                    poses.erase(found);
                }
            }
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=load", argPending.messageId, argPending.actorId);
            if (dropped) {
                finishReceipt(*dropped, ActionReceipts::Outcome::CANCELLED, "load");
            }
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        Block block = Block::Unavailable;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, block) : std::nullopt;
        if (!opened || opened->nativeHandle != argPending.nativeHandle) {
            std::optional<Pose> dropped;
            {
                std::lock_guard lock(mutex);
                const auto found = poses.find(argPending.actorId);
                if (found != poses.end() && found->second.token == argPending.token) {
                    dropped = std::move(found->second);
                    poses.erase(found);
                }
            }
            const char* reason = "actors_unavailable";
            if (block == Block::Seated) {
                reason = "seated";
            } else if (block == Block::Ineligible) {
                reason = "actor_not_eligible";
            }
            spdlog::info("toast_rejected message_id={} npc={:08X} reason={}", argPending.messageId, argPending.actorId, reason);
            if (dropped) {
                finishReceipt(*dropped, ActionReceipts::Outcome::REFUSED, reason);
            }
            return;
        }
        {
            std::optional<Pose> stale;
            {
                std::lock_guard lock(mutex);
                const auto found = poses.find(argPending.actorId);
                if (found == poses.end() || found->second.token != argPending.token || !found->second.stopReason.empty()) {
                    return;
                }
                if (found->second.rechat && found->second.rechatFence != rechatFence.load()) {
                    stale = std::move(found->second);
                    poses.erase(found);
                } else {
                    found->second.running = true;
                    observing.store(true, std::memory_order_relaxed);
                }
            }
            if (stale) {
                spdlog::info("toast_cancelled message_id={} npc={:08X} reason=stale", stale->messageId, stale->actorId);
                finishReceipt(*stale, ActionReceipts::Outcome::CANCELLED, "stale");
                return;
            }
        }
        // Both idles must exist first. Without the release idle the actor would stay in the first pose.
        if (!findIdle(START_IDLE) || !findIdle(RELEASE_IDLE)) {
            settle(npc, argPending.token, "idle_missing");
            return;
        }
        const auto* process = npc->GetActorRuntimeData().currentProcess;
        if (npc->GetCurrentScene() || (process && process->high && process->high->currentProcessIdle)) {
            settle(npc, argPending.token, "cancelled");
            return;
        }
        const bool started = playIdle(*npc, START_IDLE);
        if (!noteIdle(npc, argPending.token, START_IDLE, started)) {
            settle(npc, argPending.token, "cancelled");
        }
    }

    void Toast::onPlayerUpdate() {
        // Idle cost is the atomic. The due toasts are copied, because a poll settles them under the same mutex.
        if (!observing.load(std::memory_order_relaxed) || !ActorCondition::onMainThread()) {
            return;
        }
        std::vector<Pose> due;
        {
            std::lock_guard lock(mutex);
            const auto now = std::chrono::steady_clock::now();
            bool running = false;
            for (auto& entry : poses) {
                auto& pose = entry.second;
                running = running || pose.running;
                if (pose.running && pose.currentIdle == START_IDLE && now >= pose.nextPoll) {
                    pose.nextPoll = now + POLL_INTERVAL;
                    due.push_back(pose);
                }
            }
            observing.store(running, std::memory_order_relaxed);
        }
        for (const auto& pose : due) {
            poll(pose);
        }
    }

    void Toast::poll(const Pose& argPose) {
        // One step of the gap. The actor is looked up again, and a reused FormID is not the same actor.
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPose.actorId);
        if (actor && actor->GetHandle().native_handle() != argPose.nativeHandle) {
            actor = nullptr;
        }
        // A lost actor, a load or a game scene ends the toast without an idle: the scene owns the actor now.
        if (!actor || !LoadEpoch::matches(argPose.session) || actor->GetCurrentScene()) {
            settle(actor, argPose.token, "cancelled");
            return;
        }
        // The talk idles of the spoken line replace the toast slot while the raised glass stays in the
        // pose, so a replaced or unknown idle no longer ends the toast without its drink. The toast
        // waits for the line to end, then always finishes with the drink and a timed IdleStop.
        const bool release = mayRelease(actor, argPose.token);
        if (!release && isCurrent(actor, argPose.token)) {
            return;
        }
        if (!release && !stopOwned(actor, argPose.token)) {
            settle(actor, argPose.token, "cancelled");
            return;
        }
        const auto idle = toastIdle(*actor);
        bool accepted = playIdle(*actor, RELEASE_IDLE);
        const bool recorded = noteIdle(actor, argPose.token, RELEASE_IDLE, accepted);
        if (!accepted) {
            // A refused ending must not strand a still-active toast. Never stop by history alone.
            if (idle == IdleState::Current) {
                actor->GetActorRuntimeData().currentProcess->StopCurrentIdle(actor, false);
            }
            // The MQ201 drink needs the toast pose. Without it the stock standing drink ends the toast.
            accepted = DrinkAnimation::get().play(*actor);
            spdlog::info("toast_drink_fallback message_id={} npc={:08X} accepted={}", argPose.messageId, argPose.actorId, accepted);
        }
        // The MQ201 pair can leave the actor holding the cup, so IdleStop follows while either pose is still ours.
        DrinkAnimation::get().endLater(*actor, {START_IDLE, RELEASE_IDLE, DrinkAnimation::STANDING_IDLE}, DrinkAnimation::STANDING_HOLD);
        if (accepted) {
            drinkCarried(*actor, argPose.messageId);
        }
        settle(actor, argPose.token, release && recorded ? "dispatched" : "cancelled");
    }

    void Toast::drinkCarried(RE::Actor& argActor, std::int64_t argMessageId) {
        // Game thread. The toast drinks one carried drink when the NPC has one and shows the Consume HUD
        // line for it. Having none is fine: the animation alone is the toast. Quest items and poison are never drunk.
        auto inventory = argActor.GetInventory([](RE::TESBoundObject& argObject) {
            const auto* item = argObject.As<RE::AlchemyItem>();
            return item && DrinkAnimation::isDrink(*item);
        });
        for (const auto& [object, data] : inventory) {
            const auto& [count, entry] = data;
            auto* drink = object ? object->As<RE::AlchemyItem>() : nullptr;
            // A bottle from a leveled list of the NPC's base container is still a real drink (see ConsumeItem).
            if (!drink || count <= 0 || !entry || entry->IsQuestObject()) {
                continue;
            }
            const bool accepted = argActor.DrinkPotion(drink, DrinkAnimation::pickStack(*entry, count));
            spdlog::info("toast_drink_consumed message_id={} npc={:08X} base={:08X} accepted={}", argMessageId, argActor.GetFormID(), drink->GetFormID(),
                accepted);
            if (accepted) {
                ActionEvents::onNpcConsumed(&argActor, drink);
                // The Consume HUD line, so a drink the toast used up does not look missing later.
                const auto* display = entry->GetDisplayName();
                const auto notice = ConsumeItem::noticeFor(argActor, display && *display ? Text::from(display) : Text::from(drink->GetName()));
                if (!notice.empty()) {
                    RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                }
            }
            return;
        }
        spdlog::info("toast_drink_none message_id={} npc={:08X}", argMessageId, argActor.GetFormID());
    }

    bool Toast::isCurrent(RE::Actor* actor, const std::string& token) {
        // An invalidated line, a lost connection, a new handle or a seat ends the wait before the release idle.
        if (!ActorCondition::onMainThread() || !actor || token.empty()) {
            return false;
        }
        const auto connection = ServerHandshake::get().toastGeneration();
        std::lock_guard lock(mutex);
        const auto found = poses.find(actor->GetFormID());
        if (found == poses.end()) {
            return false;
        }
        const auto& pose = found->second;
        Block block = Block::Unavailable;
        const auto current = gate(*actor, pose.session, pose.characterId, block);
        const bool scene = connection && connection == pose.connection &&
            DirectorSceneActions::holds(pose.chainId, pose.connection, pose.actorId, pose.characterId, pose.session);
        // A continuation stays with its own generation. It does not follow the direct line's active chain.
        const bool ownedLine = pose.rechat ? rechatPoseCurrent(pose) : scene || pose.chainId == activeChain;
        return pose.stopReason.empty() && pose.token == token && current && pose.nativeHandle == current->nativeHandle &&
            ownedLine && connection == pose.connection && pose.currentIdle != RELEASE_IDLE;
    }

    bool Toast::mayRelease(RE::Actor* actor, const std::string& token) {
        // The release idle follows the speaking window. One quiet read is not enough: sentences in one
        // reply leave a short gap. The cap only allows the second idle. It does not
        // mean either idle finished.
        if (!isCurrent(actor, token)) {
            return false;
        }
        const bool speaking = SpeakerManager::isSpeaking(actor->GetFormID());
        std::lock_guard lock(mutex);
        const auto found = poses.find(actor->GetFormID());
        if (found == poses.end() || found->second.token != token || !found->second.stopReason.empty() || found->second.currentIdle != START_IDLE) {
            return false;
        }
        auto& pose = found->second;
        // Cancellation can win after isCurrent returned, before this release decision.
        if (pose.rechat && !rechatPoseCurrent(pose)) {
            return false;
        }
        if (pose.notedAt.time_since_epoch().count() != 0 && std::chrono::steady_clock::now() - pose.notedAt >= MAX_RELEASE_WAIT) {
            return true;
        }
        if (speaking) {
            pose.quietPolls = 0;
            return false;
        }
        if (pose.quietPolls < 2) {
            ++pose.quietPolls;
        }
        return pose.quietPolls >= 2;
    }

    bool Toast::stopOwned(RE::Actor* actor, const std::string& token) {
        // A cancelled toast may still request the release idle when the same standing actor is loaded.
        // Sitting, death and a changed handle do not get that request.
        if (!ActorCondition::onMainThread() || !actor || token.empty()) {
            return false;
        }
        const auto connection = ServerHandshake::get().toastGeneration();
        std::lock_guard lock(mutex);
        const auto found = poses.find(actor->GetFormID());
        if (found == poses.end()) {
            return false;
        }
        const auto& pose = found->second;
        Block block = Block::Unavailable;
        const auto current = gate(*actor, pose.session, pose.characterId, block);
        const bool scene = connection && connection == pose.connection &&
            DirectorSceneActions::holds(pose.chainId, pose.connection, pose.actorId, pose.characterId, pose.session);
        const bool chainEnded = !scene && (connection != pose.connection ||
            (pose.rechat ? !rechatPoseCurrent(pose) : pose.chainId != activeChain));
        return pose.token == token && current && pose.nativeHandle == current->nativeHandle && pose.currentIdle == START_IDLE &&
            (!pose.stopReason.empty() || chainEnded);
    }

    bool Toast::noteIdle(RE::Actor* actor, const std::string& token, RE::FormID idleId, bool accepted) {
        // Records which idle this toast last asked for. accepted is PlayIdle's return and nothing more.
        if (!ActorCondition::onMainThread() || !actor || token.empty() || (idleId != START_IDLE && idleId != RELEASE_IDLE)) {
            return false;
        }
        std::lock_guard lock(mutex);
        const auto found = poses.find(actor->GetFormID());
        if (found == poses.end() || found->second.token != token || found->second.nativeHandle != actor->GetHandle().native_handle() ||
            !LoadEpoch::matches(found->second.session)) {
            return false;
        }
        auto& pose = found->second;
        if (idleId == START_IDLE && pose.currentIdle != 0) {
            return false;
        }
        if (idleId == RELEASE_IDLE && pose.currentIdle != START_IDLE) {
            return false;
        }
        spdlog::info("toast_idle_requested message_id={} npc={:08X} idle={:08X} accepted={} completion=false", pose.messageId, pose.actorId, idleId, accepted);
        if (!accepted) {
            return false;
        }
        pose.currentIdle = idleId;
        if (idleId == START_IDLE) {
            pose.notedAt = std::chrono::steady_clock::now();
            pose.nextPoll = pose.notedAt + POLL_INTERVAL;
            pose.quietPolls = 0;
        }
        return true;
    }

    void Toast::settle(RE::Actor* actor, const std::string& token, std::string_view reason) {
        // Game thread. dispatched means both PlayIdle calls were issued for this token. It does not mean
        // the actor performed either idle. cancelled means the release was not part of a finished toast.
        std::optional<Pose> pose;
        bool rechatCancelled = false;
        {
            std::lock_guard lock(mutex);
            for (auto entry = poses.begin(); entry != poses.end(); ++entry) {
                if (entry->second.token != token) {
                    continue;
                }
                pose = std::move(entry->second);
                rechatCancelled = pose->rechat && (!rechatPoseCurrent(*pose) || !pose->stopReason.empty()
                    || (reason == "dispatched" && pose->currentIdle != RELEASE_IDLE));
                poses.erase(entry);
                break;
            }
        }
        if (!pose) {
            spdlog::info("toast_result_ignored reason=no_pose");
            return;
        }
        if (!LoadEpoch::matches(pose->session)) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=load", pose->messageId, pose->actorId);
            finishReceipt(*pose, ActionReceipts::Outcome::CANCELLED, "load");
            return;
        }
        if (rechatCancelled) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=stale", pose->messageId, pose->actorId);
            finishReceipt(*pose, ActionReceipts::Outcome::CANCELLED, "stale");
            return;
        }
        if (reason == "idle_missing") {
            spdlog::info("toast_rejected message_id={} npc={:08X} reason=idle_missing", pose->messageId, pose->actorId);
            finishReceipt(*pose, ActionReceipts::Outcome::REFUSED, "idle_missing");
            return;
        }
        if (reason == "cancelled") {
            const char* why = "cancelled";
            if (!pose->stopReason.empty()) {
                why = pose->stopReason.c_str();
            } else if (actor && seated(*actor)) {
                why = "seated";
            }
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason={} idle={:08X}", pose->messageId, pose->actorId, why, pose->currentIdle);
            finishReceipt(*pose, ActionReceipts::Outcome::CANCELLED, why);
            return;
        }
        spdlog::info("toast_requests_issued message_id={} npc={:08X} start={:08X} release={:08X} completion=false", pose->messageId, pose->actorId, START_IDLE,
            RELEASE_IDLE);
        finishReceipt(*pose, ActionReceipts::Outcome::UNKNOWN, "idles_dispatched");
    }

    void Toast::onActorLost(RE::FormID argActorId) {
        // Death or bleedout ends the gap. The next poll reports the toast as interrupted.
        std::optional<Pose> dropped;
        {
            std::lock_guard lock(mutex);
            const auto found = poses.find(argActorId);
            if (found == poses.end()) {
                return;
            }
            if (!found->second.running) {
                dropped = std::move(found->second);
                poses.erase(found);
            } else if (found->second.stopReason.empty()) {
                found->second.stopReason = "interrupted";
            }
        }
        if (dropped) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=interrupted", dropped->messageId, dropped->actorId);
            finishReceipt(*dropped, ActionReceipts::Outcome::CANCELLED, "interrupted");
        }
    }

    void Toast::clear() {
        // A load drops every toast locally. Idles are not requested on the actors of the new game.
        // Continuation receipts are discarded with the load. They are not posted afterwards.
        std::vector<Pose> dropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            ++rechatFence;
            rechatOffers.clear();
            for (auto& entry : poses) {
                dropped.push_back(std::move(entry.second));
            }
            poses.clear();
        }
        for (auto& pose : dropped) {
            spdlog::info("toast_cancelled message_id={} npc={:08X} reason=load", pose.messageId, pose.actorId);
            finishReceipt(pose, ActionReceipts::Outcome::CANCELLED, "load");
        }
    }

    bool Toast::rechatPoseCurrent(const Pose& argPose) const {
        // Check both capabilities against the offer's generation until the toast ends.
        return argPose.rechatFence == rechatFence.load()
            && ServerHandshake::get().toastGeneration() == argPose.connection
            && ServerHandshake::get().actionReceiptsGeneration() == argPose.connection;
    }

    void Toast::finishReceipt(Pose& argPose, ActionReceipts::Outcome argOutcome, const char* argReason) {
        // One report for this pose. A Director scene pose, or a direct one the server did not mark, has none.
        if (!argPose.receipt) {
            return;
        }
        auto receipt = std::move(*argPose.receipt);
        argPose.receipt.reset();
        if (argReason && std::string_view(argReason) == "load") {
            ActionReceipts::get().discard(receipt);
            return;
        }
        ActionReceipts::get().report(receipt, argOutcome, argReason);
    }

    std::vector<Toast::Pose> Toast::takeUnappliedRechat(const std::string& argChainId) {
        // The caller holds mutex. A toast that has already started is not taken.
        std::vector<Pose> taken;
        for (auto entry = poses.begin(); entry != poses.end();) {
            auto& pose = entry->second;
            const bool chain = argChainId.empty() || pose.chainId == argChainId;
            if (pose.rechat && !pose.running && chain) {
                taken.push_back(std::move(pose));
                entry = poses.erase(entry);
                continue;
            }
            ++entry;
        }
        return taken;
    }
}
