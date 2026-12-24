// Visit, Teleport and Return for the Settings NPC editor. See NpcTravel.h. Moves use the engine's
// own MoveTo, which also loads an interior or exterior cell that is not loaded yet.

#include "features/npcs/NpcTravel.h"

#include <vector>

namespace chim {
    namespace {
        // The engine function behind TESObjectREFR::MoveTo, which CommonLibSSE keeps private. It
        // moves a reference to a position in a given cell and worldspace, with no target reference.
        void moveToPlace(RE::TESObjectREFR& argReference, RE::TESObjectCELL* argCell, RE::TESWorldSpace* argWorldspace,
            const RE::NiPoint3& argPosition, const RE::NiPoint3& argAngle) {
            using MoveTo = void(RE::TESObjectREFR*, const RE::ObjectRefHandle&, RE::TESObjectCELL*, RE::TESWorldSpace*,
                const RE::NiPoint3&, const RE::NiPoint3&);
            static REL::Relocation<MoveTo> moveTo{RELOCATION_ID(56227, 56626)};
            moveTo(&argReference, RE::ObjectRefHandle(), argCell, argWorldspace, argPosition, argAngle);
        }
    }

    bool NpcTravel::isPlaced(const RE::TESObjectREFR& argReference) {
        // A reference outside every cell, disabled or deleted has no place to move to or from.
        return argReference.GetParentCell() && !argReference.IsDisabled() && !argReference.IsDeleted();
    }

    bool NpcTravel::canVisit(const RE::Actor& argNpc) {
        // The same checks visit() makes, without moving anything.
        const auto* player = RE::PlayerCharacter::GetSingleton();
        return player && isPlaced(argNpc) && player->GetParentCell();
    }

    NpcTravel::Outcome NpcTravel::visit(RE::Actor& argNpc) {
        // The player arrives where the NPC stands, facing the way it faces, as the console's MoveTo does.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !isPlaced(argNpc) || !player->GetParentCell()) {
            return Outcome::BLOCKED;
        }
        player->MoveTo(&argNpc);
        spdlog::info("npc_travel_visit npc={:08X}", argNpc.GetFormID());
        return Outcome::DONE;
    }

    NpcTravel::Outcome NpcTravel::teleport(RE::Actor& argNpc) {
        // The first Teleport keeps the NPC's own place; a second one before a Return keeps that first
        // place, so Return always brings the NPC home rather than to an earlier Teleport.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !isPlaced(argNpc) || !player->GetParentCell() || argNpc.IsPlayerRef()) {
            return Outcome::BLOCKED;
        }
        const auto id = argNpc.GetFormID();
        if (!spots.contains(id)) {
            if (spots.size() >= MAX_SPOTS) {
                return Outcome::FULL;
            }
            const auto* worldspace = argNpc.GetWorldspace();
            const auto position = argNpc.GetPosition();
            const auto angle = argNpc.GetAngle();
            spots[id] = {argNpc.GetParentCell()->GetFormID(), worldspace ? worldspace->GetFormID() : 0,
                {position.x, position.y, position.z}, {angle.x, angle.y, angle.z}};
        }
        argNpc.MoveTo(player);
        spdlog::info("npc_travel_teleport npc={:08X}", id);
        return Outcome::DONE;
    }

    NpcTravel::Outcome NpcTravel::returnBack(RE::Actor& argNpc) {
        // The kept cell and worldspace must still exist; otherwise the place is forgotten and nothing moves.
        const auto found = spots.find(argNpc.GetFormID());
        if (found == spots.end()) {
            return Outcome::NO_RETURN;
        }
        if (!isPlaced(argNpc)) {
            return Outcome::BLOCKED;
        }
        const auto spot = found->second;
        auto* cell = RE::TESForm::LookupByID<RE::TESObjectCELL>(spot.cellId);
        auto* worldspace = spot.worldspaceId != 0 ? RE::TESForm::LookupByID<RE::TESWorldSpace>(spot.worldspaceId) : nullptr;
        spots.erase(found);
        if (!cell || (spot.worldspaceId != 0 && !worldspace)) {
            spdlog::warn("npc_travel_return_lost npc={:08X} cell={:08X}", argNpc.GetFormID(), spot.cellId);
            return Outcome::NO_RETURN;
        }
        moveToPlace(argNpc, cell, worldspace, {spot.position[0], spot.position[1], spot.position[2]},
            {spot.angle[0], spot.angle[1], spot.angle[2]});
        spdlog::info("npc_travel_return npc={:08X} cell={:08X}", argNpc.GetFormID(), spot.cellId);
        return Outcome::DONE;
    }

    bool NpcTravel::hasReturn(RE::FormID argNpcId) {
        // A plain lookup; the place is checked again when Return is pressed.
        return spots.contains(argNpcId);
    }

    void NpcTravel::write(SKSE::SerializationInterface& argInterface) {
        // Nothing is written while no place is kept; an older plugin skips the record type.
        if (spots.empty()) {
            return;
        }
        std::vector<SavedSpot> saved;
        saved.reserve(spots.size());
        for (const auto& [npcId, spot] : spots) {
            saved.push_back({npcId, spot});
        }
        const auto count = static_cast<std::uint32_t>(saved.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&count, sizeof(count)) ||
            !argInterface.WriteRecordData(saved.data(), static_cast<std::uint32_t>(saved.size() * sizeof(SavedSpot)))) {
            spdlog::error("npc_travel_write_failed count={}", count);
        }
    }

    void NpcTravel::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // FormIDs are resolved against the loaded save's plugin order. An NPC, cell or worldspace
        // whose plugin is gone is skipped, so Return of that NPC simply has nothing to do.
        spots.clear();
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            count > MAX_SPOTS || argLength != sizeof(count) + count * sizeof(SavedSpot)) {
            spdlog::warn("npc_travel_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        for (std::uint32_t index = 0; index < count; ++index) {
            SavedSpot entry;
            if (argInterface.ReadRecordData(&entry, sizeof(entry)) != sizeof(entry)) {
                spdlog::error("npc_travel_read_failed index={}", index);
                spots.clear();
                return;
            }
            RE::FormID npcId = 0;
            RE::FormID cellId = 0;
            RE::FormID worldspaceId = 0;
            if (!argInterface.ResolveFormID(entry.npcId, npcId) || !argInterface.ResolveFormID(entry.spot.cellId, cellId) ||
                (entry.spot.worldspaceId != 0 && !argInterface.ResolveFormID(entry.spot.worldspaceId, worldspaceId))) {
                continue;
            }
            auto spot = entry.spot;
            spot.cellId = cellId;
            spot.worldspaceId = worldspaceId;
            spots[npcId] = spot;
        }
        spdlog::info("npc_travel_loaded count={}", spots.size());
    }

    void NpcTravel::reset() {
        // The places belong to the game being left.
        spots.clear();
    }
}
