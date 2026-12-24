// The passive CHIM Info HUD, a PrismaUI web view (Data/PrismaUI/views/CHIM/status_hud.html) that
// merges the old Status bar card and MiniHUD. It shows the actor under the crosshair with its
// registration in this load, whether a voice line is playing, the active LLM mode and the targeted
// NPC's profile. The server link is shown under the CHIM menu's title instead. The last two come from the
// server, read by native code only when the HUD is shown, comes back from behind a menu or the
// registered target changes. The view never takes focus, sends a command or reads the server
// itself. [Menu] ShowInfoHud decides whether it is on when the game starts; the CHIM menu switch
// turns it on or off until the game is closed. See docs/design/prisma-overlays.md.

#pragma once

#include "core/LoadEpoch.h"

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <string>

namespace chim {
    // Owns the Info HUD. Every public method except isEnabled() and onGameMenuChanged() runs on the game's main
    // thread; PrismaUI callbacks, which arrive on PrismaUI's own thread, are moved to the game thread
    // before they act.
    class StatusHudView {
    public:
        static constexpr auto STATUS_PATH = "CHIM/status_hud.html";
        // The page script sets its version global; a page that answers another version is never shown.
        static constexpr auto PAGE_VERSION = "6";
        // The game is read, and a changed state pushed, at most twice per second while the HUD is shown.
        static constexpr auto POLL_INTERVAL = std::chrono::milliseconds(500);
        // The server is read at most this often, and only for the events above; never by the poll alone.
        static constexpr auto SERVER_READ_INTERVAL = std::chrono::seconds(2);
        // Longest target name and profile name sent to a page, in bytes.
        static constexpr std::size_t MAX_NAME_BYTES = 128;
        static constexpr std::size_t MAX_PROFILE_BYTES = 64;
        // Longest chat mode name the LLM mode row shows, in UTF-8 bytes.
        static constexpr std::size_t MAX_MODE_BYTES = 64;
        // The setting the chat shows as LLM Model, read through the same route.
        static constexpr auto MODE_KEY = "llm.conversation_mode";

        // Creates the hidden view. Called once at kDataLoaded, after MasterMenuView::init(). The HUD
        // starts on when [Menu] ShowInfoHud is set and is then shown once a game is loaded.
        static void init();

        // The CHIM menu's Info HUD switch: turns the HUD off, or on, and leaves the menu open. Turning it
        // on when it cannot be shown now tells the player why and leaves it off.
        static void toggleFromMenu();

        // What the CHIM menu shows as the switch's state: whether the player wants the HUD on.
        static bool isEnabled() { return enabled; }

        // Hides the HUD and clears what it showed. The player's choice stays, so the next load shows
        // it again.
        static void closeAll();

        // A load or revert: nothing of the earlier game stays on screen.
        static void onGameEnding() { closeAll(); }

        // Called on the game thread from player updates or the input fallback. Costs one flag read while the HUD is off; otherwise it reads
        // the game at most every POLL_INTERVAL, shows the HUD in a newly loaded game and pushes only a
        // state that changed.
        static void poll();

        // Any thread, from the one existing menu listener: a game menu opened or closed. The player
        // update stops while the game is paused, so this is what hides the HUD behind a pausing menu
        // and brings it back at once afterwards.
        static void onGameMenuChanged();

    private:
        using Clock = std::chrono::steady_clock;

        // The view with its page state. Game thread only, except latestPage.
        struct Panel {
            // Short name used in logs, in the page check answer and in notices.
            const char* name = "";
            const char* title = "";
            const char* versionGlobal = "";
            const char* setStateFunction = "";
            std::uint64_t view = 0;
            // Newest page load PrismaUI reported, counted on PrismaUI's thread.
            std::atomic<std::uint64_t> latestPage{0};
            // The page load taken in last, and whether it answered PAGE_VERSION.
            std::uint64_t page = 0;
            bool compatible = false;
            // Shown by the player; masked while a game menu or a pause covers the game.
            bool shown = false;
            bool masked = false;
            // Changes on each showing and hiding; the page ignores a state of an earlier one.
            std::uint64_t opening = 0;
            // The facts last pushed to this page; empty forces the next push.
            std::string lastSent;
        };

        // Creates the hidden view below the CHIM windows. argOnPageLoaded is the panel's own PrismaUI
        // callback, because PrismaUI's callback cannot carry data.
        static void createPanel(Panel& argPanel, const char* argPath, void (*argOnPageLoaded)(std::uint64_t argView));

        // PrismaUI's thread: counts the page load at once, so the replaced page is refused from this
        // moment on, and hands it to the game thread.
        static void onPageLoaded(Panel& argPanel);

        // The page of argPanel was loaded or reloaded: hides it and asks the new page for its version.
        static void onDomReady(Panel& argPanel, std::uint64_t argGeneration);

        // The answer "<name>/<version>/<page load>" of a page check; only the newest load of the panel
        // with PAGE_VERSION makes it usable.
        static void onPageChecked(const std::string& argAnswer);

        // Shows the HUD in the loaded game. Returns false, showing nothing, while the view, its page or
        // a loaded game is missing or a game menu covers the game.
        static bool show();

        // Tells the page of argPanel to clear what it showed and hides the view.
        static void hide(Panel& argPanel);

        // Reads the local facts once, adds the last server answers, and brings the shown HUD up to date.
        // A game menu or a pause masks it: it is hidden and cleared until the game is played again, and
        // its return asks for a fresh server read.
        static void refresh();

        // Sends argFacts (a JSON object, or empty to clear the page) to argPanel, only when they
        // differ from what the page was sent last.
        static void push(Panel& argPanel, const std::string& argFacts);

        // Starts one read of the LLM mode and, for argCharacter above 0, of that NPC's profile name,
        // unless one is still running or the last started less than SERVER_READ_INTERVAL ago. The
        // answers are taken on the game thread, and only while they still belong to the newest read,
        // the same load and a shown HUD; the next refresh() shows them.
        static void readServer(std::int64_t argCharacter);

        // What the server said last, game thread only. character is the NPC the profile belongs to.
        struct ServerFacts {
            std::string mode;
            std::int64_t character = 0;
            std::string profile;
            bool profileKnown = false;
        };

        static inline void* prisma = nullptr;
        static inline Panel status{"status_hud", "The CHIM Info HUD", "chimStatusHudVersion", "chimStatusHudSetState"};
        // Whether the player wants the HUD: [Menu] ShowInfoHud at startup, then the CHIM menu switch.
        static inline std::atomic<bool> enabled{false};
        // The load the HUD belongs to; a registration of any other load is never shown.
        static inline LoadSession session;
        static inline Clock::time_point nextPoll;
        static inline ServerFacts serverFacts;
        // A showing, an unmasking or a new target asks for a read; readServer() takes the request.
        static inline bool readWanted = false;
        static inline bool reading = false;
        // Changes with each read and each closing, so an answer of an earlier read is dropped.
        static inline std::uint64_t readGeneration = 0;
        static inline Clock::time_point nextRead;
    };
}
