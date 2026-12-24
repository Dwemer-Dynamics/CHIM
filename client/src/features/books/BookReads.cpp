// Book reads. See BookReads.h.

#include "features/books/BookReads.h"
#include "features/books/PhysicalDiaries.h"

#include "features/bgl/BglLetterNotes.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/context/ContextEvents.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"

#include <nlohmann/json.hpp>

#include <mutex>
#include <utility>

namespace chim {
    namespace {
        // The newest read sent, and whether the server stored it. Only a recorded book of the load being
        // played can be read by the narrator; the API worker writes it and the game thread reads it. The
        // capture generation tells two reads of the same book in the same load apart, so an older answer
        // cannot mark a newer read recorded.
        struct SentRead {
            std::uint64_t epoch = 0;
            std::uint64_t capture = 0;
            std::string rid;
            bool recorded = false;
        };

        std::mutex sentMutex;
        SentRead sentRead;
        // Last capture generation handed out, guarded by sentMutex; never reused while the plugin runs.
        std::uint64_t lastCapture = 0;
    }

    void BookReads::onBookMenuOpened() {
        // The UI event only says the menu opened; the book is read in a task so the menu's target is set.
        // The previous read stops counting as recorded now, before that task runs, so a press in between
        // can never use it, even when the same book is opened again. The task and its answer carry this
        // capture and may record the read only while it is still the newest.
        std::uint64_t capture;
        {
            std::lock_guard lock(sentMutex);
            capture = ++lastCapture;
            sentRead = SentRead{0, capture, {}, false};
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("book_read_skipped reason=no_task_interface");
            return;
        }
        GameTask::add(tasks, [capture]() { reportOpenBook(capture); });
    }

    bool BookReads::onChatKey() {
        // The key belongs to the book while its menu is open, even when the summary cannot be sent: the
        // chat never opens over a book. The book itself was already sent when the menu opened, on the
        // same ordered queue, so the server knows its text before this request arrives. The summary goes to
        // the selected narrator only when its approved definition asks for it; otherwise to the NPCs as before.
        auto* ui = RE::UI::GetSingleton();
        if (!ui || !ui->IsMenuOpen(RE::BookMenu::MENU_NAME)) {
            return false;
        }
        const auto* book = RE::BookMenu::GetTargetForm();
        if (PhysicalDiaries::owns(book)) {
            return true;
        }
        if (!book) {
            spdlog::warn("book_summary_skipped reason=no_target_book");
            return true;
        }
        // A selected narrator approved to summarize books takes the press before its capture is checked, so a
        // read the server has not acknowledged yet is refused privately and never becomes an NPC request.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (const auto claim = session ? NarratorDialogue::claimBookSummary(*session) : std::nullopt) {
            const auto rid = ReferenceResolver::toRid(book->GetFormID());
            const auto proof = recordedBook(rid);
            const bool recorded = proof && proof->session == claim->session;
            if (NarratorDialogue::requestBookSummary(*claim, rid, recorded)) {
                spdlog::info("narrator_book_summary_pressed title=\"{}\" capture={}", Text::from(book->GetName()), proof ? proof->capture : 0);
            }
            return true;
        }
        // Asking an NPC about the book is a newer request than a narrator reading still waiting to start.
        NarratorDialogue::retireBook("book_summary");
        if (DialogueRequests::sendBookSummary(ReferenceResolver::toRid(book->GetFormID()))) {
            spdlog::info("book_summary_queued title=\"{}\"", Text::from(book->GetName()));
        }
        return true;
    }

    bool BookReads::onNarratorReadKey() {
        // The narrator reads only the exact book the menu shows, and only after the server stored its text
        // for this load, so the server reads it from the stored row and never from a guess. The reading
        // itself waits until every menu has closed.
        auto* ui = RE::UI::GetSingleton();
        if (!ui || !ui->IsMenuOpen(RE::BookMenu::MENU_NAME)) {
            return false;
        }
        const auto* book = RE::BookMenu::GetTargetForm();
        if (PhysicalDiaries::owns(book)) {
            return true;
        }
        if (!book) {
            spdlog::warn("narrator_book_refused reason=no_target_book");
            return true;
        }
        const auto rid = ReferenceResolver::toRid(book->GetFormID());
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        bool recorded;
        {
            std::lock_guard lock(sentMutex);
            recorded = epoch != 0 && sentRead.epoch == epoch && sentRead.rid == rid && sentRead.recorded;
        }
        if (!session || !recorded) {
            spdlog::info("narrator_book_refused reason=not_recorded");
            // The press happens in the book menu, so the reason is a short notice; requestBook gives its own.
            RE::SendHUDMessage::ShowHUDMessage("CHIM: This book is not recorded yet. Close it, open it again and wait a moment.", nullptr, false);
            return true;
        }
        if (NarratorDialogue::requestBook(*session, rid)) {
            spdlog::info("narrator_book_pressed title=\"{}\"", Text::from(book->GetName()));
        }
        return true;
    }

    std::optional<BookReads::RecordedBook> BookReads::recordedBook(const std::string& argRid) {
        // The same proof the narrator reading checks, with the capture that made it, so a later request can
        // name the one read it was granted for. The epoch is read once and its session must still match it.
        const auto epoch = LoadEpoch::ready();
        auto session = LoadEpoch::sessionOf(epoch);
        if (!session || argRid.empty()) {
            return std::nullopt;
        }
        std::lock_guard lock(sentMutex);
        if (sentRead.epoch != epoch || sentRead.rid != argRid || !sentRead.recorded) {
            return std::nullopt;
        }
        return RecordedBook{std::move(*session), argRid, sentRead.capture};
    }

    void BookReads::reportOpenBook(std::uint64_t argCapture) {
        // The menu has a target reference only for a book read where it lies; from the inventory there is
        // none. The server only accepts reads for the playthrough it follows, so nothing is sent while a
        // save is still loading.
        auto* book = RE::BookMenu::GetTargetForm();
        if (PhysicalDiaries::owns(book)) {
            return;
        }
        if (!book) {
            spdlog::warn("book_read_skipped reason=no_target_book");
            return;
        }
        const bool fromWorld = RE::BookMenu::GetTargetReference() != nullptr;
        // The name the player sees: a letter note carries its letter's title, not the book's own name.
        auto title = BglLetterNotes::openBookTitle(*book);
        // A letter is reported with its own title and text. Without BookMenuPatch its note first opens with
        // the note's own text and closes to reopen with the letter; only the reopened one is reported.
        std::string letterBody;
        const auto  opening = BglLetterNotes::get().onBookOpened(*book, title, letterBody);
        if (opening == BglLetterNotes::Opening::REPLACING) {
            return;
        }
        // Read once: a revoke after this check must still withdraw the queued read.
        const auto originEpoch = LoadEpoch::ready();
        if (title.empty() || originEpoch == 0 || SaveState::playthroughId().empty()) {
            return;
        }

        RE::BSString content;
        if (opening == BglLetterNotes::Opening::LETTER) {
            content = letterBody.c_str();
        } else {
            book->GetDescription(content, book);
        }
        nlohmann::json details = {{"rid", ReferenceResolver::toRid(book->GetFormID())}, {"kind", book->IsNoteScroll() ? "note" : "book"},
            {"title", title}, {"content", Text::limit(Text::from(content.c_str()), MAX_CONTENT_LENGTH)}};
        if (book->TeachesSpell()) {
            if (const auto* spell = book->GetSpell()) {
                details["teaches_spell"] = Text::from(spell->GetName());
            }
        } else if (book->TeachesSkill()) {
            details["teaches_skill"] = std::to_string(std::to_underlying(book->GetSkill()));
        }
        nlohmann::json body = {{"type", "book.read"}, {"playthrough_id", SaveState::playthroughId()}, {"gamets", SaveState::currentGamets()},
            {"gametm", ContextEvents::currentGametm()}, {"read_from", fromWorld ? "world" : "inventory"}, {"party", ContextEvents::party()},
            {"book", std::move(details)}};
        auto rid = ReferenceResolver::toRid(book->GetFormID());
        {
            // Names the book only while no newer menu opening has taken a capture since. A stale task still
            // sends its read, as every opening always has, but can never make it usable by the narrator.
            std::lock_guard lock(sentMutex);
            if (sentRead.capture == argCapture) {
                sentRead = SentRead{originEpoch, argCapture, rid, false};
            }
        }
        const auto recorded = [originEpoch, argCapture, rid = std::move(rid)](const ApiResponse& argResponse) {
            onRecorded(argResponse, originEpoch, argCapture, rid);
        };
        if (ApiClient::get().post(READ_PATH, std::move(body), recorded, originEpoch)) {
            spdlog::info("book_read_queued title=\"{}\" read_from={}", title, fromWorld ? "world" : "inventory");
        }
    }

    void BookReads::onRecorded(const ApiResponse& argResponse, std::uint64_t argEpoch, std::uint64_t argCapture, const std::string& argRid) {
        // Nothing waits for the answer: a lost read is only missing from the server and the NPCs' context,
        // and the narrator cannot read that book until it is opened and recorded again.
        if (argResponse.withdrawn) {
            return;
        }
        if (argResponse.status != 200 || !argResponse.body.is_object()) {
            spdlog::warn("book_read_failed status={} error={} answer={}", argResponse.status, argResponse.error, argResponse.body.dump());
            return;
        }
        {
            std::lock_guard lock(sentMutex);
            if (sentRead.epoch == argEpoch && sentRead.capture == argCapture && sentRead.rid == argRid) {
                sentRead.recorded = true;
            }
        }
        spdlog::info("book_read_recorded book_id={} event_id={}", argResponse.body.value("book_id", nlohmann::json()).dump(),
            argResponse.body.value("event_id", nlohmann::json()).dump());
    }
}
