// NpcControl implementation. A release is recorded at once, so the three systems refuse the NPC from the moment the
// call returns; what they already hold is ended in one game task. A release belongs to its load epoch.

#include "features/npcs/NpcControl.h"

#include "core/LoadEpoch.h"
#include "features/bgl/BglDrive.h"
#include "features/orders/CompanionOrders.h"
#include "features/schedule/ScheduleTask.h"
#include "skyrim/GameTask.h"

#include <algorithm>

namespace chim {
    NpcControl& NpcControl::get() {
        static NpcControl instance;
        return instance;
    }

    bool NpcControl::release(RE::Actor* argActor, const std::string& argScopeId) {
        // One scope holds one NPC and one NPC belongs to one scope, so two plugins never fight over it.
        const auto refuse = [&](const char* argReason) {
            spdlog::warn("npc_release_refused actor={:08X} scope_id={} reason={}", argActor ? argActor->GetFormID() : 0,
                argScopeId.substr(0, MAX_SCOPE_ID_BYTES), argReason);
            return false;
        };
        if (!argActor || argActor->IsPlayerRef()) {
            return refuse("actor");
        }
        if (argScopeId.empty() || argScopeId.size() > MAX_SCOPE_ID_BYTES) {
            return refuse("scope_id");
        }
        const auto epoch = LoadEpoch::ready();
        if (!LoadEpoch::isReady(epoch)) {
            return refuse("load_not_ready");
        }
        const auto actorId = argActor->GetFormID();
        {
            std::lock_guard lock(mutex);
            std::erase_if(released, [](const Release& argRelease) { return !LoadEpoch::isReady(argRelease.epoch); });
            for (const auto& entry : released) {
                if (entry.actorId == actorId && entry.scopeId == argScopeId) {
                    return true;
                }
                if (entry.actorId == actorId) {
                    return refuse("actor_held");
                }
                if (entry.scopeId == argScopeId) {
                    return refuse("scope_held");
                }
            }
            if (released.size() >= MAX_RELEASED) {
                return refuse("full");
            }
            released.push_back({actorId, argScopeId, epoch});
        }
        spdlog::info("npc_released actor={:08X} scope_id={}", actorId, argScopeId);
        GameTask::add(SKSE::GetTaskInterface(), [actorId, epoch]() { letGo(actorId, epoch); });
        return true;
    }

    bool NpcControl::resume(const std::string& argScopeId) {
        // Nothing is re-applied: each system takes the NPC again through its own normal path (the server's next
        // drive or task, the player's next order).
        std::uint32_t actorId = 0;
        {
            std::lock_guard lock(mutex);
            const auto found = std::find_if(released.begin(), released.end(), [&](const Release& argRelease) {
                return argRelease.scopeId == argScopeId && LoadEpoch::isReady(argRelease.epoch);
            });
            if (found == released.end()) {
                return false;
            }
            actorId = found->actorId;
            released.erase(found);
        }
        spdlog::info("npc_resumed actor={:08X} scope_id={}", actorId, argScopeId);
        return true;
    }

    bool NpcControl::isReleased(std::uint32_t argActorId) {
        std::lock_guard lock(mutex);
        return std::any_of(released.begin(), released.end(), [argActorId](const Release& argRelease) {
            return argRelease.actorId == argActorId && LoadEpoch::isReady(argRelease.epoch);
        });
    }

    void NpcControl::letGo(std::uint32_t argActorId, std::uint64_t argEpoch) {
        // Companion orders first, then the Background Life slot, then the schedule task. The order ends on the next
        // player update without a notice; the other two end now.
        if (!LoadEpoch::isReady(argEpoch)) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        if (!actor) {
            spdlog::info("npc_release_skipped actor={:08X} reason=actor_gone", argActorId);
            return;
        }
        const bool order = CompanionOrders::get().requestRelease(*actor);
        const bool bgl = BglDrive::get().releaseFor(*actor, "plugin_release");
        const bool schedule = ScheduleTask::get().releaseFor(*actor, "plugin_release");
        spdlog::info("npc_release_applied actor={:08X} orders={} bgl={} schedule={}", argActorId, order, bgl, schedule);
    }
}
