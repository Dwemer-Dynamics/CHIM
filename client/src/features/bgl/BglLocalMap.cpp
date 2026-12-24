// The game's local map, saved per town for the Background Life map. See BglLocalMap.h. The map menu and
// its camera are read on the game thread; the immediate Direct3D context is used only where that is
// safe (see contextReady); decoding, encoding and the files are handled on one worker thread, and each
// result returns to the game thread before the index changes.
#include "features/bgl/BglLocalMap.h"
#include "core/LoadEpoch.h"
#include "features/bgl/BglPlaces.h"
#include "features/bgl/BglRoster.h"
#include "features/bgl/LocalMapImage.h"
#include "ui/ViewSupport.h"

#include <Windows.h>
#include <objbase.h>

#include <nlohmann/json.hpp>

#include <algorithm>
#include <array>
#include <atomic>
#include <cctype>
#include <cstring>
#include <chrono>
#include <cmath>
#include <condition_variable>
#include <ctime>
#include <filesystem>
#include <format>
#include <fstream>
#include <mutex>
#include <optional>
#include <system_error>
#include <thread>
#include <unordered_map>
#include <unordered_set>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;

        // The page's town ground colour, under any part of the image the game left transparent.
        constexpr std::uint32_t GROUND = 0x1D2430;
        constexpr int           SIDECAR_VERSION = 1;
        constexpr std::uintmax_t MAX_SIDECAR_BYTES = 8192;
        // Most sidecars and playthrough or worldspace folders read when the index is built.
        constexpr std::size_t MAX_SCAN = 512;
        constexpr std::size_t MAX_FOLDERS = 64;
        constexpr std::size_t MAX_SLUG = 40;
        constexpr float       CELL = 4096.0f;
        // Largest view captured, in game units: wider is not a town's local map.
        constexpr float MAX_SPAN = 64.0f * CELL;
        // Camera movement below this, in game units, is not a change.
        constexpr float STILL = 0.5f;

        // The camera's viewport in the target, 0..1 with y up.
        struct Port {
            float left = 0.0f;
            float right = 0.0f;
            float top = 0.0f;
            float bottom = 0.0f;
        };

        // World position of the image's top-left, top-right and bottom-left corners.
        struct Corners {
            double nwX = 0.0, nwY = 0.0, neX = 0.0, neY = 0.0, swX = 0.0, swY = 0.0;
        };

        struct Capture {
            std::string  town;
            // <playthrough>/<worldspace>, relative to the cache: a capture belongs to one playthrough.
            std::string  folder;
            std::string  file;
            std::string  date;
            double       day = 0.0;
            Corners      corners;
            int          width = 0;
            int          height = 0;
            std::int64_t captured = 0;
        };

        enum class Phase : std::uint8_t { Idle, Watching, Reading };

        // One opening of the map menu in a town.
        struct Watch {
            std::string                    town;
            std::string                    folder;
            float                          playerX = 0.0f;
            float                          playerY = 0.0f;
            float                          playerZ = 0.0f;
            Clock::time_point              start;
            Clock::time_point              lastChange;
            std::array<float, 7>           signature{};
            bool                           haveSignature = false;
            bool                           changed = false;
            bool                           threadWaited = false;
            LocalMapImage::Pending         pending;
            int                            readFrames = 0;
            double                         copyMs = 0.0;
            std::uint32_t                  target = 0;
            const char*                    source = "";
            const char*                    access = "";
            Corners                        corners;
            std::array<int, 4>             cells{};
            float                          span = 0.0f;
            bool                           northUp = false;
        };

        // Work for the worker: one image to encode and save.
        struct Job {
            Capture               capture;
            LocalMapImage::Pixels pixels;
            std::string           facts;
            double                copyMs = 0.0;
            double                readMs = 0.0;
            int                   readFrames = 0;
        };

        // The worker's answer: the saved capture, or none, and captures the size cap removed, as (key, file).
        struct Result {
            std::optional<Capture>                           saved;
            std::string                                      key;
            std::vector<std::pair<std::string, std::string>> removed;
        };

        // Only the next poll's ticket crosses threads. Zero means idle or already queued.
        std::atomic<std::uint64_t> pendingPoll{0};

        // Game thread only. Captures by key (folder and town), and whether Background Life is in use since
        // the last load: the page was opened.
        std::unordered_map<std::string, Capture> captures;
        // The ready load epoch when the Background Life page last opened; 0 when it has not.
        std::uint64_t                            pageEpoch = 0;
        bool                                     indexed = false;
        std::unordered_set<std::string>          inFlight;
        std::uint64_t                            watchId = 0;
        Phase                                    phase = Phase::Idle;
        Watch                                    current;
        std::unordered_set<std::string>          loggedReasons;
        // Set once on the game thread before the worker starts; read-only afterwards.
        std::filesystem::path cacheRoot;
        bool                  cacheReady = false;

        // Shared with the worker. At most one job waits; captures are rare.
        std::mutex              jobMutex;
        std::condition_variable jobSignal;
        std::optional<Job>      waiting;
        bool                    workerStarted = false;

        // Logs one reason a capture was skipped, once per process.
        void skipOnce(const std::string& argReason) {
            if (loggedReasons.insert(argReason).second) {
                spdlog::info("bgl_localmap_capture_skipped reason={}", argReason);
            }
        }

        // The index key of a capture: its playthrough and worldspace folder, then its town.
        std::string keyOf(const std::string& argFolder, const std::string& argTown) {
            return argFolder + '\n' + argTown;
        }

        // FNV-1a, 32 bits, of argText: keeps two names that read alike apart.
        std::uint32_t hashOf(const std::string& argText) {
            std::uint32_t hash = 2166136261u;
            for (const unsigned char c : argText) {
                hash = (hash ^ c) * 16777619u;
            }
            return hash;
        }

        // A file name for argText: lower-case ASCII letters, digits and dashes, then its hash.
        std::string slugOf(const std::string& argText) {
            std::string slug;
            for (const unsigned char c : argText) {
                if (slug.size() >= MAX_SLUG) {
                    break;
                }
                if (std::isalnum(c) && c < 0x80) {
                    slug.push_back(static_cast<char>(std::tolower(c)));
                } else if (!slug.empty() && slug.back() != '-') {
                    slug.push_back('-');
                }
            }
            while (!slug.empty() && slug.back() == '-') {
                slug.pop_back();
            }
            return std::format("{}{}{:08x}", slug, slug.empty() ? "" : "-", hashOf(argText));
        }

        // Game days passed in this playthrough, the clock captures are dated by.
        double gameDay() {
            const auto* calendar = RE::Calendar::GetSingleton();
            return calendar ? calendar->GetDaysPassed() : 0.0;
        }

        // The game date, as "17 Last Seed, 4E 201".
        std::string gameDate() {
            const auto* calendar = RE::Calendar::GetSingleton();
            if (!calendar) {
                return {};
            }
            return std::format("{} {}, 4E {}", static_cast<int>(std::floor(calendar->GetDay())), calendar->GetMonthName(), calendar->GetYear());
        }

        // The cache folder, created on first use. PrismaUI serves the views from Data/PrismaUI/views.
        bool ensureCache() {
            if (cacheReady) {
                return true;
            }
            std::error_code error;
            const auto      path = std::filesystem::current_path(error) / "Data" / "PrismaUI" / "views" / "CHIM" / "cache" / "localmap";
            if (error) {
                return false;
            }
            std::filesystem::create_directories(path, error);
            if (error) {
                skipOnce("create_directories");
                return false;
            }
            cacheRoot = path;
            cacheReady = true;
            return true;
        }

        // The corners as the page and the sidecar take them: whole game units.
        nlohmann::json cornersJson(const Corners& argCorners) {
            return {{"nw", {std::lround(argCorners.nwX), std::lround(argCorners.nwY)}}, {"ne", {std::lround(argCorners.neX), std::lround(argCorners.neY)}},
                {"sw", {std::lround(argCorners.swX), std::lround(argCorners.swY)}}};
        }

        // One [x, y] of a sidecar, finite and within the game's range.
        bool readPoint(const nlohmann::json& argPoint, double& argX, double& argY) {
            if (!argPoint.is_array() || argPoint.size() != 2 || !argPoint[0].is_number() || !argPoint[1].is_number()) {
                return false;
            }
            argX = argPoint[0].get<double>();
            argY = argPoint[1].get<double>();
            return std::isfinite(argX) && std::isfinite(argY) && std::abs(argX) < 1.0e7 && std::abs(argY) < 1.0e7;
        }

        // One sidecar, checked, with its JPEG present. Any thread.
        std::optional<Capture> readSidecar(const std::filesystem::path& argPath) {
            std::error_code error;
            const auto      bytes = std::filesystem::file_size(argPath, error);
            if (error || bytes == 0 || bytes > MAX_SIDECAR_BYTES) {
                return std::nullopt;
            }
            std::ifstream in(argPath, std::ios::binary);
            const auto    data = nlohmann::json::parse(in, nullptr, false);
            if (!data.is_object() || data.value("version", 0) != SIDECAR_VERSION) {
                return std::nullopt;
            }
            Capture capture;
            capture.folder = argPath.parent_path().parent_path().filename().string() + "/" + argPath.parent_path().filename().string();
            const auto town = data.find("town");
            const auto file = data.find("file");
            const auto corners = data.find("corners");
            if (town == data.end() || !town->is_string() || file == data.end() || !file->is_string() || corners == data.end() || !corners->is_object()) {
                return std::nullopt;
            }
            capture.town = town->get<std::string>();
            capture.file = file->get<std::string>();
            capture.date = data.value("date", std::string());
            capture.day = data.value("day", 0.0);
            capture.width = data.value("width", 0);
            capture.height = data.value("height", 0);
            capture.captured = data.value("captured", std::int64_t{0});
            auto& c = capture.corners;
            if (!readPoint(corners->value("nw", nlohmann::json()), c.nwX, c.nwY) || !readPoint(corners->value("ne", nlohmann::json()), c.neX, c.neY) ||
                !readPoint(corners->value("sw", nlohmann::json()), c.swX, c.swY)) {
                return std::nullopt;
            }
            // The file must be a capture of this folder: <slug>.<time>.jpg, no path.
            if (capture.town.empty() || capture.file.find_first_of("/\\") != std::string::npos || !capture.file.ends_with(".jpg") ||
                capture.width <= 0 || capture.height <= 0 || !std::isfinite(capture.day)) {
                return std::nullopt;
            }
            if (!std::filesystem::is_regular_file(argPath.parent_path() / capture.file, error)) {
                return std::nullopt;
            }
            return capture;
        }

        // Every sidecar under the cache (<playthrough>/<worldspace>/<town>.json), at most MAX_SCAN of them,
        // with its path. Any thread.
        std::vector<std::pair<std::filesystem::path, Capture>> scan() {
            std::vector<std::pair<std::filesystem::path, Capture>> found;
            std::error_code                                         error;
            std::size_t                                             folders = 0;
            for (const auto& playthrough : std::filesystem::directory_iterator(cacheRoot, error)) {
                if (!playthrough.is_directory(error)) {
                    continue;
                }
                for (const auto& folder : std::filesystem::directory_iterator(playthrough.path(), error)) {
                    if (!folder.is_directory(error) || ++folders > MAX_FOLDERS) {
                        continue;
                    }
                    for (const auto& file : std::filesystem::directory_iterator(folder.path(), error)) {
                        if (found.size() >= MAX_SCAN) {
                            return found;
                        }
                        if (file.path().extension() == ".json") {
                            if (auto capture = readSidecar(file.path())) {
                                found.emplace_back(file.path(), std::move(*capture));
                            }
                        }
                    }
                }
            }
            return found;
        }

        // Builds the index from the files once per process. Game thread; a few small files.
        void readIndex() {
            if (indexed || !ensureCache()) {
                return;
            }
            indexed = true;
            const auto start = Clock::now();
            const auto found = scan();
            for (const auto& [path, capture] : found) {
                const auto key = keyOf(capture.folder, capture.town);
                const auto known = captures.find(key);
                if (known == captures.end() || known->second.captured < capture.captured) {
                    captures[key] = capture;
                }
            }
            spdlog::info("bgl_localmap_index captures={} ms={:.1f}", captures.size(), std::chrono::duration<double, std::milli>(Clock::now() - start).count());
        }

        // Worker thread: writes argBytes to argPath whole before it takes its name.
        bool writeFile(const std::filesystem::path& argPath, const void* argBytes, std::size_t argSize) {
            auto            partial = argPath;
            partial += ".part";
            std::error_code error;
            {
                std::ofstream out(partial, std::ios::binary | std::ios::trunc);
                if (!out.write(static_cast<const char*>(argBytes), static_cast<std::streamsize>(argSize))) {
                    out.close();
                    std::filesystem::remove(partial, error);
                    return false;
                }
            }
            std::filesystem::rename(partial, argPath, error);
            if (error) {
                std::filesystem::remove(partial, error);
                return false;
            }
            return true;
        }

        // Worker thread: removes the oldest captures past MAX_CAPTURES or MAX_CACHE_BYTES. Returns what it removed.
        std::vector<std::pair<std::string, std::string>> trim(std::size_t& argFiles, std::uintmax_t& argBytes) {
            auto found = scan();
            std::sort(found.begin(), found.end(), [](const auto& argA, const auto& argB) { return argA.second.captured > argB.second.captured; });
            std::vector<std::pair<std::string, std::string>> removed;
            std::error_code                                  error;
            argFiles = 0;
            argBytes = 0;
            for (const auto& [path, capture] : found) {
                const auto image = path.parent_path() / capture.file;
                // A size that can't be read counts as nothing; the file is then kept or removed by its age alone.
                const auto sizeOf = [&error](const std::filesystem::path& argFile) {
                    const auto size = std::filesystem::file_size(argFile, error);
                    return error ? std::uintmax_t{0} : size;
                };
                const auto bytes = sizeOf(image) + sizeOf(path);
                if (argFiles + 1 <= BglLocalMap::MAX_CAPTURES && argBytes + bytes <= BglLocalMap::MAX_CACHE_BYTES) {
                    ++argFiles;
                    argBytes += bytes;
                    continue;
                }
                std::filesystem::remove(image, error);
                std::filesystem::remove(path, error);
                removed.emplace_back(keyOf(capture.folder, capture.town), capture.file);
            }
            return removed;
        }

        // Game thread: applies the worker's answer to the index.
        void finish(Result argResult) {
            inFlight.erase(argResult.key);
            for (const auto& [key, file] : argResult.removed) {
                const auto known = captures.find(key);
                if (known != captures.end() && known->second.file == file) {
                    captures.erase(known);
                }
            }
            if (argResult.saved) {
                captures[argResult.key] = std::move(*argResult.saved);
            }
        }

        // Worker thread: encodes and saves one capture, removes the town's older image and trims the cache.
        Result save(Job& argJob) {
            Result result;
            result.key = keyOf(argJob.capture.folder, argJob.capture.town);
            const auto                start = Clock::now();
            std::vector<std::uint8_t> jpeg;
            LocalMapImage::Stats      stats;
            std::string               problem;
            if (!LocalMapImage::encode(argJob.pixels, GROUND, jpeg, stats, problem)) {
                spdlog::info("bgl_localmap_capture_skipped town={} reason=encode_{} spread={:.1f} alpha_min={:.2f} alpha_max={:.2f}", argJob.capture.town, problem,
                    stats.lumaSpread, stats.alphaMin, stats.alphaMax);
                return result;
            }
            const auto      encodeMs = std::chrono::duration<double, std::milli>(Clock::now() - start).count();
            auto&           capture = argJob.capture;
            const auto      folder = cacheRoot / capture.folder;
            const auto      slug = slugOf(capture.town);
            std::error_code error;
            std::filesystem::create_directories(folder, error);
            capture.file = std::format("{}.{}.jpg", slug, capture.captured);
            const nlohmann::json sidecar{{"version", SIDECAR_VERSION}, {"town", capture.town}, {"file", capture.file}, {"corners", cornersJson(capture.corners)},
                {"width", capture.width}, {"height", capture.height}, {"day", capture.day}, {"date", capture.date}, {"captured", capture.captured},
                {"facts", argJob.facts}};
            const auto text = sidecar.dump(2, ' ', false, nlohmann::json::error_handler_t::replace);
            if (error || !writeFile(folder / capture.file, jpeg.data(), jpeg.size()) || !writeFile(folder / (slug + ".json"), text.data(), text.size())) {
                std::filesystem::remove(folder / capture.file, error);
                spdlog::info("bgl_localmap_capture_skipped town={} reason=write", capture.town);
                return result;
            }
            // Older images of this town: same slug, another time.
            for (const auto& file : std::filesystem::directory_iterator(folder, error)) {
                const auto name = file.path().filename().string();
                if (name != capture.file && name.starts_with(slug + ".") && name.ends_with(".jpg")) {
                    std::filesystem::remove(file.path(), error);
                }
            }
            std::size_t    files = 0;
            std::uintmax_t bytes = 0;
            result.removed = trim(files, bytes);
            spdlog::info("bgl_localmap_capture town={} {} copy_ms={:.2f} read_ms={:.2f} wait_frames={} encode_ms={:.1f} bytes={} alpha_min={:.2f} alpha_max={:.2f} "
                         "alpha_mean={:.2f} alpha_used={} spread={:.1f} cache_files={} cache_bytes={} removed={}",
                capture.town, argJob.facts, argJob.copyMs, argJob.readMs, argJob.readFrames, encodeMs, jpeg.size(), stats.alphaMin, stats.alphaMax,
                stats.alphaMean, stats.alphaUsed, stats.lumaSpread, files, bytes, result.removed.size());
            result.saved = capture;
            return result;
        }

        // The worker: one capture at a time, each answer returned to the game thread.
        void work() {
            // WIC, which writes the JPEG, needs COM on this thread.
            const auto com = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
            if (FAILED(com) && com != RPC_E_CHANGED_MODE) {
                spdlog::warn("bgl_localmap_worker_failed reason=com");
            }
            for (;;) {
                Job job;
                {
                    std::unique_lock lock(jobMutex);
                    jobSignal.wait(lock, [] { return waiting.has_value(); });
                    job = std::move(*waiting);
                    waiting.reset();
                }
                auto result = save(job);
                ViewSupport::onGameThread([result = std::move(result)]() mutable { finish(std::move(result)); });
            }
        }

        // Hands one capture to the worker; false when one is still waiting or the worker can't start.
        bool submit(Job argJob) {
            {
                std::lock_guard lock(jobMutex);
                if (!workerStarted) {
                    try {
                        std::thread(work).detach();
                        workerStarted = true;
                    } catch (const std::system_error&) {
                        return false;
                    }
                }
                if (waiting) {
                    return false;
                }
                waiting = std::move(argJob);
            }
            jobSignal.notify_one();
            return true;
        }

        // Ends the current watch and drops any copy still on the GPU.
        void stop() {
            LocalMapImage::release(current.pending);
            phase = Phase::Idle;
        }

        // The cache folder of the playthrough being played, or empty before a load is ready.
        std::string playthroughFolder() {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            return session && !session->playthroughId.empty() ? slugOf(session->playthroughId) : std::string();
        }

        // Background Life is in use in this game: it has roster NPCs, or its page was opened since the load.
        bool inUse() {
            const auto ready = LoadEpoch::ready();
            return BglRoster::active() || (ready != 0 && pageEpoch == ready);
        }

        // A menu over the map, or one that takes the game away from it.
        bool blocked() {
            auto* ui = RE::UI::GetSingleton();
            if (!ui) {
                return true;
            }
            // The tween and fader menus are left out: they can stay in the menu stack around the map.
            for (const auto name : {RE::LoadingMenu::MENU_NAME, RE::Console::MENU_NAME, RE::MainMenu::MENU_NAME, RE::JournalMenu::MENU_NAME,
                     RE::MessageBoxMenu::MENU_NAME}) {
                if (ui->IsMenuOpen(name)) {
                    return true;
                }
            }
            return false;
        }

        // Where this task may use the immediate context: anywhere when Direct3D serialises it, else only on
        // the engine's main thread, which renders and is between frames while it runs a task. Empty when
        // neither holds; the watch then waits for a frame that does.
        const char* contextReady(void* argContext) {
            if (LocalMapImage::contextProtected(argContext)) {
                return "protected";
            }
            const auto* main = RE::Main::GetSingleton();
            if (main && main->GetMainRuntimeData().threadID == GetCurrentThreadId()) {
                return "main";
            }
            return "";
        }

        // Starts watching one opening of the map menu when Background Life is in use and the player stands in
        // a discovered town whose capture for this playthrough is missing or older than RECAPTURE_DAYS. Only
        // in-memory state is read: the places must already be read (the page opened once), never walked here.
        void begin() {
            if (!inUse()) {
                return;
            }
            if (REL::Module::IsVR()) {
                skipOnce("vr");
                return;
            }
            if (!BglPlaces::isWalked()) {
                skipOnce("places_not_read");
                return;
            }
            const auto playthrough = playthroughFolder();
            if (playthrough.empty()) {
                skipOnce("no_playthrough");
                return;
            }
            auto*       player = RE::PlayerCharacter::GetSingleton();
            const auto* cell = player ? player->GetParentCell() : nullptr;
            auto*       world = player ? player->GetWorldspace() : nullptr;
            if (!cell || cell->IsInteriorCell() || !world) {
                return;
            }
            if (player->IsInCombat()) {
                skipOnce("combat");
                return;
            }
            const auto position = player->GetPosition();
            const auto town = BglPlaces::townAt(world, position.x, position.y);
            if (!town) {
                return;
            }
            const auto* editorId = world->GetFormEditorID();
            const auto  folder = playthrough + "/" + slugOf(editorId && *editorId ? std::string(editorId) : std::format("{:08X}", world->GetFormID()));
            const auto  key = keyOf(folder, town->name);
            readIndex();
            if (!cacheReady || inFlight.contains(key)) {
                return;
            }
            const double today = gameDay();
            if (const auto known = captures.find(key); known != captures.end() && today >= known->second.day &&
                                                                today - known->second.day < BglLocalMap::RECAPTURE_DAYS) {
                spdlog::debug("bgl_localmap_fresh town={} day={:.1f} today={:.1f}", town->name, known->second.day, today);
                return;
            }
            current = {};
            current.town = town->name;
            current.folder = folder;
            current.playerX = position.x;
            current.playerY = position.y;
            current.playerZ = position.z;
            current.start = Clock::now();
            current.lastChange = current.start;
            phase = Phase::Watching;
            spdlog::info("bgl_localmap_watch town={} folder={}", current.town, current.folder);
        }

        // Reads the image's bounds from the camera; false when the view is not this town's, yet.
        bool readBounds(const RE::LocalMapCamera& argLocalCamera, RE::NiCamera& argCamera, std::uint32_t argWidth, std::uint32_t argHeight,
            LocalMapImage::Region& argRegion) {
            // Where three world points land in the target, through the engine's own projection: screen
            // coordinates run 0..1 across the whole target, with y up.
            const auto& matrix = argCamera.GetRuntimeData().worldToCam;
            // NiRect keeps its edges protected; it is four floats: left, right, top, bottom.
            static_assert(sizeof(RE::NiRect<float>) == sizeof(Port));
            Port port;
            std::memcpy(&port, &argCamera.GetRuntimeData2().port, sizeof(port));
            const float cx = argCamera.world.translate.x, cy = argCamera.world.translate.y;
            const float step = 1024.0f;
            float       u[3]{}, v[3]{}, z = 0.0f;
            const float xs[3] = {cx, cx + step, cx};
            const float ys[3] = {cy, cy, cy + step};
            for (int i = 0; i < 3; ++i) {
                if (!RE::NiCamera::WorldPtToScreenPt3(matrix, argCamera.GetRuntimeData2().port, RE::NiPoint3(xs[i], ys[i], current.playerZ), u[i], v[i], z, 1.0e-5f)) {
                    skipOnce("projection");
                    return false;
                }
            }
            // screen = A * (world - centre) + screen(centre); A's columns are the screen steps of +x and +y.
            const double a = (u[1] - u[0]) / step, c = (v[1] - v[0]) / step, b = (u[2] - u[0]) / step, d = (v[2] - v[0]) / step;
            const double det = a * d - b * c;
            if (!std::isfinite(det) || std::abs(det) < 1.0e-14) {
                skipOnce("projection_flat");
                return false;
            }
            // The rendered part of the target, in pixels; row 0 is the top, where screen y is 1.
            const auto clampTo = [](float argValue, std::uint32_t argMax) {
                return static_cast<std::uint32_t>(std::clamp(std::lround(argValue * static_cast<float>(argMax)), 0l, static_cast<long>(argMax)));
            };
            argRegion = {clampTo(port.left, argWidth), clampTo(1.0f - port.top, argHeight), clampTo(port.right, argWidth), clampTo(1.0f - port.bottom, argHeight)};
            if (argRegion.right <= argRegion.left || argRegion.bottom <= argRegion.top) {
                skipOnce("port");
                return false;
            }
            const auto worldAt = [&](std::uint32_t argPx, std::uint32_t argPy, double& argX, double& argY) {
                const double su = static_cast<double>(argPx) / argWidth - u[0];
                const double sv = 1.0 - static_cast<double>(argPy) / argHeight - v[0];
                argX = cx + (d * su - b * sv) / det;
                argY = cy + (-c * su + a * sv) / det;
            };
            auto& corners = current.corners;
            worldAt(argRegion.left, argRegion.top, corners.nwX, corners.nwY);
            worldAt(argRegion.right, argRegion.top, corners.neX, corners.neY);
            worldAt(argRegion.left, argRegion.bottom, corners.swX, corners.swY);
            const double seX = corners.neX + corners.swX - corners.nwX, seY = corners.neY + corners.swY - corners.nwY;
            current.span = static_cast<float>(std::hypot(corners.neX - corners.nwX, corners.neY - corners.nwY));
            current.northUp = d > std::abs(b);
            const auto xMin = (std::min)({corners.nwX, corners.neX, corners.swX, seX}), xMax = (std::max)({corners.nwX, corners.neX, corners.swX, seX});
            const auto yMin = (std::min)({corners.nwY, corners.neY, corners.swY, seY}), yMax = (std::max)({corners.nwY, corners.neY, corners.swY, seY});
            current.cells = {static_cast<int>(std::floor(xMin / CELL)), static_cast<int>(std::floor(yMin / CELL)), static_cast<int>(std::floor(xMax / CELL)),
                static_cast<int>(std::floor(yMax / CELL))};
            if (!std::isfinite(current.span) || current.span > MAX_SPAN) {
                skipOnce("span");
                return false;
            }
            spdlog::debug("bgl_localmap_bounds town={} span={:.0f} extent_min=({:.0f},{:.0f}) extent_max=({:.0f},{:.0f}) rotation={:.3f}", current.town,
                current.span, argLocalCamera.minExtent.x, argLocalCamera.minExtent.y, argLocalCamera.maxExtent.x, argLocalCamera.maxExtent.y,
                argLocalCamera.zRotation);
            // A close zoom, or a view panned away from the player, waits for the next change of the camera.
            return current.span >= BglLocalMap::MIN_SPAN && std::hypot(cx - current.playerX, cy - current.playerY) <= BglLocalMap::MAX_CAMERA_OFFSET;
        }

        // Watching: waits for the local map camera to change and then stay still, then copies the image.
        void watchCamera(Clock::time_point argNow) {
            auto* ui = RE::UI::GetSingleton();
            auto  menu = ui ? ui->GetMenu<RE::MapMenu>() : nullptr;
            if (!menu) {
                stop();
                return;
            }
            // CommonLibSSE-NG has no VR layout for the map menu's runtime data and returns null there.
            auto* mapData = menu->GetRuntimeData();
            auto* localCamera = mapData ? mapData->localMapMenu.localCullingProcess.GetLocalMapCamera() : nullptr;
            auto* camera = localCamera ? localCamera->camera.get() : nullptr;
            if (!camera) {
                skipOnce("no_camera");
                stop();
                return;
            }
            const auto&                frustum = camera->GetRuntimeData2().viewFrustum;
            const std::array<float, 7> signature{camera->world.translate.x, camera->world.translate.y, frustum.fLeft, frustum.fRight, frustum.fTop,
                frustum.fBottom, localCamera->zRotation};
            if (!current.haveSignature) {
                // The camera as the menu opened; the engine moves it when it draws the local map.
                current.signature = signature;
                current.haveSignature = true;
                return;
            }
            bool moved = false;
            for (std::size_t i = 0; i < signature.size(); ++i) {
                moved = moved || !(std::abs(signature[i] - current.signature[i]) <= STILL);
            }
            if (moved) {
                current.signature = signature;
                current.changed = true;
                current.lastChange = argNow;
                return;
            }
            if (!current.changed || argNow - current.lastChange < std::chrono::milliseconds(BglLocalMap::SETTLE_MS)) {
                return;
            }
            auto* renderer = RE::BSGraphics::Renderer::GetRendererDataSingleton();
            if (!renderer || !renderer->forwarder || !renderer->context) {
                skipOnce("no_renderer");
                stop();
                return;
            }
            const char* access = contextReady(renderer->context);
            if (!*access) {
                current.threadWaited = true;
                return;
            }
            // The render target the menu's image is drawn from, when it names one of the local map's.
            using Target = RE::RENDER_TARGETS::RENDER_TARGET;
            const auto named = mapData->localMapMenu.GetRuntimeData().unk303A0.renderTarget;
            current.target = named == Target::kLOCAL_MAP || named == Target::kLOCAL_MAP_SWAP ? named : static_cast<std::uint32_t>(Target::kLOCAL_MAP);
            current.source = current.target == named ? "menu" : "default";
            void*         texture = renderer->renderTargets[current.target].texture;
            std::uint32_t width = 0, height = 0;
            if (!texture || !LocalMapImage::size(texture, width, height)) {
                skipOnce("no_target");
                stop();
                return;
            }
            LocalMapImage::Region region;
            if (!readBounds(*localCamera, *camera, width, height, region)) {
                current.changed = false;
                return;
            }
            const auto  start = Clock::now();
            std::string problem;
            if (!LocalMapImage::copy(renderer->forwarder, renderer->context, texture, region, current.pending, problem)) {
                skipOnce("copy_" + problem);
                stop();
                return;
            }
            current.copyMs = std::chrono::duration<double, std::milli>(Clock::now() - start).count();
            current.access = access;
            current.readFrames = 0;
            phase = Phase::Reading;
        }

        // Reading: maps the copy without waiting; once it is there, hands it to the worker.
        void readBack() {
            auto* renderer = RE::BSGraphics::Renderer::GetRendererDataSingleton();
            if (!renderer || !renderer->context) {
                stop();
                return;
            }
            if (!*contextReady(renderer->context)) {
                return;
            }
            const auto            start = Clock::now();
            LocalMapImage::Pixels pixels;
            std::string           problem;
            const auto            outcome = LocalMapImage::read(renderer->context, current.pending, pixels, problem);
            if (outcome == LocalMapImage::Read::NotReady) {
                if (++current.readFrames > BglLocalMap::MAX_READ_FRAMES) {
                    skipOnce("gpu_wait");
                    stop();
                }
                return;
            }
            if (outcome == LocalMapImage::Read::Failed) {
                skipOnce("read_" + problem);
                stop();
                return;
            }
            Job job;
            job.capture.town = current.town;
            job.capture.folder = current.folder;
            job.capture.day = gameDay();
            job.capture.date = gameDate();
            job.capture.corners = current.corners;
            job.capture.width = static_cast<int>(pixels.width);
            job.capture.height = static_cast<int>(pixels.height);
            job.capture.captured = static_cast<std::int64_t>(std::time(nullptr));
            job.facts = std::format("folder={} target={} source={} access={} format={} size={}x{} span={:.0f} cells={},{}..{},{} north_up={}", current.folder,
                current.target, current.source, current.access, pixels.format, pixels.width, pixels.height, current.span, current.cells[0], current.cells[1],
                current.cells[2], current.cells[3], current.northUp);
            job.copyMs = current.copyMs;
            job.readMs = std::chrono::duration<double, std::milli>(Clock::now() - start).count();
            job.readFrames = current.readFrames;
            job.pixels = std::move(pixels);
            const auto key = keyOf(current.folder, current.town);
            stop();
            if (submit(std::move(job))) {
                inFlight.insert(key);
            } else {
                skipOnce("worker_busy");
            }
        }

        // A task queued from here can run in the same dispatch, before the camera or GPU advances.
        // Leave one ticket for a later input batch instead, even when the map is blocked.
        void poll(std::uint64_t argWatch) {
            if (argWatch != watchId || phase == Phase::Idle) {
                return;
            }
            const auto now = Clock::now();
            const auto* player = RE::PlayerCharacter::GetSingleton();
            if (now - current.start > std::chrono::seconds(BglLocalMap::WATCH_SECONDS) || (player && player->IsInCombat())) {
                if (current.threadWaited) {
                    skipOnce("thread");
                }
                stop();
                return;
            }
            if (blocked()) {
                // Read only once the map is alone again and the camera has stayed still since.
                current.lastChange = now;
            } else if (phase == Phase::Watching) {
                watchCamera(now);
            } else {
                readBack();
            }
            if (phase != Phase::Idle) {
                pendingPoll.store(argWatch);
            }
        }
    }

    void BglLocalMap::onMapMenu(bool argOpening) {
        ViewSupport::onGameThread([argOpening]() {
            // Every open and close ends the last watch; an open in a town starts a new one.
            ++watchId;
            pendingPoll.store(0);
            stop();
            if (!argOpening) {
                return;
            }
            begin();
            if (phase != Phase::Idle) {
                poll(watchId);
            }
        });
    }

    // Input can arrive off-thread. Claim one ticket and let the game task check for close or reopen.
    void BglLocalMap::onInputBatch() {
        if (pendingPoll.load() == 0) {
            return;
        }
        if (const auto watch = pendingPoll.exchange(0)) {
            ViewSupport::onGameThread([watch]() { poll(watch); });
        }
    }

    void BglLocalMap::onPageOpened() {
        // Background Life is in use for this load from now on.
        pageEpoch = LoadEpoch::ready();
    }

    std::string BglLocalMap::payload() {
        // The captures of the playthrough being played, the newest one per town name; the page keeps only
        // those of towns it shows. Another save's captures, with its fog of war, are never sent.
        readIndex();
        const auto                                      prefix = playthroughFolder() + "/";
        std::unordered_map<std::string, const Capture*> newest;
        for (const auto& [key, capture] : captures) {
            if (prefix.size() <= 1 || !capture.folder.starts_with(prefix)) {
                continue;
            }
            auto& slot = newest[capture.town];
            if (!slot || slot->captured < capture.captured) {
                slot = &capture;
            }
        }
        auto maps = nlohmann::json::array();
        for (const auto& [town, found] : newest) {
            const auto& capture = *found;
            auto        entry = cornersJson(capture.corners);
            entry["town"] = town;
            entry["src"] = std::string(CACHE_URL) + capture.folder + "/" + capture.file;
            entry["w"] = capture.width;
            entry["h"] = capture.height;
            entry["day"] = std::round(capture.day * 100.0) / 100.0;
            entry["date"] = capture.date;
            maps.push_back(std::move(entry));
        }
        const nlohmann::json data{{"now", {{"day", std::round(gameDay() * 100.0) / 100.0}, {"date", gameDate()}}}, {"maps", std::move(maps)}};
        return data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
    }
}
