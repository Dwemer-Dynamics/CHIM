// The loaded cells around the player. See LoadedCells.h.

#include "skyrim/LoadedCells.h"

#include <algorithm>
#include <cmath>
#include <cstdint>

namespace chim {
    namespace {
        // Side of an exterior grid cell in game units.
        constexpr float EXTERIOR_CELL_SIZE = 4096.0f;
        // Largest radius the lookup honours; at most 5 x 5 exterior cells are looked up.
        constexpr float MAX_CELL_SEARCH_RADIUS = 8192.0f;
    }

    std::vector<RE::TESObjectCELL*> LoadedCells::aroundPlayer(RE::TES& argTes, RE::PlayerCharacter& argPlayer, float argRadius) {
        // TES::GetCell is the engine's own lookup of the loaded cell at a point.
        std::vector<RE::TESObjectCELL*> cells;
        auto* parent = argPlayer.GetParentCell();
        if (!parent) {
            return cells;
        }
        if (parent->IsInteriorCell()) {
            cells.push_back(parent);
            return cells;
        }
        // Every exterior grid cell the square overlaps is looked up once, at its centre, so the lookup
        // never lands on a cell boundary and no cell between the square's edges is skipped.
        const auto origin = argPlayer.GetPosition();
        const float radius = std::isfinite(argRadius) ? std::clamp(argRadius, 0.0f, MAX_CELL_SEARCH_RADIUS) : 0.0f;
        if (std::isfinite(origin.x) && std::isfinite(origin.y)) {
            const auto firstX = static_cast<std::int32_t>(std::floor((origin.x - radius) / EXTERIOR_CELL_SIZE));
            const auto lastX = static_cast<std::int32_t>(std::floor((origin.x + radius) / EXTERIOR_CELL_SIZE));
            const auto firstY = static_cast<std::int32_t>(std::floor((origin.y - radius) / EXTERIOR_CELL_SIZE));
            const auto lastY = static_cast<std::int32_t>(std::floor((origin.y + radius) / EXTERIOR_CELL_SIZE));
            for (auto cellX = firstX; cellX <= lastX; ++cellX) {
                for (auto cellY = firstY; cellY <= lastY; ++cellY) {
                    const RE::NiPoint3 centre{(static_cast<float>(cellX) + 0.5f) * EXTERIOR_CELL_SIZE, (static_cast<float>(cellY) + 0.5f) * EXTERIOR_CELL_SIZE, origin.z};
                    auto* cell = argTes.GetCell(centre);
                    if (cell && cell->IsAttached() && !cell->IsInteriorCell() && std::find(cells.begin(), cells.end(), cell) == cells.end()) {
                        cells.push_back(cell);
                    }
                }
            }
        }
        if (std::find(cells.begin(), cells.end(), parent) == cells.end()) {
            cells.push_back(parent);
        }
        return cells;
    }
}
