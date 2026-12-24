// Go through. The offer lists load doors in the loaded cells near the NPC, whether or not it faces them: it knows the
// place it stands in. The walk is the Travel package of a Background Life slot whose target is the door on the other
// side, so the game's own pathing opens the entrance and the trip goes on when the NPC is no longer loaded. The slot
// is local: the server does not see it in bgl.drive.list. The outcome is one action receipt. Nothing is saved; after a
// load the server finds a slot it does not know and frees it.

#include "features/dialogue/GoThrough.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/bgl/BglDrive.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorApproach.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "skyrim/LoadDoors.h"
#include "skyrim/LoadedCells.h"
#include "skyrim/PlayerFollowers.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NAME_BYTES = 160;
        constexpr auto CHECK_INTERVAL = std::chrono::milliseconds(500);

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or 0 when it is missing or not an integer.
        std::int64_t integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return 0;
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_number_integer() ? found->get<std::int64_t>() : 0;
        }

        float hoursPassed() {
            const auto* calendar = RE::Calendar::GetSingleton();
            return calendar ? calendar->GetHoursPassed() : -1.0f;
        }

        // A game name within half of the row's byte limit, so a place and its door fit together. Empty for none.
        std::string clean(const char* argName) {
            return argName ? Text::limit(Text::from(argName), MAX_NAME_BYTES / 2 - 8) : std::string();
        }

        // Where an entrance leads: the interior's name, or outdoors the location, else the worldspace.
        std::string destinationOf(const RE::TESObjectREFR& argFarDoor, const RE::TESObjectCELL& argCell, bool argFromInside) {
            if (argCell.IsInteriorCell()) {
                return clean(argCell.GetFullName());
            }
            const auto* location = argFarDoor.GetCurrentLocation();
            auto name = location ? clean(location->GetFullName()) : std::string();
            if (name.empty()) {
                const auto* world = argFarDoor.GetWorldspace();
                name = world ? clean(world->GetFullName()) : std::string();
            }
            if (!argFromInside) {
                return name;
            }
            return name.empty() ? "Outside" : "Outside, " + name;
        }

        // Whether argActor may open a locked entrance because it, or a faction of its, owns the door.
        bool owns(RE::Actor& argActor, RE::TESObjectREFR& argDoor) {
            auto* owner = argDoor.GetOwner();
            const auto* faction = owner ? owner->As<RE::TESFaction>() : nullptr;
            return owner && (owner == argActor.GetActorBase() || (faction && argActor.IsInFaction(faction)));
        }

        // The receipt outcome of a reason.
        ActionReceipts::Outcome outcomeOf(std::string_view argReason) {
            if (argReason == "went_through") {
                return ActionReceipts::Outcome::APPLIED;
            }
            if (argReason == "actors_unavailable" || argReason == "entrance_unavailable" || argReason == "no_free_slot" ||
                argReason == "binding_mismatch") {
                return ActionReceipts::Outcome::REFUSED;
            }
            if (argReason == "superseded" || argReason == "replaced") {
                return ActionReceipts::Outcome::CANCELLED;
            }
            return ActionReceipts::Outcome::FAILED;
        }
    }

    GoThrough& GoThrough::get() {
        // One instance for the process. The offer and the walks are not saved.
        static GoThrough instance;
        return instance;
    }

    std::optional<std::int64_t> GoThrough::gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
        std::uint32_t& argHandle) {
        // A seated or sleeping NPC is fine: the package takes it out of the furniture.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argActor.IsPlayerRef() || argActor.IsDeleted() ||
            argActor.IsDisabled() || !argActor.Is3DLoaded() || !argActor.GetParentCell() || argActor.IsCommandedActor() ||
            !argActor.GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argActor.GetFormID()));
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle) || (argCharacterId != 0 && agent->characterId != argCharacterId)) {
            return std::nullopt;
        }
        if (argActor.AsActorState()->GetLifeState() != RE::ACTOR_LIFE_STATE::kAlive || argActor.IsInCombat()) {
            return std::nullopt;
        }
        argHandle = handle;
        return agent->characterId;
    }

    bool GoThrough::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
        nlohmann::json& argTargets) {
        argTargets = nlohmann::json();
        std::uint32_t handle = 0;
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* tes = RE::TES::GetSingleton();
        const auto characterId = argChainId.empty() || argConnection == 0 ? std::nullopt : gate(argActor, argSession, 0, handle);
        if (!characterId || !player || !tes || !player->Is3DLoaded() || !BglDrive::get().readyForDialogue()) {
            return false;
        }
        const float gap = ActorApproach::distance(&argActor, player);
        if (gap < 0.0f || gap > CANDIDATE_RANGE) {
            return false;
        }
        // A cheap visit first, holding only strong references; names and links are read after it releases its locks.
        // Exterior load doors are persistent, so the worldspace's persistent cell is visited too.
        const auto origin = argActor.GetPosition();
        const bool inside = argActor.GetParentCell()->IsInteriorCell();
        std::vector<RE::NiPointer<RE::TESObjectREFR>> doors;
        const auto collect = [&doors](RE::TESObjectREFR* argReference) {
            if (argReference && !argReference->IsDeleted() && !argReference->IsDisabled() &&
                argReference->extraList.HasType<RE::ExtraTeleport>() &&
                std::none_of(doors.begin(), doors.end(), [argReference](const auto& argKnown) { return argKnown.get() == argReference; })) {
                doors.emplace_back(argReference);
            }
            return RE::BSContainer::ForEachResult::kContinue;
        };
        for (auto* cell : LoadedCells::aroundPlayer(*tes, *player, ENTRANCE_RANGE + CANDIDATE_RANGE)) {
            cell->ForEachReferenceInRange(origin, ENTRANCE_RANGE, collect);
        }
        const auto* world = inside ? nullptr : argActor.GetWorldspace();
        if (world && world->persistentCell) {
            world->persistentCell->ForEachReferenceInRange(origin, ENTRANCE_RANGE, collect);
        }
        struct Found {
            Entrance entrance;
            float distance = 0.0f;
        };
        std::vector<Found> found;
        std::size_t locked = 0;
        for (const auto& door : doors) {
            const auto farDoor = LoadDoors::linkedDoor(*door);
            const auto* cell = farDoor ? LoadDoors::cellOf(*farDoor) : nullptr;
            const float distance = origin.GetDistance(door->GetPosition());
            if (!cell || !std::isfinite(distance) || distance > ENTRANCE_RANGE) {
                continue;
            }
            if (door->IsLocked() && !owns(argActor, *door)) {
                ++locked;
                continue;
            }
            auto name = destinationOf(*farDoor, *cell, inside);
            const auto kind = clean(door->GetDisplayFullName());
            if (name.empty()) {
                name = kind;
            } else if (!kind.empty() && kind != name) {
                name += " (" + kind + ")";
            }
            if (name.empty()) {
                continue;
            }
            found.push_back({Entrance{door->GetFormID(), farDoor->GetFormID(), ReferenceResolver::toRid(door->GetFormID()), std::move(name)}, distance});
        }
        std::sort(found.begin(), found.end(), [](const Found& argLeft, const Found& argRight) {
            return argLeft.distance != argRight.distance ? argLeft.distance < argRight.distance
                                                         : argLeft.entrance.doorId < argRight.entrance.doorId;
        });
        auto targets = nlohmann::json::array();
        std::vector<Entrance> entrances;
        for (auto& entry : found) {
            if (entrances.size() == MAX_TARGETS) {
                break;
            }
            nlohmann::json row = {{"rid", entry.entrance.rid}, {"name", entry.entrance.name},
                {"distance", std::round(entry.distance * 10.0f) / 10.0f}};
            try {
                // Skip malformed engine text before the request serializer substitutes bytes.
                (void)row.dump();
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            targets.push_back(std::move(row));
            entrances.push_back(std::move(entry.entrance));
        }
        spdlog::info("go_through_scan chain_id={} npc={:08X} doors={} listed={} locked={} inside={}", argChainId, argActor.GetFormID(),
            doors.size(), entrances.size(), locked, inside);
        if (entrances.empty()) {
            return false;
        }
        {
            std::lock_guard lock(mutex);
            capturedOffer = Offer{argSession, argChainId, ReferenceResolver::toRid(argActor.GetFormID()), argActor.GetFormID(), handle,
                *characterId, argConnection, std::move(entrances), std::nullopt};
        }
        argTargets = std::move(targets);
        return true;
    }

    void GoThrough::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        if (capturedOffer && (!argConnection || capturedOffer->chainId != argChainId || capturedOffer->connection != *argConnection)) {
            capturedOffer.reset();
        }
    }

    void GoThrough::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so an action for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void GoThrough::finish(Run& argRun, const char* argReason) {
        // One log line and at most one receipt per action.
        spdlog::info("go_through_result message_id={} npc={:08X} door={:08X} reason={}", argRun.messageId, argRun.actorId,
            argRun.entrance.doorId, argReason);
        if (argRun.receipt) {
            ActionReceipts::get().report(*argRun.receipt, outcomeOf(argReason), argReason);
            argRun.receipt.reset();
        }
    }

    void GoThrough::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // The nested object is exactly entrance_rid, and it must be one of the references this line offered.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        const auto chosen = result.find(RESULT_FIELD);
        const bool shaped = chosen != result.end() && chosen->is_object() && chosen->size() == 1 && chosen->contains("entrance_rid");
        const auto rid = shaped ? text(*chosen, "entrance_rid") : std::string();
        const auto connection = ServerHandshake::get().goThroughGeneration();
        Run run;
        run.messageId = argMessageId;
        run.session = argSession;
        run.receipt = std::move(argReceipt);
        const char* refused = nullptr;
        {
            std::lock_guard lock(mutex);
            if (capturedOffer && capturedOffer->acceptedMessageId && *capturedOffer->acceptedMessageId == argMessageId) {
                spdlog::info("go_through_replay message_id={}", argMessageId);
                return;
            }
            if (text(argPayload, "origin_request_id").empty() || chainId.empty() || owner.empty() || characterId <= 0 || rid.empty()) {
                refused = "binding_mismatch";
            } else if (!connection || activeChain != chainId || activeConnection != connection || !capturedOffer ||
                       capturedOffer->chainId != chainId || capturedOffer->connection != *connection || capturedOffer->session != argSession) {
                refused = "superseded";
            } else {
                const auto offered = std::ranges::find(capturedOffer->entrances, rid, &Entrance::rid);
                if (capturedOffer->acceptedMessageId || capturedOffer->ownerRid != owner || capturedOffer->characterId != characterId ||
                    offered == capturedOffer->entrances.end()) {
                    refused = "binding_mismatch";
                } else {
                    capturedOffer->acceptedMessageId = argMessageId;
                    run.actorId = capturedOffer->actorId;
                    run.nativeHandle = capturedOffer->nativeHandle;
                    run.characterId = capturedOffer->characterId;
                    run.entrance = *offered;
                }
            }
        }
        if (refused) {
            finish(run, refused);
            return;
        }
        // The API worker must not touch the actor.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            finish(run, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, ready = std::move(run)]() mutable { start(std::move(ready)); });
    }

    void GoThrough::start(Run argRun) {
        // A load since the reply drops the action without a report.
        if (!LoadEpoch::matches(argRun.session)) {
            if (argRun.receipt) {
                ActionReceipts::get().discard(*argRun.receipt);
            }
            return;
        }
        auto* npc = RE::TESForm::LookupByID<RE::Actor>(argRun.actorId);
        std::uint32_t handle = 0;
        if (!npc || !gate(*npc, argRun.session, argRun.characterId, handle) || handle != argRun.nativeHandle) {
            finish(argRun, "actors_unavailable");
            return;
        }
        auto* door = RE::TESForm::LookupByID<RE::TESObjectREFR>(argRun.entrance.doorId);
        RE::NiPointer<RE::TESObjectREFR> farDoor;
        if (door && !door->IsDeleted() && !door->IsDisabled()) {
            farDoor = LoadDoors::linkedDoor(*door);
        }
        if (!farDoor || farDoor->GetFormID() != argRun.entrance.farDoorId || (door->IsLocked() && !owns(*npc, *door))) {
            finish(argRun, "entrance_unavailable");
            return;
        }
        std::optional<Run> replaced;
        {
            std::lock_guard lock(mutex);
            const auto same = std::ranges::find(runs, argRun.actorId, &Run::actorId);
            if (same != runs.end()) {
                replaced = std::move(*same);
                runs.erase(same);
            }
        }
        if (replaced && !replaced->crossed) {
            finish(*replaced, "replaced");
        }
        if (const char* failure = BglDrive::get().startLocal(*npc, *farDoor)) {
            finish(argRun, failure);
            return;
        }
        spdlog::info("go_through_started message_id={} npc={:08X} door={:08X} far_door={:08X}", argRun.messageId, argRun.actorId,
            argRun.entrance.doorId, argRun.entrance.farDoorId);
        argRun.deadline = std::chrono::steady_clock::now() + WALK_LIMIT;
        std::lock_guard lock(mutex);
        runs.push_back(std::move(argRun));
    }

    bool GoThrough::isThrough(RE::Actor& argActor, const Entrance& argEntrance) {
        // Interiors are compared by cell, the outdoors by worldspace. The distance covers a door whose two sides are
        // in the same cell or worldspace.
        const auto* farDoor = RE::TESForm::LookupByID<RE::TESObjectREFR>(argEntrance.farDoorId);
        const auto* target = farDoor ? LoadDoors::cellOf(*farDoor) : nullptr;
        const auto* here = LoadDoors::cellOf(argActor);
        if (!target || !here || here->IsInteriorCell() != target->IsInteriorCell()) {
            return false;
        }
        const bool samePlace = target->IsInteriorCell() ? here == target : argActor.GetWorldspace() == farDoor->GetWorldspace();
        return samePlace && argActor.GetPosition().GetDistance(farDoor->GetPosition()) <= THROUGH_DISTANCE;
    }

    void GoThrough::onPlayerUpdate() {
        // The walk itself is the game's; this only notices when it is over.
        const auto now = std::chrono::steady_clock::now();
        std::vector<Run> current;
        {
            std::lock_guard lock(mutex);
            if (runs.empty() || now < nextCheck) {
                return;
            }
            nextCheck = now + CHECK_INTERVAL;
            current.swap(runs);
        }
        auto& drive = BglDrive::get();
        std::erase_if(current, [&](Run& argRun) {
            if (!LoadEpoch::matches(argRun.session)) {
                if (argRun.receipt) {
                    ActionReceipts::get().discard(*argRun.receipt);
                }
                return true;
            }
            auto* npc = RE::TESForm::LookupByID<RE::Actor>(argRun.actorId);
            if (!npc || npc->IsDead() || npc->IsDeleted() || npc->IsDisabled()) {
                if (npc) {
                    drive.releaseLocal(*npc, "go_through_actor_lost");
                }
                if (!argRun.crossed) {
                    finish(argRun, "interrupted");
                }
                return true;
            }
            if (!drive.keepLocal(*npc)) {
                // Another order, a travel or the reset key took the slot: the NPC belongs to that now.
                if (!argRun.crossed) {
                    finish(argRun, "replaced");
                }
                return true;
            }
            if (argRun.crossed) {
                if (argRun.holdUntil < 0.0f || hoursPassed() < argRun.holdUntil) {
                    return false;
                }
                drive.releaseLocal(*npc, "go_through_hold_over");
                return true;
            }
            if (isThrough(*npc, argRun.entrance)) {
                drive.settleLocal(*npc);
                argRun.crossed = true;
                argRun.holdUntil = PlayerFollowers::standingOf(*npc) == PlayerFollowers::Standing::ACTIVE ? -1.0f : hoursPassed() + HOLD_HOURS;
                finish(argRun, "went_through");
                return false;
            }
            if (now >= argRun.deadline) {
                drive.releaseLocal(*npc, "go_through_out_of_reach");
                finish(argRun, "out_of_reach");
                return true;
            }
            return false;
        });
        std::lock_guard lock(mutex);
        for (auto& run : current) {
            runs.push_back(std::move(run));
        }
    }

    void GoThrough::onActorLost(RE::FormID argActorId) {
        std::optional<Run> ended;
        {
            std::lock_guard lock(mutex);
            const auto found = std::ranges::find(runs, argActorId, &Run::actorId);
            if (found == runs.end() || found->crossed) {
                return;
            }
            ended = std::move(*found);
            runs.erase(found);
        }
        if (auto* npc = RE::TESForm::LookupByID<RE::Actor>(argActorId)) {
            BglDrive::get().releaseLocal(*npc, "go_through_interrupted");
        }
        finish(*ended, "interrupted");
    }

    void GoThrough::clear() {
        // The loaded game has its own slots; BglDrive forgets the local marks itself.
        std::vector<Run> dropped;
        {
            std::lock_guard lock(mutex);
            capturedOffer.reset();
            activeChain.clear();
            activeConnection.reset();
            dropped.swap(runs);
        }
        for (const auto& run : dropped) {
            if (run.receipt) {
                ActionReceipts::get().discard(*run.receipt);
            }
        }
    }
}
