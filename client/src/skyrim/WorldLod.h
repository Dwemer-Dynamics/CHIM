// A worldspace's terrain LOD settings, read from the game's LODSettings\<EditorID>.lod (loose file or
// archive). The file says which cells the terrain LOD covers and which LOD levels exist, so the
// Background Life map and the location export know where a worldspace has terrain textures. A
// worldspace without a readable file has no terrain LOD.
//
// The file is 16 bytes, little-endian: int16 south-west cell X, int16 south-west cell Y, int32 cells
// per side (the stride), int32 lowest LOD level, int32 highest LOD level.
#pragma once

#include <cstdint>
#include <mutex>
#include <optional>
#include <unordered_map>

namespace chim {
    // Static reader with a cache per worldspace FormID. Reads go through the game's resource system, so
    // call it on the game thread; the cache itself is guarded by a lock.
    class WorldLod {
    public:
        struct Settings {
            // South-west cell of the area the terrain LOD covers.
            int x0 = 0;
            int y0 = 0;
            // Cells per side of that area.
            int stride = 0;
            // Lowest and highest LOD level, such as 4 and 32.
            int minLevel = 0;
            int maxLevel = 0;

            // True when the cell (argX, argY) lies inside the covered area.
            bool contains(int argX, int argY) const { return argX >= x0 && argY >= y0 && argX < x0 + stride && argY < y0 + stride; }
        };

        // Largest stride and level accepted; a larger value means the file is not a LOD settings file.
        static constexpr int MAX_STRIDE = 1024;
        static constexpr int MAX_LEVEL = 256;

        // The settings of argWorld, or nothing when the worldspace has no editor ID or no valid file.
        // Each worldspace is read once per process. Game thread.
        static std::optional<Settings> of(const RE::TESWorldSpace* argWorld);

    private:
        static inline std::mutex                                                 cacheMutex;
        static inline std::unordered_map<RE::FormID, std::optional<Settings>> cache;
    };
}
