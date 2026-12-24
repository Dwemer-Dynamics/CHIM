// The Utilities window, a PrismaUI web view (Data/PrismaUI/views/CHIM/utilities.html) separate from
// the chat. A key opens it; it holds maintenance tools that are run now and then rather than during
// play: Initialize CHIM, the voice export, the location export, building the Background Life map tiles, naming the place the player stands on
// and stopping every AI quest. The page is laid out like the Tools foldout of the
// original CHIM master menu. Everything PrismaUI-specific stays in src/ui.

#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    // Single Utilities window. Every public method runs on the game's main thread; PrismaUI callbacks,
    // which arrive on PrismaUI's own thread, are moved to the game thread before they act.
    class UtilitiesView {
    public:
        static constexpr auto VIEW_PATH = "CHIM/utilities.html";
        // JavaScript functions: web -> native command, native -> web updates.
        static constexpr auto COMMAND_FUNCTION = "chimUtilitiesCommand";
        static constexpr auto SET_VOICE_EXPORT_FUNCTION = "chimUtilitiesSetVoiceExport";
        static constexpr auto SET_LOCATION_EXPORT_FUNCTION = "chimUtilitiesSetLocationExport";
        static constexpr auto SET_NAMED_PLACE_FUNCTION = "chimUtilitiesSetNamedPlace";
        static constexpr auto SET_MAP_TILES_FUNCTION = "chimUtilitiesSetMapTiles";
        static constexpr auto SET_QUEST_STOP_FUNCTION = "chimUtilitiesSetQuestStop";
        static constexpr auto SET_INITIALIZE_FUNCTION = "chimUtilitiesSetInitialize";
        // utilities.js sets window.chimUtilitiesVersion; the plugin only opens a page with this version.
        static constexpr auto PAGE_VERSION = "11";
        static constexpr auto PAGE_CHECK_SCRIPT = "String(window.chimUtilitiesVersion)";
        static constexpr auto SET_OPENING_FUNCTION = "chimUtilitiesSetOpening";

        // Called when the player presses a tool's button.
        using ActionHandler = std::function<void()>;

        // The Custom location card's buttons: save the spot with a name, a size, whether every
        // playthrough keeps it, its types and a description; update (name, size, types, description) or
        // remove the place with this server ID. An update's argRadius of 0 keeps the current size.
        using CreatePlaceHandler = std::function<void(const std::string& argName, double argRadius, bool argShared,
            const std::vector<std::string>& argTags, const std::string& argDescription)>;
        using RenamePlaceHandler = std::function<void(std::int64_t argPlaceId, const std::string& argName, double argRadius,
            const std::vector<std::string>& argTags, const std::string& argDescription)>;
        using RemovePlaceHandler = std::function<void(std::int64_t argPlaceId)>;

        // What the Name this place card shows.
        struct NamedPlaceState {
            bool         busy = false;
            bool         outdoors = false;
            bool         hasPlace = false;
            std::int64_t placeId = 0;
            std::string  placeName;
            std::string  placeKind;
            std::vector<std::string> placeTags;
            std::string  placeDescription;
            std::string  placeParent;
            std::string  placeHold;
            bool         bglPlace = false;
            std::size_t  count = 0;
            std::size_t  limit = 0;
            std::string  message;
        };

        // What the AI quests card shows: a stop on its way, and the last answer.
        struct QuestStopState {
            bool        busy = false;
            std::string message;
        };

        // What the voice export section shows.
        struct VoiceExportState {
            bool        running = false;
            std::size_t total = 0;
            std::size_t stored = 0;
            std::size_t failed = 0;
            std::size_t missing = 0;
            std::string message;
        };

        // What the location export section shows.
        struct LocationExportState {
            bool        running = false;
            std::size_t total = 0;
            std::size_t sent = 0;
            std::size_t stored = 0;
            std::size_t refused = 0;
            std::string message;
        };

        // What the Initialize CHIM card shows: the step running (1 to steps) and its line.
        struct InitializeState {
            bool        running = false;
            std::size_t step = 0;
            std::size_t steps = 0;
            std::string message;
        };

        // What the Build map tiles section shows.
        struct MapTilesState {
            bool        running = false;
            std::size_t total = 0;
            std::size_t done = 0;
            std::size_t ready = 0;
            std::size_t missing = 0;
            std::size_t uploaded = 0;
            std::size_t refused = 0;
            std::string message;
        };

        // Creates the hidden view and listens to argToggleKey (DirectInput code; 0 disables the key).
        // Called once at kDataLoaded. argOnOpen runs each time the window opens, to refresh what it shows.
        static void init(ActionHandler argOnExportVoices, ActionHandler argOnStopVoices, ActionHandler argOnOpen);

        // Game-thread visibility check used by window capture.
        static bool isVisible() { return isOpen; }

        // Opens the window in place of the CHIM menu, which gives up its focus first. Returns false,
        // and does nothing, unless the menu owned the keyboard. argPlaceOnly shows only the Custom location
        // card (the menu's Custom Location); otherwise every tool but it is shown.
        static bool openFromMenu(bool argPlaceOnly = false);

        // Shows the voice export progress. Kept by the page while the window is hidden.
        static void setVoiceExport(const VoiceExportState& argState);

        // Sets what the location export buttons do. Call once, right after init().
        static void setLocationActions(ActionHandler argOnExportLocations, ActionHandler argOnStopLocations);

        // Shows the location export progress. Kept by the page while the window is hidden.
        static void setLocationExport(const LocationExportState& argState);

        // Sets what the Build map tiles buttons do. Call once, right after init().
        static void setMapTileActions(ActionHandler argOnBuildMapTiles, ActionHandler argOnStopMapTiles);

        // Shows the map tile build progress. Kept by the page while the window is hidden.
        static void setMapTiles(const MapTilesState& argState);

        // Sets what the Initialize CHIM buttons do. Call once, right after init().
        static void setInitializeActions(ActionHandler argOnInitialize, ActionHandler argOnStopInitialize);

        // Shows the Initialize CHIM progress. Kept by the page while the window is hidden.
        static void setInitialize(const InitializeState& argState);

        // Sets what the Name this place buttons do. Call once, right after init().
        static void setPlaceActions(CreatePlaceHandler argOnCreate, RenamePlaceHandler argOnRename, RemovePlaceHandler argOnRemove);

        // Shows the named place at the player's spot and the last answer. Kept by the page while hidden.
        static void setNamedPlace(const NamedPlaceState& argState);

        // Sets what the confirmed Stop all AI quests press does. Call once, right after init().
        static void setQuestStopAction(ActionHandler argOnStopQuests);

        // Shows the AI quests card's state. Kept by the page while hidden.
        static void setQuestStop(const QuestStopState& argState);

    private:
        // Shows and focuses the window, or hides it when it is open.
        static void toggle();
        static void open(bool argPlaceOnly = false);
        static void close();
        static void openReady(bool argPlaceOnly);
        // Retires the old opening and checks only the newest reported page, on the game thread.
        static void onDomReady(std::uint64_t argGeneration);

        // A command from the page (game thread): {"action":"export_voices" | "stop_voices" |
        // "export_locations" | "stop_locations" | "build_map_tiles" | "stop_map_tiles" | "initialize" | "stop_initialize" | "create_place" (name, radius, shared, tags, description) |
        // "update_place" (location_id, name, radius, tags, description) | "remove_place" (location_id) | "stop_ai_quests" |
        // "close" | "menu"}. Place commands are checked here for their types; the server checks them again. "menu" is the title: the window
        // closes and the CHIM menu opens. Navigation and close echo the current opening; exports keep
        // their existing payloads. The callback captures the game and page before queueing work.
        static void onCommand(const std::string& argJson, std::uint64_t argEpoch, std::uint64_t argGeneration);

        static inline void*             prisma = nullptr;
        static inline std::uint64_t     view = 0;
        static inline std::atomic<bool> domReady{false};
        static inline std::atomic<bool> pageCompatible{false};
        static inline std::atomic<bool> pageChecked{false};
        static inline bool              isOpen = false;
        static inline std::atomic<std::uint64_t> latestDomGeneration{0};
        static inline std::uint64_t     domGeneration = 0;
        static inline std::uint64_t     openingSequence = 0;
        static inline std::uint64_t     openEpoch = 0;
        static inline ActionHandler     onExportVoices;
        static inline ActionHandler     onStopVoices;
        static inline ActionHandler     onExportLocations;
        static inline ActionHandler     onStopLocations;
        static inline ActionHandler     onBuildMapTiles;
        static inline ActionHandler     onStopMapTiles;
        static inline ActionHandler     onInitialize;
        static inline ActionHandler     onStopInitialize;
        static inline CreatePlaceHandler onCreatePlace;
        static inline RenamePlaceHandler onRenamePlace;
        static inline RemovePlaceHandler onRemovePlace;
        static inline ActionHandler     onStopQuests;
        static inline ActionHandler     onOpen;
    };
}
