// Letters from Background Life NPCs to the player, carried by the vanilla courier. See BglLetterNotes.h.

#include "features/bgl/BglLetterNotes.h"
#include "features/books/PhysicalDiaries.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "skyrim/BookMenuPatch.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <format>
#include <fstream>
#include <sstream>
#include <string_view>
#include <system_error>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        // The string field argKey of argParams when it is 1 to argMax bytes long, else empty.
        std::string textOf(const nlohmann::json& argParams, const char* argKey, std::size_t argMax) {
            const auto found = argParams.find(argKey);
            if (found == argParams.end() || !found->is_string()) {
                return {};
            }
            auto value = found->get<std::string>();
            return value.size() <= argMax ? value : std::string();
        }

        // The positive letter_id of argParams, or 0.
        std::int64_t letterIdOf(const nlohmann::json& argParams) {
            const auto found = argParams.find("letter_id");
            if (found == argParams.end() || !found->is_number_integer()) {
                return 0;
            }
            const auto value = found->get<std::int64_t>();
            return value > 0 ? value : 0;
        }

        // True when argParams names the load being played.
        bool currentLoad(const nlohmann::json& argParams) {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            return session && session->sessionId == textOf(argParams, "session_id", BglLetterNotes::MAX_ID) &&
                   session->playthroughId == textOf(argParams, "playthrough_id", BglLetterNotes::MAX_ID);
        }

        // The Skyrim.esm form argLocalId as type T, or nullptr.
        template <class T>
        T* skyrimForm(RE::FormID argLocalId) {
            auto* data = RE::TESDataHandler::GetSingleton();
            return data ? data->LookupForm<T>(argLocalId, "Skyrim.esm") : nullptr;
        }

        // A stable file name for argText: its FNV-1a hash as 16 hex digits.
        std::string hashKey(const std::string& argText) {
            std::uint64_t hash = 14695981039346656037ULL;
            for (const unsigned char character : argText) {
                hash = (hash ^ character) * 1099511628211ULL;
            }
            return std::format("{:016x}", hash);
        }
    }

    BglLetterNotes& BglLetterNotes::get() {
        // Heap allocated and never deleted: game tasks and Papyrus may still reference it while the process ends.
        static auto* instance = new BglLetterNotes();
        return *instance;
    }

    void BglLetterNotes::install() {
        // Notes and inventories are engine data, so both calls run on the game thread and keep their connection.
        RpcDispatcher::get().add(QUEUE_METHOD, RpcDispatcher::Thread::BoundTask, queue);
        RpcDispatcher::get().add(STATUS_METHOD, RpcDispatcher::Thread::BoundTask, status);
    }

    void BglLetterNotes::installReading() {
        // Without the patch the letter still shows, by closing and reopening the menu.
        if (!BookMenuPatch::install(&BglLetterNotes::textToOpen)) {
            spdlog::warn("bgl_letter_note_reopen_mode reason=book_menu_patch_unavailable");
        } else {
            PhysicalDiaries::enable();
        }
    }

    std::optional<std::string> BglLetterNotes::textToOpen(RE::TESObjectBOOK& argBook, const RE::ExtraDataList* argExtraList,
        RE::TESObjectREFR* argReference) {
        // Every opening forgets the letter before it, so a report can never use an older one.
        auto&       notes = get();
        const auto* note = skyrimForm<RE::TESObjectBOOK>(NOTE_BOOK);
        {
            std::lock_guard lock(notes.shownMutex);
            notes.shown.reset();
        }
        if (!note || &argBook != note) {
            return PhysicalDiaries::open(argBook);
        }
        // The name is the reference's when it lies in the world, or the item stack's when read from a menu.
        std::string title;
        if (argReference) {
            title = Text::from(argReference->GetDisplayFullName());
        } else if (argExtraList) {
            title = Text::from(const_cast<RE::ExtraDataList*>(argExtraList)->GetDisplayName(&argBook));
        }
        auto body = title.empty() ? std::nullopt : readFile(textPath(title));
        if (!body) {
            return std::nullopt;
        }
        auto       text = pageMarkup(title, *body);
        const bool drawn = !text.empty();
        if (!drawn) {
            // The text is shown now, and the page the next time this letter is read.
            requestPage(title, *body);
            text = bookText(title, *body);
        }
        spdlog::info("bgl_letter_note_opening title=\"{}\" from={} shown_as={}", title, argReference ? "world" : "menu", drawn ? "page" : "text");
        std::lock_guard lock(notes.shownMutex);
        notes.shown = Shown{std::move(title), std::move(*body)};
        return text;
    }

    std::string BglLetterNotes::pageMarkup(const std::string& argTitle, const std::string& argBody) {
        // The file is written whole before it gets this name, so one that exists is complete.
        const auto      file = pageFile(argTitle, argBody);
        std::error_code error;
        if (!std::filesystem::is_regular_file(pageFolder() / file, error)) {
            return {};
        }
        return std::format("<img src='img://textures/CHIM/Letters/{}' width='{}' height='{}'>\r\n", file, PAGE_WIDTH, PAGE_HEIGHT);
    }

    void BglLetterNotes::requestPage(const std::string& argTitle, const std::string& argBody) {
        // The server repeats bgl.letter.queue until the courier has the note, so most calls find the page.
        const auto      file = pageFile(argTitle, argBody);
        std::error_code error;
        if (std::filesystem::is_regular_file(pageFolder() / file, error)) {
            return;
        }
        auto& notes = get();
        {
            std::lock_guard lock(notes.pagesMutex);
            if (!notes.requestedPages.insert(file).second) {
                return;
            }
        }
        const bool queued = ApiClient::get().post(PAGE_PATH, {{"title", argTitle}, {"text", argBody}},
            [file](const ApiResponse& argResponse) { get().onPage(argResponse, file); });
        if (!queued) {
            std::lock_guard lock(notes.pagesMutex);
            notes.requestedPages.erase(file);
        }
    }

    void BglLetterNotes::onPage(const ApiResponse& argResponse, const std::string& argFile) {
        // 1. Only a whole PNG is accepted; anything else leaves the letter as text.
        // 2. It is written under another name and renamed, so the menu never loads half a file.
        const bool refused = argResponse.status >= 400 && argResponse.status < 500;
        const auto encoded = argResponse.status == 200 && argResponse.body.is_object() ? argResponse.body.value("png", nlohmann::json()) : nlohmann::json();
        const auto png = encoded.is_string() ? Text::fromBase64(encoded.get_ref<const std::string&>()) : std::nullopt;
        const bool whole = png && png->starts_with("\x89PNG\r\n\x1a\n") && png->ends_with("IEND\xAE\x42\x60\x82");
        bool       stored = false;
        if (whole) {
            const auto      target = pageFolder() / argFile;
            const auto      partial = pageFolder() / (argFile + ".tmp");
            std::error_code error;
            if (writeFile(partial, *png)) {
                std::filesystem::rename(partial, target, error);
                stored = !error;
            }
            if (!stored) {
                std::filesystem::remove(partial, error);
            }
        }
        if (!refused) {
            std::lock_guard lock(pagesMutex);
            requestedPages.erase(argFile);
        }
        if (!stored) {
            spdlog::warn("bgl_letter_page_missing file={} status={} error={} whole={}", argFile, argResponse.status, argResponse.error, whole);
            return;
        }
        spdlog::info("bgl_letter_page_stored file={} bytes={}", argFile, png->size());
        prunePages();
    }

    void BglLetterNotes::prunePages() {
        // Only the API worker stores and prunes pages, so nothing changes the folder meanwhile.
        std::vector<std::pair<std::filesystem::file_time_type, std::filesystem::path>> pages;
        std::error_code error;
        for (std::filesystem::directory_iterator entry(pageFolder(), error), end; !error && entry != end; entry.increment(error)) {
            std::error_code timeError;
            const auto      written = entry->last_write_time(timeError);
            if (!timeError && entry->path().extension() == ".png") {
                pages.emplace_back(written, entry->path());
            }
        }
        if (pages.size() <= MAX_PAGES_KEPT) {
            return;
        }
        std::ranges::sort(pages);
        for (std::size_t index = 0; index < pages.size() - MAX_PAGES_KEPT; ++index) {
            std::filesystem::remove(pages[index].second, error);
        }
    }

    std::filesystem::path BglLetterNotes::pageFolder() {
        // The book menu loads img:// files only from the game's data.
        return std::filesystem::path("Data") / "textures" / "CHIM" / "Letters";
    }

    std::string BglLetterNotes::pageFile(const std::string& argTitle, const std::string& argBody) {
        // The name covers the title, the text and the look, so another text is always another image and the
        // game never shows a texture it kept from before.
        return hashKey(std::format("{}\n{}\n{}", PAGE_VERSION, argTitle, argBody)) + ".png";
    }

    RpcOutcome BglLetterNotes::queue(const nlohmann::json& argParams) {
        // 1. The call is checked whole, and only the load being played may send a letter.
        // 2. The text is stored first, so the note can always be read once the player has it.
        // 3. A note already with the player or the courier, or one being handed over, is never placed again.
        const auto letterId = letterIdOf(argParams);
        const auto title = textOf(argParams, "title", MAX_TITLE_BYTES);
        const auto body = textOf(argParams, "body", MAX_BODY_BYTES);
        if (letterId == 0 || title.empty() || body.empty() || Text::folded(title).empty()) {
            return RpcOutcome::failure("bad_params", "The call needs letter_id, title and body.");
        }
        if (!currentLoad(argParams)) {
            return RpcOutcome::failure("wrong_session", "The call is for another load than the one being played.");
        }
        if (!writeFile(textPath(title), body) || !writeFile(titlePath(letterId), title)) {
            return RpcOutcome::failure("storage_failed", "The letter's text could not be stored.");
        }

        requestPage(title, body);

        auto&      notes = get();
        const auto sessionId = textOf(argParams, "session_id", MAX_ID);
        auto*      container = skyrimForm<RE::TESObjectREFR>(COURIER_CONTAINER);
        const bool placed = holds(RE::PlayerCharacter::GetSingleton(), title) || holds(container, title);
        std::string token;
        {
            std::lock_guard lock(notes.lettersMutex);
            auto&           letter = notes.letters[letterId];
            const bool      sent = letter.sessionId == sessionId && !letter.failed;
            if (!placed && !sent) {
                letter = Letter{sessionId, title, std::format("letter-note-{}", notes.nextToken++), false, false};
                token = letter.token;
            }
        }
        auto* note = skyrimForm<RE::TESObjectBOOK>(NOTE_BOOK);
        if (!token.empty() && (!note || !Papyrus::letterNoteToCourier(note, title, token))) {
            notes.onHandOffFailed(token, note ? "helper_not_queued" : "no_note_book");
        } else if (!token.empty()) {
            spdlog::info("bgl_letter_note_queued letter={} token={}", letterId, token);
        }
        return RpcOutcome::success(answer(argParams, letterId, title));
    }

    RpcOutcome BglLetterNotes::status(const nlohmann::json& argParams) {
        // The title comes from this process, or from the file written when the letter was queued.
        const auto letterId = letterIdOf(argParams);
        if (letterId == 0) {
            return RpcOutcome::failure("bad_params", "The call needs letter_id.");
        }
        if (!currentLoad(argParams)) {
            return RpcOutcome::failure("wrong_session", "The call is for another load than the one being played.");
        }
        std::string title;
        {
            auto&           notes = get();
            std::lock_guard lock(notes.lettersMutex);
            const auto      found = notes.letters.find(letterId);
            title = found == notes.letters.end() ? std::string() : found->second.title;
        }
        if (title.empty()) {
            title = readFile(titlePath(letterId)).value_or(std::string());
        }
        return RpcOutcome::success(answer(argParams, letterId, title));
    }

    nlohmann::json BglLetterNotes::answer(const nlohmann::json& argParams, std::int64_t argLetterId, const std::string& argTitle) {
        // Only what the inventories show now is claimed: the player holding the note is the delivery,
        // the courier's container holding it is the handoff. An unknown title claims neither.
        const bool playerHolding = !argTitle.empty() && holds(RE::PlayerCharacter::GetSingleton(), argTitle);
        const bool courierHolding = !playerHolding && !argTitle.empty() && holds(skyrimForm<RE::TESObjectREFR>(COURIER_CONTAINER), argTitle);
        return {{"playthrough_id", argParams.value("playthrough_id", "")}, {"session_id", argParams.value("session_id", "")}, {"letter_id", argLetterId},
            {"receipt", playerHolding ? "observed" : "queued"}, {"observed_delivery", playerHolding}, {"player_holding", playerHolding},
            {"courier_holding", courierHolding}};
    }

    bool BglLetterNotes::holds(RE::TESObjectREFR* argReference, const std::string& argTitle) {
        // Every stack of the note is compared by its own name, so several letters in one inventory stay apart.
        auto* note = skyrimForm<RE::TESObjectBOOK>(NOTE_BOOK);
        if (!argReference || !note) {
            return false;
        }
        const auto wanted = Text::folded(argTitle);
        auto       inventory = argReference->GetInventory([note](RE::TESBoundObject& argObject) { return &argObject == note; });
        const auto found = inventory.find(note);
        if (found == inventory.end() || found->second.first <= 0 || !found->second.second || !found->second.second->extraLists) {
            return false;
        }
        for (auto* extraList : *found->second.second->extraLists) {
            const char* name = extraList ? extraList->GetDisplayName(note) : nullptr;
            if (name && Text::folded(name) == wanted) {
                return true;
            }
        }
        return false;
    }

    bool BglLetterNotes::storeText(const std::string& argTitle, const std::string& argBody) {
        // The same file a Background Life letter of that title uses, so the read path shows it unchanged.
        if (argBody.empty() || Text::folded(argTitle).empty() || !writeFile(textPath(argTitle), argBody)) {
            return false;
        }
        requestPage(argTitle, argBody);
        return true;
    }

    std::string BglLetterNotes::openBookTitle(RE::TESObjectBOOK& argBook) {
        // From the world the reference carries the name; from the inventory, the entry selected when the
        // book was opened does. Any other source falls back to the book's own name.
        if (const auto reference = RE::BookMenu::GetTargetReference()) {
            return Text::from(reference->GetDisplayFullName());
        }
        auto* ui = RE::UI::GetSingleton();
        auto  menu = ui && ui->IsMenuOpen(RE::InventoryMenu::MENU_NAME) ? ui->GetMenu<RE::InventoryMenu>() : RE::GPtr<RE::InventoryMenu>{};
        auto* list = menu ? menu->GetRuntimeData().itemList : nullptr;
        auto* item = list ? list->GetSelectedItem() : nullptr;
        auto* entry = item ? item->data.objDesc : nullptr;
        if (entry && entry->object == &argBook) {
            if (const char* name = entry->GetDisplayName()) {
                return Text::from(name);
            }
        }
        return Text::from(argBook.GetName());
    }

    BglLetterNotes::Opening BglLetterNotes::onBookOpened(RE::TESObjectBOOK& argBook, std::string& argTitle, std::string& argBody) {
        // 1. A letter BookMenuPatch gave to the menu is already on screen: it is the read to report.
        // 2. Without it, a first opening of a letter note closes the menu and waits for onBookMenuClosed(),
        //    and the reopening this plugin asked for is the read to report.
        std::optional<Shown> letter;
        {
            std::lock_guard lock(shownMutex);
            letter = std::exchange(shown, std::nullopt);
        }
        const auto* note = skyrimForm<RE::TESObjectBOOK>(NOTE_BOOK);
        if (!note || &argBook != note) {
            reopening = false;
            return Opening::OTHER;
        }
        if (letter) {
            reopening = false;
            argTitle = std::move(letter->title);
            argBody = std::move(letter->body);
            return Opening::LETTER;
        }
        const auto body = readFile(textPath(argTitle));
        if (!body) {
            reopening = false;
            return Opening::OTHER;
        }
        if (reopening) {
            reopening = false;
            argBody = *body;
            return Opening::LETTER;
        }
        const auto reference = RE::BookMenu::GetTargetReference();
        pendingReopen = Reopen{reference ? reference->GetFormID() : 0, argBook.GetFormID(), bookText(argTitle, *body)};
        if (auto* queue = RE::UIMessageQueue::GetSingleton()) {
            queue->AddMessage(RE::BookMenu::MENU_NAME, RE::UI_MESSAGE_TYPE::kHide, nullptr);
        }
        spdlog::info("bgl_letter_note_reopening title=\"{}\"", argTitle);
        return Opening::REPLACING;
    }

    void BglLetterNotes::onBookMenuClosed() {
        // The menu must be fully closed before it can open again, so the reopen runs as a game task.
        if (!pendingReopen) {
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            pendingReopen.reset();
            return;
        }
        GameTask::add(tasks, [this]() {
            if (!pendingReopen) {
                return;
            }
            const auto reopen = std::move(*pendingReopen);
            pendingReopen.reset();
            auto* book = RE::TESForm::LookupByID<RE::TESObjectBOOK>(reopen.bookId);
            auto* reference = reopen.referenceId ? RE::TESForm::LookupByID<RE::TESObjectREFR>(reopen.referenceId) : nullptr;
            if (!book) {
                return;
            }
            const RE::NiPoint3  position = reference ? reference->GetPosition() : RE::NiPoint3{};
            const RE::NiMatrix3 rotation = reference ? RE::NiMatrix3(reference->GetAngle()) : RE::NiMatrix3{};
            const float         scale = reference ? reference->GetScale() : 1.0f;
            // The engine keeps a reference to the description while the menu is open, so it outlives this task.
            shownDescription = std::make_unique<RE::BSString>(reopen.description.c_str());
            reopening = true;
            // CommonLibSSE-NG 20.1.0 declares BookMenu::OpenBookMenu without defining it, so the engine function is called here.
            using OpenBookMenu = void(const RE::BSString&, const RE::ExtraDataList*, RE::TESObjectREFR*, RE::TESObjectBOOK*,
                const RE::NiPoint3&, const RE::NiMatrix3&, float, bool);
            static REL::Relocation<OpenBookMenu> openBookMenu{RELOCATION_ID(50122, 51053)};
            openBookMenu(*shownDescription, nullptr, reference, book, position, rotation, scale, true);
        });
    }

    void BglLetterNotes::showDropped(const char* argReason) {
        // The drop is still running when its event arrives, so the letters are looked for in the next task.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        tasks->AddTask([argReason] {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* cell = player ? player->GetParentCell() : nullptr;
            if (!cell) {
                return;
            }
            // 1. The visitor holds the cell's lock, so the notes are only collected there. Outdoors a
            //    persistent reference belongs to the world's persistent cell.
            std::vector<RE::NiPointer<RE::TESObjectREFR>> notes;
            const auto collect = [&notes](RE::TESObjectREFR* argReference) {
                const auto* base = argReference->GetBaseObject();
                if (base && base->GetFormID() == NOTE_BOOK && !argReference->IsDeleted()) {
                    notes.emplace_back(argReference);
                }
                return RE::BSContainer::ForEachResult::kContinue;
            };
            const auto  origin = player->GetPosition();
            const auto* world = cell->IsInteriorCell() ? nullptr : player->GetWorldspace();
            cell->ForEachReferenceInRange(origin, DROP_DISTANCE, collect);
            if (world && world->persistentCell && world->persistentCell != cell) {
                world->persistentCell->ForEachReferenceInRange(origin, DROP_DISTANCE, collect);
            }
            // 2. Only a note with a stored text is a letter; another mod's copy keeps its state.
            for (const auto& note : notes) {
                const auto title = Text::from(note->GetDisplayFullName());
                std::error_code error;
                if (title.empty() || !std::filesystem::is_regular_file(textPath(title), error)) {
                    continue;
                }
                const bool disabled = note->IsDisabled();
                if (disabled) {
                    note->Enable(false);
                }
                const auto position = note->GetPosition();
                spdlog::info("bgl_letter_note_on_ground reason={} title=\"{}\" reference={:08X} was_disabled={} disabled={} flags={:08X} loaded_3d={} "
                             "distance={:.0f} height={:.0f}",
                    argReason, title, note->GetFormID(), disabled, note->IsDisabled(), note->GetFormFlags(), note->Is3DLoaded(),
                    origin.GetDistance(position), position.z - origin.z);
            }
            if (notes.empty() && std::string_view(argReason) != INVENTORY_CLOSED) {
                spdlog::warn("bgl_letter_note_not_on_ground reason={}", argReason);
            }
        });
    }

    void BglLetterNotes::onHandedOff(const std::string& argToken) {
        // Only the token's own letter is marked; the answer itself is read from the inventories.
        std::lock_guard lock(lettersMutex);
        for (auto& [letterId, letter] : letters) {
            if (letter.token == argToken) {
                letter.handedOff = true;
                spdlog::info("bgl_letter_note_handed_off letter={} token={}", letterId, argToken);
            }
        }
    }

    void BglLetterNotes::onHandOffFailed(const std::string& argToken, const std::string& argReason) {
        // A failed handoff lets the server's next queue call place the note again.
        std::lock_guard lock(lettersMutex);
        for (auto& [letterId, letter] : letters) {
            if (letter.token == argToken) {
                letter.failed = true;
                spdlog::warn("bgl_letter_note_failed letter={} token={} reason={}", letterId, argToken, argReason);
            }
        }
    }

    std::filesystem::path BglLetterNotes::folder() {
        // Next to the plugin's other data, so it survives loads and restarts.
        return std::filesystem::path("Data") / "SKSE" / "Plugins" / "CHIM" / "letters";
    }

    std::filesystem::path BglLetterNotes::textPath(const std::string& argTitle) {
        // One file per title: the note carries only its name.
        return folder() / (hashKey(Text::folded(argTitle)) + ".txt");
    }

    std::filesystem::path BglLetterNotes::titlePath(std::int64_t argLetterId) {
        // One file per letter, so a status read after a restart still knows which note to look for.
        return folder() / std::format("id-{}.txt", argLetterId);
    }

    bool BglLetterNotes::writeFile(const std::filesystem::path& argPath, const std::string& argText) {
        // The folder is created on first use; an error is logged and reported to the caller.
        std::error_code error;
        std::filesystem::create_directories(argPath.parent_path(), error);
        std::ofstream output(argPath, std::ios::binary | std::ios::trunc);
        if (error || !output) {
            spdlog::warn("bgl_letter_note_store_failed path={} error={}", argPath.string(), error.message());
            return false;
        }
        output.write(argText.data(), static_cast<std::streamsize>(argText.size()));
        return static_cast<bool>(output);
    }

    std::optional<std::string> BglLetterNotes::readFile(const std::filesystem::path& argPath) {
        // A missing or empty file reads as nothing.
        std::ifstream input(argPath, std::ios::binary);
        if (!input) {
            return std::nullopt;
        }
        std::ostringstream content;
        content << input.rdbuf();
        auto text = content.str();
        return text.empty() ? std::nullopt : std::optional(std::move(text));
    }

    std::string BglLetterNotes::bookText(const std::string& argTitle, const std::string& argBody) {
        // The book menu reads its own markup, so the letter's characters that start markup are escaped.
        const auto escape = [](const std::string& argText) {
            std::string result;
            result.reserve(argText.size());
            for (const char character : argText) {
                switch (character) {
                    case '<': result += "&lt;"; break;
                    case '>': result += "&gt;"; break;
                    case '&': result += "&amp;"; break;
                    case '\r': break;
                    default: result += character;
                }
            }
            return result;
        };
        return "<p align='center'>" + escape(argTitle) + "</p>\n\n" + escape(argBody);
    }
}
