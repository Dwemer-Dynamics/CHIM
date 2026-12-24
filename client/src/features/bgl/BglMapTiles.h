// Background Life map tiles for the server. Every terrain tile BglTerrain finishes, for any worldspace
// and whether built now or found in its cache, is sent once per process to the server
// (POST /api/v1/bgl/map-tiles), so the server's map can show the player's own terrain. The Utilities
// window's Build map tiles button builds every tile of levels 32, 16 and 8 inside the terrain LOD area
// of the player's current worldspace, plus level 4 around its map markers, through BglTerrain's own
// throttled queue; each finished tile is then sent the same way.
#pragma once

#include "features/bgl/BglTerrain.h"

#include <cstddef>
#include <cstdint>
#include <deque>
#include <filesystem>
#include <functional>
#include <string>
#include <unordered_set>

namespace chim {
    // Single shared service. Every public method runs on the game thread; uploads run on the ApiClient
    // worker and hand their answers back to the game thread, so its state is only touched there.
    class BglMapTiles {
    public:
        static constexpr auto UPLOAD_PATH = "/api/v1/bgl/map-tiles";
        // Tiles per upload request; one request is on its way at a time.
        static constexpr std::size_t UPLOAD_BATCH = 8;
        // Largest JPEG sent; a larger cache file is skipped as damaged.
        static constexpr std::uintmax_t MAX_TILE_BYTES = 1024 * 1024;
        // Tiles waiting to be sent; past it new tiles are not sent in this process.
        static constexpr std::size_t MAX_UPLOAD_QUEUE = 4096;
        // Build tiles handed to BglTerrain at once; the next goes when one finishes.
        static constexpr std::size_t BUILD_IN_FLIGHT = 8;
        // Level 4 tiles are built within this many cells of each map marker of the worldspace.
        static constexpr int MARKER_RADIUS_CELLS = 12;
        // Game units along one side of an exterior cell.
        static constexpr float CELL_UNITS = 4096.0f;

        // What the Utilities window shows. Counts cover the current or last build.
        struct Progress {
            bool        running = false;
            // Tiles the build asked for, and how many of them finished.
            std::size_t total = 0;
            std::size_t done = 0;
            // Finished tiles with terrain, and those the player's game has no textures for.
            std::size_t ready = 0;
            std::size_t missing = 0;
            // Tiles the server stored or already had, and tiles it refused, since the build started.
            std::size_t uploaded = 0;
            std::size_t refused = 0;
            std::string message;
        };

        // Called on the game thread each time the progress changes.
        using ProgressHandler = std::function<void(const Progress&)>;

        // Returns the shared service.
        static BglMapTiles& get();

        // Listens to BglTerrain's finished tiles. Called once at kDataLoaded.
        void init();

        // Sets who hears about progress (the Utilities window). Call once, before start().
        void setProgressHandler(ProgressHandler argHandler);

        // The Build map tiles button: builds the tiles of the player's current worldspace unless a build runs.
        void start();

        // The Stop button: tiles not yet read are dropped; tiles already built are still sent.
        void stop();

        // Game thread, kPreLoadGame and kNewGame: stops a build without a notification and drops the
        // tiles waiting to be sent. Tiles already sent are remembered for the process.
        void onGameEnding();

        // Returns the latest progress, such as for a window that just opened.
        const Progress& getProgress() const { return progress; }

    private:
        BglMapTiles() = default;

        struct BuildTile {
            int level = 0;
            int x = 0;
            int y = 0;
        };

        struct Upload {
            RE::FormID            world = 0;
            std::string           editorId;
            int                   level = 0;
            int                   x = 0;
            int                   y = 0;
            std::uint64_t         signature = 0;
            std::filesystem::path file;
        };

        // A tile finished in BglTerrain: queued for the upload when ready, and counted when the build waits for it.
        void onFinished(const BglTerrain::Finished& argFinished);

        // Lists the build's tiles of argWorld: levels 32, 16 and 8 over its LOD area, then level 4
        // around its map markers. Returns how many were listed.
        std::size_t listTiles(RE::TESWorldSpace* argWorld);

        // Hands the next tiles to BglTerrain until BUILD_IN_FLIGHT wait, and ends the build when none is left.
        void feed();

        // Marks the build finished, tells the window and shows a notification unless argQuiet.
        void finish(const std::string& argMessage, bool argQuiet);

        // Passes the progress to the handler.
        void report();

        // Remembers argFinished for the upload unless it was sent already in this process.
        void queueUpload(const BglTerrain::Finished& argFinished);

        // Sends up to UPLOAD_BATCH waiting tiles of one worldspace, unless a request is on its way.
        void sendNextUpload();

        // One upload request was answered; counts it and sends the next. argUnknownMap: the server has no map for
        // the batch's worldspace (404 unknown_map), so only that worldspace's tiles are dropped.
        void onUploadAnswered(std::uint64_t argRun, int argStatus, bool argConnected, bool argWithdrawn, bool argUnknownMap, std::size_t argStored,
            std::size_t argUnchanged, std::size_t argRefused, const std::string& argError);

        // Forgets that tiles were queued, so a later build or page visit may queue them again: the request on its
        // way (when its answer failed) and, with argAll, every waiting tile too, or with argWorld only that
        // worldspace's waiting tiles.
        void releaseInFlight();
        void dropWaiting(bool argAll, RE::FormID argWorld = 0);

        ProgressHandler onProgress;
        Progress        progress;

        // The build: its worldspace, the tiles not yet handed over and those BglTerrain is working on.
        RE::FormID                      buildWorld = 0;
        std::string                     buildWorldName;
        std::deque<BuildTile>           pending;
        std::unordered_set<std::uint64_t> waiting;
        // True while feed() hands tiles over, so a tile that finishes at once does not call feed() again.
        bool                            feeding = false;

        // The upload: tiles waiting, and every tile queued in this process (worldspace and file name).
        std::deque<Upload>              uploads;
        std::unordered_set<std::string> queuedNames;
        bool                            uploadInFlight = false;
        // The names and worldspace of the request on its way.
        std::vector<std::string>        inFlightNames;
        RE::FormID                      inFlightWorld = 0;
        // Changes on each load, so the answer of a request of the old game is not counted.
        std::uint64_t                   uploadRun = 0;
        // Set by a server without the endpoint (404 or 405) or one that cannot be reached; cleared by a load.
        bool                            uploadDisabled = false;
        // Failed answers and a full queue are logged once per process.
        bool                            failureLogged = false;
        bool                            overflowLogged = false;
    };
}
