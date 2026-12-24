// Sheathe weapon. The engine call is Actor::DrawWeaponMagicHands(false), the same sheathe as
// AIAgentScriptProxy command 75 at CHIM 3764eea. Equipped forms stay equipped. Package owners are
// not asked to release or evaluate anything. A sheathe is applied only after kEndSheathe is seen
// for that actor inside the observation window and the weapon state is sheathed.

#include "features/dialogue/SheatheWeapon.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorSceneActions.h"

#include "core/AgentRegistry.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PlayerFollowers.h"

#include <spdlog/spdlog.h>

#include <string_view>

namespace chim {
    namespace {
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

        // True when argActor is asleep or waking. Sitting and riding are awake.
        bool sleeping(const RE::Actor& argActor) {
            switch (argActor.AsActorState()->GetSitSleepState()) {
                case RE::SIT_SLEEP_STATE::kWantToSleep:
                case RE::SIT_SLEEP_STATE::kWaitingForSleepAnim:
                case RE::SIT_SLEEP_STATE::kIsSleeping:
                case RE::SIT_SLEEP_STATE::kWantToWake:
                    return true;
                default:
                    return false;
            }
        }
    }

    SheatheWeapon& SheatheWeapon::get() {
        // One instance for the process. The offer and the watch are not saved.
        static SheatheWeapon instance;
        return instance;
    }

    std::optional<SheatheWeapon::Gate> SheatheWeapon::gate(RE::Actor& argActor, const LoadSession& argSession,
        std::int64_t argCharacterId, Block& argBlock) {
        // Game thread. The actor has to be this load's managed follower, and the weapon has to be drawn
        // now. A sheathe already under way is not drawn, so it is not offered and not requested again.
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
        argBlock = Block::Ineligible;
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || sleeping(argActor) ||
            argActor.AsActorState()->GetWeaponState() != RE::WEAPON_STATE::kDrawn ||
            PlayerFollowers::standingOf(argActor) != PlayerFollowers::Standing::ACTIVE) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool SheatheWeapon::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection) {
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
        capturedOffer = Offer{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection, std::nullopt};
        return true;
    }

    bool SheatheWeapon::sceneEligible(RE::Actor& argActor, const LoadSession& argSession) {
        // Same gate as a direct offer. Nothing is recorded, so another line's offer stays in place.
        Block block = Block::Unavailable;
        return ActorCondition::onMainThread() && LoadEpoch::matches(argSession) && static_cast<bool>(gate(argActor, argSession, 0, block));
    }

    bool SheatheWeapon::runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // The scene ticket is what request() accepts. The captured direct-line offer is not replaced.
        if (!sceneEligible(argActor, argSession) || argChainId.empty() || argConnection == 0 || argMessageId <= 0 ||
            ServerHandshake::get().sheatheWeaponGeneration() != argConnection) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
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
        schedule(Pending{argMessageId, argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), argActor.GetFormID(), opened->nativeHandle,
            opened->characterId, argConnection, std::move(argReceipt)});
        return true;
    }

    void SheatheWeapon::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // The captured chain stays only while this direct line still carries the same capability generation.
        Ended expired;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            expired = expireLocked(Clock::now());
        }
        finish(std::move(expired));
    }

    void SheatheWeapon::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    SheatheWeapon::Ended SheatheWeapon::expireLocked(Clock::time_point argNow) {
        // A watch past its window, or from a load that is no longer playing, cannot be applied.
        if (!watch) {
            return {};
        }
        if (argNow <= watch->until && LoadEpoch::matches(watch->session)) {
            return {};
        }
        Ended ended;
        ended.taken = true;
        ended.messageId = watch->messageId;
        ended.actorId = watch->actorId;
        ended.reason = LoadEpoch::matches(watch->session) ? "not_observed" : "load";
        ended.receipt = std::move(watch->receipt);
        watch.reset();
        return ended;
    }

    void SheatheWeapon::labelUnknown(std::int64_t argMessageId, const char* argReason) {
        // Records the missing completion evidence locally even when a receipt was not negotiated.
        spdlog::info("sheathe_weapon_unknown message_id={} reason={}", argMessageId, argReason ? argReason : "");
    }

    void SheatheWeapon::finish(Ended argEnded) {
        // Applied requires observation. A current unobserved outcome is unknown. An old load drops its receipt.
        if (!argEnded.taken) {
            return;
        }
        if (argEnded.applied) {
            spdlog::info("sheathe_weapon_observed message_id={} npc={:08X}", argEnded.messageId, argEnded.actorId);
            if (argEnded.receipt) {
                ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::APPLIED, "weapon_sheathed");
            }
            return;
        }
        labelUnknown(argEnded.messageId, argEnded.reason);
        if (!argEnded.receipt) {
            return;
        }
        if (argEnded.reason && std::string_view(argEnded.reason) == "load") {
            ActionReceipts::get().discard(*argEnded.receipt);
        } else {
            ActionReceipts::get().report(*argEnded.receipt, ActionReceipts::Outcome::UNKNOWN, argEnded.reason);
        }
    }

    void SheatheWeapon::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor and the chain the direct line captured. It does not name a closing line.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().sheatheWeaponGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0;
        if (!bound) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        Ended expired;
        {
            std::lock_guard lock(mutex);
            expired = expireLocked(Clock::now());
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId || capturedOffer->characterId != *characterId) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->actorId, capturedOffer->nativeHandle, capturedOffer->characterId,
                    capturedOffer->connection, std::move(argReceipt)};
            }
        }
        finish(std::move(expired));
        if (replay) {
            spdlog::info("sheathe_weapon_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void SheatheWeapon::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the call.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=helper_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { request(pending); });
    }

    void SheatheWeapon::request(const Pending& argPending) {
        // Game thread. The actor, load, chain and flags are read again here, after the action was queued.
        // DrawWeaponMagicHands(false) sheathes. It does not unequip and it does not evaluate a package.
        if (!LoadEpoch::matches(argPending.session)) {
            Ended ended;
            ended.taken = true;
            ended.messageId = argPending.messageId;
            ended.reason = "load";
            ended.receipt = argPending.receipt;
            finish(std::move(ended));
            return;
        }
        if (!ActorCondition::onMainThread()) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        const auto connection = ServerHandshake::get().sheatheWeaponGeneration();
        bool current = false;
        bool busy = false;
        {
            std::lock_guard lock(mutex);
            const bool scene = connection && *connection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            current = scene || (capturedOffer && capturedOffer->chainId == argPending.chainId && capturedOffer->actorId == argPending.actorId &&
                capturedOffer->characterId == argPending.characterId && capturedOffer->connection == argPending.connection &&
                capturedOffer->session == argPending.session && activeChain == argPending.chainId && connection && activeConnection &&
                *activeConnection == *connection && *connection == argPending.connection);
            busy = watch && Clock::now() <= watch->until && LoadEpoch::matches(watch->session);
        }
        if (!current) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=superseded", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (busy) {
            // A sheathe is already waiting on its event, so this request does not call the engine.
            spdlog::info("sheathe_weapon_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        if (!actor || actor->GetHandle().native_handle() != argPending.nativeHandle) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=actors_unavailable", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            }
            return;
        }
        Block block = Block::Unavailable;
        if (!gate(*actor, argPending.session, argPending.characterId, block)) {
            const char* reason = block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable";
            spdlog::info("sheathe_weapon_rejected message_id={} reason={}", argPending.messageId, reason);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, reason);
            }
            return;
        }
        if (!SKSE::GetActionEventSource()) {
            actor->DrawWeaponMagicHands(false);
            spdlog::info("sheathe_weapon_requested message_id={} npc={:08X} observable=false", argPending.messageId, argPending.actorId);
            Ended ended;
            ended.taken = true;
            ended.messageId = argPending.messageId;
            ended.actorId = argPending.actorId;
            ended.reason = "unobservable";
            ended.receipt = argPending.receipt;
            finish(std::move(ended));
            return;
        }
        Ended stale;
        {
            std::lock_guard lock(mutex);
            stale = expireLocked(Clock::now());
            if (watch && Clock::now() <= watch->until && LoadEpoch::matches(watch->session)) {
                busy = true;
            } else {
                watch = Watch{argPending.messageId, argPending.session, argPending.actorId, argPending.nativeHandle, argPending.receipt,
                    Clock::now() + OBSERVATION_WINDOW};
            }
        }
        finish(std::move(stale));
        if (busy) {
            spdlog::info("sheathe_weapon_rejected message_id={} reason=actor_not_eligible", argPending.messageId);
            if (argPending.receipt) {
                ActionReceipts::get().report(*argPending.receipt, ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            }
            return;
        }
        actor->DrawWeaponMagicHands(false);
        spdlog::info("sheathe_weapon_requested message_id={} npc={:08X}", argPending.messageId, argPending.actorId);
    }

    void SheatheWeapon::onWeaponEvent(RE::Actor* argActor, bool argDrawn) {
        // Game thread. kEndSheathe for the watched actor, with the weapon sheathed, is the only applied
        // outcome. A draw that finishes instead is not that outcome. Another actor does not settle it.
        if (!argActor || !ActorCondition::onMainThread()) {
            return;
        }
        Ended ended;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && argActor->GetFormID() == watch->actorId &&
                argActor->GetHandle().native_handle() == watch->nativeHandle) {
                const auto state = argActor->AsActorState()->GetWeaponState();
                if (!argDrawn && state == RE::WEAPON_STATE::kSheathed) {
                    ended.taken = true;
                    ended.applied = true;
                    ended.messageId = watch->messageId;
                    ended.actorId = watch->actorId;
                    ended.reason = "weapon_sheathed";
                    ended.receipt = std::move(watch->receipt);
                    watch.reset();
                } else if (argDrawn && (state == RE::WEAPON_STATE::kDrawn || state == RE::WEAPON_STATE::kDrawing ||
                    state == RE::WEAPON_STATE::kWantToDraw)) {
                    ended.taken = true;
                    ended.messageId = watch->messageId;
                    ended.actorId = watch->actorId;
                    ended.reason = "interrupted";
                    ended.receipt = std::move(watch->receipt);
                    watch.reset();
                }
            }
        }
        finish(std::move(ended));
    }

    void SheatheWeapon::onActorLost(RE::FormID argActorId) {
        // The actor can no longer show the sheathe we asked for. The receipt is not applied.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            ended = expireLocked(Clock::now());
            if (!ended.taken && watch && watch->actorId == argActorId) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = "actor_lost";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
            }
        }
        finish(std::move(ended));
    }

    void SheatheWeapon::clear() {
        // Local only. A sheathe that was not observed is not posted after the load.
        Ended ended;
        {
            std::lock_guard lock(mutex);
            if (watch) {
                ended.taken = true;
                ended.messageId = watch->messageId;
                ended.actorId = watch->actorId;
                ended.reason = "load";
                ended.receipt = std::move(watch->receipt);
                watch.reset();
            }
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
        }
        finish(std::move(ended));
    }
}
