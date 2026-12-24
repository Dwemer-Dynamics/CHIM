// The CHIM menu, a PrismaUI web view (Data/PrismaUI/views/CHIM/master_menu.html) laid out like the
// original CHIM master menu. The title of the chat or of the Utilities window opens it, and so does
// [Menu] ToggleKey when set. A tap of that key while looking at an NPC opens the NPC wheel instead: a
// focused ring of that NPC's actions. It hands over to the other CHIM windows and displays, shows the
// Recent Context switch, and runs nothing itself. Everything PrismaUI-specific stays in src/ui.

#pragma once

#include "core/LoadEpoch.h"

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <string>
#include <vector>

namespace chim {
    // An item located for a narrator or Make this an NPC; see features/narrator/NarratorObject.h.
    struct NarratorObjectSelection;

    // Single CHIM menu. Every public method runs on the game's main thread; PrismaUI callbacks, which
    // arrive on PrismaUI's own thread, are moved to the game thread before they act.
    class MasterMenuView {
    public:
        static constexpr auto VIEW_PATH = "CHIM/master_menu.html";
        // JavaScript functions: web -> native command, native -> web state.
        static constexpr auto COMMAND_FUNCTION = "chimMasterMenuCommand";
        static constexpr auto SET_STATE_FUNCTION = "chimMasterMenuSetState";
        // master_menu.js sets window.chimMasterMenuVersion; the plugin only opens a page with this
        // version. The check script gets the page load's generation appended when it is run.
        static constexpr auto PAGE_VERSION = "23";
        static constexpr auto PAGE_CHECK_SCRIPT = "String(window.chimMasterMenuVersion)";
        // Allow one JSON character import. Ordinary commands retain the smaller bound for a name
        // and a short bio (ObjectNpcs::MAX_NAME_BYTES and MAX_BIO_BYTES), escaped as JSON.
        static constexpr std::size_t MAX_COMMAND_LENGTH = 640 * 1024;

        // Creates the hidden view and listens to argToggleKey ([Menu] ToggleKey, DirectInput code; 0 = no
        // key). Called once at kDataLoaded, after the chat and the Utilities window.
        static void init();

        // Only a focused menu can authorize one matching placement or profile write.
        static bool consumeCreatorRequest(const std::string& requestId, const std::string& operation);

        // True while the menu is shown and owns the keyboard (game thread).
        static bool isVisible() { return isOpen; }

        // Opens the menu for a CHIM window that had the keyboard and closed itself just before this
        // call, or for the menu key. It refuses while a game menu blocks play, the game is paused or
        // any PrismaUI view has focus. Does nothing when the menu is already open; a refused focus
        // leaves the game running.
        static void openFromWindow();

        // For a CHIM window that owned the keyboard with a pause and has just closed itself: opens the
        // menu as openFromWindow() does once that pause has lifted, which may take a few frames.
        static void openAfterHandoff();

        // The chat's title hands the item aimed at when the chat opened, or null, just before openAfterHandoff(): the
        // crosshair pick is gone once the chat had focus. The next opening uses it when it finds nothing under the
        // crosshair itself, only within a few seconds and while that item is still loaded.
        static void handObject(const NarratorObjectSelection* argSelection);

        // [Menu] ToggleKey (game thread): closes an open menu, otherwise opens it as openFromWindow() does.
        static void toggleFromKey();

        // A key held at least this long (seconds) opens the full menu even while looking at an NPC; a
        // shorter tap on an NPC opens the NPC wheel when the key is released.
        static constexpr float NPC_TAP_SECONDS = 0.3f;
        // A press on an NPC with neither a release nor a long hold seen by then counts as a tap: the game drops a
        // release that comes in the same poll as its press.
        static constexpr std::chrono::milliseconds NPC_TAP_FALLBACK{350};

        // The Make this an NPC power (game thread): opens the menu as openFromWindow() does, on its Make this an NPC
        // section for the item under the crosshair.
        static void openForObjectNpc();

        // Closes an open menu and says whether it still owned focus in this game. A child may open only
        // after a true result, and must still check for another focus owner or game menu. While a
        // button's handoff runs, the menu is already closed and this answers true once.
        static bool releaseFocus();

        // A load or revert retires the menu and its queued commands before the next game is played.
        static void onGameEnding();
        static void onTitleClosed();

    private:
        // [Menu] ToggleKey press, hold and release (game thread). A press with an NPC under the crosshair
        // waits: a release before NPC_TAP_SECONDS opens the NPC wheel, a longer hold opens the full menu
        // at once. Any other press toggles the full menu as before. VR reports presses only.
        static void onMenuKey(bool argDown, bool argUp, float argHeldSeconds);

        // Opens the menu on the NPC wheel of argActorId, as openFromWindow() does.
        static void openForNpc(RE::FormID argActorId);

        // The page was loaded or reloaded (game thread): closes an open menu and checks the new page.
        static void onDomReady(std::uint64_t argGeneration);

        // A command from the page (game thread): {"action": "chat" | "utilities" | "context" |
        // "close" | another window or display, "opening"}, or from the NPC wheel {"action": "npcTab",
        // "tab", "opening"}, {"action": "npcActivate" or "npcDeactivate", "opening"} and {"action": "npcPortrait", "opening"}. argOriginEpoch is
        // LoadEpoch::current() and argGeneration the newest page load when PrismaUI delivered it. A
        // command of an earlier opening, page or game does nothing.
        static void onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration);

        // Gives the keyboard back to the game and hides the page.
        static void close();

        // Tells the page its opening, whether the Recent Context and the Info HUD are on, the plugin version for the
        // footer, the item Make this an NPC would turn into an NPC, and the NPC the wheel is for.
        static void sendState(bool argCornerSaveFailed = false);
        static void checkConnection();
        static void sendConnection(std::string_view argNotice = {});
        static inline bool startupAvailable = false;
        static inline bool startup = false;
        static inline bool checking = false;
        static inline std::string health;
        static inline std::string serverBuild;

        // Make this an NPC (game thread): item argIndex of the list noted when the menu opened becomes an NPC named
        // argName with argBio, argVoice (empty for random) and argPrivate. A refusal is told in a notification and keeps
        // the menu open; once queued, the menu closes.
        static void createObjectNpc(const std::string& argName, const std::string& argBio, const std::string& argVoice, bool argPrivate,
            std::size_t argIndex);

        // How often, and for how long, a handoff waits for the released pause to lift.
        static constexpr std::chrono::milliseconds SETTLE_INTERVAL{50};
        static constexpr std::chrono::milliseconds SETTLE_TIMEOUT{2000};
        // Runs argOpen on the game thread once the pause of the window that just closed has lifted. A
        // window that pauses the game hands its pause back only on a later frame, and every window
        // refuses to open while the game is paused. A newer handoff, an opening or a load ends this one.
        static void afterPauseLifts(const char* argTo, std::function<void()> argOpen);
        // One check of a waiting handoff (game thread). Waits while the game is paused or a view has
        // focus; ends on a game menu, a load or the deadline.
        static void settleHandoff(std::uint64_t argTicket, const char* argTo, const std::function<void()>& argOpen,
            const LoadSession& argSession, std::chrono::steady_clock::time_point argDeadline);

        static inline void*         prisma = nullptr;
        static inline std::uint64_t view = 0;
        // Newest page load PrismaUI reported, counted on PrismaUI's thread, so a command of a replaced
        // page is refused before the game thread takes the new load in.
        static inline std::atomic<std::uint64_t> latestDomGeneration = 0;
        // Page state, game thread only. domGeneration is the page load taken in last.
        static inline bool          pageCompatible = false;
        static inline bool          pageChecked = false;
        static inline std::uint64_t domGeneration = 0;
        static inline bool          isOpen = false;
        // Changes on each opening, closing and page load; the page echoes it, so a late click of an
        // earlier opening cannot open or close anything.
        static inline std::uint64_t openingSequence = 0;
        // The game being played when the menu opened; its buttons do nothing for another game.
        static inline std::uint64_t openEpoch = 0;
        // Make this an NPC: the names of the items it offers, aimed item first (or why there is none), and whether
        // the menu opens on that section. Game thread only.
        static inline std::vector<std::string> objectNpcItems;
        static inline std::string objectNpcReason;
        static inline bool objectNpcOpen = false;
        // NPC wheel: the NPC under the crosshair when the key went down, while its tap is still undecided,
        // and the NPC the open wheel is for. 0 for none. Game thread only.
        static inline RE::FormID tapNpcId = 0;
        // Changes with every press, so a fallback timer of an earlier press does nothing. Game thread only.
        static inline std::uint64_t tapTicket = 0;
        static inline RE::FormID npcWheelId = 0;
        // Activation can target an unregistered actor, so retain its handle independently of the registry.
        static inline RE::ActorHandle wheelActor;
        // Ticket of the newest handoff; the waiting thread reads it, so it is atomic.
        static inline std::atomic<std::uint64_t> handoffTicket = 0;
        // True only while a settled button handoff calls its child, so releaseFocus() answers for it.
        static inline bool handingOver = false;
        // [Menu] ToggleKey as DirectInput code; 0 when no key is set.
    };
}
