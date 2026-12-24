// Location export: sends every BGSLocation of the load order to the server's location catalog,
// with its parent, keywords, cleared flag and marker references (the five BGSLocationRefType
// special refs and the world and horse markers) with their cell, worldspace and position. The
// server stores them by plugin and local FormID and works out hierarchy, holds and map positions.
// Started from the Utilities window, or automatically once per load when the server's sync-status
// says the catalog needs it; a single location is also sent the first time the player enters it in a
// session, so locations added by mods appear without a full export.
// Replaces the previous CHIM plugin's sendLocationFast and getLocationCenterMarker (Plugin/Papyrus.cpp).

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <string>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace chim {
    // Single shared export. Every public method runs on the game thread; uploads run on the ApiClient
    // worker and hand their answers back to the game thread, so the export's state is only touched there.
    class LocationExport {
    public:
        static constexpr auto BATCH_PATH = "/api/v1/locations/batch";
        static constexpr auto UPSERT_PATH = "/api/v1/locations/upsert";
        // Answers whether the catalog needs a full export: empty, never fully exported, or the plugin
        // manifest changed since the last complete one (a batch with final true).
        static constexpr auto SYNC_STATUS_PATH = "/api/v1/locations/sync-status";
        // The locations the player has been to in the playthrough (locations.visited).
        static constexpr auto VISITED_PATH = "/api/v1/locations/visited";
        // Raised when the records change in a way the server should see for every location. A server whose
        // last complete export used an older format gets one automatic full export, even when sync-status
        // says the catalog is current. 2: outside doors carry their cell and interior flag. 3: editor IDs from the
        // plugin files when the game has none (PluginEditorIds). 4: uses_parent_map only for worldspaces that share the
        // parent's coordinates (sharesParentCoordinates).
        static constexpr int EXPORT_FORMAT = 4;
        // In the SKSE log folder: the export format of the last complete export, by ApiUrl.
        static constexpr auto EXPORT_STATE_FILE = "chim_locations_export.json";
        // Records per request. The server takes at most 200; 100 keeps each request small and each
        // game-thread slice short.
        static constexpr std::size_t BATCH_SIZE = 100;
        // The server's limits per record; anything beyond is left out rather than refused.
        static constexpr std::size_t MAX_MARKERS = 32;
        static constexpr std::size_t MAX_KEYWORDS = 64;
        static constexpr std::size_t MAX_NAME_BYTES = 255;
        // Parents looked through for a named one; the server walks at most 16 levels as well.
        static constexpr std::size_t MAX_PARENT_DEPTH = 16;
        // Outside doors sent per location (enabled ones first), and doors kept per location while indexing.
        static constexpr std::size_t MAX_DOORS = 4;
        static constexpr std::size_t MAX_INDEXED_DOORS = 16;
        // A world map marker named like a city, town or settlement is added to it when it stands this close
        // (game units, four cells) to the location's world marker, in the same worldspace.
        static constexpr float       MAX_NAMED_MARKER_DISTANCE = 16384.0f;

        // What the Utilities window shows. Counts cover the current or last export.
        struct Progress {
            bool        running = false;
            // Named locations in the load order.
            std::size_t total = 0;
            // Locations sent so far, whatever the answer.
            std::size_t sent = 0;
            // Locations the server stored (new, changed or already up to date).
            std::size_t stored = 0;
            // Locations the server refused, or that were in a batch that failed.
            std::size_t refused = 0;
            std::string message;
        };

        // Called on the game thread each time the progress changes.
        using ProgressHandler = std::function<void(const Progress&)>;

        // Returns the shared export.
        static LocationExport& get();

        // Sets who hears about progress (the Utilities window). Call once, before start().
        void setProgressHandler(ProgressHandler argHandler);

        // Starts an export unless one is running.
        void start();

        // Stops after the batch that is on its way; locations already stored stay on the server.
        void stop();

        // Any thread: the plugin manifest of the load argEpoch was accepted. Once per epoch, and only
        // while it is still the ready one and [Utilities] AutoSyncLocations is on, asks the server's
        // sync-status and starts the export when it says the catalog needs it. An answer that is not
        // a usable 200 is logged once and nothing else happens in that load.
        void onManifestAccepted(std::uint64_t argEpoch);

        // Game thread, kPreLoadGame and kNewGame: an export that started automatically stops after the
        // batch on its way, without a notification. A manual export goes on as before.
        void onGameEnding();

        // Returns the latest progress, such as for a window that just opened.
        const Progress& getProgress() const { return progress; }

        // Sends argLocation once per game session (process), before the location event that names it,
        // so the server can give that event its stable location ID. ApiClient keeps the order.
        void sendOnFirstEntry(RE::BGSLocation* argLocation);

        // True when the location has a full name. Unnamed locations are neither exported nor sent on entry.
        static bool isNamed(const RE::BGSLocation* argLocation);

        // Builds the record the server expects for one location. Game thread: reads engine objects.
        static nlohmann::json recordOf(RE::BGSLocation* argLocation);

        // Describes a worldspace and whether it shows its parent's map (the walled cities in Tamriel), with
        // its terrain LOD area and levels when it has LOD settings. Game thread. Also used by NamedPlaces, so a place names its worldspace the way a marker does.
        static nlohmann::json worldspaceOf(RE::TESWorldSpace* argWorldspace);

        // True when the worldspace stands in its parent's coordinates (the walled cities in Tamriel): it has a parent,
        // shows the parent's map and its world map offset (ONAM) is the identity. Sovngarde, Blackreach, the Soul Cairn
        // and caves also show the parent's map but have their own coordinates. Game thread.
        static bool sharesParentCoordinates(const RE::TESWorldSpace& argWorldspace);

    private:
        LocationExport() = default;

        // Builds one marker: the reference's rid and, when the reference is in memory, its cell (the save's
        // cell when it is not loaded), whether that is an interior, its worldspace, position and disabled flag. Game thread.
        static nlohmann::json markerOf(const char* argType, RE::FormID argRefId);

        // The nearest parent with a name, skipping unnamed ones, or null when there is none.
        static const RE::BGSLocation* namedParentOf(const RE::BGSLocation* argLocation);

        // The marker type name of a BGSLocationRefType, or null for types the server does not use.
        static const char* markerTypeOf(RE::FormID argRefTypeId);

        // An editor ID the server accepts: 1 to 255 printable characters without spaces; else empty.
        static std::string usableEditorId(const char* argEditorId);

        // Indexes the outside doors of locations: every persistent load door in a worldspace whose other side
        // stands in an interior cell, filed under that cell's location. A house or shop with markers only inside
        // then gets a position where its door stands (outside_door markers). The same walk files every world map
        // marker under its lowercase map name (markerNameIndex). Game thread; once per export, or on the first
        // record built before any export.
        static void buildDoorIndex();
        // The world map markers named like a city, town or settlement near it (markerNameIndex); none for other locations.
        static std::vector<RE::FormID> namedMarkersOf(RE::BGSLocation* argLocation);
        // Whether one of the location's map markers can be fast travelled to, which the game allows only after a visit.
        static bool visitedOnMap(RE::BGSLocation* argLocation);
        // Game thread, after each load: sends every named location the player has been to by the map (complete list).
        void sendVisited(std::uint64_t argEpoch);
        // Game thread: adds the location the player just entered to the playthrough's visited list, once per load.
        void markVisited(RE::BGSLocation* argLocation);

        // Game thread: lists the locations and sends the first batch. argAutomatic marks a start from sync-status.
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

        // Game thread: marks the export finished, tells the window and shows a notification.
        void finish(const std::string& argMessage);

        // Game thread: passes the progress to the handler.
        void report();

        ProgressHandler               onProgress;
        Progress                      progress;
        std::deque<RE::FormID>        queue;
        // Locations already sent in this process, by the export or on first entry.
        std::unordered_set<RE::FormID> sentThisSession;
        std::string                   exportId;
        // The ApiUrl the running export sends to, so its completion is recorded for that server.
        std::string                   exportServer;
        // True when the plugin files' editor IDs were known as the running export began, so it counts for EXPORT_FORMAT.
        bool                          editorIdsKnown = false;
        std::size_t                   sequence = 0;
        // Changes with every start, so late answers of an older export are ignored.
        std::uint64_t                 runId = 0;
        bool                          stopRequested = false;
        // True while the running export was started by sync-status rather than the button.
        bool                          automatic = false;
        // Set when a load stopped an automatic export, so its end shows no notification.
        bool                          quietFinish = false;
        // Set when a batch was not stored (non-200), so the export never sends final: true and the server asks again next load.
        bool                          batchFailed = false;
        // Set once a batch with final: true went out, so the export is not closed twice.
        bool                          finalSent = false;
        // The last epoch whose sync-status was asked, so each load asks at most once.
        std::uint64_t                 syncCheckedEpoch = 0;
        // Outside doors by location FormID (buildDoorIndex), and whether the index was built in this process.
        static inline std::unordered_map<RE::FormID, std::vector<RE::FormID>> doorIndex;
        static inline bool                                                   doorIndexBuilt = false;
        // World map markers by lowercase map name (buildDoorIndex): a city's own marker is listed by no location
        // in some load orders (Whiterun's capitol marker), so recordOf finds it by name.
        static inline std::unordered_map<std::string, std::vector<RE::FormID>> markerNameIndex;
        // Locations sent as visited since the last complete list (sendVisited), so an entry is sent once per load.
        std::unordered_set<RE::FormID> visitedThisLoad;
    };
}
