// Delete Events and the per-line delete of the chat's Recent Context. Both read the load's public
// history first (POST /api/v1/context/history), choose the event ids there and then send them to the
// server's history delete (POST /api/v1/context/history/delete) in batches of at most 50. The server
// decides what may go: it keeps lines of an earlier load, lines a memory or other record still uses
// and anything that is not a public conversation line, and it says so for each id. Every answer
// returns to the game thread and is dropped once another game is loaded.
//
// The result given to the report:
//   {"mode": "recent" | "line", "outcome": "done" | "not_found" | "failed" | "other_game",
//    "asked", "found", "deleted": [{"kind", "text"}], "absent",
//    "kept": {"earlier_load", "referenced", "not_public"}, "message"}
// "deleted" lists the removed lines so the page can take them out of the Recent Context; "message"
// is the sentence shown to the player, "" when nothing needs saying.
#include "ui/ChatEventDelete.h"
#include "core/Text.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"
#include <algorithm>
#include <memory>
#include <spdlog/spdlog.h>
#include <utility>

namespace chim {
    namespace {
        // The history read lists at most this many lines (PrismaHistoryReadDAO).
        constexpr std::size_t MAX_HISTORY_ITEMS = 100;

        // "1 line" or "5 lines".
        std::string lines(int argCount) {
            return std::to_string(argCount) + (argCount == 1 ? " line" : " lines");
        }
    }

    void ChatEventDelete::deleteRecent(const LoadSession& argSession, int argCount, Report argReport) {
        // The newest argCount lines the server lists are chosen, whether or not it will let them go, so
        // the result can say how many of them survived and why.
        Progress progress;
        progress.session = argSession;
        progress.mode = "recent";
        progress.asked = argCount;
        progress.report = std::move(argReport);
        if (busy || std::ranges::find(COUNTS, argCount) == COUNTS.end()) {
            progress.failure = busy ? "another delete is still running" : "that number is not offered";
            finish(progress);
            return;
        }
        busy = true;
        spdlog::info("chat_events_delete_requested count={}", argCount);
        readHistory(argSession, [progress = std::move(progress)](std::vector<Item> argItems, std::string argFailure) mutable {
            if (!argFailure.empty()) {
                progress.failure = std::move(argFailure);
                finish(progress);
                return;
            }
            if (argItems.size() > static_cast<std::size_t>(progress.asked)) {
                argItems.resize(static_cast<std::size_t>(progress.asked));
            }
            progress.found = static_cast<int>(argItems.size());
            progress.pending = std::move(argItems);
            deleteNext(std::move(progress));
        });
    }

    void ChatEventDelete::deleteLine(const LoadSession& argSession, Line argLine, const std::string& argLineKey, Report argReport) {
        // An unsaved line can have the same text as an older one. Require the server to identify this row.
        Progress progress;
        progress.session = argSession;
        progress.mode = "line";
        progress.asked = 1;
        progress.report = std::move(argReport);
        if (busy || (argLine.kind != "player" && argLine.kind != "npc") || argLineKey.empty() || argLineKey.size() > 64) {
            progress.failure = busy ? "another delete is still running" : "that line cannot be deleted";
            finish(progress);
            return;
        }
        busy = true;
        const auto wanted = comparable(argLine.text);
        readHistory(argSession, [progress = std::move(progress), kind = std::move(argLine.kind), wanted](
                                    std::vector<Item> argItems, std::string argFailure) mutable {
            if (!argFailure.empty()) {
                progress.failure = std::move(argFailure);
                finish(progress);
                return;
            }
            if (argItems.size() == 1 && argItems.front().line.kind == kind && comparable(argItems.front().line.text) == wanted) {
                progress.found = 1;
                progress.pending = std::move(argItems);
            }
            spdlog::info("chat_line_delete_requested found={}", progress.found);
            deleteNext(std::move(progress));
        }, argLineKey);
    }

    void ChatEventDelete::readHistory(const LoadSession& argSession, std::function<void(std::vector<Item>, std::string)> argNext, const std::string& argLineKey) {
        // The public conversation history read (POST /api/v1/context/history); items come newest first.
        auto next = std::make_shared<std::function<void(std::vector<Item>, std::string)>>(std::move(argNext));
        const bool queued = ApiClient::get().post("/api/v1/context/history",
            {{"type", "history.read"}, {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}, {"line_key", argLineKey}},
            [argSession, next, single = !argLineKey.empty()](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, argSession, next, single]() {
                    if (!LoadEpoch::matches(argSession)) {
                        (*next)({}, "other_game");
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "history.result" ||
                        data.value("playthrough_id", nlohmann::json()) != argSession.playthroughId ||
                        data.value("session_id", nlohmann::json()) != argSession.sessionId ||
                        !data.contains("items") || !data["items"].is_array() || data["items"].size() > MAX_HISTORY_ITEMS) {
                        spdlog::warn("chat_events_delete_read_failed status={}", response.status);
                        (*next)({}, response.status == 409 ? "other_game" : "the saved history could not be read");
                        return;
                    }
                    std::vector<Item> items;
                    for (const auto& entry : data["items"]) {
                        const auto id = entry.is_object() ? entry.value("id", nlohmann::json()) : nlohmann::json();
                        const auto kind = entry.is_object() ? entry.value("kind", nlohmann::json()) : nlohmann::json();
                        const auto text = entry.is_object() ? entry.value("text", nlohmann::json()) : nlohmann::json();
                        if (!id.is_number_integer() || id.get<std::int64_t>() < 1 || (kind != "player" && kind != "npc") || !text.is_string()) {
                            spdlog::warn("chat_events_delete_read_failed reason=malformed_item");
                            (*next)({}, "the saved history could not be read");
                            return;
                        }
                        // Older servers cannot confirm a single line. Never fall back to guessing by text.
                        if (single && (!entry.contains("matches_line") || entry["matches_line"] != true)) {
                            continue;
                        }
                        items.push_back({id.get<std::int64_t>(), {kind.get<std::string>(), text.get<std::string>()}});
                    }
                    (*next)(std::move(items), {});
                });
            },
            argSession.localEpoch);
        if (!queued) {
            (*next)({}, "the server could not be reached");
        }
    }

    void ChatEventDelete::deleteNext(Progress argProgress) {
        // Batches go one after another; a failed batch stops the rest, and what was already deleted is
        // still reported.
        if (argProgress.pending.empty() || !argProgress.failure.empty()) {
            finish(argProgress);
            return;
        }
        const auto count = std::min(argProgress.pending.size(), MAX_IDS_PER_REQUEST);
        std::vector<Item> batch(argProgress.pending.begin(), argProgress.pending.begin() + static_cast<std::ptrdiff_t>(count));
        argProgress.pending.erase(argProgress.pending.begin(), argProgress.pending.begin() + static_cast<std::ptrdiff_t>(count));
        auto ids = nlohmann::json::array();
        for (const auto& item : batch) {
            ids.push_back(item.id);
        }
        const auto session = argProgress.session;
        const auto body = nlohmann::json{{"type", "history.delete"}, {"playthrough_id", session.playthroughId},
            {"session_id", session.sessionId}, {"event_ids", std::move(ids)}};
        auto progress = std::make_shared<Progress>(std::move(argProgress));
        const bool queued = ApiClient::get().post("/api/v1/context/history/delete", body,
            [progress, batch, session](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([progress, batch, session, response]() {
                    const auto& data = response.body;
                    if (!LoadEpoch::matches(session)) {
                        progress->failure = "other_game";
                    } else if (response.status == 409) {
                        progress->failure = "other_game";
                    } else if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "history.deleted" ||
                               !data.contains("deleted") || !data["deleted"].is_array() || !data.contains("kept") || !data["kept"].is_array() ||
                               !data.contains("absent") || !data["absent"].is_array()) {
                        spdlog::warn("chat_events_delete_failed status={}", response.status);
                        progress->failure = response.connected ? "the server refused the delete" : "the server could not be reached";
                    } else {
                        // Only ids of this batch count; each removed one is matched back to its line.
                        for (const auto& id : data["deleted"]) {
                            const auto found = std::ranges::find_if(batch, [&id](const Item& argItem) { return id == argItem.id; });
                            if (found != batch.end()) {
                                progress->deleted.push_back(*found);
                            }
                        }
                        for (const auto& kept : data["kept"]) {
                            const auto reason = kept.is_object() ? kept.value("reason", nlohmann::json()) : nlohmann::json();
                            if (reason == "earlier_load") {
                                ++progress->earlierLoad;
                            } else if (reason == "referenced") {
                                ++progress->referenced;
                            } else {
                                ++progress->notPublic;
                            }
                        }
                        progress->absent += static_cast<int>(data["absent"].size());
                    }
                    deleteNext(std::move(*progress));
                });
            },
            session.localEpoch);
        if (!queued) {
            progress->failure = "the server could not be reached";
            finish(*progress);
        }
    }

    void ChatEventDelete::finish(const Progress& argProgress) {
        // Builds the one result of this delete, logs it and frees the control for the next one.
        const auto& p = argProgress;
        const int keptCount = p.earlierLoad + p.referenced + p.notPublic;
        std::string outcome = "done";
        std::string message;
        if (p.failure == "other_game") {
            outcome = "other_game";
            message = "Another game was loaded, so the delete was stopped.";
        } else if (p.mode == "line" && p.failure.empty() && p.found == 0) {
            outcome = "not_found";
            message = "This line is not in the saved conversation history of this game, so nothing was deleted. "
                      "It may not have been saved yet.";
        } else if (p.mode == "line" && p.failure.empty()) {
            if (p.earlierLoad > 0) {
                message = "This line was kept: it is from before the save you loaded.";
            } else if (p.referenced > 0) {
                message = "This line was kept: a memory, diary or other saved record still uses it.";
            } else if (p.notPublic > 0) {
                message = "This line was kept: it is not a public conversation line.";
            } else if (p.absent > 0) {
                message = "This line had already been deleted.";
            }
        } else if (p.mode == "recent" && p.failure.empty() && p.found == 0) {
            message = "There are no saved conversation lines in this game to delete.";
        } else if (p.found > 0 || p.mode == "recent") {
            if (p.found < p.asked && p.mode == "recent") {
                message = "Deleted " + std::to_string(p.deleted.size()) + " of the " + lines(p.found) + " saved in this game.";
            } else if (p.mode == "recent") {
                message = "Deleted " + std::to_string(p.deleted.size()) + " of the last " + lines(p.asked) + ".";
            }
            if (keptCount > 0) {
                message += " Kept " + std::to_string(keptCount) + ":";
                std::string parts;
                const auto add = [&parts](int argCount, const char* argWhy) {
                    if (argCount > 0) {
                        parts += (parts.empty() ? " " : "; ") + std::to_string(argCount) + " " + argWhy;
                    }
                };
                add(p.earlierLoad, "from before the save you loaded");
                add(p.referenced, "still used by a memory, diary or other saved record");
                add(p.notPublic, "not public conversation lines");
                message += parts + ".";
            }
            if (p.absent > 0) {
                message += " " + lines(p.absent) + " had already been deleted.";
            }
        }
        if (!p.failure.empty() && p.failure != "other_game") {
            outcome = "failed";
            const auto why = Text::limit(p.failure, 120);
            if (p.mode == "line") {
                message = "This line was not deleted: " + why + ".";
            } else if (p.deleted.empty()) {
                message = "Nothing was deleted: " + why + ".";
            } else {
                message += " The rest were not deleted: " + why + ".";
            }
        }
        if (!message.empty() && message.front() == ' ') {
            message.erase(0, 1);
        }
        auto deleted = nlohmann::json::array();
        for (const auto& item : p.deleted) {
            deleted.push_back({{"kind", item.line.kind}, {"text", Text::limit(item.line.text, MAX_TEXT_LENGTH)}});
        }
        spdlog::info("chat_events_delete_finished mode={} outcome={} asked={} found={} deleted={} kept_earlier_load={} kept_referenced={} kept_not_public={} absent={}",
            p.mode, outcome, p.asked, p.found, p.deleted.size(), p.earlierLoad, p.referenced, p.notPublic, p.absent);
        // A refused start (busy) never set busy, so only a running delete frees it.
        if (p.failure != "another delete is still running") {
            busy = false;
        }
        if (p.report) {
            p.report(nlohmann::json{{"mode", p.mode}, {"outcome", outcome}, {"asked", p.asked}, {"found", p.found},
                {"deleted", std::move(deleted)}, {"absent", p.absent},
                {"kept", {{"earlier_load", p.earlierLoad}, {"referenced", p.referenced}, {"not_public", p.notPublic}}},
                {"message", message}});
        }
    }

    std::string ChatEventDelete::comparable(const std::string& argText) {
        // The chat cuts a line to 1000 bytes; the history read to 1000 characters. Cutting both the
        // same way and ignoring surrounding spaces lets the same saved line match its shown copy.
        auto text = Text::limit(argText, MAX_TEXT_LENGTH);
        const auto first = text.find_first_not_of(" \t\r\n");
        if (first == std::string::npos) {
            return {};
        }
        const auto last = text.find_last_not_of(" \t\r\n");
        return text.substr(first, last - first + 1);
    }
}
