// One CHIM journal form per issued diary. Skyrim owns item movement, the loaded session owns the pages.
#include "features/books/PhysicalDiaries.h"

#include "core/LoadEpoch.h"
#include "features/bgl/BglLetterNotes.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"

#include <algorithm>
#include <array>
#include <chrono>
#include <map>
#include <mutex>
#include <set>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;
        constexpr auto REFRESH = std::chrono::seconds(15);
        constexpr RE::FormID FIRST_BOOK = 0xC00;
        constexpr std::size_t CAPACITY = 256;
        constexpr auto PATH = "/api/v1/context/diaries";

        struct Pages {
            std::string title;
            std::string markup;
            std::string plugin;
            RE::FormID  refid;
        };

        // Only the book menu may read pages off the game thread.
        std::mutex pagesMutex;
        std::map<std::uint32_t, Pages> pages;
        std::array<std::uint32_t, CAPACITY> authors{};
        std::string revision;
        std::uint64_t epoch = 0;
        Clock::time_point nextCheck{};
        std::mutex replyMutex;
        std::optional<std::pair<LoadSession, ApiResponse>> reply;
        bool pending = false;
        Clock::time_point expires{};
        bool enabled = false;
        bool invalidSave = false;

        // Check the generated record before doing anything to its name or inventory.
        RE::TESObjectBOOK* journal(std::size_t argIndex) {
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* book = data ? data->LookupForm<RE::TESObjectBOOK>(FIRST_BOOK + static_cast<RE::FormID>(argIndex), "CHIM.esp") : nullptr;
            return PhysicalDiaries::owns(book) ? book : nullptr;
        }

        // Keep the slot even if the book is no longer in its original owner's inventory.
        // An actor who cannot be resolved yet gets another chance on the next poll.
        void issueBooks() {
            for (const auto& [author, entry] : pages) {
                auto slot = std::ranges::find(authors, author);
                if (slot != authors.end()) {
                    if (auto* book = journal(slot - authors.begin())) {
                        book->fullName = entry.title.c_str();
                    }
                    continue;
                }
                auto* actor = entry.plugin.empty() ? ReferenceResolver::findActor(entry.refid) :
                    ReferenceResolver::findActor(entry.plugin, entry.refid);
                if (!actor || actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || !actor->Is3DLoaded()) {
                    continue;
                }
                slot = std::ranges::find(authors, 0U);
                if (slot == authors.end()) {
                    spdlog::warn("physical_diary_capacity_reached");
                    return;
                }
                const auto index = slot - authors.begin();
                auto* book = journal(index);
                if (!book) {
                    spdlog::warn("physical_diary_missing_form index={}", index);
                    return;
                }
                book->fullName = entry.title.c_str();
                {
                    std::lock_guard lock(pagesMutex);
                    *slot = author;
                }
                actor->AddObjectToContainer(book, nullptr, 1, nullptr);
                const auto inventory = actor->GetInventoryCounts([book](RE::TESBoundObject& argItem) { return &argItem == book; });
                const auto held = inventory.find(book);
                spdlog::info("physical_diary_issued character={} actor={:08X} book={:08X} count={}", author, actor->GetFormID(),
                    book->GetFormID(), held == inventory.end() ? 0 : held->second);
            }
        }

        // Reject the whole reply on a malformed entry. Never leave another author's text in a slot.
        bool accept(const nlohmann::json& argData, const LoadSession& argOrigin) {
            if (!argData.is_object() || argData.value("type", "") != "diary.physical" ||
                argData.value("session_id", "") != argOrigin.sessionId || argData.value("playthrough_id", "") != argOrigin.playthroughId) {
                return false;
            }
            const auto updated = argData.value("revision", "");
            if (updated.size() != 64) {
                return false;
            }
            if (!argData.contains("books")) {
                return revision == updated;
            }
            const auto& books = argData.at("books");
            if (!books.is_array() || books.size() > CAPACITY) {
                return false;
            }
            std::map<std::uint32_t, Pages> next;
            for (const auto& item : books) {
                const auto id = item.at("character_id").get<std::int64_t>();
                const auto name = item.value("name", "");
                const auto body = item.value("text", "");
                const auto plugin = item.value("plugin", "");
                const auto refid = ReferenceResolver::parseRid(item.value("refid", ""));
                if (id <= 0 || id > INT32_MAX || name.empty() || name.size() > 512 || body.empty() || body.size() > 164000 ||
                    plugin.size() > 260 || !refid || next.contains(static_cast<std::uint32_t>(id))) {
                    return false;
                }
                const auto title = name + "'s Diary";
                next.emplace(static_cast<std::uint32_t>(id), Pages{title, BglLetterNotes::bookText(title, body), plugin, *refid});
            }
            spdlog::info("physical_diary_refresh books={}", next.size());
            pages.swap(next);
            revision = updated;
            return true;
        }
    }

    void PhysicalDiaries::enable() {
        // Called once when the existing book reader is installed.
        enabled = true;
    }

    bool PhysicalDiaries::owns(const RE::TESForm* argForm) {
        // Filter by local ID first. The same number in any other plugin is unrelated.
        if (!argForm || !argForm->Is(RE::FormType::Book)) {
            return false;
        }
        const auto local = argForm->GetLocalFormID();
        const auto* file = argForm->GetFile(0);
        return local >= FIRST_BOOK && local < FIRST_BOOK + CAPACITY && file && _stricmp(file->GetFilename().data(), "CHIM.esp") == 0;
    }

    std::optional<std::string> PhysicalDiaries::open(const RE::TESObjectBOOK& argBook) {
        // A revoked, expired or stale book opens with the harmless blank description from CHIM.esp.
        if (!owns(&argBook)) {
            return std::nullopt;
        }
        std::lock_guard lock(pagesMutex);
        const auto author = authors[argBook.GetLocalFormID() - FIRST_BOOK];
        const auto entry = pages.find(author);
        if (entry == pages.end() || !LoadEpoch::isReady(epoch) || Clock::now() >= expires) {
            return std::nullopt;
        }
        spdlog::info("physical_diary_open character={} book={:08X}", author, argBook.GetFormID());
        return entry->second.markup;
    }

    void PhysicalDiaries::poll() {
        // The worker hands over one reply. Only the next player update may touch an inventory.
        if (!enabled || invalidSave) {
            return;
        }
        if (pending) {
            std::optional<std::pair<LoadSession, ApiResponse>> received;
            {
                std::lock_guard lock(replyMutex);
                if (!reply) {
                    return;
                }
                received.swap(reply);
            }
            pending = false;
            const auto& [origin, response] = *received;
            if (!LoadEpoch::matches(origin)) {
                return;
            }
            bool valid = false;
            {
                std::lock_guard lock(pagesMutex);
                try {
                    valid = response.status == 200 && accept(response.body, origin);
                } catch (const nlohmann::json::exception&) {
                    valid = false;
                }
                epoch = origin.localEpoch;
                expires = Clock::now() + REFRESH * 2;
                if (!valid) {
                    pages.clear();
                    revision.clear();
                    spdlog::warn("physical_diary_read_failed status={}", response.status);
                }
            }
            if (valid) {
                issueBooks();
            }
            nextCheck = Clock::now() + REFRESH;
        }
        if (Clock::now() < nextCheck) {
            return;
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            return;
        }
        nextCheck = Clock::now() + REFRESH;
        const nlohmann::json body = {{"type", "diary.physical"}, {"playthrough_id", session->playthroughId},
            {"session_id", session->sessionId}, {"revision", revision}};
        pending = ApiClient::get().post(PATH, body, [origin = *session](const ApiResponse& argResponse) {
            std::lock_guard lock(replyMutex);
            if (LoadEpoch::matches(origin)) {
                reply.emplace(origin, argResponse);
            }
        }, session->localEpoch);
        if (!pending) {
            spdlog::warn("physical_diary_request_rejected");
        }
    }

    void PhysicalDiaries::write(SKSE::SerializationInterface& argStream) {
        // Persist a bad record as unusable instead of silently reassigning its books.
        std::lock_guard lock(pagesMutex);
        if (!argStream.OpenRecord(RECORD_TYPE, invalidSave ? 0 : 1) ||
            !argStream.WriteRecordData(authors.data(), sizeof(authors))) {
            spdlog::error("physical_diary_save_failed");
        }
    }

    void PhysicalDiaries::read(SKSE::SerializationInterface& argStream, std::uint32_t argVersion, std::uint32_t argLength) {
        // Zero means unissued. A repeated owner makes the saved assignment ambiguous.
        std::lock_guard lock(pagesMutex);
        std::set<std::uint32_t> seen;
        if (argVersion != 1 || argLength != sizeof(authors) || argStream.ReadRecordData(authors.data(), argLength) != argLength ||
            std::ranges::any_of(authors, [&seen](auto id) { return id && !seen.insert(id).second; })) {
            invalidSave = true;
            spdlog::error("physical_diary_save_invalid");
        }
    }

    void PhysicalDiaries::reset() {
        // Forget permissions and content on every revert, including loads of pre-feature saves.
        std::scoped_lock lock(pagesMutex, replyMutex);
        pending = false;
        reply.reset();
        for (std::size_t i = 0; i < CAPACITY; ++i) {
            if (authors[i]) {
                if (auto* book = journal(i)) {
                    book->fullName = "Diary";
                }
            }
        }
        authors.fill(0);
        pages.clear();
        revision.clear();
        epoch = 0;
        nextCheck = {};
        invalidSave = false;
    }
}
