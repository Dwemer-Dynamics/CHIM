// Hosts the configured server's existing pages without giving the remote document a native command bridge.
#pragma once

#include <atomic>
#include <chrono>
#include <cstdint>
#include <string>
#include <string_view>
#include <nlohmann/json_fwd.hpp>
#include "core/LoadEpoch.h"

namespace chim {
    class BrowserView {
    public:
        // The only server pages this view opens. Each maps to one fixed chim path in serverUrl; there is
        // no way to ask for any other path. PLUGIN_PAGE is a plugin's own web page (openPluginPage).
        enum class Page { HOME, BACKGROUND_LIFE, BACKGROUND_LIFE_HISTORY, MODELS, PROFILES, PLAYER, PLAYER_DIARY, NARRATOR_DIARY, NARRATORS, PROMPTS, NPCS, SETTINGS,
            PLUGIN_PAGE };
        // Page version checked against window.chimBrowserVersion before the view is used.
        static constexpr auto PAGE_VERSION = "5";
        // Creates only the local shell; no server page is loaded until an explicit open.
        static void init();
        // The CHIM menu releases focus before this view loads one of the fixed pages.
        static void openFromMenu(Page argPage);
        // The checked address of the server home page, or "" when the configured base is not a plain http address.
        static std::string homeUrl() { return serverUrl(Page::HOME); }
        // Resolve a server NPC portrait without accepting arbitrary image URLs.
        static std::string livePortrait(const nlohmann::json& argItem);
        // NPC display follows the server style. The player's gallery selection always names the original file.
        static std::string portraitUrl(const nlohmann::json& argItem, std::string_view argRace = {}, bool argPlayer = false);
        // For a window that has already closed itself and given up focus, such as Background Life.
        static void openAfterHandoff(Page argPage, std::int64_t argRecord = 0);
        // Opens a plugin's own web page after the Plugins window closed itself. argPath is the server's
        // "plugin/<id>/web/<file>" path; anything else is refused (isPluginPagePath).
        static void openPluginPage(const std::string& argPath);
        // Whether argPath is a plugin web page path this view may open: plugin/<id>/web/ plus plain segments.
        static bool isPluginPagePath(const std::string& argPath);
        // A game transition discards the page, including drafts; submitted saves are not rolled back.
        static void onGameEnding();
        // Admission checks run on the game thread.
        static bool isVisible() { return isOpen; }

    private:
        // Carry the selected record through the pause and page-load callbacks by value.
        struct Destination {
            Page page;
            std::int64_t record = 0;
            // PLUGIN_PAGE only: the checked plugin/<id>/web/ path.
            std::string pluginPath;
        };
        static void openReady(Destination argPage);
        // A replacement local document must complete its own version handshake.
        static void onDomReady(std::uint64_t argGeneration);
        // Only the current local document may close its current opening.
        static void onCommand(std::string argJson, std::uint64_t argGeneration);
        // How often, and for how long, a requested open waits for the released pause and focus to settle.
        static constexpr std::chrono::milliseconds SETTLE_INTERVAL{50};
        static constexpr std::chrono::milliseconds SETTLE_TIMEOUT{2000};
        // Starts the checks of one open under a new ticket, for the game that is loaded now. The window
        // that asked has already given up the keyboard, but the pause may only lift on a later frame.
        static void requestOpen(Destination argPage);
        // One check of a requested open (game thread). Waits while the game is paused or a view still
        // has focus; drops the open when it was replaced, the game changed, a game menu or another CHIM
        // window opened meanwhile, or argDeadline passed. Otherwise opens the page.
        static void settleOpen(std::uint64_t argTicket, Destination argPage, const LoadSession& argSession,
            std::chrono::steady_clock::time_point argDeadline);
        // Shared admission checks and opening, once the game runs again without another view focused.
        static void open(Destination argPage);
        // Constructs one of the fixed paths from a strictly checked configured HTTP base.
        static std::string serverUrl(Page argPage);
        // No script source is constructed from a URL or server content.
        static void sendState(const char* argStatus, const std::string& argUrl = "");
        // Clears remote content, releases focus and retires the opening.
        static void close();
        static inline void* prisma = nullptr;
        static inline std::uint64_t view = 0;
        static inline std::atomic<std::uint64_t> latestGeneration{0};
        static inline std::uint64_t generation = 0;
        static inline std::uint64_t opening = 0;
        static inline bool compatible = false;
        static inline bool isOpen = false;
        // Changes when an open is requested, started or dropped, and on every close, so a check still
        // queued for an earlier request does nothing. Written on the game thread, read by the short wait.
        static inline std::atomic<std::uint64_t> pendingOpen{0};
    };
}
