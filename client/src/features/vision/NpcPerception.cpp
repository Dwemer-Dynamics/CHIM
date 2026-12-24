// Point-of-view scans added to reply requests. See NpcPerception.h.
#include "features/vision/NpcPerception.h"

#include "core/Config.h"
#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/PerceptionScan.h"
#include "features/vision/PerceptionView.h"

#include <cmath>

namespace chim {
    NpcPerception& NpcPerception::get() {
        static NpcPerception instance;
        return instance;
    }

    std::optional<nlohmann::json> NpcPerception::forReply(RE::Actor* argNpc) {
        const auto& config = Config::get();
        if (!config.perceptionEnabled || !argNpc || !ActorCondition::onMainThread() || !ServerHandshake::get().npcPerceptionGeneration()) {
            return std::nullopt;
        }
        const auto* cell = argNpc->GetParentCell();
        const auto cellId = cell ? cell->GetFormID() : 0u;
        const auto position = argNpc->GetPosition();
        const auto now = std::chrono::steady_clock::now();
        {
            // The same NPC answering again a moment later from the same spot sees the same things.
            std::lock_guard lock(mutex);
            const auto found = recent.find(argNpc->GetFormID());
            if (found != recent.end() && found->second.cellId == cellId && now - found->second.at < REUSE_SECONDS
                && found->second.position.GetDistance(position) < REUSE_DISTANCE) {
                return found->second.scan;
            }
        }
        const float range = cell && cell->IsInteriorCell() ? config.perceptionInteriorRange : config.perceptionExteriorRange;
        const auto reading = PerceptionScan::read(argNpc, config.perceptionFovDegrees, range);
        if (!reading) {
            return std::nullopt;
        }
        spdlog::debug("npc_perception_scan rid={} tags={} visited={} sight_checks={} partial={}", ReferenceResolver::toRid(argNpc->GetFormID()),
            reading->tags.size(), reading->visited, reading->sightChecks, reading->partial);
        auto scan = reading->toJson();
        {
            std::lock_guard lock(mutex);
            // Only the NPCs who spoke in the last few seconds matter; old entries are dropped as the table grows.
            if (recent.size() > 64) {
                std::erase_if(recent, [now](const auto& argEntry) { return now - argEntry.second.at >= REUSE_SECONDS; });
            }
            recent[argNpc->GetFormID()] = {cellId, position, now, scan};
        }
        // A fresh scan may also bring a described picture of the NPC's view, when the server's policy allows one.
        PerceptionView::get().afterScan(argNpc, *reading);
        return scan;
    }
}
