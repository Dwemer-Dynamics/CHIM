// The editor IDs of factions and locations, read from the plugin files. The game drops most editor IDs at load, so
// TESFaction and BGSLocation return an empty GetFormEditorID() unless a mod such as po3 Tweaks keeps them. The
// faction and location exports use these when the game has none, so the server still gets editor_id.
//
// The files are read with skqe on a worker thread (NavmeshLinks::readEditorIds) and the result is cached in the SKSE
// log folder, keyed by the load order and each plugin's size and time, like the navmesh cache (BglNavGraph). Until
// the worker is done, and for any form it does not know, lookups return an empty string.
#pragma once

#include <atomic>
#include <cstdint>
#include <filesystem>
#include <functional>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <thread>
#include <unordered_map>
#include <vector>

namespace chim {
    // Single shared service. start() runs on the game thread, the lookups on any thread, the reading on its worker.
    class PluginEditorIds {
    public:
        // The editor ID cache, in the SKSE log folder.
        static constexpr auto          CACHE_FILE = "chim_editor_ids.bin";
        static constexpr std::uint32_t CACHE_VERSION = 1;
        // Bound of a cache file, so a damaged one is refused rather than read past.
        static constexpr std::uint32_t MAX_CACHE_ENTRIES = 1000000;

        // Returns the shared service.
        static PluginEditorIds& get();

        // Game thread, kDataLoaded: lists the load order and starts the worker, which reads the editor IDs from the
        // cache or the plugin files. A second call does nothing.
        void start();

        // Any thread: the editor ID of a faction or location in its winning plugin file, or "" when not read (yet).
        const char* factionEditorId(std::uint32_t argFormId) const;
        const char* locationEditorId(std::uint32_t argFormId) const;

        // Any thread: true once the worker is done, whether it read the IDs or not (also when start() found no data).
        bool isFinished() const;

        // Game thread: runs argWork now when the worker is done, else queues it on the game thread for when it is.
        // The automatic exports wait on this, so they never send records before the editor IDs are known.
        void whenFinished(std::function<void()> argWork);

    private:
        PluginEditorIds() = default;

        using EditorIdMap = std::unordered_map<std::uint32_t, std::string>;

        struct Input {
            std::vector<std::string>                                                  pluginNames;
            std::vector<std::filesystem::path>                                        pluginPaths;
            // Loaded plugins by lower-case name: base and mask of their runtime FormIDs.
            std::unordered_map<std::string, std::pair<std::uint32_t, std::uint32_t>> slots;
            std::optional<std::filesystem::path>                                      cacheFile;
        };

        // The worker: fills the maps from the cache or the files, then publishes them and logs the coverage.
        void run(std::stop_token argStop, Input argInput);

        // Game thread: logs how many factions and locations have no editor ID in the game and how many of those the
        // files give.
        void logCoverage() const;

        // Any thread: marks the worker done and queues the work that waited on it (whenFinished) on the game thread.
        void finish();

        mutable std::mutex mutex;
        bool               started = false;
        std::jthread       worker;
        // Under mutex: whether finish() ran, and the work waiting for it.
        bool                               finished = false;
        std::vector<std::function<void()>> waiting;

        // Written by the worker before ready is set, and never changed after; read only once ready is true.
        std::atomic<bool> ready = false;
        EditorIdMap       factions;
        EditorIdMap       locations;
    };
}
