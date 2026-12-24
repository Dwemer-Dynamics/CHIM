// Installs the server halves of CHIM plugins from the mod folders. At kDataLoaded the plugin folders
// are scanned on a background thread (PluginScan). Each time a compatible server reports
// capabilities.plugin_sync, the scan is sent (POST plugins/sync); the folders the server asks for
// are uploaded in 1 MiB chunks and installed, one plugin at a time, on this class's own worker, never
// on the ordered request queue. The outcome fills a status cache, is logged and shown in the HUD or compatibility dialog.
// A reconnect or a lost link cancels the running upload; the next sync resumes it. The protocol is
// docs/plugins/sync.md. The answer's removed list becomes CHIM_PluginRemoved, sent once per removal.
// A failed upload is reported to POST plugins/sync/problem, so Server Plugins shows it. The game's own state files
// (installed versions, announced removals, the hash cache) live in the SKSE log folder, out of the mod folders.
// Once per game load, each enabled plugin whose manifest names a load_script has <load_script>.OnChimGameLoaded() called.

#pragma once

#include "features/plugins/PluginScan.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <condition_variable>
#include <cstdint>
#include <functional>
#include <map>
#include <mutex>
#include <optional>
#include <set>
#include <stop_token>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    // The one plugin sync of chim.dll. Public methods are safe from any thread unless noted.
    class PluginSync {
    public:
        static constexpr int  SYNC_PROTOCOL = 1;
        static constexpr auto CAPABILITY = "plugin_sync";
        static constexpr auto PLUGINS_FOLDER = "Data/CHIM/Plugins";
        static constexpr auto HASH_CACHE_FILE = "chim_plugin_hashes.json";
        static constexpr std::size_t CHUNK_BYTES = 1024 * 1024;
        // Most plugin HUD lines (installed, updated or a problem) after the summary; the rest become one "more" line.
        static constexpr std::size_t MAX_DETAIL_LINES = 5;
        // Most HUD lines kept while no game is on screen; the oldest are dropped first.
        static constexpr std::size_t MAX_PENDING_LINES = 2 * (MAX_DETAIL_LINES + 2);
        // The last version this game saw running for each mod plugin, so a new install can say "updated to". In the SKSE
        // log folder.
        static constexpr auto INSTALLED_VERSIONS_FILE = "chim_plugins_installed.json";
        // Removals already announced, so each is sent once across game sessions. In the SKSE log folder.
        static constexpr auto REMOVED_SENT_FILE = "chim_plugins_removed.json";
        static constexpr std::size_t MAX_REMOVED = 256;
        // Status codes of the sync.md state table.
        static constexpr int PENDING_STATUS = 1;
        static constexpr int ENABLED_STATUS = 2;
        static constexpr int STATUS_INCOMPATIBLE = 4;
        static constexpr int STATUS_FAILED = 5;

        // What the current connection's health answer said about plugin sync.
        enum class ServerSupport {
            // No usable answer: offline, malformed or not compatible. No sync request is sent.
            Unknown,
            // A compatible or legacy server without the capability: every scanned plugin is server_too_old.
            Missing,
            Available,
        };

        // Returns the shared instance. It lives for the whole process and is never destroyed.
        static PluginSync& get();

        // Plugin load, main thread: keeps the SKSE load interface, which answers whether an SKSE plugin is loaded.
        void install(const SKSE::LoadInterface* argSkse);

        // Game thread at kDataLoaded: collects the loaded plugin names and starts the worker, which scans the
        // folders first. A second call does nothing.
        void startScan();

        // After every kept health answer, without the handshake lock. argGeneration is the handshake generation
        // the answer belongs to. A new generation with the capability starts one sync; any running sync stops.
        void onHandshake(std::uint64_t argGeneration, ServerSupport argSupport, std::string argWarning, bool argIncompatible);

        // The socket dropped or the API went down: stops the running sync at the next request boundary.
        void onConnectionLost();

        // Game thread: the loading menu closed. HUD lines kept while no game was shown are shown now.
        void onLoadingFinished();

        // Called after load setup too, since a new game can start after the loading screen closes.
        void queueCompatibilityNotice();

        // Game thread: read the current failure at display time. An empty callback withdraws it.
        void setConnectionWarning(std::function<std::string()> argWarning);

        // Retry once the previous dialog or game menu has relinquished the screen.
        void pollCompatibilityNotice();
        bool noticePending() const { return compatibilityPending.load(); }

        // The cached GetPluginStatus code of argId: 0 when unknown, else the sync.md state code.
        int statusCode(const std::string& argId) const;

        // The version the status cache holds for argId, or "".
        std::string version(const std::string& argId) const;

        // The value of setting argKey of argId from the last sync answer or status push, or nothing.
        std::optional<nlohmann::json> setting(const std::string& argId, const std::string& argKey) const;

        // Socket thread: a status push ({"type": "plugins.status", "status": {...}, "settings": {...}, "changed":
        // {id: [names]}}) from the server. Merges it into the caches, shows a HUD line for each plugin that turned
        // failed, sends CHIM_Plugin_<snake>_SettingsChanged for each plugin a save changed and sends CHIM_PluginsReady.
        void onStatusPush(const nlohmann::json& argData);

        // Any thread: while a game is loaded, sends CHIM_PluginRemoved (strArg = plugin id) for each removal of the
        // last sync answer not sent before, and remembers it in REMOVED_SENT_FILE. Does nothing without a loaded game.
        void sendRemovedEvents();

        // The global Papyrus function a manifest's load_script names, called with no arguments.
        static constexpr auto LOAD_HOOK_FUNCTION = "OnChimGameLoaded";

        // Any thread: while a game is loaded, calls <load_script>.OnChimGameLoaded() on the game thread for each scanned
        // plugin with a load_script whose cached status is enabled, at most once per plugin and load. Called when a
        // load is ready and after every status cache change, because the sync status may arrive after the load.
        void callLoadHooks();

    private:
        // Why one plugin's upload stopped, or nothing when it finished.
        struct UploadOutcome {
            bool        cancelled = false;
            std::string failure;
            nlohmann::json status;
        };

        PluginSync() = default;

        // Worker: scans once, then runs one sync for each new generation until the process ends.
        void run(PluginScanInput argInput);

        // Worker: one whole sync for argGeneration: request, uploads, installs and the report.
        void runSync(std::uint64_t argGeneration, std::stop_token argStop);

        // Worker: sends the sync request on the ordered queue and waits for its answer, or nothing when it
        // was cancelled.
        std::optional<ApiResponse> sendSyncRequest(std::uint64_t argGeneration, std::stop_token argStop);

        // Worker: the generated list, every file the server asks for, then the install request.
        UploadOutcome uploadPlugin(const ScannedPlugin& argPlugin, std::uint64_t argGeneration, std::stop_token argStop);

        // Worker: one file in chunks from offset 0, resuming from the server's received count on 409 and
        // sending the whole file once more after a 422. Empty on success, "cancelled", or a failure detail.
        std::string uploadFile(const std::string& argBasePath, const PluginFile& argFile, std::uint64_t argGeneration, std::stop_token argStop);

        // Worker: sends one request with the retry rule for 5xx and no answer (after 1, 2 and 4 seconds). The
        // answer of the last attempt is returned; status 0 with error "cancelled" when stopped.
        ApiResponse sendWithRetry(const std::function<ApiResponse()>& argSend, std::uint64_t argGeneration, std::stop_token argStop);

        // True while argGeneration is still the current handshake generation with the capability.
        bool isCurrent(std::uint64_t argGeneration, std::stop_token argStop) const;

        // Worker: sends one problem report for argPlugin (reason upload_failed) and logs the answer. One attempt.
        void sendProblem(const ScannedPlugin& argPlugin, const std::string& argDetail, std::stop_token argStop);

        // Worker: fills the status cache from argStatus entries, logs the totals and shows the HUD lines. argInstalled
        // holds the ids this sync uploaded and installed, which get an "installed" or "updated to" line.
        void report(std::stop_token argStop, const nlohmann::json& argStatus, bool argSyncFailed, const std::set<std::string>& argInstalled = {});

        // Under mutex: argLine when it is new for argId in this game session, else "". Remembers it as shown.
        std::string takeNotice(const std::string& argId, const std::string& argLine);

        // Under mutex: reads INSTALLED_VERSIONS_FILE the first time it is needed.
        void loadInstalledVersions();

        // Under mutex: writes installedVersions to INSTALLED_VERSIONS_FILE, or logs why it could not.
        void saveInstalledVersions() const;

        // Replaces the settings of each plugin in argSettings ({"<id>": {"<key>": value}}). Locks mutex itself.
        void mergeSettings(const nlohmann::json& argSettings);

        // Worker: keeps the answer's removed list ([{id, version, since}]) and forgets sent removals it no longer lists,
        // so a later removal of the same plugin (a new since) is announced again.
        void noteRemoved(const nlohmann::json& argRemoved);

        // Under mutex: reads REMOVED_SENT_FILE the first time it is needed.
        void loadRemovedSent();

        // Under mutex: writes removedSent to REMOVED_SENT_FILE, or logs why it could not.
        void saveRemovedSent() const;

        // Sends CHIM_PluginsReady with the number of enabled plugins in the status cache.
        void announceReady();

        // Shows argLines on the HUD now when a game is on screen, else keeps them for onLoadingFinished().
        void showLines(std::vector<std::string> argLines);

        const SKSE::LoadInterface* skse = nullptr;

        mutable std::mutex      mutex;
        std::condition_variable wakeUp;
        std::thread             worker;
        bool                    started = false;
        std::vector<ScannedPlugin> plugins;
        // Under mutex: the newest handshake generation and what it said; handledGeneration is the last one acted on.
        std::uint64_t           requestedGeneration = 0;
        ServerSupport           requestedSupport = ServerSupport::Unknown;
        std::uint64_t           handledGeneration = 0;
        // Under mutex: stops the running sync; replaced for every new sync.
        std::stop_source        runningStop;
        // Under mutex: id to the last status object from the server or the game.
        std::map<std::string, nlohmann::json> statusCache;
        // Under mutex: id to its settings object from the last sync answer or status push.
        std::map<std::string, nlohmann::json> settingsCache;
        // Under mutex: HUD lines waiting for a game on screen.
        std::vector<std::string> pendingLines;
        // Under mutex: the last summary line shown and each plugin's last line, so a reconnect with the same
        // outcome stays quiet and each plugin gets one line per outcome in a game session.
        std::string             lastSummary;
        std::map<std::string, std::string> shownNotices;
        // Under mutex: id to the last version seen running, from INSTALLED_VERSIONS_FILE.
        std::map<std::string, std::string> installedVersions;
        bool                    installedLoaded = false;
        bool                    hudReady = false;
        // Game thread only, except the input fallback reads the pending flag.
        std::atomic<bool> compatibilityPending{false};
        std::function<std::string()> connectionWarning;
        std::uint64_t warningEpoch = 0;
        // Under mutex: track the release and plugin results independently.
        std::string versionWarning;
        bool protocolMismatch = false;
        bool reportReady = false;
        std::vector<std::string> pluginIssues;
        std::string lastVersionWarning;
        std::string lastPluginWarning;
        // Under mutex: (id, since) pairs the last sync answer listed as removed, and the pairs already announced.
        std::vector<std::pair<std::string, std::string>> removedListed;
        std::set<std::pair<std::string, std::string>>    removedSent;
        bool                    removedLoaded = false;
        // Under mutex: the ready load epoch the load hooks were called for, and the plugin ids called in it.
        std::uint64_t           loadHookEpoch = 0;
        std::set<std::string>   loadHooksCalled;
    };
}
