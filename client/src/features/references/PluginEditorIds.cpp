// Faction and location editor IDs from the plugin files, read on a worker thread and cached. See PluginEditorIds.h.
#include "features/references/PluginEditorIds.h"
#include "features/bgl/NavmeshLinks.h"
#include "skyrim/GameTask.h"
#include "skyrim/PluginForms.h"

#include <chrono>
#include <format>
#include <fstream>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;

        constexpr std::uint32_t CACHE_MAGIC = 0x4449'4543;  // "CEID"

        double millisecondsSince(Clock::time_point argStart) {
            return std::chrono::duration<double, std::milli>(Clock::now() - argStart).count();
        }

        // The cache key: FNV-1a (64 bits) of each plugin's name, size and time in load order, as the navmesh cache
        // keys its file. Not a security hash. Nothing when a file cannot be read, so the IDs are read again and not saved.
        std::optional<std::uint64_t> cacheKey(const std::vector<std::string>& argNames, const std::vector<std::filesystem::path>& argPaths) {
            std::uint64_t hash = 0xcbf29ce484222325ull;
            for (std::size_t index = 0; index < argPaths.size(); ++index) {
                std::error_code error;
                const auto      size = std::filesystem::file_size(argPaths[index], error);
                if (error) {
                    return std::nullopt;
                }
                const auto time = std::filesystem::last_write_time(argPaths[index], error);
                if (error) {
                    return std::nullopt;
                }
                for (const unsigned char character : std::format("{}|{}|{};", NavmeshLinks::lowerName(argNames[index]), size, time.time_since_epoch().count())) {
                    hash = (hash ^ character) * 0x100000001b3ull;
                }
            }
            return hash;
        }

        // Reads the cache file into argFactions and argLocations; false when it is missing, damaged, of another
        // version or of another load order.
        bool readCache(const std::filesystem::path& argFile, std::uint64_t argKey, std::unordered_map<std::uint32_t, std::string>& argFactions,
            std::unordered_map<std::uint32_t, std::string>& argLocations) {
            std::ifstream file(argFile, std::ios::binary);
            if (!file) {
                return false;
            }
            const auto    read = [&file](auto& argValue) { return static_cast<bool>(file.read(reinterpret_cast<char*>(&argValue), sizeof(argValue))); };
            std::uint32_t magic = 0;
            std::uint32_t version = 0;
            std::uint64_t key = 0;
            std::uint32_t factionCount = 0;
            std::uint32_t locationCount = 0;
            if (!read(magic) || !read(version) || !read(key) || !read(factionCount) || !read(locationCount) || magic != CACHE_MAGIC
                || version != PluginEditorIds::CACHE_VERSION || key != argKey || factionCount > PluginEditorIds::MAX_CACHE_ENTRIES
                || locationCount > PluginEditorIds::MAX_CACHE_ENTRIES) {
                return false;
            }
            for (auto [target, count] : {std::pair{&argFactions, factionCount}, std::pair{&argLocations, locationCount}}) {
                for (std::uint32_t entry = 0; entry < count; ++entry) {
                    std::uint32_t id = 0;
                    std::uint32_t length = 0;
                    if (!read(id) || !read(length) || length == 0 || length > NavmeshLinks::MAX_EDITOR_ID_BYTES) {
                        return false;
                    }
                    std::string editorId(length, '\0');
                    if (!file.read(editorId.data(), length)) {
                        return false;
                    }
                    (*target)[id] = std::move(editorId);
                }
            }
            return true;
        }

        // Writes the cache file whole under another name first, so a failed write never leaves a damaged cache.
        void writeCache(const std::filesystem::path& argFile, std::uint64_t argKey, const std::unordered_map<std::uint32_t, std::string>& argFactions,
            const std::unordered_map<std::uint32_t, std::string>& argLocations) {
            const auto partial = std::filesystem::path(argFile).concat(".part");
            {
                std::ofstream file(partial, std::ios::binary | std::ios::trunc);
                const auto    write = [&file](const auto& argValue) { file.write(reinterpret_cast<const char*>(&argValue), sizeof(argValue)); };
                write(CACHE_MAGIC);
                write(PluginEditorIds::CACHE_VERSION);
                write(argKey);
                write(static_cast<std::uint32_t>(argFactions.size()));
                write(static_cast<std::uint32_t>(argLocations.size()));
                for (const auto* source : {&argFactions, &argLocations}) {
                    for (const auto& [id, editorId] : *source) {
                        write(id);
                        write(static_cast<std::uint32_t>(editorId.size()));
                        file.write(editorId.data(), static_cast<std::streamsize>(editorId.size()));
                    }
                }
                if (!file) {
                    spdlog::warn("editor_ids_cache_failed reason=write file={}", argFile.string());
                    return;
                }
            }
            std::error_code error;
            std::filesystem::rename(partial, argFile, error);
            if (error) {
                spdlog::warn("editor_ids_cache_failed reason=rename error={}", error.message());
                std::filesystem::remove(partial, error);
            }
        }

        // The editor ID of argFormId in argMap, or "".
        const char* find(const std::unordered_map<std::uint32_t, std::string>& argMap, std::uint32_t argFormId) {
            const auto found = argMap.find(argFormId);
            return found != argMap.end() ? found->second.c_str() : "";
        }
    }

    PluginEditorIds& PluginEditorIds::get() {
        // Heap allocated and never deleted, like the other shared services: its worker may still run at exit.
        static auto* instance = new PluginEditorIds();
        return *instance;
    }

    void PluginEditorIds::start() {
        // Only the load order is read here, on the game thread; the files are read on the worker.
        {
            std::lock_guard lock(mutex);
            if (started) {
                return;
            }
            started = true;
        }
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            spdlog::warn("editor_ids_unavailable reason=no_data_handler");
            finish();
            return;
        }
        Input input;

        // The load order, with where each plugin's records land in the running game (as BglNavGraph lists it).
        std::error_code error;
        const auto      dataFolder = std::filesystem::current_path(error) / "Data";
        for (auto* file : data->files) {
            if (!file || error) {
                continue;
            }
            const std::string name(file->GetFilename());
            const auto        probe = PluginForms::formId(*data, 0xFFF, name);
            if (probe == 0) {
                continue;
            }
            const bool light = (probe >> 24) == 0xFE;
            input.slots[NavmeshLinks::lowerName(name)] = light ? std::pair{probe & 0xFFFFF000u, 0xFFFu} : std::pair{probe & 0xFF000000u, 0xFFFFFFu};
            input.pluginNames.push_back(name);
            input.pluginPaths.push_back(dataFolder / name);
        }
        if (const auto logDirectory = SKSE::log::log_directory()) {
            input.cacheFile = *logDirectory / CACHE_FILE;
        }
        worker = std::jthread([this, input = std::move(input)](std::stop_token argStop) mutable { run(argStop, std::move(input)); });
    }

    void PluginEditorIds::run(std::stop_token argStop, Input argInput) {
        // A cache of the same plugins, sizes and times is used as it is; otherwise every plugin is read and the cache saved.
        const auto began = Clock::now();
        const auto key = cacheKey(argInput.pluginNames, argInput.pluginPaths);
        if (key && argInput.cacheFile && readCache(*argInput.cacheFile, *key, factions, locations)) {
            spdlog::info("editor_ids_cached factions={} locations={} ms={:.0f}", factions.size(), locations.size(), millisecondsSince(began));
        } else {
            factions.clear();
            locations.clear();
            std::vector<NavmeshLinks::Plugin>                       plugins;
            std::unordered_map<std::string, NavmeshLinks::LoadSlot> slots;
            for (std::size_t index = 0; index < argInput.pluginNames.size(); ++index) {
                plugins.push_back({argInput.pluginNames[index], argInput.pluginPaths[index]});
            }
            for (const auto& [name, slot] : argInput.slots) {
                slots[name] = {slot.first, slot.second};
            }
            auto result = NavmeshLinks::readEditorIds(plugins, slots, argStop);
            if (result.stopped) {
                return;
            }
            factions = std::move(result.factions);
            locations = std::move(result.locations);
            spdlog::info("editor_ids_read plugins={} failed_plugins={} failed_records={} factions={} locations={} ms={:.0f}", result.pluginsRead,
                result.pluginsFailed, result.recordsFailed, factions.size(), locations.size(), millisecondsSince(began));
            if (key && argInput.cacheFile && result.pluginsFailed == 0 && result.recordsFailed == 0) {
                writeCache(*argInput.cacheFile, *key, factions, locations);
            }
        }
        ready.store(true, std::memory_order_release);

        // The coverage is counted on the game thread, which owns the forms.
        if (!GameTask::add(SKSE::GetTaskInterface(), [this]() { logCoverage(); })) {
            spdlog::warn("editor_ids_coverage_skipped reason=no_task_interface");
        }
        finish();
    }

    void PluginEditorIds::finish() {
        // The waiting work is taken under the lock, so whenFinished() never queues work that is not run.
        std::vector<std::function<void()>> work;
        {
            std::lock_guard lock(mutex);
            finished = true;
            work.swap(waiting);
        }
        for (auto& item : work) {
            if (!GameTask::add(SKSE::GetTaskInterface(), std::move(item))) {
                spdlog::warn("editor_ids_waiting_work_skipped reason=no_task_interface");
            }
        }
    }

    bool PluginEditorIds::isFinished() const {
        std::lock_guard lock(mutex);
        return finished;
    }

    void PluginEditorIds::whenFinished(std::function<void()> argWork) {
        // Runs outside the lock, since the work may call back into this service.
        {
            std::lock_guard lock(mutex);
            if (!finished) {
                waiting.push_back(std::move(argWork));
                return;
            }
        }
        argWork();
    }

    void PluginEditorIds::logCoverage() const {
        // "Before" is the game's own editor ID, "after" adds the files' one; only stable forms are exported.
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return;
        }
        std::size_t factionCount = 0;
        std::size_t factionsEmpty = 0;
        std::size_t factionsFilled = 0;
        for (const auto* faction : data->GetFormArray<RE::TESFaction>()) {
            if (!faction || faction->IsDynamicForm()) {
                continue;
            }
            factionCount++;
            const auto* own = faction->GetFormEditorID();
            if (!own || !*own) {
                factionsEmpty++;
                factionsFilled += *factionEditorId(faction->GetFormID()) != '\0';
            }
        }
        std::size_t locationCount = 0;
        std::size_t locationsEmpty = 0;
        std::size_t locationsFilled = 0;
        for (const auto* location : data->GetFormArray<RE::BGSLocation>()) {
            if (!location || location->IsDynamicForm()) {
                continue;
            }
            locationCount++;
            const auto* own = location->GetFormEditorID();
            if (!own || !*own) {
                locationsEmpty++;
                locationsFilled += *locationEditorId(location->GetFormID()) != '\0';
            }
        }
        spdlog::info("editor_ids_coverage factions={} factions_game_empty={} factions_from_files={} locations={} locations_game_empty={} locations_from_files={}",
            factionCount, factionsEmpty, factionsFilled, locationCount, locationsEmpty, locationsFilled);
    }

    const char* PluginEditorIds::factionEditorId(std::uint32_t argFormId) const {
        // Nothing until the worker has published the map.
        return ready.load(std::memory_order_acquire) ? find(factions, argFormId) : "";
    }

    const char* PluginEditorIds::locationEditorId(std::uint32_t argFormId) const {
        // Nothing until the worker has published the map.
        return ready.load(std::memory_order_acquire) ? find(locations, argFormId) : "";
    }
}
