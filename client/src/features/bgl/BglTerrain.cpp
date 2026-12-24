// Terrain tiles for the Background Life map. Only the engine reads run on the game thread, a few
// megabytes per task, while the page is open or a build runs; hashing, the cache and the encoding run
// on one worker thread, and each outcome returns to the game thread before it is delivered.
#include "features/bgl/BglTerrain.h"
#include "features/bgl/TerrainTile.h"
#include "core/Text.h"
#include "skyrim/WorldLod.h"
#include "ui/ViewSupport.h"

#include <Windows.h>
#include <objbase.h>

#include <algorithm>
#include <atomic>
#include <cctype>
#include <chrono>
#include <condition_variable>
#include <cstdio>
#include <deque>
#include <format>
#include <fstream>
#include <map>
#include <mutex>
#include <optional>
#include <system_error>
#include <thread>
#include <tuple>
#include <unordered_map>
#include <utility>

namespace chim {
    namespace {
        enum class State : std::uint8_t { Unknown, Reading, Building, Ready, Missing };

        struct Entry {
            State         state = State::Unknown;
            std::string   src;
            // The JPEG's file name and the signature in it, while the tile is Ready.
            std::string   name;
            std::uint64_t signature = 0;
            // While Reading: who waits for it. A tile the page wants waits in pageReads, else in buildReads.
            bool          wantedByPage = false;
            bool          wantedByBuild = false;
        };

        // A worldspace tiles are made for. Game thread only.
        struct World {
            std::string                              editorId;
            // Its terrain LOD settings; Tamriel's page requests do not need them.
            std::optional<WorldLod::Settings>        lod;
            // The folder its tiles are saved in, and the page URL of that folder.
            std::filesystem::path                    cachePath;
            std::string                              cacheUrl;
            bool                                     cacheReady = false;
            std::unordered_map<std::uint64_t, Entry> entries;
        };

        struct Read {
            RE::FormID world = 0;
            int        level = 0;
            int        x = 0;
            int        y = 0;
        };

        struct Job {
            RE::FormID                world = 0;
            int                       level = 0;
            int                       x = 0;
            int                       y = 0;
            std::filesystem::path     cachePath;
            std::string               cacheUrl;
            std::vector<std::uint8_t> colour;
            std::vector<std::uint8_t> normal;
            // A build tile waits behind the page's tiles and is the first dropped from a full queue.
            bool                      forBuild = false;
            // Only asks the worker to trim the cache, after a build ended.
            bool                      trimOnly = false;
        };

        // Game thread only.
        std::unordered_map<RE::FormID, World> worlds;
        std::deque<Read>                      pageReads;
        std::deque<Read>                      buildReads;
        // Changes on cancel, so a read task queued before it does nothing.
        std::uint64_t                         readGeneration = 0;
        bool                                  readScheduled = false;
        BglTerrain::Sink                      sink;
        BglTerrain::FinishedHandler           onFinished;
        std::size_t                           readCount = 0;
        std::size_t                           readBytes = 0;
        double                                readMs = 0.0;

        // Shared with the worker.
        std::mutex              queueMutex;
        std::condition_variable queueSignal;
        std::deque<Job>         jobs;
        bool                    workerStarted = false;
        std::atomic<bool>       building{false};

        // Worker thread only: the batch since the cache was last trimmed, and the worldspaces it touched.
        std::size_t batchTiles = 0;
        std::size_t batchCached = 0;
        double      batchMs = 0.0;
        double      batchMaxMs = 0.0;
        std::size_t batchBytes = 0;
        std::map<RE::FormID, std::pair<std::filesystem::path, std::string>> batchWorlds;

        std::uint64_t key(int argLevel, int argX, int argY) {
            return (static_cast<std::uint64_t>(static_cast<std::uint8_t>(argLevel)) << 32) |
                   (static_cast<std::uint64_t>(static_cast<std::uint16_t>(argX)) << 16) | static_cast<std::uint16_t>(argY);
        }

        std::string fileName(int argLevel, int argX, int argY, std::uint64_t argSignature) {
            return std::format("{}.{}.{}.{:016x}.jpg", argLevel, argX, argY, argSignature);
        }

        // The folder name of a worldspace's tiles: its editor ID in lower case, other characters as '_'.
        std::string folderOf(const std::string& argEditorId) {
            std::string folder;
            for (const unsigned char character : argEditorId) {
                if (std::isalnum(character) || character == '_' || character == '-') {
                    folder += static_cast<char>(std::tolower(character));
                } else {
                    folder += '_';
                }
            }
            return folder;
        }

        // The worldspace argWorld, set up on first use, or null when it is not a worldspace with an editor ID.
        World* worldOf(RE::FormID argWorld) {
            if (const auto found = worlds.find(argWorld); found != worlds.end()) {
                return found->second.editorId.empty() ? nullptr : &found->second;
            }
            auto&       world = worlds[argWorld];
            const auto* form = RE::TESForm::LookupByID<RE::TESWorldSpace>(argWorld);
            const auto  editorId = form ? Text::from(form->GetFormEditorID()) : std::string();
            if (editorId.empty() || editorId.size() > 128 || editorId.find_first_of("\\/:*?\"<>|") != std::string::npos) {
                return nullptr;
            }
            world.editorId = editorId;
            world.lod = WorldLod::of(form);
            // Tamriel keeps the folder and URLs the page has always used.
            if (argWorld == BglTerrain::TAMRIEL) {
                world.cacheUrl = BglTerrain::CACHE_URL;
            } else {
                world.cacheUrl = std::string(BglTerrain::CACHE_URL) + folderOf(editorId) + "/";
            }
            return &world;
        }

        // The worldspace's cache folder, created on first use. PrismaUI serves the views from Data/PrismaUI/views.
        bool ensureCache(RE::FormID argWorld, World& argWorldData) {
            if (argWorldData.cacheReady) {
                return true;
            }
            std::error_code error;
            auto            path = std::filesystem::current_path(error) / "Data" / "PrismaUI" / "views" / "CHIM" / "cache" / "terrain";
            if (error) {
                return false;
            }
            if (argWorld != BglTerrain::TAMRIEL) {
                path /= folderOf(argWorldData.editorId);
            }
            std::filesystem::create_directories(path, error);
            if (error) {
                spdlog::warn("bgl_terrain_cache_failed reason=create_directories world={}", argWorldData.editorId);
                return false;
            }
            argWorldData.cachePath = path;
            argWorldData.cacheReady = true;
            spdlog::info("bgl_terrain_cache world={} path={} max_files={} max_bytes={}", argWorldData.editorId, path.string(), BglTerrain::MAX_CACHE_FILES,
                BglTerrain::MAX_CACHE_BYTES);
            return true;
        }

        // Page tiles of any worldspace; a tile only a build wanted reaches the page too, which drops tiles it did not ask for.
        void deliver(RE::FormID argWorld, std::vector<BglTerrain::Tile> argTiles) {
            if (!sink || argTiles.empty()) {
                return;
            }
            for (auto& tile : argTiles) {
                tile.world = argWorld;
            }
            sink(argTiles);
        }

        // Tells the finished handler how one tile ended.
        void notify(RE::FormID argWorld, const World& argWorldData, int argLevel, int argX, int argY, BglTerrain::Outcome argOutcome, const Entry* argEntry) {
            if (!onFinished) {
                return;
            }
            BglTerrain::Finished finished{argWorld, argWorldData.editorId, argLevel, argX, argY, argOutcome, 0, {}};
            if (argOutcome == BglTerrain::Outcome::Ready && argEntry) {
                finished.signature = argEntry->signature;
                finished.file = argWorldData.cachePath / argEntry->name;
            }
            onFinished(finished);
        }

        // The whole file at argPath (relative to Data), through archives and loose files alike.
        bool readFile(const std::string& argPath, std::vector<std::uint8_t>& argOut) {
            RE::BSResourceNiBinaryStream stream(argPath);
            if (!stream.good() || !stream.stream) {
                return false;
            }
            const auto size = stream.stream->totalSize;
            if (size == 0 || size > TerrainTile::MAX_TEXTURE_BYTES) {
                return false;
            }
            argOut.resize(size);
            return stream.read(argOut.data(), size);
        }

        // Worker thread: the tile's JPEG next to the others, written whole before it takes its name;
        // older builds of the same tile are removed. A failed write leaves no partial file.
        bool save(const Job& argJob, const std::vector<std::uint8_t>& argJpeg, const std::string& argName) {
            const auto      target = argJob.cachePath / argName;
            const auto      partial = argJob.cachePath / (argName + ".part");
            std::error_code error;
            bool            written = false;
            {
                std::ofstream out(partial, std::ios::binary | std::ios::trunc);
                written = out && out.write(reinterpret_cast<const char*>(argJpeg.data()), static_cast<std::streamsize>(argJpeg.size())) && out.flush();
            }
            if (written) {
                std::filesystem::rename(partial, target, error);
            }
            if (!written || error) {
                std::error_code ignored;
                std::filesystem::remove(partial, ignored);
                return false;
            }
            const auto prefix = std::format("{}.{}.{}.", argJob.level, argJob.x, argJob.y);
            for (const auto& file : std::filesystem::directory_iterator(argJob.cachePath, error)) {
                const auto name = file.path().filename().string();
                if (name != argName && name.starts_with(prefix) && name.ends_with(".jpg") && name.size() == argName.size()) {
                    std::error_code ignored;
                    std::filesystem::remove(file.path(), ignored);
                }
            }
            return true;
        }

        // The level, x and y a cache file name starts with, or false for a name that is not a tile.
        bool parseName(const std::string& argName, int& argLevel, int& argX, int& argY) {
            unsigned long long signature = 0;
            char               rest = 0;
            return std::sscanf(argName.c_str(), "%d.%d.%d.%16llx.jp%c", &argLevel, &argX, &argY, &signature, &rest) == 5 && rest == 'g';
        }

        // Game thread: tiles evicted from a worldspace's cache are built again when asked for.
        void forget(RE::FormID argWorld, const std::vector<std::tuple<int, int, int, std::string>>& argEvicted) {
            const auto world = worlds.find(argWorld);
            if (world == worlds.end()) {
                return;
            }
            for (const auto& [level, x, y, src] : argEvicted) {
                const auto found = world->second.entries.find(key(level, x, y));
                if (found != world->second.entries.end() && found->second.state == State::Ready && found->second.src == src) {
                    found->second = {};
                }
            }
        }

        // Worker thread: removes leftover partial files of one worldspace's folder, then its least recently
        // used tiles (oldest write time; a cache hit touches its file) until it is within MAX_CACHE_FILES and
        // MAX_CACHE_BYTES. Sub-folders, the other worldspaces' caches, are not touched.
        void trimCache(RE::FormID argWorld, const std::filesystem::path& argPath, const std::string& argUrl) {
            struct File {
                std::filesystem::path           path;
                std::filesystem::file_time_type time;
                std::uintmax_t                  bytes = 0;
            };
            std::vector<File> files;
            std::uintmax_t    total = 0;
            std::error_code   error;
            for (const auto& file : std::filesystem::directory_iterator(argPath, error)) {
                std::error_code fileError;
                if (!file.is_regular_file(fileError)) {
                    continue;
                }
                const auto extension = file.path().extension();
                if (extension == ".part") {
                    std::filesystem::remove(file.path(), fileError);
                } else if (extension == ".jpg") {
                    File entry{file.path(), file.last_write_time(fileError), file.file_size(fileError)};
                    if (!fileError) {
                        total += entry.bytes;
                        files.push_back(std::move(entry));
                    }
                }
            }
            std::size_t kept = files.size();
            if (kept > BglTerrain::MAX_CACHE_FILES || total > BglTerrain::MAX_CACHE_BYTES) {
                std::sort(files.begin(), files.end(), [](const File& argLeft, const File& argRight) { return argLeft.time < argRight.time; });
                std::vector<std::tuple<int, int, int, std::string>> evicted;
                std::uintmax_t                                     evictedBytes = 0;
                for (const auto& file : files) {
                    if (kept <= BglTerrain::MAX_CACHE_FILES && total <= BglTerrain::MAX_CACHE_BYTES) {
                        break;
                    }
                    std::error_code removeError;
                    std::filesystem::remove(file.path, removeError);
                    if (removeError) {
                        continue;
                    }
                    --kept;
                    total -= file.bytes;
                    evictedBytes += file.bytes;
                    const auto name = file.path.filename().string();
                    int        level = 0, x = 0, y = 0;
                    if (parseName(name, level, x, y)) {
                        evicted.emplace_back(level, x, y, argUrl + name);
                    }
                }
                spdlog::info("bgl_terrain_evicted world={:08X} files={} bytes={} cache_files={} cache_bytes={}", argWorld, evicted.size(), evictedBytes, kept,
                    total);
                ViewSupport::onGameThread([argWorld, evicted = std::move(evicted)]() { forget(argWorld, evicted); });
            }
            spdlog::info("bgl_terrain_built world={:08X} tiles={} cached={} avg_ms={:.1f} max_ms={:.1f} bytes={} cache_files={} cache_bytes={}", argWorld,
                batchTiles, batchCached, batchTiles ? batchMs / static_cast<double>(batchTiles) : 0.0, batchMaxMs, batchBytes, kept, total);
        }

        // Game thread: records how a tile ended and tells the page (Tamriel) and the finished handler.
        void finish(RE::FormID argWorld, int argLevel, int argX, int argY, std::string argSrc, std::string argName, std::uint64_t argSignature) {
            auto* world = worldOf(argWorld);
            if (!world) {
                return;
            }
            auto& entry = world->entries[key(argLevel, argX, argY)];
            if (argSrc.empty()) {
                entry = {State::Missing, {}, {}, 0, false, false};
            } else {
                entry = {State::Ready, argSrc, std::move(argName), argSignature, false, false};
            }
            deliver(argWorld, {{argWorld, argLevel, argX, argY, std::move(argSrc), false}});
            notify(argWorld, *world, argLevel, argX, argY, entry.state == State::Ready ? BglTerrain::Outcome::Ready : BglTerrain::Outcome::Missing, &entry);
        }

        // What the worker learned of one tile: its URL, file name and signature, or an empty URL on failure.
        struct Resolved {
            std::string   src;
            std::string   name;
            std::uint64_t signature = 0;
        };

        // Worker thread: signs the textures and answers from the cache when the tile's JPEG exists (touching
        // it, for the eviction order), else builds and saves it.
        Resolved resolve(const Job& argJob) {
            const auto      signature = TerrainTile::signature(argJob.colour, argJob.normal);
            const auto      name = fileName(argJob.level, argJob.x, argJob.y, signature);
            std::error_code error;
            if (std::filesystem::is_regular_file(argJob.cachePath / name, error)) {
                std::filesystem::last_write_time(argJob.cachePath / name, std::filesystem::file_time_type::clock::now(), error);
                ++batchCached;
                return {argJob.cacheUrl + name, name, signature};
            }
            const auto                start = std::chrono::steady_clock::now();
            std::vector<std::uint8_t> jpeg;
            std::string               problem;
            const bool                built = TerrainTile::build(argJob.colour, argJob.normal, jpeg, problem);
            const bool                saved = built && save(argJob, jpeg, name);
            const double ms = std::chrono::duration<double, std::milli>(std::chrono::steady_clock::now() - start).count();
            if (!problem.empty() || (built && !saved)) {
                spdlog::warn("bgl_terrain_tile_problem world={:08X} level={} x={} y={} reason={}", argJob.world, argJob.level, argJob.x, argJob.y,
                    saved || !built ? problem : "write");
            }
            if (!saved) {
                return {};
            }
            ++batchTiles;
            batchMs += ms;
            batchMaxMs = (std::max)(batchMaxMs, ms);
            batchBytes += jpeg.size();
            spdlog::debug("bgl_terrain_tile world={:08X} level={} x={} y={} ms={:.1f} bytes={}", argJob.world, argJob.level, argJob.x, argJob.y, ms,
                jpeg.size());
            return {argJob.cacheUrl + name, name, signature};
        }

        void work() {
            // WIC, which writes the JPEG, needs COM on this thread.
            const auto com = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
            if (FAILED(com) && com != RPC_E_CHANGED_MODE) {
                spdlog::warn("bgl_terrain_worker_failed reason=com");
            }
            for (;;) {
                Job job;
                {
                    std::unique_lock lock(queueMutex);
                    queueSignal.wait(lock, [] { return !jobs.empty(); });
                    job = std::move(jobs.front());
                    jobs.pop_front();
                }
                if (!job.trimOnly) {
                    batchWorlds.try_emplace(job.world, job.cachePath, job.cacheUrl);
                    auto resolved = resolve(job);
                    ViewSupport::onGameThread([world = job.world, level = job.level, x = job.x, y = job.y, resolved = std::move(resolved)]() mutable {
                        finish(world, level, x, y, std::move(resolved.src), std::move(resolved.name), resolved.signature);
                    });
                }
                bool drained = false;
                {
                    std::lock_guard lock(queueMutex);
                    drained = jobs.empty();
                }
                // During a build the worker is idle between tiles, so the cache is trimmed in larger steps.
                const auto batch = batchTiles + batchCached;
                if (drained && batch > 0 && (!building.load() || batch >= BglTerrain::BUILD_TRIM_TILES)) {
                    for (const auto& [world, folder] : batchWorlds) {
                        trimCache(world, folder.first, folder.second);
                    }
                    batchWorlds.clear();
                    batchTiles = 0;
                    batchCached = 0;
                    batchMs = 0.0;
                    batchMaxMs = 0.0;
                    batchBytes = 0;
                }
            }
        }

        // Starts the worker on first use. Called with queueMutex held; false when the thread cannot start.
        bool startWorker() {
            if (!workerStarted) {
                try {
                    std::thread(work).detach();
                    workerStarted = true;
                } catch (const std::system_error&) {
                    spdlog::warn("bgl_terrain_worker_failed reason=thread_start");
                }
            }
            return workerStarted;
        }

        void enqueue(Job argJob) {
            std::vector<Read> dropped;
            {
                std::lock_guard lock(queueMutex);
                if (startWorker()) {
                    // Newest page tile first: the page asks for what it shows now. Build tiles wait behind them.
                    if (argJob.forBuild) {
                        jobs.push_back(std::move(argJob));
                    } else {
                        jobs.push_front(std::move(argJob));
                    }
                    while (jobs.size() > BglTerrain::MAX_QUEUE) {
                        dropped.push_back({jobs.back().world, jobs.back().level, jobs.back().x, jobs.back().y});
                        jobs.pop_back();
                    }
                } else {
                    dropped.push_back({argJob.world, argJob.level, argJob.x, argJob.y});
                }
            }
            queueSignal.notify_one();
            // A dropped tile is forgotten here and the page and the build are told, so they ask again when needed.
            for (const auto& read : dropped) {
                auto* world = worldOf(read.world);
                if (!world) {
                    continue;
                }
                world->entries[key(read.level, read.x, read.y)] = {};
                deliver(read.world, {{read.world, read.level, read.x, read.y, {}, true}});
                notify(read.world, *world, read.level, read.x, read.y, BglTerrain::Outcome::Dropped, nullptr);
            }
            if (!dropped.empty()) {
                spdlog::info("bgl_terrain_dropped tiles={}", dropped.size());
            }
        }

        // Game thread: reads one tile's two textures and hands them to the worker. Returns the bytes read.
        std::size_t readTile(const Read& argRead) {
            auto* world = worldOf(argRead.world);
            if (!world) {
                return 0;
            }
            const auto start = std::chrono::steady_clock::now();
            const auto base = std::format("Textures\\Terrain\\{0}\\{0}.{1}.{2}.{3}", world->editorId, argRead.level, argRead.x, argRead.y);
            auto&      entry = world->entries[key(argRead.level, argRead.x, argRead.y)];
            const bool forBuild = !entry.wantedByPage;
            Job        job{argRead.world, argRead.level, argRead.x, argRead.y, world->cachePath, world->cacheUrl, {}, {}, forBuild, false};
            if (!readFile(base + ".dds", job.colour)) {
                entry = {State::Missing, {}, {}, 0, false, false};
                deliver(argRead.world, {{argRead.world, argRead.level, argRead.x, argRead.y, {}, false}});
                notify(argRead.world, *world, argRead.level, argRead.x, argRead.y, BglTerrain::Outcome::Missing, nullptr);
                return 0;
            }
            if (!readFile(base + "_n.dds", job.normal)) {
                job.normal.clear();
            }
            const auto bytes = job.colour.size() + job.normal.size();
            ++readCount;
            readBytes += bytes;
            readMs += std::chrono::duration<double, std::milli>(std::chrono::steady_clock::now() - start).count();
            entry.state = State::Building;
            entry.wantedByPage = false;
            entry.wantedByBuild = false;
            enqueue(std::move(job));
            return bytes;
        }

        void readSome(std::uint64_t argGeneration);

        // Queues a read task unless one is queued already.
        void scheduleReads() {
            if ((pageReads.empty() && buildReads.empty()) || readScheduled) {
                return;
            }
            readScheduled = true;
            ViewSupport::onGameThread([generation = readGeneration]() { readSome(generation); });
        }

        // Reads waiting tiles, the page's first, until READ_BYTES_PER_TASK is reached (and at most
        // BUILD_READS_PER_TASK build tiles), then queues itself again. A cancel changes the generation,
        // which retires every task already queued.
        void readSome(std::uint64_t argGeneration) {
            if (argGeneration != readGeneration) {
                return;
            }
            readScheduled = false;
            std::size_t bytes = 0;
            while (!pageReads.empty() && bytes < BglTerrain::READ_BYTES_PER_TASK) {
                const auto read = pageReads.front();
                pageReads.pop_front();
                bytes += readTile(read);
            }
            std::size_t buildTiles = 0;
            while (!buildReads.empty() && bytes < BglTerrain::READ_BYTES_PER_TASK && buildTiles < BglTerrain::BUILD_READS_PER_TASK) {
                const auto read = buildReads.front();
                buildReads.pop_front();
                bytes += readTile(read);
                ++buildTiles;
            }
            if (!pageReads.empty() || !buildReads.empty()) {
                scheduleReads();
            } else if (readCount > 0) {
                spdlog::info("bgl_terrain_read tiles={} bytes={} avg_ms={:.2f}", readCount, readBytes, readMs / static_cast<double>(readCount));
                readCount = 0;
                readBytes = 0;
                readMs = 0.0;
            }
        }
    }

    void BglTerrain::setSink(Sink argSink) {
        sink = std::move(argSink);
    }

    void BglTerrain::setFinishedHandler(FinishedHandler argHandler) {
        // Set once at kDataLoaded by the map tile upload.
        onFinished = std::move(argHandler);
    }

    bool BglTerrain::validRange(int argLevel, int argX0, int argY0, int argX1, int argY1) {
        // The page's own range check, for Tamriel; unchanged so the in-game map behaves as before.
        if (argLevel != 4 && argLevel != 8 && argLevel != 16 && argLevel != 32) {
            return false;
        }
        for (const auto value : {argX0, argY0, argX1, argY1}) {
            if (value % argLevel != 0 || value < MIN_CELL || value > MAX_CELL - argLevel) {
                return false;
            }
        }
        if (argX1 < argX0 || argY1 < argY0) {
            return false;
        }
        const auto count = static_cast<std::size_t>((argX1 - argX0) / argLevel + 1) * static_cast<std::size_t>((argY1 - argY0) / argLevel + 1);
        return count <= MAX_REQUEST;
    }

    bool BglTerrain::validRange(RE::FormID argWorld, int argLevel, int argX0, int argY0, int argX1, int argY1) {
        if (argWorld == TAMRIEL) {
            return validRange(argLevel, argX0, argY0, argX1, argY1);
        }
        auto* world = worldOf(argWorld);
        if (!world || !world->lod) {
            return false;
        }
        const auto& lod = *world->lod;
        if ((argLevel != 4 && argLevel != 8 && argLevel != 16 && argLevel != 32) || argLevel < lod.minLevel || argLevel > lod.maxLevel) {
            return false;
        }
        for (const auto [x, y] : {std::pair{argX0, argY0}, std::pair{argX1, argY1}}) {
            if ((x - lod.x0) % argLevel != 0 || (y - lod.y0) % argLevel != 0 || !lod.contains(x, y)) {
                return false;
            }
        }
        if (argX1 < argX0 || argY1 < argY0) {
            return false;
        }
        const auto count = static_cast<std::size_t>((argX1 - argX0) / argLevel + 1) * static_cast<std::size_t>((argY1 - argY0) / argLevel + 1);
        return count <= MAX_REQUEST;
    }

    void BglTerrain::request(RE::FormID argWorld, int argLevel, int argX0, int argY0, int argX1, int argY1) {
        // Known tiles are answered at once; the others are read in later game-thread tasks.
        auto* world = validRange(argWorld, argLevel, argX0, argY0, argX1, argY1) ? worldOf(argWorld) : nullptr;
        if (!world || !ensureCache(argWorld, *world)) {
            return;
        }
        std::vector<Tile> known;
        for (int x = argX0; x <= argX1; x += argLevel) {
            for (int y = argY0; y <= argY1; y += argLevel) {
                auto& entry = world->entries[key(argLevel, x, y)];
                if (entry.state == State::Ready) {
                    known.push_back({argWorld, argLevel, x, y, entry.src, false});
                } else if (entry.state == State::Missing) {
                    known.push_back({argWorld, argLevel, x, y, {}, false});
                } else if (entry.state == State::Unknown) {
                    entry.state = State::Reading;
                    entry.wantedByPage = true;
                    pageReads.push_back({argWorld, argLevel, x, y});
                } else if (entry.state == State::Reading && !entry.wantedByPage) {
                    // Waiting for the build: the page needs it now, so it moves to the page's reads.
                    entry.wantedByPage = true;
                    std::erase_if(buildReads, [argWorld, argLevel, x, y](const Read& argRead) {
                        return argRead.world == argWorld && argRead.level == argLevel && argRead.x == x && argRead.y == y;
                    });
                    pageReads.push_back({argWorld, argLevel, x, y});
                }
            }
        }
        deliver(argWorld, known);
        scheduleReads();
    }

    void BglTerrain::cancel() {
        // Tiles the build also waits for move to its reads; the others are forgotten.
        ++readGeneration;
        readScheduled = false;
        std::size_t dropped = 0;
        for (const auto& read : pageReads) {
            auto* world = worldOf(read.world);
            if (!world) {
                continue;
            }
            auto& entry = world->entries[key(read.level, read.x, read.y)];
            entry.wantedByPage = false;
            if (entry.wantedByBuild) {
                buildReads.push_front(read);
            } else {
                entry = {};
                ++dropped;
            }
        }
        if (dropped > 0) {
            spdlog::info("bgl_terrain_read_cancelled tiles={}", dropped);
        }
        pageReads.clear();
        scheduleReads();
    }

    bool BglTerrain::build(RE::FormID argWorld, int argLevel, int argX, int argY) {
        // Only the worldspace's own LOD tiles: a level its settings list, south-west cells on its grid.
        auto* world = worldOf(argWorld);
        if (!world || !world->lod || !ensureCache(argWorld, *world)) {
            return false;
        }
        const auto& lod = *world->lod;
        const bool  levelKnown = argLevel == 4 || argLevel == 8 || argLevel == 16 || argLevel == 32;
        if (!levelKnown || argLevel < lod.minLevel || argLevel > lod.maxLevel || !lod.contains(argX, argY) || (argX - lod.x0) % argLevel != 0 ||
            (argY - lod.y0) % argLevel != 0 || argX < INT16_MIN || argX > INT16_MAX || argY < INT16_MIN || argY > INT16_MAX) {
            return false;
        }
        auto& entry = world->entries[key(argLevel, argX, argY)];
        switch (entry.state) {
            case State::Unknown:
                entry.state = State::Reading;
                entry.wantedByBuild = true;
                buildReads.push_back({argWorld, argLevel, argX, argY});
                scheduleReads();
                break;
            case State::Reading:
                entry.wantedByBuild = true;
                break;
            case State::Building:
                // The worker finishes it, and finish() tells the handler.
                break;
            case State::Ready:
                notify(argWorld, *world, argLevel, argX, argY, Outcome::Ready, &entry);
                break;
            case State::Missing:
                notify(argWorld, *world, argLevel, argX, argY, Outcome::Missing, nullptr);
                break;
        }
        return true;
    }

    void BglTerrain::cancelBuild() {
        // The page's reads keep their tiles; a tile only the build wanted is forgotten.
        for (const auto& read : buildReads) {
            if (auto* world = worldOf(read.world)) {
                world->entries[key(read.level, read.x, read.y)] = {};
            }
        }
        for (const auto& read : pageReads) {
            if (auto* world = worldOf(read.world)) {
                world->entries[key(read.level, read.x, read.y)].wantedByBuild = false;
            }
        }
        if (!buildReads.empty()) {
            spdlog::info("bgl_terrain_build_cancelled tiles={}", buildReads.size());
        }
        buildReads.clear();
    }

    void BglTerrain::setBuilding(bool argBuilding) {
        // Ending a build sends the worker a job that only trims, so the cache is within its limits again.
        const bool was = building.exchange(argBuilding);
        if (!was || argBuilding) {
            return;
        }
        {
            std::lock_guard lock(queueMutex);
            if (!workerStarted) {
                return;
            }
            Job trim;
            trim.trimOnly = true;
            jobs.push_back(std::move(trim));
        }
        queueSignal.notify_one();
    }
}
