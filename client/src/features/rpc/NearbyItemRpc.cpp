// Converts bounded game-thread readings into the transient nearby-item observation.
#include "features/rpc/NearbyItemRpc.h"

#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/NearbyLooseItems.h"

namespace chim {
    RpcOutcome NearbyItemRpc::capture(RE::Actor* listener, RE::FormID expectedRef, RE::FormID expectedCell) {
        // Avoid even a bounded scan if the captured actor has already left the original cell.
        if (!ActorCondition::onMainThread() || !listener || !expectedCell) {
            return RpcOutcome::failure("observation_unavailable", "The original listener cannot be observed.");
        }
        const auto* cell = listener->GetParentCell();
        if (!cell || cell->GetFormID() != expectedCell) {
            return RpcOutcome::failure("observation_unavailable", "The original listener changed cells.");
        }
        const auto reading = NearbyLooseItems::read(listener, expectedRef);
        if (!reading || reading->cellId != expectedCell) {
            return RpcOutcome::failure("observation_unavailable", "Nearby objects could not be observed.");
        }
        spdlog::info("nearby_loose_items_scan source=rpc npc={:08X} cell={:08X} visited={} candidates={} sight_checks={} "
            "accepted={} dropped_included={} partial={} elapsed_us={}", expectedRef, reading->cellId, reading->visited,
            reading->candidates, reading->sightChecks, reading->items.size(), reading->droppedIncluded, reading->partial,
            reading->elapsedMicros);

        // A placed reference and its base are different identities. Send only entries whose
        // base has an owner in the current load order, without retaining any engine pointers.
        auto items = nlohmann::json::array();
        bool partial = reading->partial;
        for (const auto& item : reading->items) {
            const auto plugin = ReferenceResolver::owningPlugin(item.baseId);
            if (plugin.empty()) {
                partial = true;
                continue;
            }
            nlohmann::json row = {{"rid", ReferenceResolver::toRid(item.refId)}, {"base_rid", ReferenceResolver::toRid(item.baseId)},
                {"base_plugin", plugin}, {"name", item.name}, {"form_type", item.type}, {"distance", item.distance}};
            // Optional flags, sent only when true, so older servers see the same rows as before.
            if (item.stealing) {
                row["stealing"] = true;
            }
            if (item.lookingAt) {
                row["looking_at"] = true;
            }
            try {
                // Skip malformed engine text before the WebSocket serializer substitutes bytes.
                (void)row.dump();
                items.push_back(std::move(row));
            } catch (const nlohmann::json::type_error&) {
                partial = true;
            }
        }
        return RpcOutcome::success({{"owner_rid", ReferenceResolver::toRid(expectedRef)}, {"cell_rid", ReferenceResolver::toRid(expectedCell)},
            {"partial", partial}, {"items", std::move(items)}});
    }
}
