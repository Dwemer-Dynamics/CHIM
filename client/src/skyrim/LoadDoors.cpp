// Load doors. See LoadDoors.h.

#include "skyrim/LoadDoors.h"

#include <algorithm>
#include <cstddef>
#include <vector>

namespace chim {
    namespace {
        // The most interiors searched for a way out; a deeper dungeon falls back to its location's marker.
        constexpr std::size_t MAX_INTERIORS = 24;
    }

    RE::NiPointer<RE::TESObjectREFR> LoadDoors::linkedDoor(const RE::TESObjectREFR& argDoor) {
        const auto* teleport = argDoor.extraList.GetByType<RE::ExtraTeleport>();
        return teleport && teleport->teleportData ? teleport->teleportData->linkedDoor.get() : RE::NiPointer<RE::TESObjectREFR>();
    }

    RE::TESObjectCELL* LoadDoors::cellOf(const RE::TESObjectREFR& argReference) {
        auto* cell = argReference.GetParentCell();
        return cell ? cell : argReference.GetSaveParentCell();
    }

    std::optional<LoadDoors::Outside> LoadDoors::outsideOf(RE::Actor& argActor) {
        auto* start = argActor.GetParentCell();
        if (!start) {
            return std::nullopt;
        }
        if (!start->IsInteriorCell()) {
            auto* world = argActor.GetWorldspace();
            return world ? std::optional(Outside{world, argActor.GetPosition()}) : std::nullopt;
        }
        // Breadth first over the interiors the doors connect, so the way out through the fewest doors wins.
        std::vector<RE::TESObjectCELL*> interiors{start};
        for (std::size_t index = 0; index < interiors.size(); ++index) {
            std::vector<RE::NiPointer<RE::TESObjectREFR>> farDoors;
            interiors[index]->ForEachReference([&farDoors](RE::TESObjectREFR* argReference) {
                if (argReference && !argReference->IsDeleted() && !argReference->IsDisabled()) {
                    if (auto linked = linkedDoor(*argReference)) {
                        farDoors.push_back(std::move(linked));
                    }
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            for (const auto& farDoor : farDoors) {
                auto* cell = cellOf(*farDoor);
                if (!cell) {
                    continue;
                }
                if (!cell->IsInteriorCell()) {
                    if (auto* world = farDoor->GetWorldspace()) {
                        return Outside{world, farDoor->GetPosition()};
                    }
                } else if (interiors.size() < MAX_INTERIORS && std::find(interiors.begin(), interiors.end(), cell) == interiors.end()) {
                    interiors.push_back(cell);
                }
            }
        }
        for (const auto* location = argActor.GetCurrentLocation(); location; location = location->parentLoc) {
            const auto marker = location->worldLocMarker.get();
            auto* world = marker && !marker->IsDeleted() ? marker->GetWorldspace() : nullptr;
            if (world) {
                return Outside{world, marker->GetPosition()};
            }
        }
        return std::nullopt;
    }
}
