// Faction export (Send All Factions): sends every TESFaction of the load order, all plugins, to the
// server's faction catalog, so the Factions page lists factions no registered NPC belongs to yet. Each
// record carries what npc.add sends for a membership (rid, owning plugin, display name, vendor flag)
// plus the editor ID when the game or its plugin file (PluginEditorIds) gives it. Started from the CHIM MCM, which waits on the page for
// the final message, or automatically once per load order when the server's sync-status says the
// catalog needs it. Replaces the previous CHIM plugin's sendAllfactions and sendFactionFast
// (AIAgentPapyrusFunctions.psc, Plugin/Papyrus.cpp), with acknowledged batches instead of log lines.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    // Single shared export. Every public method runs on the game thread; uploads run on the ApiClient
    // worker and hand their answers back to the game thread, so the export's state is only touched there.
    class FactionExport {
    public:
        static constexpr auto BATCH_PATH = "/api/v1/factions/batch";
        // Answers whether the catalog needs a full export: never fully exported, or the plugin manifest
        // changed since the last complete one (a batch with final true).
        static constexpr auto SYNC_STATUS_PATH = "/api/v1/factions/sync-status";
        // Raised when the records change in a way the server should see for every faction. A server whose last
        // complete export used an older format gets one automatic full export, even when sync-status says the
        // catalog is current (as LocationExport::EXPORT_FORMAT). 1: editor IDs from the plugin files (PluginEditorIds).
        static constexpr int EXPORT_FORMAT = 1;
        // In the SKSE log folder: the export format of the last complete export, by ApiUrl.
        static constexpr auto EXPORT_STATE_FILE = "chim_factions_export.json";
        // Records per request. The server takes at most 500; a faction record is small.
        static constexpr std::size_t BATCH_SIZE = 200;
        // The server's limits per record; a longer name is shortened, a longer editor ID left out.
        static constexpr std::size_t MAX_NAME_BYTES = 128;
        static constexpr std::size_t MAX_EDITOR_ID_BYTES = 255;
        // Times one batch is sent before it counts as failed: a 503 or a dropped connection gets one more try.
        static constexpr std::size_t MAX_BATCH_ATTEMPTS = 2;

        // What the MCM shows. Counts cover the current or last export.
        struct Progress {
            bool        running = false;
            // Factions with a stable FormID and an owning plugin in the load order.
            std::size_t total = 0;
            // Factions sent so far, whatever the answer.
            std::size_t sent = 0;
            // Factions the server stored (new, changed or already up to date).
            std::size_t stored = 0;
            // Factions the server refused, or that were in a batch that failed.
            std::size_t refused = 0;
            // True when the last export ended with every batch stored and the server reachable.
            bool        succeeded = false;
            std::string message;
        };

        // Called on the game thread each time the progress changes.
        using ProgressHandler = std::function<void(const Progress&)>;

        // Returns the shared export.
        static FactionExport& get();

        // Sets who hears about progress (Initialize CHIM). Call once, before start().
        void setProgressHandler(ProgressHandler argHandler);

        // Starts an export unless one is running; a running automatic one becomes the player's own.
        void start();

        // Game thread: stops after the batch on its way (Initialize CHIM's Stop); factions already stored stay on the server.
        void stop();

        // Any thread: the plugin manifest of the load argEpoch was accepted. Once per epoch, and only
        // while it is still the ready one and [Utilities] AutoSyncFactions is on, asks the server's
        // sync-status and starts the export when it says the catalog needs it. An answer that is not
        // a usable 200 is logged once and nothing else happens in that load.
        void onManifestAccepted(std::uint64_t argEpoch);

        // Game thread, kPreLoadGame and kNewGame: an export that started automatically stops after the
        // batch on its way, without a notification. A manual export goes on as before.
        void onGameEnding();

        // Returns the latest progress, such as for the MCM page that waits on it.
        const Progress& getProgress() const { return progress; }

    private:
        FactionExport() = default;

        // Builds the record the server expects for one faction, or null when it has no owning plugin. Game thread.
        static nlohmann::json recordOf(const RE::TESFaction* argFaction);

        // Game thread: lists the factions and sends the first batch. argAutomatic marks a start from sync-status.
        void begin(bool argAutomatic);

        // Game thread: queues GET sync-status for argEpoch, once per epoch.
        void requestSyncStatus(std::uint64_t argEpoch);

        // Game thread: the export format of the last complete export to argServer, or 0 when there was none.
        static int exportedFormatOf(const std::string& argServer);

        // Game thread: records that a complete export in EXPORT_FORMAT reached argServer.
        static void saveExportedFormat(const std::string& argServer);

        // Game thread: sync-status of argEpoch said the catalog needs an export for argReason. Waits for the
        // plugin files' editor IDs (PluginEditorIds) first, so the export sends them.
        void onSyncNeeded(std::uint64_t argEpoch, const std::string& argReason);

        // Game thread: builds the next batch and queues it, or ends the export when none is left.
        void sendNextBatch();

        // Game thread: one batch was answered; counts it and continues.
        void onBatchAnswered(std::uint64_t argRunId, std::size_t argCount, int argStatus, bool argConnected, std::size_t argStored,
            std::size_t argRefused, const std::string& argError);

        // Game thread: marks the export finished and shows a notification.
        void finish(const std::string& argMessage);

        ProgressHandler        onProgress;
        Progress               progress;
        std::deque<RE::FormID> queue;
        // The factions of the batch on its way, put back at the front of the queue when it is sent again.
        std::vector<RE::FormID> inFlight;
        // Sends of the batch on its way so far.
        std::size_t            attempt = 0;
        std::string            exportId;
        // The ApiUrl the running export sends to, so its completion is recorded for that server.
        std::string            exportServer;
        // True when the plugin files' editor IDs were known as the running export began, so it counts for EXPORT_FORMAT.
        bool                   editorIdsKnown = false;
        std::size_t            sequence = 0;
        // Changes with every start, so late answers of an older export are ignored.
        std::uint64_t          runId = 0;
        bool                   stopRequested = false;
        // True while the running export was started by sync-status rather than the MCM.
        bool                   automatic = false;
        // Set when a load stopped an automatic export, so its end shows no notification.
        bool                   quietFinish = false;
        // Set when a batch was not stored (non-200), so the export never sends final: true and the server asks again next load.
        bool                   batchFailed = false;
        // Set once a batch with final: true went out, so the export is not closed twice.
        bool                   finalSent = false;
        // Set when the server could not be reached, so the export reports failure.
        bool                   unreachable = false;
        // The last epoch whose sync-status was asked, so each load asks at most once.
        std::uint64_t          syncCheckedEpoch = 0;
    };
}
