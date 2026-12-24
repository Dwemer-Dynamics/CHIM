// Letters from Background Life NPCs to the player, carried by the vanilla courier. The server asks
// with "bgl.letter.queue" to send one letter and reads it back with "bgl.letter.status". The game
// places one note (a copy of Skyrim.esm's unused DBHandPrintNote, renamed with the letter's title),
// stores the letter's text on disk under its title, and gives the note to the vanilla courier through
// WICourierScript.addRefToContainer, as the old plugin did; the courier finds the player and hands it
// over. When the player opens such a note, BookMenuPatch asks for its text before the menu opens, and the
// menu shows the letter at once: its page drawn by the server when it is on disk, its plain text otherwise. Where
// that patch is not installed, the menu is closed and opened again with the letter. The read is reported
// to the server with the letter's title, so it marks the letter read. The design is in docs/design/bgl-letters.md.

#pragma once

#include "features/rpc/RpcDispatcher.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <map>
#include <memory>
#include <mutex>
#include <optional>
#include <set>
#include <string>

namespace chim {
    // Registers and answers bgl.letter.queue and bgl.letter.status, and shows a letter's text when its note is read.
    class BglLetterNotes {
    public:
        static constexpr auto QUEUE_METHOD = "bgl.letter.queue";
        static constexpr auto STATUS_METHOD = "bgl.letter.status";
        // Skyrim.esm forms: the note every letter copies (DBHandPrintNote, "Note", no script, never placed),
        // the WICourier quest with WICourierScript, and that script's pCourierContainer reference.
        static constexpr RE::FormID NOTE_BOOK = 0xC2BE4;
        static constexpr RE::FormID COURIER_QUEST = 0x39F82;
        static constexpr RE::FormID COURIER_CONTAINER = 0x39FB9;
        // The server's limits: a title of 120 characters and a body of 4000, so at most four bytes each.
        static constexpr std::size_t MAX_TITLE_BYTES = 480;
        static constexpr std::size_t MAX_BODY_BYTES = 16000;
        static constexpr std::size_t MAX_ID = 64;
        // Draws a letter's page. The answer's png is base64, and width and height the size the menu shows it at.
        static constexpr auto PAGE_PATH = "/api/v1/books/letter-page";
        // The note's page in the book menu, in its own units: the whole sheet, as the old plugin used it.
        static constexpr int PAGE_WIDTH = 371;
        static constexpr int PAGE_HEIGHT = 471;
        // Version of the drawn page, part of its file name: raise it when the server draws letters differently.
        static constexpr int PAGE_VERSION = 2;
        // Pages kept on disk; past it the oldest are deleted. A deleted page is asked for again when its letter is read.
        static constexpr std::size_t MAX_PAGES_KEPT = 200;
        // The reason showDropped gets when the inventory closed, where finding no letter is usual.
        static constexpr auto INVENTORY_CLOSED = "inventory_closed";
        // How far from the player, in game units, a dropped letter is looked for.
        static constexpr float DROP_DISTANCE = 1024.0f;

        // What reportOpenBook should do with the book the menu shows.
        enum class Opening : std::uint8_t {
            // Not a letter: report the book as it is.
            OTHER,
            // A letter shown with the note's own text (no BookMenuPatch): the menu is closing to reopen with the letter, so report nothing now.
            REPLACING,
            // The menu shows the letter: report it with argTitle and argBody.
            LETTER
        };

        // The one instance for the process.
        static BglLetterNotes& get();

        // Registers both methods with RpcDispatcher. Called once from the plugin entry point.
        static void install();

        // Plugin load only: installs BookMenuPatch, so letters are shown without reopening the menu.
        static void installReading();

        // Any thread: stores argBody as the text shown for a NOTE_BOOK copy named argTitle (AI quest letters
        // use the same notes). False when it could not be written.
        static bool storeText(const std::string& argTitle, const std::string& argBody);

        // Game thread: true when argReference's inventory holds the letter note named argTitle (NPC plans check a
        // handed-over note with it too).
        static bool holds(RE::TESObjectREFR* argReference, const std::string& argTitle);

        // Game thread: the title of the book the menu shows. The name of the reference read in the world,
        // or of the inventory entry selected when it was read from the inventory; the book's own name otherwise.
        static std::string openBookTitle(RE::TESObjectBOOK& argBook);

        // Game thread, when the book menu shows argBook named argTitle. See Opening. For LETTER, argTitle
        // and argBody receive the letter's title and text.
        Opening onBookOpened(RE::TESObjectBOOK& argBook, std::string& argTitle, std::string& argBody);

        // Main thread, when the book menu closed: opens it again with the letter's text, when a letter is waiting.
        void onBookMenuClosed();

        // Any thread, when the player dropped a note or closed the inventory: enables the letters lying disabled
        // around the player. A letter placed disabled stays so in an inventory and is invisible once dropped.
        static void showDropped(const char* argReason);

        // Any thread (CHIM_Functions.letterNoteHandedOff): the helper gave the note of argToken to the courier.
        void onHandedOff(const std::string& argToken);

        // Any thread (CHIM_Functions.letterNoteFailed): the helper could not place the note or reach the courier.
        void onHandOffFailed(const std::string& argToken, const std::string& argReason);

        // The letter's text as book markup: its title centred, then the body with <, > and & escaped.
        static std::string bookText(const std::string& argTitle, const std::string& argBody);

    private:
        // One letter sent in this process: its load session, title and whether the courier took it.
        struct Letter {
            std::string sessionId;
            std::string title;
            std::string token;
            bool handedOff = false;
            bool failed = false;
        };

        // A letter whose note is being closed, to be opened again with its text.
        struct Reopen {
            RE::FormID referenceId = 0;
            RE::FormID bookId = 0;
            std::string description;
        };

        // A letter BookMenuPatch just gave to the menu, until its read is reported.
        struct Shown {
            std::string title;
            std::string body;
        };

        BglLetterNotes() = default;

        // BookMenuPatch's handler: the letter's markup when argBook is a letter note, nothing for any other book.
        static std::optional<std::string> textToOpen(RE::TESObjectBOOK& argBook, const RE::ExtraDataList* argExtraList,
            RE::TESObjectREFR* argReference);

        // The markup of the letter's page, or empty when it is not on disk.
        static std::string pageMarkup(const std::string& argTitle, const std::string& argBody);

        // Any thread: asks the server to draw the letter's page, unless it is on disk or already asked for.
        static void requestPage(const std::string& argTitle, const std::string& argBody);

        // API worker: stores the page the server drew as argFile. A server that did not answer is asked again
        // at the next chance; one that refused the letter, or does not know the route, is not until a restart.
        void onPage(const ApiResponse& argResponse, const std::string& argFile);

        // Deletes the oldest pages above MAX_PAGES_KEPT.
        static void prunePages();

        // The folder of drawn pages, inside the game's textures, and the file name of one letter's page.
        static std::filesystem::path pageFolder();
        static std::string pageFile(const std::string& argTitle, const std::string& argBody);

        // params {playthrough_id, session_id, letter_id, title, body}: places the note for the courier once.
        // Errors: bad_params, wrong_session, storage_failed.
        static RpcOutcome queue(const nlohmann::json& argParams);

        // params {playthrough_id, session_id, letter_id}: reads where that letter's note is, placing nothing.
        // Errors: bad_params, wrong_session.
        static RpcOutcome status(const nlohmann::json& argParams);

        // The answer both methods share: the scope, the letter, and where its note is now.
        static nlohmann::json answer(const nlohmann::json& argParams, std::int64_t argLetterId, const std::string& argTitle);

        // The folder of stored letters, and the files of one title's text and of one letter's title.
        static std::filesystem::path folder();
        static std::filesystem::path textPath(const std::string& argTitle);
        static std::filesystem::path titlePath(std::int64_t argLetterId);

        // Writes argText to argPath whole; false when it could not.
        static bool writeFile(const std::filesystem::path& argPath, const std::string& argText);

        // The whole content of argPath, or nothing when it cannot be read.
        static std::optional<std::string> readFile(const std::filesystem::path& argPath);


        // The letters sent in this process, by letter_id. The Papyrus helper reports from its own thread.
        std::mutex lettersMutex;
        std::map<std::int64_t, Letter> letters;
        std::uint64_t nextToken = 1;

        // Files of the pages asked for and not to be asked for again. Any thread.
        std::mutex pagesMutex;
        std::set<std::string> requestedPages;

        // The letter the menu is opening with. The menu may open on another thread than the report's.
        std::mutex shownMutex;
        std::optional<Shown> shown;

        // The menu reopen. Touched only on the game and main threads, which are the same thread here.
        std::optional<Reopen> pendingReopen;
        bool reopening = false;
        std::unique_ptr<RE::BSString> shownDescription;
    };
}
