// The in-game Plugins window (Data/PrismaUI/views/CHIM/plugins.html), opened from the CHIM menu: the
// installed server plugins with their on/off switches, and each plugin's settings form as the server
// lays it out (GET /api/v1/plugins/<id>/settings?for=game). A plugin may ship its own page instead
// (manifest "ingame_page", a file in its mod folder Data/CHIM/Plugins/<id>/ingame/), shown inside the
// window; it reaches its settings and its own routes only through this view.
// Native code owns every request and sends it through ApiClient to the configured server, so the
// window works when the server runs on another machine. The page only names what to read or save and
// receives values picked field by field from the server's answers. A secret setting is write-only:
// the typed value goes once into the save request and is never kept, logged or sent back to the page.
// PrismaUI stays in src/ui.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json_fwd.hpp>

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <map>
#include <string>

namespace chim {
    struct ApiResponse;

    // Single Plugins window. Every public method runs on the game's main thread; PrismaUI and HTTP
    // callbacks are moved to the game thread before they act.
    class PluginsView {
    public:
        // plugins.js sets window.chimPluginsVersion; a page that answers another version is never shown.
        static constexpr auto PAGE_VERSION = "1";
        // Longest command the page may send (a save of long text settings); a longer one is ignored.
        static constexpr std::size_t MAX_COMMAND_LENGTH = 64 * 1024;
        // Limits of what is read from the server; an answer over one is refused whole and logged.
        static constexpr std::size_t MAX_PLUGINS = 200;
        static constexpr std::size_t MAX_SECTIONS = 100;
        static constexpr std::size_t MAX_SETTINGS = 1000;
        static constexpr std::size_t MAX_OPTIONS = 200;
        static constexpr std::size_t MAX_CONNECTORS = 200;
        // Longest text value passed either way, in bytes (8000 characters of the manifest's max_length,
        // up to four bytes each), and longest secret (4096 characters).
        static constexpr std::size_t MAX_TEXT_BYTES = 32000;
        static constexpr std::size_t MAX_SECRET_BYTES = 16384;
        // Longest route answer handed to a plugin's own page.
        static constexpr std::size_t MAX_ROUTE_ANSWER_BYTES = 48 * 1024;

        // Creates the hidden view after the CHIM menu. Nothing is read until the window opens.
        static void init();
        // The CHIM menu must release its focus before this view can take it.
        static void openFromMenu();
        // A game transition closes the window and drops unsaved edits; a sent save keeps its own outcome.
        static void onGameEnding();
        // Used by the gameplay admission checks of other windows, on the game thread.
        static bool isVisible() { return isOpen; }

    private:
        // What the last list answer said about one plugin, so commands only act on listed plugins.
        struct Entry {
            bool enabled = false;
            bool hasSettings = false;
            // Checked "plugin/<id>/web/..." path of its web page, or "".
            std::string pagePath;
            // Checked "ingame/..." path of its in-game page, or "".
            std::string ingamePage;
        };

        static void openReady();
        // DOM callbacks can arrive on another thread; generations invalidate the old page immediately.
        static void onDomReady(std::uint64_t argGeneration);
        // Only current opening/page commands can read, save or close.
        static void onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch);
        // Reads the plugin list (GET /plugins?fields=summary) for argRequest.
        static void readList(std::uint64_t argRequest);
        // Reads one plugin's settings form for argRequest.
        static void readForm(std::uint64_t argRequest, const std::string& argPlugin);
        // Sends one checked save of the open form for argWrite.
        static void saveForm(std::uint64_t argWrite, const std::string& argPlugin, const nlohmann::json& argValues);
        // Switches one listed plugin on or off for argWrite.
        static void setEnabled(std::uint64_t argWrite, const std::string& argPlugin, bool argEnabled);
        // Shows a plugin's own in-game page for argRequest, after checking its file in the mod folder.
        static void openAuthorPage(std::uint64_t argRequest, const std::string& argPlugin);
        // Sends one call of the shown plugin page to its own server route; argCall is the page's own number.
        static void callRoute(const std::string& argCall, const nlohmann::json& argCommand);
        // Builds the page's copy of a settings form answer, or a discarded value when it breaks a limit.
        static nlohmann::json pageForm(const nlohmann::json& argBody, const std::string& argPlugin);
        // Releases input and retires the current opening.
        static void close();
        // Sends only constructed public values, never an HTTP body as a whole.
        static void sendState(const char* argKind, const char* argStatus, const nlohmann::json& argData);
        static inline void* prisma = nullptr;
        static inline std::uint64_t view = 0;
        static inline std::atomic<std::uint64_t> latestGeneration{0};
        static inline std::uint64_t generation = 0;
        static inline std::uint64_t opening = 0;
        // Page receipts: the newest read and the newest write it asked for.
        static inline std::uint64_t request = 0;
        static inline std::uint64_t write = 0;
        static inline bool compatible = false;
        static inline bool isOpen = false;
        static inline LoadSession session;
        static inline std::map<std::string, Entry> plugins;
        // The plugin whose form was read last, and each of its settings' type; a save names only these.
        static inline std::string formPlugin;
        static inline std::map<std::string, std::string> formTypes;
        // The plugin whose own page is shown; only it may call routes.
        static inline std::string authorPlugin;
        // One write at a time. After an unknown save outcome the form must be read again before the next save.
        static inline bool writing = false;
        static inline bool fenced = false;
    };
}
