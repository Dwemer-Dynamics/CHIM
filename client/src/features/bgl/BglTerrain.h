// Terrain tiles for the Background Life map, generated in game from the player's own terrain LOD
// textures (textures/terrain/<world>/<world>.<level>.<x>.<y>.dds and its _n normal map). CHIM ships
// none of them: each tile is read through the game's resource system, so loose files and archives of
// texture mods show through, then hill-shaded and saved as a JPEG under the CHIM views folder, where
// the page loads it. A tile's file name holds a signature of its source textures, so a texture change
// builds it again. Tiles are built lazily, when the page asks for them, or by the Build map tiles
// action of the Utilities window (BglMapTiles).
//
// Levels 4, 8, 16 and 32: a tile covers level x level cells (4096 game units each) and is named after
// its south-west cell. Tamriel's LOD covers cells -96 to 95 on both axes, and its tiles keep the cache
// folder and URLs they always had. Any other worldspace (the in-game map shows each map of the registry)
// is read only inside the area and levels of its LODSettings file (WorldLod), and cached in a folder of
// its own.
#pragma once

#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    // Static. request, cancel, build, cancelBuild, the setters and the deliveries run on the game thread;
    // hashing, the cache and the encoding run on one worker thread of its own.
    class BglTerrain {
    public:
        // Tamriel in Skyrim.esm.
        static constexpr RE::FormID TAMRIEL = 0x0000003C;
        // The cells the in-game map may ask for in Tamriel.
        static constexpr int MIN_CELL = -96;
        static constexpr int MAX_CELL = 96;
        // Most tiles one request may name.
        static constexpr std::size_t MAX_REQUEST = 64;
        // Texture bytes read from the game per game-thread task; a task always reads at least one tile. Kept at
        // 1 MB so panning the map costs about 1-2 ms of a frame rather than 2-4 ms.
        static constexpr std::size_t READ_BYTES_PER_TASK = 1024 * 1024;
        // Build tiles looked up per game-thread task, found or not, so a large area without textures is
        // not searched in a single frame.
        static constexpr std::size_t BUILD_READS_PER_TASK = 32;
        // Most tiles waiting for the worker; past it the oldest are dropped and the page is told to ask again.
        static constexpr std::size_t MAX_QUEUE = 256;
        // Each worldspace's cache keeps at most this many tiles and bytes; past either, the least recently
        // used go. About 17 KB a vanilla tile: every level 8 to 32 tile plus about 450 level 4 tiles fit.
        static constexpr std::size_t MAX_CACHE_FILES = 1200;
        static constexpr std::uintmax_t MAX_CACHE_BYTES = 32ull * 1024 * 1024;
        // While a build runs, the cache is trimmed after this many tiles instead of each time the worker is idle.
        static constexpr std::size_t BUILD_TRIM_TILES = 64;
        // Where Tamriel's tiles are saved, under the CHIM views folder, and the URL the page loads them by.
        // Another worldspace's tiles go to a folder named after its editor ID, in lower case, below it.
        static constexpr auto CACHE_URL = "cache/terrain/";

        struct Tile {
            RE::FormID  world = 0;
            int         level = 0;
            int         x = 0;
            int         y = 0;
            // The page's URL of the JPEG, or empty when the player's game has no such tile.
            std::string src;
            // Dropped from a full queue before it was built: the page should ask again when it needs it.
            bool        retry = false;
        };
        using Sink = std::function<void(const std::vector<Tile>&)>;

        // How a tile of any worldspace ended.
        enum class Outcome : std::uint8_t {
            // Built now or found in the cache: file holds its JPEG.
            Ready,
            // The player's game has no textures for it, or it could not be built.
            Missing,
            // Dropped from a full queue before it was built; it may be asked for again.
            Dropped
        };

        // A tile of any worldspace that finished, for the build and the map tile upload.
        struct Finished {
            RE::FormID            world = 0;
            std::string           editorId;
            int                   level = 0;
            int                   x = 0;
            int                   y = 0;
            Outcome               outcome = Outcome::Missing;
            // The signature of its source textures, also the last part of its file name (Ready only).
            std::uint64_t         signature = 0;
            std::filesystem::path file;
        };
        using FinishedHandler = std::function<void(const Finished&)>;

        // Receives every tile the page asked for that becomes known, of any worldspace: at once for one already
        // built or missing, later for one that is built now. The Background Life view passes them to the page.
        static void setSink(Sink argSink);
        // Receives every tile of every worldspace that finishes, and the build's tiles that were already known.
        static void setFinishedHandler(FinishedHandler argHandler);
        // Whether level and the south-west cells form a valid range of at most MAX_REQUEST Tamriel tiles.
        static bool validRange(int argLevel, int argX0, int argY0, int argX1, int argY1);
        // The same for any worldspace: Tamriel by the range above, another by its LOD settings (a level they
        // list, south-west cells on its grid inside its area). False for a worldspace without terrain LOD.
        static bool validRange(RE::FormID argWorld, int argLevel, int argX0, int argY0, int argX1, int argY1);
        // Asks for the tiles of argWorld of one level from (argX0, argY0) to (argX1, argY1), inclusive, for
        // the page. Invalid ranges are ignored.
        static void request(RE::FormID argWorld, int argLevel, int argX0, int argY0, int argX1, int argY1);
        // Stops the page's reads still waiting, for a page that closed. Tiles already handed to the
        // worker finish there and are kept in the cache; the build's reads go on.
        static void cancel();
        // Queues one tile of argWorld for the build, after the page's reads. False, with nothing queued,
        // when the worldspace has no terrain LOD or the tile is not one of its LOD tiles. The outcome
        // reaches the finished handler: at once for a tile already known, else once it is read and built.
        static bool build(RE::FormID argWorld, int argLevel, int argX, int argY);
        // Drops the build's tiles that wait to be read; the page's reads go on.
        static void cancelBuild();
        // Tells the worker whether a build runs, so it trims the cache every BUILD_TRIM_TILES tiles rather
        // than each time it is idle. Turning it off trims the cache once more.
        static void setBuilding(bool argBuilding);
    };
}
