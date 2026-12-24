// Come closer. The walk is CHIM_Helpers.ComeCloser, which uses the same KeepOffsetFromActor bounds as
// Inspect and clears only through ReleaseOwnedApproach. Issuing that offset is not arrival. The
// receipt reason arrived is sent only after onResult reads the distance again.

#include "features/dialogue/ComeCloser.h"
#include "skyrim/GameTask.h"
#include "features/dialogue/DirectorSceneActions.h"

#include "core/AgentRegistry.h"
#include "core/Uuid.h"
#include "features/connection/ServerHandshake.h"
#include "features/orders/FollowActor.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/Papyrus.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <string_view>
#include <utility>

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

        // The known helper reasons. Anything else is ignored so a script typo cannot invent a receipt.
        bool knownReason(const std::string& argReason) {
            return argReason == "arrived" || argReason == "out_of_reach" || argReason == "interrupted" ||
                argReason == "actors_unavailable" || argReason == "movement_held" || argReason == "not_game_thread";
        }
    }

    ComeCloser& ComeCloser::get() {
        // One instance for the process. The offer and the walk are not saved.
        static ComeCloser instance;
        return instance;
    }

    std::optional<ComeCloser::Gate> ComeCloser::gate(RE::Actor& argActor, const LoadSession& argSession,
        std::int64_t argCharacterId, Block& argBlock) {
        // Game thread. Ordinary NPCs and followers both qualify. The player and the narrator's
        // non-actor path do not. A package is not read and not changed.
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
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || sleeping(argActor) || argActor.IsInCombat()) {
            return std::nullopt;
        }
        return Gate{agent->characterId, handle};
    }

    bool ComeCloser::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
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

    bool ComeCloser::offerMove(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
        std::uint64_t argConnection, nlohmann::json& argTargets) {
        // The same actor gate as come_closer. The targets are the follow scan's nearby actors, never the player.
        argTargets = nlohmann::json::array();
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        Block block = Block::Unavailable;
        const auto opened = gate(argActor, argSession, 0, block);
        if (!opened) {
            return false;
        }
        std::vector<FollowActor::SceneRow> rows;
        FollowActor::get().sceneRows(argActor, true, rows);
        std::vector<MoveTarget> targets;
        for (const auto& row : rows) {
            if (row.player || row.formId == argActor.GetFormID() || row.rid.empty() || row.name.empty()) {
                continue;
            }
            nlohmann::json entry = {{"rid", row.rid}, {"name", row.name}, {"player", false},
                {"distance", std::round(row.distance * 100.0f) / 100.0f}};
            try {
                (void)entry.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            argTargets.push_back(std::move(entry));
            targets.push_back(MoveTarget{row.formId, row.nativeHandle, row.rid});
        }
        if (targets.empty()) {
            argTargets = nlohmann::json::array();
            return false;
        }
        const auto owner = ReferenceResolver::toRid(argActor.GetFormID());
        std::lock_guard lock(mutex);
        capturedMoveOffer = MoveOffer{Offer{argSession, argChainId, owner, argActor.GetFormID(), opened->nativeHandle, opened->characterId, argConnection,
                                          std::nullopt},
            std::move(targets)};
        spdlog::info("move_to_offered chain_id={} targets={}", argChainId, argTargets.size());
        return true;
    }

    std::optional<std::uint64_t> ComeCloser::generationOf(bool argMove) {
        return argMove ? ServerHandshake::get().moveToGeneration() : ServerHandshake::get().comeCloserGeneration();
    }

    RE::Actor* ComeCloser::targetOf(RE::FormID argTargetId, std::uint32_t argTargetHandle) {
        // Game thread. come_closer walks to the player; move_to to the frozen actor, while it is still that loaded,
        // living actor.
        if (argTargetId == 0) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return player && player->Is3DLoaded() ? player : nullptr;
        }
        auto* target = RE::TESForm::LookupByID<RE::Actor>(argTargetId);
        if (!target || target->GetHandle().native_handle() != argTargetHandle || target->IsDead() || target->IsDisabled() ||
            target->IsDeleted() || !target->Is3DLoaded() || !target->GetParentCell()) {
            return nullptr;
        }
        return target;
    }

    bool ComeCloser::sceneEligible(RE::Actor& argActor, const LoadSession& argSession) {
        // Same gate as a direct offer. The stored offer is not replaced.
        Block block = Block::Unavailable;
        return ActorCondition::onMainThread() && LoadEpoch::matches(argSession) && static_cast<bool>(gate(argActor, argSession, 0, block));
    }

    bool ComeCloser::runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt) {
        // The scene ticket lets schedule() and the walk keep this actor without taking the direct-line offer.
        if (!sceneEligible(argActor, argSession) || argChainId.empty() || argConnection == 0 || argMessageId <= 0 ||
            ServerHandshake::get().comeCloserGeneration() != argConnection) {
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
            opened->characterId, argConnection, Uuid::random(), std::move(argReceipt)});
        return true;
    }

    void ComeCloser::releaseToken(RE::FormID argActorId, const std::string& argToken) {
        // Queues the clear only when this token still owns an offset. The script checks the token again.
        const auto release = ActorApproach::releaseOrDrop(argToken);
        if (!release) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        if (!actor) {
            return;
        }
        Papyrus::releaseOwnedApproach(actor, *release);
    }

    void ComeCloser::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection,
        std::optional<std::uint64_t> argMoveConnection) {
        // A new line or a cancel releases movement this action still owns, a move_to walk too. Inspect's slot is not taken.
        std::vector<Walk> ended;
        {
            std::lock_guard lock(mutex);
            activeChain = argChainId;
            activeConnection = argConnection;
            activeMoveConnection = argMoveConnection;
            const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
            if (!same) {
                capturedOffer.reset();
            }
            const bool sameMove = capturedMoveOffer && argMoveConnection && capturedMoveOffer->base.chainId == argChainId &&
                                  capturedMoveOffer->base.connection == *argMoveConnection;
            if (!sameMove) {
                capturedMoveOffer.reset();
            }
            for (auto entry = walks.begin(); entry != walks.end();) {
                if (entry->second.chainId == argChainId) {
                    ++entry;
                    continue;
                }
                ended.push_back(std::move(entry->second));
                entry = walks.erase(entry);
            }
        }
        for (auto& walk : ended) {
            releaseToken(walk.actorId, walk.token);
            if (!LoadEpoch::matches(walk.session)) {
                finish(std::move(walk), "load", false);
            } else {
                finish(std::move(walk), "superseded", false);
            }
        }
    }

    void ComeCloser::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
        if (capturedMoveOffer && capturedMoveOffer->base.chainId == argChainId) {
            capturedMoveOffer.reset();
        }
    }

    void ComeCloser::finish(Walk argWalk, const char* argReason, bool argArrived) {
        // applied/arrived is the measured distance only. Every other reason is a refusal, failure or cancel.
        if (argArrived) {
            spdlog::info("{}_observed message_id={} npc={:08X}", argWalk.targetId != 0 ? MOVE_ACTION : ACTION, argWalk.messageId, argWalk.actorId);
            // Come closer and move to end with the NPC waiting where it stopped, not back on its own package,
            // which could take it away again. The Wait order is the same one the CHIM window's Wait button gives.
            auto* npc = RE::TESForm::LookupByID<RE::Actor>(argWalk.actorId);
            const bool waiting = npc && ActorCondition::onMainThread() &&
                CompanionOrders::get().queuePlayerOrder(*npc, CompanionOrderCommand::Verb::WAIT, argWalk.session);
            spdlog::info("{}_wait message_id={} npc={:08X} queued={}", argWalk.targetId != 0 ? MOVE_ACTION : ACTION, argWalk.messageId, argWalk.actorId, waiting);
            if (argWalk.receipt) {
                ActionReceipts::get().report(*argWalk.receipt, ActionReceipts::Outcome::APPLIED, "arrived");
            }
            return;
        }
        spdlog::info("{}_result message_id={} reason={}", argWalk.targetId != 0 ? MOVE_ACTION : ACTION, argWalk.messageId, argReason ? argReason : "");
        if (!argWalk.receipt) {
            return;
        }
        if (argReason && std::string_view(argReason) == "load") {
            ActionReceipts::get().discard(*argWalk.receipt);
            return;
        }
        const auto reason = argReason ? argReason : "interrupted";
        ActionReceipts::Outcome outcome = ActionReceipts::Outcome::FAILED;
        if (std::string_view(reason) == "actors_unavailable" || std::string_view(reason) == "movement_held" ||
            std::string_view(reason) == "actor_not_eligible" || std::string_view(reason) == "binding_mismatch" ||
            std::string_view(reason) == "target_unavailable" ||
            std::string_view(reason) == "not_game_thread") {
            outcome = ActionReceipts::Outcome::REFUSED;
        } else if (std::string_view(reason) == "superseded" || std::string_view(reason) == "replaced") {
            outcome = ActionReceipts::Outcome::CANCELLED;
        }
        ActionReceipts::get().report(*argWalk.receipt, outcome, reason);
    }

    void ComeCloser::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The action names the actor and the chain the direct line captured. It does not name a target.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().comeCloserGeneration();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0;
        if (!bound) {
            spdlog::info("come_closer_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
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
                ready = Pending{argMessageId, argSession, chainId, owner, capturedOffer->actorId, capturedOffer->nativeHandle, capturedOffer->characterId,
                    capturedOffer->connection, Uuid::random(), std::move(argReceipt)};
            }
        }
        if (replay) {
            spdlog::info("come_closer_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("come_closer_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch || !ready) {
            spdlog::info("come_closer_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void ComeCloser::onMoveAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // result.move_to is exactly {target_rid}, and that rid has to be one actor this line froze.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto move = result.find(MOVE_RESULT_FIELD);
        const bool shaped = move != result.end() && move->is_object() && move->size() == 1 && move->contains("target_rid");
        const auto targetRid = shaped ? text(*move, "target_rid") : std::string();
        const auto connection = ServerHandshake::get().moveToGeneration();
        if (requestId.empty() || chainId.empty() || !actorId || !characterId || *characterId <= 0 || targetRid.empty()) {
            spdlog::info("move_to_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        std::optional<Pending> ready;
        bool replay = false;
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            const MoveTarget* target = nullptr;
            if (capturedMoveOffer) {
                const auto found = std::find_if(capturedMoveOffer->targets.begin(), capturedMoveOffer->targets.end(),
                    [&targetRid](const MoveTarget& argRow) { return argRow.rid == targetRid; });
                target = found != capturedMoveOffer->targets.end() ? &*found : nullptr;
            }
            const Offer* offer = capturedMoveOffer ? &capturedMoveOffer->base : nullptr;
            if (offer && offer->acceptedMessageId && *offer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeMoveConnection || *activeMoveConnection != *connection || !offer ||
                       offer->chainId != chainId || offer->connection != *connection || offer->session != argSession) {
                superseded = true;
            } else if (!offer->acceptedMessageId && offer->ownerRid == owner && offer->actorId == *actorId && offer->characterId == *characterId &&
                       target && target->formId != offer->actorId) {
                capturedMoveOffer->base.acceptedMessageId = argMessageId;
                ready = Pending{argMessageId, argSession, chainId, owner, offer->actorId, offer->nativeHandle, offer->characterId, offer->connection,
                    Uuid::random(), std::move(argReceipt), target->formId, target->nativeHandle};
            }
        }
        if (replay) {
            spdlog::info("move_to_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("move_to_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (!ready) {
            spdlog::info("move_to_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        schedule(std::move(*ready));
    }

    void ComeCloser::schedule(Pending argPending) {
        // The API worker must not touch the actor. The task rechecks the captured chain before the walk.
        Walk walk{argPending.messageId, argPending.session, argPending.chainId, argPending.ownerRid, argPending.actorId,
            argPending.nativeHandle, argPending.characterId, argPending.connection, argPending.token, std::move(argPending.receipt),
            argPending.targetId, argPending.targetHandle};
        const bool moving = argPending.targetId != 0;
        std::optional<Walk> replaced;
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            const bool scene = DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId,
                argPending.session);
            superseded = !scene && (activeChain != argPending.chainId ||
                                       (moving ? activeMoveConnection : activeConnection) != argPending.connection);
            if (!superseded) {
                const auto found = walks.find(argPending.actorId);
                if (found != walks.end()) {
                    replaced = std::move(found->second);
                }
                walks.insert_or_assign(argPending.actorId, std::move(walk));
            }
        }
        if (superseded) {
            finish(std::move(walk), "superseded", false);
            return;
        }
        if (replaced) {
            // The earlier walk's token stays until start() takes the slot or the helper clears it.
            finish(std::move(*replaced), "replaced", false);
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            std::optional<Walk> missing;
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found != walks.end() && found->second.token == argPending.token) {
                    missing = std::move(found->second);
                    walks.erase(found);
                }
            }
            if (missing) {
                finish(std::move(*missing), "helper_unavailable", false);
            }
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(argPending)]() { start(pending); });
    }

    void ComeCloser::start(const Pending& argPending) {
        // Game thread. A short gap is measured and reported without movement. A longer gap takes the
        // shared slot only when Inspect does not already hold it, then the helper walks.
        Walk mine;
        bool superseded = false;
        const bool moving = argPending.targetId != 0;
        const auto connection = generationOf(moving);
        {
            std::lock_guard lock(mutex);
            const auto found = walks.find(argPending.actorId);
            if (found == walks.end() || found->second.token != argPending.token) {
                return;
            }
            const bool scene = !moving && connection && connection == argPending.connection &&
                DirectorSceneActions::holds(argPending.chainId, argPending.connection, argPending.actorId, argPending.characterId, argPending.session);
            superseded = !scene && (activeChain != argPending.chainId ||
                                       (moving ? activeMoveConnection : activeConnection) != argPending.connection ||
                                       connection != argPending.connection);
            if (superseded) {
                mine = std::move(found->second);
                walks.erase(found);
            } else {
                mine = found->second;
            }
        }
        if (superseded) {
            finish(std::move(mine), "superseded", false);
            return;
        }
        if (!LoadEpoch::matches(argPending.session)) {
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found != walks.end() && found->second.token == argPending.token) {
                    walks.erase(found);
                }
            }
            finish(std::move(mine), "load", false);
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argPending.actorId);
        // The target is the player for come_closer, the frozen actor for move_to.
        auto* player = targetOf(argPending.targetId, argPending.targetHandle);
        Block block = Block::Unavailable;
        const auto opened = npc ? gate(*npc, argPending.session, argPending.characterId, block) : std::nullopt;
        const float gap = ActorApproach::distance(npc, player);
        const bool farTarget = moving && player && (gap < 0.0f || gap > FollowActor::RANGE);
        if (opened && opened->nativeHandle == argPending.nativeHandle && (!player || farTarget) && moving) {
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found != walks.end() && found->second.token == argPending.token) {
                    walks.erase(found);
                }
            }
            finish(std::move(mine), "target_unavailable", false);
            return;
        }
        if (!opened || opened->nativeHandle != argPending.nativeHandle || !player || !player->Is3DLoaded() || gap < 0.0f) {
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found != walks.end() && found->second.token == argPending.token) {
                    walks.erase(found);
                }
            }
            finish(std::move(mine), block == Block::Ineligible ? "actor_not_eligible" : "actors_unavailable", false);
            return;
        }
        const bool willWalk = gap > WALK_DISTANCE;
        // A seated NPC does not get up for KeepOffsetFromActor (it slides out of the furniture) or for
        // PathToReference (the call never returned in game), and a standing one can stay on its own
        // package through both. The CHIM Follow order changes its package, so it stands up if needed
        // and walks over; onPlayerUpdate switches it to Wait.
        // The Follow order goes to the player, so a move_to walk never takes this route.
        const bool approach = !moving && willWalk;
        const bool sitting = approach && seated(*npc);
        const bool followQueued = approach && CompanionOrders::get().queueApproach(*npc, argPending.session);
        if (approach && !followQueued) {
            // The order slots refused this NPC (see companion_order_not_queued). The Papyrus walk still tries.
            spdlog::info("come_closer_follow_refused message_id={} npc={:08X}", argPending.messageId, argPending.actorId);
        }
        if (followQueued) {
            // A second request while the NPC is still on its way: one route reports, the newer one.
            std::optional<Walk> earlier;
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found == walks.end() || found->second.token != argPending.token) {
                    return;
                }
                mine = std::move(found->second);
                walks.erase(found);
                const auto same = std::find_if(follows.begin(), follows.end(),
                    [&argPending](const FollowRoute& argRoute) { return argRoute.walk.actorId == argPending.actorId; });
                if (same != follows.end()) {
                    earlier = std::move(same->walk);
                    follows.erase(same);
                }
                follows.push_back(FollowRoute{std::move(mine), std::chrono::steady_clock::now() + FOLLOW_LIMIT});
            }
            if (earlier) {
                finish(std::move(*earlier), "replaced", false);
            }
            spdlog::info("come_closer_started message_id={} npc={:08X} walk=follow_order seated={}", argPending.messageId, argPending.actorId, sitting);
            return;
        }
        const auto granted = ActorApproach::grant(ActorApproach::Request{argPending.token, ActorApproach::Purpose::ComeCloser,
            argPending.session, argPending.chainId, argPending.actorId, player->GetFormID(),
            opened->nativeHandle, player->GetHandle().native_handle()});
        if (granted == ActorApproach::Grant::Rejected) {
            if (willWalk) {
                {
                    std::lock_guard lock(mutex);
                    const auto found = walks.find(argPending.actorId);
                    if (found != walks.end() && found->second.token == argPending.token) {
                        walks.erase(found);
                    }
                }
                finish(std::move(mine), "movement_held", false);
                return;
            }
            const bool arrived = gap >= 0.0f && gap <= ActorApproach::ARRIVED_DISTANCE && !npc->IsDead() && !npc->IsInCombat();
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found == walks.end() || found->second.token != argPending.token) {
                    return;
                }
                mine = std::move(found->second);
                walks.erase(found);
            }
            finish(std::move(mine), arrived ? "arrived" : "out_of_reach", arrived);
            return;
        }
        if (!willWalk && granted == ActorApproach::Grant::Granted) {
            ActorApproach::releaseOrDrop(argPending.token);
            const bool arrived = gap >= 0.0f && gap <= ActorApproach::ARRIVED_DISTANCE && !npc->IsDead() && !npc->IsInCombat();
            {
                std::lock_guard lock(mutex);
                const auto found = walks.find(argPending.actorId);
                if (found == walks.end() || found->second.token != argPending.token) {
                    return;
                }
                mine = std::move(found->second);
                walks.erase(found);
            }
            finish(std::move(mine), arrived ? "arrived" : "out_of_reach", arrived);
            return;
        }
        spdlog::info("{}_started message_id={} npc={:08X} target={:08X} walk={}", moving ? MOVE_ACTION : ACTION, argPending.messageId,
            argPending.actorId, player->GetFormID(), willWalk);
        if (Papyrus::comeCloser(npc, player, argPending.token)) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            const auto found = walks.find(argPending.actorId);
            if (found != walks.end() && found->second.token == argPending.token) {
                walks.erase(found);
            } else {
                mine.receipt.reset();
            }
        }
        releaseToken(argPending.actorId, argPending.token);
        if (mine.receipt) {
            finish(std::move(mine), "helper_unavailable", false);
        }
    }

    bool ComeCloser::isCurrent(RE::Actor* actor, const std::string& token) {
        // An invalidated reply or a lost connection ends the wait so the helper can release its offset.
        if (!ActorApproach::owns(actor, token)) {
            return false;
        }
        std::lock_guard lock(mutex);
        const auto found = walks.find(actor->GetFormID());
        if (found == walks.end()) {
            return false;
        }
        const auto& walk = found->second;
        const auto connection = generationOf(walk.targetId != 0);
        const bool scene = walk.targetId == 0 && connection && connection == walk.connection &&
            DirectorSceneActions::holds(walk.chainId, walk.connection, walk.actorId, walk.characterId, walk.session);
        return walk.token == token &&
            (scene || walk.chainId == activeChain) && walk.connection == connection && LoadEpoch::matches(walk.session);
    }

    void ComeCloser::onResult(RE::Actor* argNpc, const std::string& argToken, const std::string& argReason) {
        // Game thread. The helper's "arrived" is checked against the actor's distance now. Movement
        // that was only issued does not get here as applied.
        if (!ActorCondition::onMainThread() || !knownReason(argReason) || argToken.empty()) {
            spdlog::info("come_closer_result_ignored reason=unrecognized");
            return;
        }
        std::optional<Walk> walk;
        bool superseded = false;
        const auto closerConnection = ServerHandshake::get().comeCloserGeneration();
        const auto moveConnection = ServerHandshake::get().moveToGeneration();
        {
            std::lock_guard lock(mutex);
            for (auto entry = walks.begin(); entry != walks.end(); ++entry) {
                if (entry->second.token != argToken) {
                    continue;
                }
                if ((!argNpc && argReason != "actors_unavailable") ||
                    (argNpc && (entry->second.actorId != argNpc->GetFormID() ||
                        entry->second.nativeHandle != argNpc->GetHandle().native_handle()))) {
                    spdlog::info("come_closer_result_ignored message_id={} reason=actor", entry->second.messageId);
                    return;
                }
                const bool moving = entry->second.targetId != 0;
                const auto connection = moving ? moveConnection : closerConnection;
                const bool scene = !moving && connection && connection == entry->second.connection &&
                    DirectorSceneActions::holds(entry->second.chainId, entry->second.connection, entry->second.actorId, entry->second.characterId,
                        entry->second.session);
                superseded = !scene && (activeChain != entry->second.chainId ||
                                           (moving ? activeMoveConnection : activeConnection) != entry->second.connection ||
                                           connection != entry->second.connection);
                walk = std::move(entry->second);
                walks.erase(entry);
                break;
            }
        }
        if (!walk) {
            spdlog::info("come_closer_result_ignored reason=no_walk");
            return;
        }
        if (argReason != "arrived") {
            releaseToken(walk->actorId, walk->token);
        }
        if (!LoadEpoch::matches(walk->session)) {
            finish(std::move(*walk), "load", false);
            return;
        }
        if (superseded) {
            finish(std::move(*walk), "superseded", false);
            return;
        }
        if (argReason != "arrived") {
            finish(std::move(*walk), argReason.c_str(), false);
            return;
        }
        auto* player = targetOf(walk->targetId, walk->targetHandle);
        const float gap = ActorApproach::distance(argNpc, player);
        Block block = Block::Unavailable;
        const bool eligible = argNpc && gate(*argNpc, walk->session, walk->characterId, block);
        const bool deadOrFighting = !eligible || !player || !player->Is3DLoaded();
        const bool arrived = !deadOrFighting && gap >= 0.0f && gap <= ActorApproach::ARRIVED_DISTANCE;
        if (arrived) {
            finish(std::move(*walk), "arrived", true);
            return;
        }
        finish(std::move(*walk), deadOrFighting ? "interrupted" : "out_of_reach", false);
    }

    bool ComeCloser::seated(RE::Actor& argActor) {
        // Sitting, about to sit, or getting up. Sleeping is refused by gate() before this is read.
        switch (argActor.AsActorState()->GetSitSleepState()) {
            case RE::SIT_SLEEP_STATE::kWantToSit:
            case RE::SIT_SLEEP_STATE::kWaitingForSitAnim:
            case RE::SIT_SLEEP_STATE::kIsSitting:
            case RE::SIT_SLEEP_STATE::kWantToStand:
                return true;
            default:
                return false;
        }
    }

    void ComeCloser::onPlayerUpdate(RE::PlayerCharacter& argPlayer) {
        // Game thread. The Follow order already moves the NPC; this only decides when it stops.
        std::vector<FollowRoute> done;
        std::vector<const char*> reasons;
        {
            std::lock_guard lock(mutex);
            if (follows.empty()) {
                return;
            }
            const auto now = std::chrono::steady_clock::now();
            for (auto entry = follows.begin(); entry != follows.end();) {
                const char* reason = nullptr;
                auto* npc = RE::TESForm::LookupByID<RE::Actor>(entry->walk.actorId);
                if (!LoadEpoch::matches(entry->walk.session)) {
                    reason = "load";
                } else if (!npc || npc->IsDead() || npc->IsInCombat() || npc->GetHandle().native_handle() != entry->walk.nativeHandle) {
                    reason = "interrupted";
                } else if (!CompanionOrders::get().isApproaching(*npc)) {
                    // The player gave another order meanwhile, or this one was refused or ended. A Wait now
                    // would undo that other order.
                    reason = "replaced";
                } else {
                    const float gap = ActorApproach::distance(npc, &argPlayer);
                    if (gap >= 0.0f && gap <= WAIT_DISTANCE && !seated(*npc)) {
                        reason = "arrived";
                    } else if (now >= entry->deadline) {
                        reason = "out_of_reach";
                    }
                }
                if (!reason) {
                    ++entry;
                    continue;
                }
                done.push_back(std::move(*entry));
                reasons.push_back(reason);
                entry = follows.erase(entry);
            }
        }
        for (std::size_t index = 0; index < done.size(); ++index) {
            auto& route = done[index];
            const std::string_view reason = reasons[index];
            if (reason == "arrived") {
                // finish() gives the Wait order where the NPC stands now.
                finish(std::move(route.walk), "arrived", true);
                continue;
            }
            if (reason == "out_of_reach") {
                // Still too far after FOLLOW_LIMIT: it stops and waits where it got to instead of following on.
                if (auto* npc = RE::TESForm::LookupByID<RE::Actor>(route.walk.actorId)) {
                    const bool waiting = CompanionOrders::get().queuePlayerOrder(*npc, CompanionOrderCommand::Verb::WAIT, route.walk.session);
                    spdlog::info("come_closer_wait message_id={} npc={:08X} queued={} reason=follow_limit", route.walk.messageId, route.walk.actorId, waiting);
                }
            }
            finish(std::move(route.walk), reasons[index], false);
        }
    }

    void ComeCloser::onActorLost(RE::FormID argActorId) {
        // The offset clear is the caller's, and only when the token still owns it. This drops the walk
        // so a later helper result cannot report arrival after combat or death.
        std::optional<Walk> walk;
        {
            std::lock_guard lock(mutex);
            const auto found = walks.find(argActorId);
            if (found == walks.end()) {
                return;
            }
            walk = std::move(found->second);
            walks.erase(found);
        }
        if (!LoadEpoch::matches(walk->session)) {
            finish(std::move(*walk), "load", false);
            return;
        }
        finish(std::move(*walk), "interrupted", false);
    }

    void ComeCloser::clear() {
        // A load drops every walk locally and does not clear an offset on the actors of the new game.
        std::vector<Walk> dropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            capturedMoveOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            activeMoveConnection.reset();
            for (auto& entry : walks) {
                dropped.push_back(std::move(entry.second));
            }
            walks.clear();
            // The loaded game has its own orders. A Follow given before the load is not touched here.
            for (auto& route : follows) {
                dropped.push_back(std::move(route.walk));
            }
            follows.clear();
        }
        for (auto& walk : dropped) {
            finish(std::move(walk), "load", false);
        }
    }
}
