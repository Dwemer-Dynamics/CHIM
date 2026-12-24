// Vampire feed. See VampireFeed.h. The offer reuses FollowActor's nearby scan; the game change is
// CHIM_Helpers.VampireFeed, which reports back through CHIM_Functions.notifyVampireFeed.

#include "features/dialogue/VampireFeed.h"
#include "features/plugins/ActorLocks.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ActionEvents.h"
#include "features/orders/FollowActor.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <utility>

namespace chim {
    namespace {
        // VampireFaction, Skyrim.esm. Its members are vampires even when their race carries no Vampire keyword.
        constexpr RE::FormID VAMPIRE_FACTION_ID = 0x00027242;
        // The vanilla paired feeding idles, by plugin and local FormID. The bed and bedroll idles are the player's
        // sleeping-victim feed; the standing one is Dawnguard's feed from the front.
        constexpr RE::FormID IDLE_BED_LEFT = 0x0002361F;
        constexpr RE::FormID IDLE_BED_RIGHT = 0x00023621;
        constexpr RE::FormID IDLE_BEDROLL_LEFT = 0x00023622;
        constexpr RE::FormID IDLE_BEDROLL_RIGHT = 0x00023623;
        constexpr RE::FormID IDLE_STANDING_FRONT = 0x0000E6A8;
        // Idle forms that mean a victim is tied up in the knees-bound pose (IdleBoundKneesStart), as read from
        // the actor's current high-process idle.
        constexpr RE::FormID IDLE_BOUND_KNEES_A = 0x000A19E4;
        constexpr RE::FormID IDLE_BOUND_KNEES_B = 0x000A19E1;
        constexpr auto STATE_BLEEDING_OUT = "bleeding_out";
        constexpr auto STATE_SLEEPING = "sleeping";
        constexpr auto STATE_RESTRAINED = "restrained";
        constexpr auto STATE_UNCONSCIOUS = "unconscious";
        constexpr auto STATE_TIED = "tied";
        // Living and nearby, but none of the states above: the offer lists it, and the feed refuses it.
        constexpr auto STATE_AWAKE = "awake";

        // True when the state is one the feed may use. An awake person is listed but refused.
        bool helpless(const std::string& argState) {
            return argState == STATE_BLEEDING_OUT || argState == STATE_SLEEPING || argState == STATE_RESTRAINED ||
                argState == STATE_UNCONSCIOUS || argState == STATE_TIED;
        }

        // True when argActor's current high-process idle is the knees-bound pose.
        bool inKneesBoundIdle(RE::Actor& argActor) {
			bool inKnees = false;
            const auto* process = argActor.GetActorRuntimeData().currentProcess;
            const auto* idle = process && process->high ? process->high->currentProcessIdle : nullptr;
            inKnees = idle && (idle->GetFormID() == IDLE_BOUND_KNEES_A || idle->GetFormID() == IDLE_BOUND_KNEES_B);

            RE::BSTSmartPointer<RE::BSAnimationGraphManager> animGraphManager;
            
            argActor.GetAnimationGraphManager(animGraphManager);

            if (animGraphManager) {
                for (const auto& graph : animGraphManager->graphs) {
                    if (graph && graph->behaviorGraph) {
                        auto* activeNodes = graph->behaviorGraph->activeNodes;
                        if (activeNodes) {
                            // First active node.
                            const auto node = activeNodes->front();
                            spdlog::info("active node for {} : {}", argActor.GetName(),node.nodeTemplate ? node.nodeTemplate->name.c_str() : "null");
                            if (node.nodeTemplate &&
                                std::strcmp(node.nodeTemplate->name.c_str(), "AOBoundKneesIdle.hkx") == 0) {
                                inKnees = true;
                            }
                        }
                    }
                }
            }



            return inKnees;
        }

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not an integer.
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

        // A live actor for the handle, or null when it is gone, disabled, deleted, unloaded or dead.
        RE::NiPointer<RE::Actor> liveActor(std::uint32_t argHandle, RE::FormID argFormId) {
            auto actor = RE::Actor::LookupByHandle(argHandle);
            if (!actor || actor->GetFormID() != argFormId || actor->IsDisabled() || actor->IsDeleted() || !actor->Is3DLoaded() ||
                actor->IsDead()) {
                return {};
            }
            return actor;
        }

        // True when argActor or its race carries the Vampire keyword, or it is in VampireFaction.
        bool isVampireActor(RE::Actor& argActor) {
            if (argActor.HasKeywordByEditorID("Vampire")) {
                return true;
            }
            const auto* race = argActor.GetRace();
            if (race && race->HasKeywordString("Vampire")) {
                return true;
            }
            auto* data = RE::TESDataHandler::GetSingleton();
            const auto* faction = data ? data->LookupForm<RE::TESFaction>(VAMPIRE_FACTION_ID, "Skyrim.esm") : nullptr;
            return faction && argActor.IsInFaction(faction);
        }

        // The paired idle for argFeeder over argVictim, or null when its plugin is missing. A sleeper in a bedroll
        // gets the bedroll idle, any other sleeper the bed idle, on the side of the victim argFeeder stands on.
        RE::TESIdleForm* pickIdle(RE::Actor& argFeeder, RE::Actor& argVictim, const std::string& argState) {
            auto* data = RE::TESDataHandler::GetSingleton();
            if (!data) {
                return nullptr;
            }
            // Only a sleeper lies in a bed or bedroll; every other helpless victim gets the standing feed.
            if (argState != STATE_SLEEPING) {
                return data->LookupForm<RE::TESIdleForm>(IDLE_STANDING_FRONT, "Dawnguard.esm");
            }
            const auto furniture = argVictim.GetOccupiedFurniture().get();
            const bool bedroll = furniture && furniture->HasKeywordByEditorID("FurnitureBedRoll");
            // The victim's right is (cos z, -sin z) for heading z. The feeder kneels on the side it comes from.
            const auto feeder = argFeeder.GetPosition();
            const auto victim = argVictim.GetPosition();
            const float heading = argVictim.GetAngleZ();
            const bool right = (feeder.x - victim.x) * std::cos(heading) - (feeder.y - victim.y) * std::sin(heading) >= 0.0f;
            const RE::FormID idle = bedroll ? (right ? IDLE_BEDROLL_RIGHT : IDLE_BEDROLL_LEFT) : (right ? IDLE_BED_RIGHT : IDLE_BED_LEFT);
            return data->LookupForm<RE::TESIdleForm>(idle, "Skyrim.esm");
        }

        // The receipt for a helper reason. Unknown reasons are not trusted.
        std::pair<ActionReceipts::Outcome, const char*> outcomeOf(const std::string& argReason) {
            if (argReason == "fed") {
                return {ActionReceipts::Outcome::APPLIED, "fed"};
            }
            if (argReason == "actors_unavailable" || argReason == "interrupted") {
                return {ActionReceipts::Outcome::REFUSED, "actors_unavailable"};
            }
            if (argReason == "out_of_reach") {
                return {ActionReceipts::Outcome::FAILED, "out_of_reach"};
            }
            if (argReason == "engine_refused") {
                return {ActionReceipts::Outcome::FAILED, "engine_refused"};
            }
            return {ActionReceipts::Outcome::UNKNOWN, "not_observed"};
        }
    }

    VampireFeed& VampireFeed::get() {
        static VampireFeed instance;
        return instance;
    }

    bool VampireFeed::isVampire(RE::Actor& argActor) {
        return isVampireActor(argActor);
    }

    bool VampireFeed::canFeed(RE::Actor& argActor) {
        // Awake, standing, calm and in its normal form. A Vampire Lord has its own skeleton and no such idle.
        const auto* state = argActor.AsActorState();
        if (!state || argActor.IsDead() || argActor.IsChild() || argActor.IsInCombat() || argActor.IsOnMount() || argActor.IsInKillMove() ||
            ActorLocks::isLocked(ActorLocks::Kind::Animation, argActor.GetFormID()) || state->IsBleedingOut() || state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal) {
            return false;
        }
        const auto voice = ActorCondition::readVoiceState(&argActor);
        return !voice || !voice->form || *voice->form == ActorForm::Normal;
    }

    std::string VampireFeed::victimState(RE::Actor& argActor) {
        // A living humanoid adult that is not the player or a child; a vampire can be a victim too. Every such
        // actor is named: the state says what it is doing, and start() refuses any state that is not helpless().
        const auto* state = argActor.AsActorState();
        if (!state || argActor.IsPlayerRef() || argActor.IsDead() || argActor.IsChild() || argActor.IsInKillMove() ||
            ActorLocks::isLocked(ActorLocks::Kind::Animation, argActor.GetFormID()) ||
            !argActor.HasKeywordByEditorID("ActorTypeNPC")) {
            return {};
        }
        if (state->GetLifeState() == RE::ACTOR_LIFE_STATE::kRestrained) {
            return STATE_RESTRAINED;
        }
        if (state->GetLifeState() == RE::ACTOR_LIFE_STATE::kUnconcious) {
            return STATE_UNCONSCIOUS;
        }
        if (state->IsBleedingOut()) {
            return STATE_BLEEDING_OUT;
        }
        if (state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSleeping) {
            return STATE_SLEEPING;
        }
        return inKneesBoundIdle(argActor) ? STATE_TIED : STATE_AWAKE;
    }

    bool VampireFeed::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        nlohmann::json& argBody) {
        // The game decides who is a vampire and who is helpless. An unmanaged NPC gets nothing.
        if (argChainId.empty() || argConnection == 0 || !ActorCondition::onMainThread() || !canFeed(argActor)) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != argActor.GetHandle().native_handle())) {
            return false;
        }
        std::vector<FollowActor::SceneRow> rows;
        FollowActor::get().sceneRows(argActor, true, rows);
        std::vector<Target> targets;
        nlohmann::json exposure = nlohmann::json::array();
        for (const auto& row : rows) {
            if (row.player || row.formId == argActor.GetFormID() || row.distance > RANGE) {
                continue;
            }
            auto actor = liveActor(row.nativeHandle, row.formId);
            const auto state = actor ? victimState(*actor) : std::string();
            if (state.empty()) {
                continue;
            }
            exposure.push_back({{"rid", row.rid}, {"name", row.name}, {"state", state}, {"distance", std::round(row.distance * 100.0f) / 100.0f}});
            targets.push_back(Target{row.formId, row.nativeHandle, row.rid, row.name});
            if (targets.size() == MAX_TARGETS) {
                break;
            }
        }
        if (targets.empty()) {
            return false;
        }
        argBody[CAPABILITY] = 1;
        argBody[TARGETS] = std::move(exposure);
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, rid, argActor.GetFormID(), argActor.GetHandle().native_handle(), agent->characterId, argConnection,
            std::chrono::steady_clock::now() + OFFER_LIFETIME, std::move(targets), std::nullopt};
        spdlog::info("vampire_feed_offered chain_id={} targets={}", argChainId, capturedOffer->targets.size());
        return true;
    }

    void VampireFeed::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A line that did not carry the flag drops the previous list, so a late action cannot use it.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void VampireFeed::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it was not offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void VampireFeed::clear() {
        // The handles named the world that just ended. A running helper reports to nobody.
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            ended = std::move(pending);
            pending.reset();
        }
        if (ended && ended->receipt) {
            ActionReceipts::get().discard(*ended->receipt);
        }
    }

    void VampireFeed::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The result object is exactly target_rid, one victim this line listed.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().vampireFeedGeneration();
        const auto field = result.find(RESULT_FIELD);
        const bool shaped = field != result.end() && field->is_object() && field->size() == 1 && field->contains("target_rid");
        const auto targetRid = shaped ? text(*field, "target_rid") : std::string();
        const auto refuse = [&](ActionReceipts::Outcome argOutcome, const char* argReason) {
            spdlog::info("vampire_feed_rejected message_id={} reason={}", argMessageId, argReason);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, argOutcome, argReason);
            }
        };
        if (!argReceipt) {
            // Every feed is reported. An unmarked message cannot be, so it does nothing.
            spdlog::info("vampire_feed_rejected message_id={} reason=receipt_required", argMessageId);
            return;
        }
        if (requestId.empty() || chainId.empty() || !actorId || !characterId || *characterId <= 0 || targetRid.empty()) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        std::string token;
        bool superseded = false;
        bool mismatch = false;
        bool busy = false;
        bool replay = false;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                       capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession ||
                       std::chrono::steady_clock::now() >= capturedOffer->expiresAt) {
                superseded = true;
            } else if (pending) {
                busy = true;
            } else {
                const auto found = std::ranges::find_if(capturedOffer->targets, [&](const Target& argRow) { return argRow.rid == targetRid; });
                if (capturedOffer->acceptedMessageId || found == capturedOffer->targets.end() || capturedOffer->ownerRid != owner ||
                    capturedOffer->actorId != *actorId || capturedOffer->characterId != *characterId) {
                    mismatch = true;
                } else {
                    capturedOffer->acceptedMessageId = argMessageId;
                    Pending accepted;
                    accepted.messageId = argMessageId;
                    accepted.session = capturedOffer->session;
                    accepted.actorId = capturedOffer->actorId;
                    accepted.actorHandle = capturedOffer->nativeHandle;
                    accepted.target = *found;
                    accepted.receipt = std::move(argReceipt);
                    accepted.token = Uuid::random();
                    token = accepted.token;
                    pending = std::move(accepted);
                }
            }
        }
        if (replay) {
            spdlog::info("vampire_feed_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            refuse(ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        if (busy) {
            refuse(ActionReceipts::Outcome::REFUSED, "busy");
            return;
        }
        if (mismatch) {
            refuse(ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        if (!GameTask::add(SKSE::GetTaskInterface(), [token]() { VampireFeed::get().start(token); })) {
            std::optional<Pending> ended;
            {
                std::lock_guard lock(mutex);
                ended = std::move(pending);
                pending.reset();
            }
            finish(std::move(ended), ActionReceipts::Outcome::FAILED, "helper_unavailable");
        }
    }

    void VampireFeed::start(const std::string& argToken) {
        Pending copy;
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->token != argToken || pending->running) {
                return;
            }
            copy = *pending;
        }
        const auto takeAndFinish = [this, &argToken](ActionReceipts::Outcome argOutcome, const char* argReason) {
            std::optional<Pending> ended;
            {
                std::lock_guard lock(mutex);
                if (pending && pending->token == argToken) {
                    ended = std::move(pending);
                    pending.reset();
                }
            }
            finish(std::move(ended), argOutcome, argReason);
        };
        if (!LoadEpoch::matches(copy.session)) {
            takeAndFinish(ActionReceipts::Outcome::CANCELLED, "load");
            return;
        }
        auto actor = liveActor(copy.actorHandle, copy.actorId);
        auto victim = liveActor(copy.target.nativeHandle, copy.target.formId);
        if (!actor || !victim) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "actors_unavailable");
            return;
        }
        if (!canFeed(*actor)) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "actor_not_eligible");
            return;
        }
        const auto state = victimState(*victim);
        if (!helpless(state)) {
            takeAndFinish(ActionReceipts::Outcome::REFUSED, "target_unavailable");
            return;
        }
        auto* idle = pickIdle(*actor, *victim, state);
        if (!idle) {
            takeAndFinish(ActionReceipts::Outcome::FAILED, "idle_missing");
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (!pending || pending->token != argToken) {
                return;
            }
            pending->running = true;
        }
        if (!Papyrus::vampireFeed(actor.get(), victim.get(), idle, argToken)) {
            takeAndFinish(ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        spdlog::info("vampire_feed_started message_id={} target={} state={} idle={:08X}", copy.messageId, copy.target.rid, state, idle->GetFormID());
    }

    void VampireFeed::onHelperResult(RE::Actor* argActor, const std::string& argToken, const std::string& argReason) {
        std::optional<Pending> ended;
        {
            std::lock_guard lock(mutex);
            if (!pending || !pending->running || pending->token != argToken) {
                spdlog::info("vampire_feed_helper token={} reason={}", argToken, argReason);
                return;
            }
            ended = std::move(pending);
            pending.reset();
        }
        if (!argActor) {
            finish(std::move(ended), ActionReceipts::Outcome::UNKNOWN, "actor_lost");
            return;
        }
        const auto [outcome, reason] = outcomeOf(argReason);
        if (outcome == ActionReceipts::Outcome::APPLIED) {
            // Witnesses learn of it through the feeder's npc.action. The victim may be gone by now.
            auto victim = RE::Actor::LookupByHandle(ended->target.nativeHandle);
            ActionEvents::onVampireFeed(argActor, victim && victim->GetFormID() == ended->target.formId ? victim.get() : nullptr,
                ended->target.name);
        }
        finish(std::move(ended), outcome, reason);
    }

    void VampireFeed::finish(std::optional<Pending> argPending, ActionReceipts::Outcome argOutcome, const char* argReason) {
        if (!argPending) {
            return;
        }
        spdlog::info("vampire_feed_finished message_id={} target={} reason={}", argPending->messageId, argPending->target.rid, argReason);
        if (!argPending->receipt) {
            return;
        }
        if (ActionReceipts::get().current(*argPending->receipt) && LoadEpoch::matches(argPending->session)) {
            ActionReceipts::get().report(*argPending->receipt, argOutcome, argReason);
        } else {
            ActionReceipts::get().discard(*argPending->receipt);
        }
    }
}
