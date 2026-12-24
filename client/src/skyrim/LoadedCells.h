// The loaded cells around the player, for searches that walk nearby references.

#pragma once

#include <vector>

namespace chim {
    class LoadedCells {
    public:
        // The player's interior cell, or the attached exterior cells that the square of side 2 * argRadius
        // around the player touches; empty when the player has no cell. Use this with the cell's own
        // ForEachReferenceInRange instead of TES::ForEachReferenceInRange, which also reads TES::worldSpace:
        // in an interior on 1.6.1170 that holds a bad pointer and the game crashes in GetSkyCell.
        // Game thread only.
        static std::vector<RE::TESObjectCELL*> aroundPlayer(RE::TES& argTes, RE::PlayerCharacter& argPlayer, float argRadius);
    };
}
