// Resolves an already-held book and copies its text for the server on the game thread.
// An optional base FormID narrows the exact search. An optional query matches admitted request text.
#include "features/rpc/BookLookupRpc.h"
#include "features/books/PhysicalDiaries.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/BookTitleMatch.h"
#include "features/rpc/RpcDispatcher.h"

#include <algorithm>
#include <array>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        constexpr std::size_t MAX_TITLE_BYTES = 512;
        constexpr std::size_t MAX_CONTENT_BYTES = 200000;
        constexpr std::size_t MAX_INVENTORY_ENTRIES = 4096;
        // Held book names written to the lookup log, so a miss shows what the title was compared with.
        constexpr std::size_t MAX_LOGGED_BOOKS = 12;

        struct Match {
            RE::TESObjectBOOK* book = nullptr;
            bool               ambiguous = false;
            bool               nonbook = false;
            bool               incomplete = false;
        };

        // The server's canonical base FormID: eight uppercase hex digits, never zero.
        std::optional<RE::FormID> canonicalBaseRid(std::string_view argText) {
            if (argText.size() != 8) {
                return std::nullopt;
            }
            for (const char byte : argText) {
                if ((byte < '0' || byte > '9') && (byte < 'A' || byte > 'F')) {
                    return std::nullopt;
                }
            }
            const auto formId = ReferenceResolver::parseRid(argText);
            if (!formId || *formId == 0) {
                return std::nullopt;
            }
            return formId;
        }

        // Names a held entry answers to: its display name (what the prompt's inventory shows, such as a
        // quest or custom name) and its base name. Either may carry a read marker; matching ignores it.
        std::array<std::string, 2> heldNames(const RE::TESBoundObject& argObject, RE::InventoryEntryData* argEntry) {
            auto display = argEntry ? Text::from(argEntry->GetDisplayName()) : std::string();
            auto base = Text::from(argObject.GetName());
            return {std::move(display), std::move(base)};
        }

        // Records a held book's names for the lookup log, at most MAX_LOGGED_BOOKS of them.
        void noteSeen(std::vector<std::string>& argSeen, const std::array<std::string, 2>& argNames) {
            if (argSeen.size() >= MAX_LOGGED_BOOKS) {
                return;
            }
            auto label = argNames[0].empty() || argNames[0] == argNames[1] ? argNames[1] : argNames[0] + " | " + argNames[1];
            if (std::ranges::find(argSeen, label) == argSeen.end()) {
                argSeen.push_back(std::move(label));
            }
        }

        bool namesMatchTitle(const std::array<std::string, 2>& argNames, std::string_view argTitle) {
            return std::ranges::any_of(argNames, [&](const std::string& argName) {
                return !argName.empty() && BookTitleMatch::sameTitle(argName, argTitle);
            });
        }

        bool namesMatchTokens(const std::array<std::string, 2>& argNames, const std::vector<std::string>& argTokens) {
            return std::ranges::any_of(argNames, [&](const std::string& argName) {
                return !argName.empty() && BookTitleMatch::tokensMatch(argTokens, argName);
            });
        }

        // GetInventory supplies live counts. The limit bounds this walk, not the engine's inventory construction.
        // A base FormID, when given, keeps only that held book or note, and the title is compared after that.
        Match findBook(RE::Actor& argHolder, std::string_view argTitle, std::optional<RE::FormID> argBaseFormId,
            std::vector<std::string>& argSeen) {
            Match result;
            const auto inventory = argHolder.GetInventory();
            if (inventory.size() > MAX_INVENTORY_ENTRIES) {
                result.incomplete = true;
                return result;
            }
            for (const auto& [object, data] : inventory) {
                if (!object || data.first <= 0 || object->IsDeleted() || PhysicalDiaries::owns(object)) {
                    continue;
                }
                if (argBaseFormId && (object->GetFormID() != *argBaseFormId || !object->As<RE::TESObjectBOOK>())) {
                    continue;
                }
                const auto names = heldNames(*object, data.second.get());
                if (object->As<RE::TESObjectBOOK>()) {
                    noteSeen(argSeen, names);
                }
                if (!namesMatchTitle(names, argTitle)) {
                    continue;
                }
                if (auto* book = object->As<RE::TESObjectBOOK>()) {
                    if (result.book && result.book != book) {
                        result.ambiguous = true;
                        return result;
                    }
                    result.book = book;
                } else {
                    result.nonbook = true;
                }
            }
            return result;
        }

        // One held book or note. The holder is the actor whose inventory supplied it.
        struct HeldBook {
            RE::TESObjectBOOK* book = nullptr;
            const char*        holder = "reader";
        };

        struct QueryResult {
            RE::TESObjectBOOK* book = nullptr;
            const char*        holder = "reader";
            bool               ambiguous = false;
            bool               incomplete = false;
        };

        // Keeps the first holder of a base FormID. Two distinct hits already prove ambiguity.
        void addHeldBook(std::vector<HeldBook>& argHits, RE::TESObjectBOOK* argBook, const char* argHolder) {
            if (argHits.size() == 2) {
                return;
            }
            const auto formId = argBook->GetFormID();
            for (const auto& hit : argHits) {
                if (hit.book->GetFormID() == formId) {
                    return;
                }
            }
            argHits.push_back(HeldBook{argBook, argHolder});
        }

        // Walks one inventory with the exact lookup's count, deletion and entry bound, books and notes only.
        // False means that bound was passed and no hit is usable. Exact names are stored apart from word matches.
        bool collectQueryHits(RE::Actor& argHolder, const char* argHolderName, std::string_view argRequest,
            const std::vector<std::string>& argTokens, std::vector<HeldBook>& argExact, std::vector<HeldBook>& argToken,
            std::vector<std::string>& argSeen) {
            const auto inventory = argHolder.GetInventory();
            if (inventory.size() > MAX_INVENTORY_ENTRIES) {
                return false;
            }
            for (const auto& [object, data] : inventory) {
                if (!object || data.first <= 0 || object->IsDeleted() || PhysicalDiaries::owns(object)) {
                    continue;
                }
                auto* book = object->As<RE::TESObjectBOOK>();
                if (!book) {
                    continue;
                }
                const auto names = heldNames(*object, data.second.get());
                noteSeen(argSeen, names);
                if (namesMatchTitle(names, argRequest)) {
                    addHeldBook(argExact, book, argHolderName);
                    continue;
                }
                if (namesMatchTokens(names, argTokens)) {
                    addHeldBook(argToken, book, argHolderName);
                }
            }
            return true;
        }

        // Picks one base FormID from the reader and the player. Exact names suppress word matches.
        // Two forms are ambiguous even when their names match. No form outside these inventories is read.
        QueryResult findQueriedBook(RE::Actor& argReader, RE::Actor& argPlayer, std::string_view argRequest,
            std::vector<std::string>& argSeen) {
            QueryResult result;
            const auto tokens = BookTitleMatch::queryTokens(argRequest);
            std::vector<HeldBook> exact;
            std::vector<HeldBook> token;
            if (!collectQueryHits(argReader, "reader", argRequest, tokens, exact, token, argSeen)) {
                result.incomplete = true;
                return result;
            }
            if (!collectQueryHits(argPlayer, "player", argRequest, tokens, exact, token, argSeen)) {
                result.incomplete = true;
                return result;
            }
            const std::vector<HeldBook>& chosen = exact.empty() ? token : exact;
            if (chosen.empty()) {
                return result;
            }
            if (chosen.size() > 1) {
                result.ambiguous = true;
                return result;
            }
            result.book = chosen.front().book;
            result.holder = chosen.front().holder;
            return result;
        }

        // Runs on the game thread and never opens the book menu or changes held items.
        // A base FormID never selects a form the holder does not have, or a different form when it misses.
        // A query searches only the reader and the player and returns one distinct base FormID.
        RpcOutcome lookup(const nlohmann::json& argParams) {
            const auto session = argParams.value("session_id", nlohmann::json());
            const auto readerRef = argParams.value("reader", nlohmann::json());
            const auto title = argParams.value("title", nlohmann::json());
            if (!session.is_string() || session.get_ref<const std::string&>().empty() ||
                session.get_ref<const std::string&>().size() > 128 || !readerRef.is_object() || !title.is_string() ||
                title.get_ref<const std::string&>().empty() || title.get_ref<const std::string&>().size() > MAX_TITLE_BYTES) {
                return RpcOutcome::failure("bad_params", "A session, reader and book title are required.");
            }
            const auto rid = readerRef.value("rid", nlohmann::json());
            const auto readerId = rid.is_string() ? ReferenceResolver::parseRid(rid.get_ref<const std::string&>()) : std::nullopt;
            if (!readerId || *readerId == 0) {
                return RpcOutcome::failure("bad_params", "The reader RID is invalid.");
            }
            bool naturalQuery = false;
            if (argParams.contains("query")) {
                const auto& queryFlag = argParams.at("query");
                if (!queryFlag.is_boolean()) {
                    return RpcOutcome::failure("bad_params", "The query flag must be a boolean.");
                }
                naturalQuery = queryFlag.get<bool>();
            }
            if (naturalQuery && argParams.contains("base_rid")) {
                return RpcOutcome::failure("bad_params", "A query cannot include a base RID.");
            }
            std::optional<RE::FormID> baseFormId;
            if (!naturalQuery && argParams.contains("base_rid")) {
                const auto& baseRid = argParams.at("base_rid");
                baseFormId = baseRid.is_string() ? canonicalBaseRid(baseRid.get_ref<const std::string&>()) : std::nullopt;
                if (!baseFormId) {
                    return RpcOutcome::failure("bad_params", "The book base RID is invalid.");
                }
            }
            const auto epoch = LoadEpoch::ready();
            const auto& sessionId = session.get_ref<const std::string&>();
            if (!LoadEpoch::matches(epoch, sessionId)) {
                return RpcOutcome::failure("stale_session", "The requested game session is no longer active.");
            }
            auto* reader = ReferenceResolver::findActor(*readerId);
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!reader || !player || reader == player || reader->IsDeleted() || reader->IsDisabled() ||
                reader->IsDead() || !reader->Is3DLoaded()) {
                return RpcOutcome::failure("invalid_reader", "The reader must be a loaded living NPC.");
            }

            const auto& requestedTitle = title.get_ref<const std::string&>();
            std::vector<std::string> seen;
            Match match;
            const char* holder = "reader";
            if (naturalQuery) {
                const auto queried = findQueriedBook(*reader, *player, requestedTitle, seen);
                match.book = queried.book;
                match.ambiguous = queried.ambiguous;
                match.incomplete = queried.incomplete;
                holder = queried.holder;
            } else {
                match = findBook(*reader, requestedTitle, baseFormId, seen);
                if (!match.book && !match.incomplete) {
                    const bool readerNonbook = match.nonbook;
                    match = findBook(*player, requestedTitle, baseFormId, seen);
                    match.nonbook = match.nonbook || readerNonbook;
                    holder = "player";
                }
            }
            nlohmann::json result = {
                {"session_id", sessionId}, {"reader", {{"rid", ReferenceResolver::toRid(*readerId)}}}, {"holder", nullptr}
            };
            if (naturalQuery) {
                result["query"] = true;
            }
            if (match.incomplete) {
                result["outcome"] = "incomplete";
            } else if (match.ambiguous) {
                result["outcome"] = "ambiguous";
            } else if (!match.book) {
                result["outcome"] = match.nonbook ? "nonbook" : "missing";
            } else {
                RE::BSString description;
                match.book->GetDescription(description, match.book);
                auto content = Text::from(description.c_str());
                if (content.size() > MAX_CONTENT_BYTES) {
                    return RpcOutcome::failure("content_too_large", "The book is too long to read.");
                }
                const auto formId = match.book->GetFormID();
                result["outcome"] = "found";
                result["holder"] = holder;
                result["book"] = {{"rid", ReferenceResolver::toRid(formId)}, {"plugin", ReferenceResolver::owningPlugin(formId)},
                    {"title", std::string(BookTitleMatch::normalize(Text::from(match.book->GetName())))}, {"kind", match.book->IsNoteScroll() ? "note" : "book"},
                    {"content", std::move(content)}};
            }
            std::string heldList;
            for (const auto& name : seen) {
                heldList += (heldList.empty() ? "\"" : ", \"") + name + "\"";
            }
            spdlog::info("book_lookup reader={:08X} query={} title=\"{}\" base_rid={} outcome={} matched={} holder={} held_books=[{}]",
                *readerId, naturalQuery, requestedTitle, baseFormId ? ReferenceResolver::toRid(*baseFormId) : std::string("-"),
                result["outcome"].get<std::string>(), match.book ? Text::from(match.book->GetName()) : std::string("-"),
                match.book ? holder : "-", heldList);
            if (!LoadEpoch::matches(epoch, sessionId)) {
                return RpcOutcome::failure("stale_session", "The requested game session is no longer active.");
            }
            return RpcOutcome::success(std::move(result));
        }
    }

    // Installs the lookup before the socket begins dispatching game calls.
    void BookLookupRpc::install() {
        RpcDispatcher::get().add("book.lookup", RpcDispatcher::Thread::Game, lookup);
    }
}
