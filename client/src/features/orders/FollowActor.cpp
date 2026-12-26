// Targeted follow. See FollowActor.h. The list is taken from the loaded high-process actors in the
// giver's attached interior cell or exterior worldspace, within RANGE. The player update is the only place that changes a quest alias.

#include "features/orders/FollowActor.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/orders/CompanionOrders.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"

#include <algorithm>
#include <cmath>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NAME_BYTES = 96;
        constexpr auto OFFER_LIFETIME = std::chrono::minutes(2);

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

        // A display name short enough for the request, or empty when the actor has none.
        std::string actorName(RE::Actor& argActor) {
            return Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NAME_BYTES);
        }

        // Uses the shared interior-cell or exterior-worldspace distance check for loaded actors.
        bool inReach(const RE::Actor& argGiver, const RE::Actor& argActor, float& argDistance, float argRange = FollowActor::RANGE) {
            const auto* giverCell = argGiver.GetParentCell();
            const auto* targetCell = argActor.GetParentCell();
            if (!giverCell || !targetCell || !giverCell->IsAttached() || !targetCell->IsAttached() ||
                !argActor.Is3DLoaded() || argActor.IsDisabled() || argActor.IsDeleted() ||
                (!argActor.IsPlayerRef() && !argActor.GetActorRuntimeData().currentProcess)) {
                return false;
            }
            const float gap = ActorApproach::distance(&argGiver, &argActor);
            if (!std::isfinite(gap) || gap < 0.0f || gap > argRange) {
                return false;
            }
            argDistance = gap;
            return true;
        }
    }

    FollowActor& FollowActor::get() {
        // One instance for the process. The offer is guarded by mutex; the scan runs on the game thread.
        static FollowActor instance;
        return instance;
    }

    std::vector<FollowActor::Target> FollowActor::scan(RE::Actor& argActor, bool argNpcTargets) {
        // The giver is argActor. Targets are other loaded actors in reach, plus the player when within
        // range in the same interior cell or exterior worldspace. The package is required only for other actors.
        auto* player = RE::PlayerCharacter::GetSingleton();
        std::vector<Target> targets;
        if (player && !player->IsDead()) {
            float gap = 0.0f;
            if (inReach(argActor, *player, gap)) {
                Target row;
                row.formId = player->GetFormID();
                row.handle = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(player));
                row.rid = ReferenceResolver::toRid(row.formId);
                row.name = actorName(*player);
                if (row.name.empty()) {
                    row.name = "Player";
                }
                row.player = true;
                row.distance = gap;
                if (!row.rid.empty()) {
                    targets.push_back(std::move(row));
                }
            }
        }
        std::vector<Target> npcs;
        if (argNpcTargets) {
            if (auto* processLists = RE::ProcessLists::GetSingleton()) {
                for (auto& actorHandle : processLists->highActorHandles) {
                    const auto actor = actorHandle.get();
                    if (!actor || actor->GetFormID() == argActor.GetFormID() || actor->IsPlayerRef() || actor->IsDead() ||
                        !actor->GetActorRuntimeData().currentProcess) {
                        continue;
                    }
                    float gap = 0.0f;
                    if (!inReach(argActor, *actor, gap)) {
                        continue;
                    }
                    Target row;
                    row.formId = actor->GetFormID();
                    row.handle = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(actor.get()));
                    row.rid = ReferenceResolver::toRid(row.formId);
                    row.name = actorName(*actor);
                    if (row.name.empty() || row.rid.empty()) {
                        continue;
                    }
                    row.distance = gap;
                    npcs.push_back(std::move(row));
                }
            }
        }
        std::sort(npcs.begin(), npcs.end(), [](const Target& argLeft, const Target& argRight) {
            if (argLeft.distance != argRight.distance) {
                return argLeft.distance < argRight.distance;
            }
            return argLeft.formId < argRight.formId;
        });
        if (npcs.size() > MAX_NPC_TARGETS) {
            npcs.resize(MAX_NPC_TARGETS);
        }
        targets.insert(targets.end(), std::make_move_iterator(npcs.begin()), std::make_move_iterator(npcs.end()));
        return targets;
    }

    bool FollowActor::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        bool argNpcTargets, nlohmann::json& argTargets) {
        // The direct line stores this scan. A scene roster uses sceneRows() and does not pass through here.
        const auto fence = CompanionOrders::get().cancellationFence();
        const auto expiresAt = std::chrono::steady_clock::now() + OFFER_LIFETIME;
        argTargets = nlohmann::json::array();
        if (argChainId.empty() || argConnection == 0) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(&argActor));
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != argActor.GetHandle().native_handle())) {
            return false;
        }
        auto targets = scan(argActor, argNpcTargets);
        nlohmann::json exposure = nlohmann::json::array();
        std::vector<Target> exposed;
        exposed.reserve(targets.size());
        for (auto& row : targets) {
            nlohmann::json entry = {{"rid", row.rid}, {"name", row.name}, {"player", row.player},
                {"distance", std::round(row.distance * 100.0f) / 100.0f}};
            try {
                (void)entry.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            exposure.push_back(std::move(entry));
            exposed.push_back(std::move(row));
        }
        if (exposed.empty()) {
            return false;
        }
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, rid, argActor.GetFormID(), handle, agent->characterId, argConnection, fence, expiresAt, std::move(exposed),
            std::nullopt};
        argTargets = std::move(exposure);
        spdlog::info("follow_actor_offered chain_id={} targets={}", argChainId, argTargets.size());
        return true;
    }

    void FollowActor::sceneRows(RE::Actor& argActor, bool argNpcTargets, std::vector<SceneRow>& argRows) {
        // Same actors offer() would list. The caller turns them into the scene roster and keeps the direct-line offer.
        argRows.clear();
        for (const auto& row : scan(argActor, argNpcTargets)) {
            if (row.rid.empty() || row.handle.native_handle() == 0) {
                continue;
            }
            SceneRow copy;
            copy.formId = row.formId;
            copy.nativeHandle = row.handle.native_handle();
            copy.rid = row.rid;
            copy.name = row.name;
            copy.player = row.player;
            copy.distance = row.distance;
            argRows.push_back(std::move(copy));
            // The scene request limit includes the player.
            if (argRows.size() == MAX_NPC_TARGETS) {
                break;
            }
        }
    }

    void FollowActor::hostileRows(RE::Actor& argActor, float argRange, std::size_t argLimit, std::vector<SceneRow>& argRows) {
        // Only actors past RANGE: sceneRows() already lists the nearer ones. Hostile means hostile to the NPC or
        // to the player, so a far neighbour or a guard is never listed.
        argRows.clear();
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* processLists = RE::ProcessLists::GetSingleton();
        if (argLimit == 0 || !processLists) {
            return;
        }
        for (auto& actorHandle : processLists->highActorHandles) {
            const auto actor = actorHandle.get();
            if (!actor || actor->GetFormID() == argActor.GetFormID() || actor->IsPlayerRef() || actor->IsDead() || actor->IsChild() ||
                !actor->GetActorRuntimeData().currentProcess) {
                continue;
            }
            if (!actor->IsHostileToActor(&argActor) && !(player && actor->IsHostileToActor(player))) {
                continue;
            }
            float gap = 0.0f;
            if (!inReach(argActor, *actor, gap, argRange) || gap <= RANGE) {
                continue;
            }
            SceneRow row;
            row.formId = actor->GetFormID();
            row.nativeHandle = RE::ObjectRefHandle(static_cast<RE::TESObjectREFR*>(actor.get())).native_handle();
            row.rid = ReferenceResolver::toRid(row.formId);
            row.name = actorName(*actor);
            row.distance = gap;
            if (row.name.empty() || row.rid.empty() || row.nativeHandle == 0) {
                continue;
            }
            argRows.push_back(std::move(row));
        }
        std::sort(argRows.begin(), argRows.end(), [](const SceneRow& argLeft, const SceneRow& argRight) {
            if (argLeft.distance != argRight.distance) {
                return argLeft.distance < argRight.distance;
            }
            return argLeft.formId < argRight.formId;
        });
        if (argRows.size() > argLimit) {
            argRows.resize(argLimit);
        }
    }

    void FollowActor::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A line that did not carry the flag drops the previous list, so a late action cannot use it.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void FollowActor::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it was not offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void FollowActor::clear() {
        // The exposed handles named the world that just ended.
        std::lock_guard lock(mutex);
        capturedOffer.reset();
        activeChain.clear();
        activeConnection.reset();
    }

    void FollowActor::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The result object is exactly target_rid. That rid has to be one target this line exposed.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto requestId = text(argPayload, "origin_request_id");
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto follow = result.find(RESULT_FIELD);
        const auto actorId = ReferenceResolver::parseRid(owner);
        const auto connection = ServerHandshake::get().followActorGeneration();
        const bool shaped = follow != result.end() && follow->is_object() && follow->size() == 1 && follow->contains("target_rid");
        const auto targetRid = shaped ? text(*follow, "target_rid") : std::string();
        const bool bound = !requestId.empty() && !chainId.empty() && actorId && characterId && *characterId > 0 && !targetRid.empty();
        if (!bound) {
            spdlog::info("follow_actor_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        CompanionOrderCommand command;
        bool replay = false;
        bool superseded = false;
        bool mismatch = false;
        {
            std::lock_guard lock(mutex);
            const Target* target = nullptr;
            if (capturedOffer) {
                const auto found = std::find_if(capturedOffer->targets.begin(), capturedOffer->targets.end(),
                    [&targetRid](const Target& argRow) { return argRow.rid == targetRid; });
                if (found != capturedOffer->targets.end()) {
                    target = &*found;
                }
            }
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                replay = true;
            } else if (!connection || activeChain != chainId || !activeConnection || *activeConnection != *connection || !capturedOffer ||
                capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession ||
                capturedOffer->fence != CompanionOrders::get().cancellationFence() ||
                std::chrono::steady_clock::now() >= capturedOffer->expiresAt) {
                superseded = true;
            } else if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->actorId != *actorId ||
                capturedOffer->characterId != *characterId || !target || target->formId == capturedOffer->actorId) {
                mismatch = true;
            } else {
                capturedOffer->acceptedMessageId = argMessageId;
                command.verb = CompanionOrderCommand::Verb::FOLLOW_ACTOR;
                command.session = capturedOffer->session;
                command.actor = capturedOffer->actor;
                command.formId = capturedOffer->actorId;
                command.chainId = chainId;
                command.requestId = requestId;
                command.receipt = std::move(argReceipt);
                command.target = target->handle;
                command.targetFormId = target->formId;
                command.playerTarget = target->player;
                command.connection = capturedOffer->connection;
                command.fence = capturedOffer->fence;
            }
        }
        if (replay) {
            spdlog::info("follow_actor_replay message_id={}", argMessageId);
            return;
        }
        if (superseded) {
            spdlog::info("follow_actor_rejected message_id={} reason=superseded", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            }
            return;
        }
        if (mismatch) {
            spdlog::info("follow_actor_rejected message_id={} reason=binding_mismatch", argMessageId);
            if (argReceipt) {
                ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            }
            return;
        }
        CompanionOrders::get().queue(std::move(command));
    }
}
