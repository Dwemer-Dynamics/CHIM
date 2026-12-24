// Background Life map tiles for the server. See BglMapTiles.h. Like the location export, one upload
// request is on its way at a time and the next is built on the game thread only after the answer, so
// the ApiClient queue never fills up with tiles, however many a build makes.
#include "features/bgl/BglMapTiles.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "skyrim/WorldLod.h"
#include "ui/ViewSupport.h"

#include <cmath>
#include <format>
#include <fstream>
#include <set>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        // The build's own key of one tile of its worldspace.
        std::uint64_t tileKey(int argLevel, int argX, int argY) {
            return (static_cast<std::uint64_t>(static_cast<std::uint8_t>(argLevel)) << 32) |
                   (static_cast<std::uint64_t>(static_cast<std::uint16_t>(argX)) << 16) | static_cast<std::uint16_t>(argY);
        }

        // The south-west cell of the LOD tile of argLevel that holds argCell, on the grid that starts at argOrigin.
        int tileOrigin(int argCell, int argOrigin, int argLevel) {
            const auto offset = argCell - argOrigin;
            auto       index = offset / argLevel;
            if (offset < 0 && offset % argLevel != 0) {
                --index;
            }
            return argOrigin + index * argLevel;
        }

        // The whole file at argPath, or false when it cannot be read or is larger than argLimit.
        bool readJpeg(const std::filesystem::path& argPath, std::uintmax_t argLimit, std::string& argOut) {
            std::error_code error;
            const auto      size = std::filesystem::file_size(argPath, error);
            if (error || size == 0 || size > argLimit) {
                return false;
            }
            std::ifstream in(argPath, std::ios::binary);
            if (!in) {
                return false;
            }
            argOut.resize(static_cast<std::size_t>(size));
            return static_cast<bool>(in.read(argOut.data(), static_cast<std::streamsize>(size)));
        }
    }

    BglMapTiles& BglMapTiles::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new BglMapTiles();
        return *instance;
    }

    void BglMapTiles::init() {
        // Every finished tile of every worldspace passes here, the page's as well as the build's.
        BglTerrain::setFinishedHandler([](const BglTerrain::Finished& argFinished) { BglMapTiles::get().onFinished(argFinished); });
    }

    void BglMapTiles::setProgressHandler(ProgressHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before any build can start.
        onProgress = std::move(argHandler);
    }

    void BglMapTiles::start() {
        // The worldspace the player stands in; a city that shows its parent's map builds that parent.
        if (progress.running) {
            report();
            return;
        }
        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* cell = player ? player->GetParentCell() : nullptr;
        auto*       world = player && cell && !cell->IsInteriorCell() ? player->GetWorldspace() : nullptr;
        progress = {};
        if (!world) {
            finish("Go outdoors to build the map of the worldspace you are in.", true);
            return;
        }
        if (!WorldLod::of(world) && world->parentWorld && world->parentUseFlags.all(RE::TESWorldSpace::ParentUseFlag::kUseMapData)) {
            world = world->parentWorld;
        }
        auto name = Text::from(world->GetFullName());
        if (name.find_first_not_of(" \t\r\n") == std::string::npos) {
            name = Text::from(world->GetFormEditorID());
        }
        buildWorld = world->GetFormID();
        buildWorldName = name;
        pending.clear();
        waiting.clear();
        if (listTiles(world) == 0) {
            finish(std::format("{} has no terrain LOD to build a map from.", buildWorldName), true);
            return;
        }
        progress.running = true;
        progress.total = pending.size();
        BglTerrain::setBuilding(true);
        spdlog::info("bgl_map_tiles_build_started world={:08X} tiles={}", buildWorld, progress.total);
        feed();
        if (progress.running) {
            report();
        }
    }

    std::size_t BglMapTiles::listTiles(RE::TESWorldSpace* argWorld) {
        // Coarse levels first, so the server's overview is complete before the detail around markers.
        const auto lod = WorldLod::of(argWorld);
        if (!lod) {
            return 0;
        }
        for (const int level : {32, 16, 8}) {
            if (level < lod->minLevel || level > lod->maxLevel) {
                continue;
            }
            for (int x = lod->x0; x < lod->x0 + lod->stride; x += level) {
                for (int y = lod->y0; y < lod->y0 + lod->stride; y += level) {
                    pending.push_back({level, x, y});
                }
            }
        }
        // Level 4 only near map markers: the whole area at level 4 would be thousands of tiles.
        constexpr int DETAIL_LEVEL = 4;
        if (DETAIL_LEVEL >= lod->minLevel && DETAIL_LEVEL <= lod->maxLevel && argWorld->persistentCell) {
            std::set<std::pair<int, int>> detail;
            std::size_t                   markers = 0;
            argWorld->persistentCell->ForEachReference([&](RE::TESObjectREFR* argReference) {
                const auto* marker = argReference && !argReference->IsDeleted() ? argReference->extraList.GetByType<RE::ExtraMapMarker>() : nullptr;
                if (!marker || !marker->mapData) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                const auto position = argReference->GetPosition();
                if (!std::isfinite(position.x) || !std::isfinite(position.y)) {
                    return RE::BSContainer::ForEachResult::kContinue;
                }
                ++markers;
                const auto cellX = static_cast<int>(std::floor(position.x / CELL_UNITS));
                const auto cellY = static_cast<int>(std::floor(position.y / CELL_UNITS));
                const auto firstX = tileOrigin(cellX - MARKER_RADIUS_CELLS, lod->x0, DETAIL_LEVEL);
                const auto firstY = tileOrigin(cellY - MARKER_RADIUS_CELLS, lod->y0, DETAIL_LEVEL);
                for (int x = firstX; x <= cellX + MARKER_RADIUS_CELLS; x += DETAIL_LEVEL) {
                    for (int y = firstY; y <= cellY + MARKER_RADIUS_CELLS; y += DETAIL_LEVEL) {
                        if (lod->contains(x, y)) {
                            detail.emplace(x, y);
                        }
                    }
                }
                return RE::BSContainer::ForEachResult::kContinue;
            });
            for (const auto& [x, y] : detail) {
                pending.push_back({DETAIL_LEVEL, x, y});
            }
            spdlog::info("bgl_map_tiles_detail world={:08X} markers={} tiles={}", argWorld->GetFormID(), markers, detail.size());
        }
        return pending.size();
    }

    void BglMapTiles::feed() {
        // A tile BglTerrain refuses counts as without terrain; a tile it already knows finishes inside build().
        if (!progress.running) {
            return;
        }
        feeding = true;
        while (waiting.size() < BUILD_IN_FLIGHT && !pending.empty()) {
            const auto tile = pending.front();
            pending.pop_front();
            const auto tile64 = tileKey(tile.level, tile.x, tile.y);
            waiting.insert(tile64);
            if (!BglTerrain::build(buildWorld, tile.level, tile.x, tile.y) && waiting.erase(tile64) > 0) {
                ++progress.done;
                ++progress.missing;
            }
        }
        feeding = false;
        if (pending.empty() && waiting.empty()) {
            finish("Done.", false);
            return;
        }
        progress.message = std::format("Built {} of {} tiles of {}...", progress.done, progress.total, buildWorldName);
    }

    void BglMapTiles::onFinished(const BglTerrain::Finished& argFinished) {
        // Every ready tile goes to the upload; the build only counts the tiles it waits for.
        if (argFinished.outcome == BglTerrain::Outcome::Ready) {
            queueUpload(argFinished);
        }
        if (!progress.running || argFinished.world != buildWorld) {
            return;
        }
        const auto tile64 = tileKey(argFinished.level, argFinished.x, argFinished.y);
        if (waiting.erase(tile64) == 0) {
            return;
        }
        if (argFinished.outcome == BglTerrain::Outcome::Dropped) {
            // Dropped from a full worker queue before it was built: asked for again later.
            pending.push_back({argFinished.level, argFinished.x, argFinished.y});
        } else {
            ++progress.done;
            if (argFinished.outcome == BglTerrain::Outcome::Ready) {
                ++progress.ready;
            } else {
                ++progress.missing;
            }
        }
        if (feeding) {
            return;
        }
        feed();
        // The window is told every few tiles, not for each one.
        if (progress.running && progress.done % BUILD_IN_FLIGHT == 0) {
            report();
        }
    }

    void BglMapTiles::stop() {
        // Tiles already with the worker still finish and are sent, but no longer counted.
        if (!progress.running) {
            return;
        }
        BglTerrain::cancelBuild();
        finish("Stopped.", false);
    }

    void BglMapTiles::onGameEnding() {
        // A build of the old game stops quietly; its waiting uploads are dropped with it.
        if (progress.running) {
            BglTerrain::cancelBuild();
            finish("Stopped by a load.", true);
        }
        // Dropped tiles were never sent, so a later build or page visit may queue them again. The answer of the
        // request on its way is dropped (uploadRun), so its tiles are released too.
        if (!uploads.empty()) {
            spdlog::info("bgl_map_tiles_upload_dropped tiles={} reason=load_changed", uploads.size());
        }
        releaseInFlight();
        dropWaiting(true);
        ++uploadRun;
        uploadInFlight = false;
        uploadDisabled = false;
    }

    void BglMapTiles::releaseInFlight() {
        for (const auto& name : inFlightNames) {
            queuedNames.erase(name);
        }
        inFlightNames.clear();
    }

    void BglMapTiles::dropWaiting(bool argAll, RE::FormID argWorld) {
        std::erase_if(uploads, [this, argAll, argWorld](const Upload& argUpload) {
            if (!argAll && argUpload.world != argWorld) {
                return false;
            }
            queuedNames.erase(argUpload.editorId + "/" + argUpload.file.filename().string());
            return true;
        });
    }

    void BglMapTiles::finish(const std::string& argMessage, bool argQuiet) {
        // The summary goes to the window, the log and, since the window may be closed, a notification.
        const bool wasRunning = progress.running;
        progress.running = false;
        pending.clear();
        waiting.clear();
        if (wasRunning) {
            BglTerrain::setBuilding(false);
            progress.message = std::format("{} Built {} of {} tiles: {} with terrain, {} without.", argMessage, progress.done, progress.total, progress.ready,
                progress.missing);
            spdlog::info("bgl_map_tiles_build_finished world={:08X} done={} total={} ready={} missing={} message={}", buildWorld, progress.done, progress.total,
                progress.ready, progress.missing, argMessage);
        } else {
            progress.message = argMessage;
        }
        report();
        if (!argQuiet) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM map: " + progress.message).c_str(), nullptr, false);
        }
    }

    void BglMapTiles::report() {
        // Game thread, so the handler may call into the Utilities window directly.
        if (onProgress) {
            onProgress(progress);
        }
    }

    void BglMapTiles::queueUpload(const BglTerrain::Finished& argFinished) {
        // A tile is queued once per process, by worldspace and file name (which holds its signature).
        if (uploadDisabled || argFinished.file.empty()) {
            return;
        }
        const auto name = argFinished.editorId + "/" + argFinished.file.filename().string();
        if (queuedNames.contains(name)) {
            return;
        }
        if (uploads.size() >= MAX_UPLOAD_QUEUE) {
            if (!overflowLogged) {
                overflowLogged = true;
                spdlog::warn("bgl_map_tiles_upload_queue_full tiles={}", uploads.size());
            }
            return;
        }
        queuedNames.insert(name);
        uploads.push_back({argFinished.world, argFinished.editorId, argFinished.level, argFinished.x, argFinished.y, argFinished.signature, argFinished.file});
        sendNextUpload();
    }

    void BglMapTiles::sendNextUpload() {
        // The batch holds tiles of one worldspace, the one at the front; a file that is gone is skipped.
        if (uploadInFlight || uploadDisabled || uploads.empty()) {
            return;
        }
        RE::FormID  world = 0;
        std::string editorId;
        auto        tiles = nlohmann::json::array();
        inFlightNames.clear();
        while (tiles.empty() && !uploads.empty()) {
            world = uploads.front().world;
            editorId = uploads.front().editorId;
            while (!uploads.empty() && uploads.front().world == world && tiles.size() < UPLOAD_BATCH) {
                const auto  upload = std::move(uploads.front());
                uploads.pop_front();
                auto        name = upload.editorId + "/" + upload.file.filename().string();
                std::string jpeg;
                if (!readJpeg(upload.file, MAX_TILE_BYTES, jpeg)) {
                    // Trimmed from the cache before its turn: the next build or page visit makes and queues it again.
                    queuedNames.erase(name);
                    continue;
                }
                inFlightNames.push_back(std::move(name));
                tiles.push_back({{"level", upload.level}, {"x", upload.x}, {"y", upload.y}, {"sig", std::format("{:016x}", upload.signature)},
                    {"jpeg", Text::base64(jpeg)}});
            }
        }
        if (tiles.empty()) {
            return;
        }
        nlohmann::json body{{"type", "bgl.map.tiles"}, {"worldspace", {{"rid", ReferenceResolver::toRid(world)}, {"editor_id", editorId}}},
            {"tiles", std::move(tiles)}};
        uploadInFlight = true;
        inFlightWorld = world;
        const auto queued = ApiClient::get().post(
            UPLOAD_PATH, std::move(body),
            [run = uploadRun](const ApiResponse& argResponse) {
                // Worker thread: only plain values go back to the game thread.
                const auto& answer = argResponse.body;
                const auto  count = [&answer](const char* argKey) {
                    return answer.is_object() && answer.contains(argKey) && answer[argKey].is_number_unsigned() ? answer[argKey].get<std::size_t>()
                                                                                                                 : std::size_t{0};
                };
                const auto stored = count("stored");
                const auto unchanged = count("unchanged");
                const auto refused = count("refused");
                const bool unknownMap = argResponse.status == 404 && answer.is_object() && answer.contains("error") && answer["error"].is_string()
                                        && answer["error"].get<std::string>() == "unknown_map";
                ViewSupport::onGameThread([run, status = argResponse.status, connected = argResponse.connected, withdrawn = argResponse.withdrawn,
                                              unknownMap, stored, unchanged, refused, error = argResponse.error]() {
                    BglMapTiles::get().onUploadAnswered(run, status, connected, withdrawn, unknownMap, stored, unchanged, refused, error);
                });
            },
            LoadEpoch::current());
        if (!queued) {
            // No server connection is configured, or the ApiClient queue is full: tiles are not sent this load, and
            // are released so a later build or page visit after the next load queues them again.
            uploadInFlight = false;
            uploadDisabled = true;
            releaseInFlight();
            dropWaiting(true);
            if (!failureLogged) {
                failureLogged = true;
                spdlog::warn("bgl_map_tiles_upload_failed reason=not_queued");
            }
        }
    }

    void BglMapTiles::onUploadAnswered(std::uint64_t argRun, int argStatus, bool argConnected, bool argWithdrawn, bool argUnknownMap,
        std::size_t argStored, std::size_t argUnchanged, std::size_t argRefused, const std::string& argError) {
        // An older chim without the endpoint ends the upload until the next load; a worldspace the server has no map
        // for drops only that worldspace's tiles; other failures are logged once.
        if (argRun != uploadRun) {
            return;
        }
        uploadInFlight = false;
        if (argWithdrawn) {
            releaseInFlight();
            sendNextUpload();
            return;
        }
        if (argUnknownMap) {
            // The location export has not sent this worldspace yet, or no map draws it. Its tiles are released, so a
            // build after Send locations sends them.
            spdlog::info("bgl_map_tiles_upload_unknown_map world={:08X} tiles={}", inFlightWorld, inFlightNames.size());
            releaseInFlight();
            dropWaiting(false, inFlightWorld);
            sendNextUpload();
            return;
        }
        if (argStatus == 200) {
            inFlightNames.clear();
            progress.uploaded += argStored + argUnchanged;
            progress.refused += argRefused;
            if (progress.running) {
                progress.message = std::format("Built {} of {} tiles of {}...", progress.done, progress.total, buildWorldName);
            }
            report();
        } else if (argStatus == 404 || argStatus == 405) {
            uploadDisabled = true;
            releaseInFlight();
            dropWaiting(true);
            spdlog::info("bgl_map_tiles_upload_unsupported status={}", argStatus);
            return;
        } else {
            if (!failureLogged) {
                failureLogged = true;
                spdlog::warn("bgl_map_tiles_upload_failed status={} error={}", argStatus, argError);
            }
            // The failed batch may be sent again by a later build or page visit.
            releaseInFlight();
            // A server that cannot be reached is not asked again for every tile in this load.
            if (!argConnected) {
                uploadDisabled = true;
                dropWaiting(true);
                return;
            }
        }
        sendNextUpload();
    }
}
