// VR uses Skyrim message boxes for actions and arrests. The shared web view
// (Data/PrismaUI/views/CHIM/confirmation.html) asks Buy/Cancel for a confirmed purchase,
// Give Gold/Cancel for a payment the player is asked to make, Submit/Resist/Cancel for an arrest,
// Keep/Delete/Later for an archived save rollback, Confirm/Cancel for an
// NPC action (attack, brawl, surrender), or Allow/Cancel for a typed narrator action or a plugin's CHIM_API.Confirm. It only asks: it reads no inventory, crime or jail state and
// changes nothing. Each caller decides what the answer means and keeps its own fallback for every case
// this view refuses. See docs/design/prisma-overlays.md.

#pragma once

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <string>
#include <string_view>

namespace chim {
    // One dialog at a time. Every public method except onGameMenuChanged() runs on the game's main
    // thread; PrismaUI callbacks, which arrive on PrismaUI's own thread, are moved to the game thread
    // before they act.
    class ConfirmationView {
    public:
        // Native prompts use the game factory only on supported builds.
        static bool supportsNativeBox();

        static constexpr auto VIEW_PATH = "CHIM/confirmation.html";
        // JavaScript functions: web -> native answer, native -> web state.
        static constexpr auto ANSWER_FUNCTION = "chimConfirmationAnswer";
        static constexpr auto SET_STATE_FUNCTION = "chimConfirmationSetState";
        // confirmation.js sets window.chimConfirmationVersion; only a page with this version is used.
        static constexpr auto PAGE_VERSION = "13";
        // Longest answer the page may send and longest question shown, in bytes.
        static constexpr std::size_t MAX_ANSWER_LENGTH = 128;
        static constexpr std::size_t MAX_MESSAGE_BYTES = 1024;

        // Receives the one answer of an opening, after the dialog gave its focus back. Called on the
        // game thread with the token and load epoch given to open() or openPayment(); argAccepted is
        // true only for Buy, Give Gold, Confirm or Allow.
        using AnswerHandler = void (*)(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // The one answer of an arrest question. DISMISS (Cancel, Escape, the close control, or a
        // Submit or Resist that no longer counts) answers nothing and must change nothing.
        enum class Kind { PURCHASE, PAYMENT, ARREST, ROLLBACK, ROLLBACK_DELETE, ACTION, NARRATOR, PLUGIN, VERSION, INCOMPATIBLE, PLUGIN_ISSUES, CONNECTION };

        // A dismiss-only startup notice. False leaves the caller responsible for a HUD fallback.
        static bool openCompatibility(const std::string& argMessage, Kind argKind, void (*argOnClosed)());

        // A busy screen delays a warning. A missing view still permits the caller's fallback.
        static bool compatibilityBlocked();

        // Wait for the active warning to release focus before presenting another.
        static bool showingCompatibility() { return onNoticeClosed != nullptr; }

        enum class ArrestAnswer { SUBMIT, RESIST, DISMISS };
        // Receives the one answer of an arrest opening, after the dialog gave its focus back. Called on
        // the game thread with the token and load epoch given to openArrest().
        using ArrestAnswerHandler = void (*)(std::uint64_t argToken, std::uint64_t argEpoch, ArrestAnswer argAnswer);

        // The one answer of a rollback question. DISMISS (Later, Escape, the close control, or a Keep or
        // Delete that no longer counts) answers nothing; the server then keeps the archive pending.
        // Not named DELETE: <Windows.h> defines that as a macro.
        enum class RollbackAnswer { KEEP, DISCARD, DISMISS };
        // Receives the one answer of a rollback opening, after the dialog gave its focus back. Called on
        // the game thread with the token and load epoch given to openRollback().
        using RollbackAnswerHandler = void (*)(std::uint64_t argToken, std::uint64_t argEpoch, RollbackAnswer argAnswer);

        // Creates the hidden view. Called once at kDataLoaded.
        static void init();

        // Shows argMessage with Buy and Cancel and takes the keyboard and mouse without pausing the
        // game. Returns false, showing nothing, when the dialog cannot own the question: PrismaUI or a
        // compatible page is missing, a gamepad is enabled, a game menu or another focused view is
        // open, a dialog is already open or argEpoch is not the game being played. The caller then
        // uses the game's message box, so the two are never shown together.
        static bool open(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer);

        // Shows argMessage with Give Gold and Cancel, refusing in exactly the cases open() does, so
        // false means the caller uses the game's message box. argMessage already names the amount and
        // the NPC; the buttons never repeat it. Cancel has the focus; Cancel, Escape and the close
        // control answer argAccepted false. isAnswerable() and close() take Kind::PAYMENT. The token
        // shares one space with the purchase and arrest tokens.
        static bool openPayment(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer);

        // Shows Submit, Resist and Cancel. VR uses a native menu with Cancel first. On desktop
        // Cancel has focus until the player moves it. A refusal means the dialog is unavailable.
        // Use Kind::ARREST to check or close this opening. Tokens must be unique across callers.
        static bool openArrest(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, ArrestAnswerHandler argOnAnswer);

        // Ask before an NPC action. VR uses a native menu with Cancel first. On desktop Cancel has
        // focus. Only Confirm grants permission. Refusal cancels the action. isAnswerable() and close()
        // take Kind::ACTION, so an action token never matches another caller's opening.
        static bool openAction(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer,
            std::uint64_t argReplacedToken = 0);

        // The game's own Cancel/Confirm message box for an NPC action, for a caller whose CHIM dialog was refused.
        // Refuses under a menu, a pause or another open question. isAnswerable() and close() take Kind::ACTION.
        static bool openNativeAction(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer);

        // ROLLBACK asks what to do with the archive. ROLLBACK_DELETE separately confirms deletion.
        // Both focus the safe answer and fall back to the game message box when refused.
        static bool openRollback(Kind argKind, std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage,
            RollbackAnswerHandler argOnAnswer);

        // Shows argMessage (it names the narrator and the exact effect) with Allow and Cancel, refusing in exactly
        // the cases open() does, so false means the caller uses the game's message box. Cancel has the focus;
        // Cancel, Escape and the close control answer argAccepted false. isAnswerable() and close() take
        // Kind::NARRATOR, so a narrator token never matches another caller's opening.
        static bool openNarrator(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer);

        // Shows a plugin's CHIM_API.Confirm question with Allow and Cancel, refusing in exactly the cases open()
        // does; false then means the plugin is told the question was cancelled. Cancel has the focus; Cancel,
        // Escape and the close control answer argAccepted false. isAnswerable() and close() take Kind::PLUGIN.
        static bool openPlugin(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, AnswerHandler argOnAnswer);

        // Called after each player update while the question of argToken waits. False when its dialog
        // is gone or was interrupted by a game menu (also one already closed again), a pause, a lost
        // focus, a reloaded page or a load;
        // the caller must then withdraw the purchase. Never true again for that opening.
        static bool isAnswerable(std::uint64_t argToken, Kind argKind = Kind::PURCHASE);

        // True when the last dialog isAnswerable() closed was closed only because PrismaUI never gave it the focus
        // within FOCUS_GRACE, so the caller may ask the same question in the game's message box instead. Game thread.
        static bool closedWithoutFocus();

        // The question of argToken was withdrawn or expired: closes its dialog without an answer.
        static void close(std::uint64_t argToken, Kind argKind = Kind::PURCHASE);

        // A load or revert closes the dialog; an accept still on its way is discarded.
        static void onGameEnding();

        // Any thread, from the one existing menu listener, for every menu event. The opening of a game
        // menu that takes the screen or pauses the game ends the open dialog from this moment on, also
        // when that menu is closed again before the game thread runs: Buy no longer counts, a game
        // task closes the dialog, and isAnswerable() withdraws its purchase. Closings and every other
        // menu, PrismaUI's own focus menu included, do nothing.
        static void onGameMenuChanged(std::string_view argMenuName, bool argOpening);

        // Game thread. True while any game menu of INTERRUPTING_MENUS is open, the same list whose
        // opening ends the dialog. For callers that open a question on their own and must not ask
        // over a map, journal, lockpicking, book or any other such menu.
        static bool isInterruptingMenuOpen();

        // Block competing inputs while the page or a native prompt owns the question.
        static bool isVisible();

        // Game thread, after the question owners have checked cancellation and expiry.
        static void pollVrPrompt();

    private:
        // Queue a native VR question with exactly one of the two typed handlers.
        static bool openVrPrompt(std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage,
            AnswerHandler argAction, ArrestAnswerHandler argArrest);

        // Which buttons the open dialog shows and which handler gets its answer.


        // Checks that the dialog can own the screen, then shows argMessage as a question of argKind
        // and takes the focus. The caller stores its handler only after this returned true.
        static void sendQuestion(Kind argKind, const std::string& argMessage);
        static bool show(Kind argKind, std::uint64_t argToken, std::uint64_t argEpoch, const std::string& argMessage, bool argHasHandler);

        // The page was loaded or reloaded: closes an open dialog and checks the new page's version.
        static void onDomReady(std::uint64_t argGeneration);

        // An answer from the page: {"opening", "answer"}, where the answer is "buy" | "cancel" for a
        // purchase, "give" | "cancel" for a payment, "submit" | "resist" | "dismiss" for an arrest,
        // "keep" | "delete" | "dismiss" for a rollback, "confirm" | "cancel" for an action and "allow" | "cancel"
        // for a narrator action. argOriginEpoch is
        // LoadEpoch::current() and argGeneration the newest page load when PrismaUI delivered it.
        static void onAnswer(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration);

        // True while this dialog still owns the screen of the game it was opened in. argNeedsFocus false skips only
        // the PrismaUI focus check, for the grace after opening.
        static bool ownsScreen(bool argNeedsFocus = true);

        // Gives the keyboard back, hides and empties the page, and retires the opening.
        static void retire();

        static inline void*         prisma = nullptr;
        static inline std::uint64_t view = 0;
        // Newest page load PrismaUI reported, counted on PrismaUI's thread.
        static inline std::atomic<std::uint64_t> latestDomGeneration = 0;
        // Openings of interrupting game menus seen so far, counted on the menu listener's thread.
        static inline std::atomic<std::uint64_t> menuInterruptions = 0;
        // Page state, game thread only. domGeneration is the page load taken in last.
        static inline bool          pageCompatible = false;
        static inline std::uint64_t domGeneration = 0;
        static inline bool          isOpen = false;
        // Changes on each opening and closing; the page echoes it, so a late or repeated click of an
        // earlier opening answers nothing.
        static inline std::uint64_t openingSequence = 0;
        // The question the open dialog asks, the game it belongs to and who gets the answer; only the
        // handler of openKind is set: onAnswered for a purchase or a payment, onArrestAnswered for an
        // arrest.
        static inline void (*onNoticeClosed)() = nullptr;
        static inline Kind          openKind = Kind::PURCHASE;
        static inline std::uint64_t token = 0;
        static inline std::uint64_t openEpoch = 0;
        static inline AnswerHandler onAnswered = nullptr;
        static inline ArrestAnswerHandler onArrestAnswered = nullptr;
        static inline RollbackAnswerHandler onRollbackAnswered = nullptr;
        // menuInterruptions when the dialog opened, game thread only. A higher count now means a game
        // menu opened over this dialog.
        static inline std::uint64_t openInterruptions = 0;
        // PrismaUI can grant the focus a few frames after Focus(): until FOCUS_GRACE after opening, a dialog that only
        // lacks the focus stays open. Game thread only.
        static constexpr auto FOCUS_GRACE = std::chrono::milliseconds(2000);
        static inline std::chrono::steady_clock::time_point openedAt{};
        static inline bool lastCloseWithoutFocus = false;
    };
}
