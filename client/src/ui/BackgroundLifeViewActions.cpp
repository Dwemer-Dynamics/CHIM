// Handles individual NPC requests and their replies for enrolment, Run Now and History.
#include "ui/BackgroundLifeView.h"
#include "features/bgl/BglRoster.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"
#include "ui/BackgroundLifeViewInternal.h"
#include <utility>

namespace chim {
    using backgroundLifeViewDetail::api;
    using backgroundLifeViewDetail::flagOf;
    using backgroundLifeViewDetail::MAX_NAME;
    using backgroundLifeViewDetail::MAX_WORD;
    using backgroundLifeViewDetail::textOrNull;

    namespace {
        // Longest History texts sent to the page, in bytes; the server caps them in characters.
        constexpr std::size_t MAX_ENTRY_TEXT = 4000;
        constexpr std::size_t MAX_ENTRY_TITLE = 480;
        constexpr std::size_t MAX_ENTRY_NOTE = 800;
        // Most entries one History answer may hold (the server sends at most 50).
        constexpr std::size_t MAX_ENTRIES = 50;

        // What a refused rules write means to the player. The server's tokens are a fixed list.
        std::string rulesMessage(const std::string& argError) {
            if (argError == "inactive_playthrough" || argError == "inactive_session") {
                return "The server follows another game. Load the save again and retry.";
            }
            if (argError == "unknown_actor") {
                return "The server doesn't know this NPC yet. Talk to them once, then try again.";
            }
            if (argError == "ambiguous_actor") {
                return "The server can't tell this NPC apart from another one.";
            }
            if (argError == "conflict") {
                return "Their settings changed meanwhile. Refresh and try again.";
            }
            return "The server refused the change.";
        }

        // What a Run now answer means to the player. The outcome is from the server's fixed list; the
        // page is told whether it was queued, refused or unclear.
        std::pair<std::string, std::string> runAnswer(const std::string& argOutcome) {
            if (argOutcome == "queued") {
                return {"queued", "Queued. Runs at the next update."};
            }
            if (argOutcome == "already_pending") {
                return {"queued", "Already queued. Runs at the next update."};
            }
            if (argOutcome == "not_on_roster") {
                return {"refused", "No longer on the Background Life roster."};
            }
            if (argOutcome == "model_requests_off") {
                return {"refused", "Background Life model requests are off on the server."};
            }
            if (argOutcome == "budget") {
                return {"refused", "This hour's Background Life budget is used up. Try later."};
            }
            if (argOutcome == "no_game_time") {
                return {"refused", "The server has no game time for this save yet. Play a little first."};
            }
            return {"unknown", "No clear answer from the server. Refresh to see whether it was queued."};
        }

        // The History entry kinds the page shows, as the server names them.
        bool isEntryKind(const std::string& argKind) {
            for (const auto* kind : {"thought", "diary", "letter", "deal", "move", "conversation", "encounter", "inception"}) {
                if (argKind == kind) {
                    return true;
                }
            }
            return false;
        }
    }

    void BackgroundLifeView::writeEnabled(std::uint64_t argWrite, RE::FormID argActor, bool argEnabled) {
        // One rules write: the server checks the session and the actor and writes bgl.enabled. After a
        // change the game's roster copy is asked for again, so the package watcher follows it.
        write = argWrite;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.npc.rules"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"rid", ReferenceResolver::toRid(argActor)}, {"rules", {{"enabled", argEnabled}}}};
        const bool queued = ApiClient::get().post(RULES_PATH, body,
            [origin, originOpening, originPage, argWrite](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argWrite]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        write != argWrite || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 200 && data.is_object() && data.value("type", nlohmann::json()) == "bgl.npc.rules" &&
                        data.value("playthrough_id", nlohmann::json()) == origin.playthroughId) {
                        sendWrite(argWrite, "done", "");
                        BglRoster::synchronize();
                        refresh();
                        return;
                    }
                    if (response.status == 409 && data.is_object() && data.contains("error") && data["error"].is_string()) {
                        sendWrite(argWrite, "refused", rulesMessage(data["error"].get<std::string>()));
                        return;
                    }
                    if (response.status == 400 || response.status == 404 || response.status == 405) {
                        sendWrite(argWrite, "refused", "The server refused the change.");
                        return;
                    }
                    sendWrite(argWrite, "unknown", "No clear answer from the server. Refresh to see whether it changed.");
                });
            }, origin.localEpoch);
        if (!queued) {
            sendWrite(argWrite, "not_sent", "Not sent: the server link is busy or down.");
        }
    }

    // Match the enrolment change to the write that requested it.
    void BackgroundLifeView::sendWrite(std::uint64_t argWrite, const std::string& argOutcome, const std::string& argMessage) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"write", std::to_string(argWrite)},
                {"outcome", argOutcome}, {"message", argMessage}}
                                   .dump();
            api(prisma)->InteropCall(view, "chimBglSetWrite", state.c_str());
        }
    }

    void BackgroundLifeView::runNow(std::uint64_t argRun, std::int64_t argCharacterId) {
        // One Run now: the server queues it for the bgl-life worker, or says why not. A clear answer
        // reads the roster again so the row shows Queued; the page keeps the outcome beside it.
        run = argRun;
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.run"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"character_id", argCharacterId}};
        const bool queued = ApiClient::get().post(RUN_PATH, body,
            [origin, originOpening, originPage, argRun, argCharacterId](const ApiResponse& argResponse) {
                // No page calls occur on the HTTP worker.
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argRun, argCharacterId]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 200 && data.is_object() && data.value("type", nlohmann::json()) == "bgl.game.run" &&
                        data.value("playthrough_id", nlohmann::json()) == origin.playthroughId &&
                        data.value("session_id", nlohmann::json()) == origin.sessionId &&
                        data.value("character_id", nlohmann::json()) == argCharacterId && data.contains("outcome") && data["outcome"].is_string()) {
                        const auto [outcome, message] = runAnswer(data["outcome"].get<std::string>());
                        sendRun(argRun, argCharacterId, outcome, message);
                        if (outcome != "unknown") {
                            refresh();
                        }
                        return;
                    }
                    if (response.status == 409) {
                        sendRun(argRun, argCharacterId, "refused", rulesMessage("inactive_session"));
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        sendRun(argRun, argCharacterId, "refused", "This server can't run Background Life from the game yet. Update the server, or use Open on server.");
                        return;
                    }
                    if (response.status == 400 || response.status == 403) {
                        sendRun(argRun, argCharacterId, "refused", "The server refused the request.");
                        return;
                    }
                    sendRun(argRun, argCharacterId, "unknown", "No clear answer from the server. Refresh to see whether it was queued.");
                });
            }, origin.localEpoch);
        if (!queued) {
            sendRun(argRun, argCharacterId, "not_sent", "Not sent: the server link is busy or down.");
        }
    }

    // Identify both the NPC and the request when reporting a run outcome.
    void BackgroundLifeView::sendRun(std::uint64_t argRun, std::int64_t argCharacterId, const std::string& argOutcome, const std::string& argMessage) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"run", std::to_string(argRun)},
                {"id", std::to_string(argCharacterId)}, {"outcome", argOutcome}, {"message", argMessage}}
                                   .dump();
            api(prisma)->InteropCall(view, "chimBglSetRun", state.c_str());
        }
    }

    void BackgroundLifeView::readHistory(std::uint64_t argRead, std::int64_t argCharacterId, int argOffset) {
        // One page of History. Each entry is copied field by field into a fixed shape; the page shows
        // every text as plain text.
        historyRead = argRead;
        sendHistory(argRead, "loading");
        const auto origin = session;
        const auto originOpening = opening;
        const auto originPage = generation;
        const auto body = nlohmann::json{{"type", "bgl.game.journal"}, {"playthrough_id", origin.playthroughId}, {"session_id", origin.sessionId},
            {"character_id", argCharacterId}, {"limit", HISTORY_PAGE}, {"offset", argOffset}};
        const bool queued = ApiClient::get().post(JOURNAL_PATH, body,
            [origin, originOpening, originPage, argRead, argCharacterId, argOffset](const ApiResponse& argResponse) {
                const auto response = argResponse;
                ViewSupport::onGameThread([response, origin, originOpening, originPage, argRead, argCharacterId, argOffset]() {
                    if (!isOpen || opening != originOpening || generation != originPage || latestGeneration.load() != originPage ||
                        historyRead != argRead || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    const auto& data = response.body;
                    if (response.status == 409) {
                        sendHistory(argRead, "stale");
                        return;
                    }
                    if (response.status == 404 || response.status == 405) {
                        sendHistory(argRead, "unsupported");
                        return;
                    }
                    if (response.status != 200 || !data.is_object() || data.value("type", nlohmann::json()) != "bgl.game.journal" ||
                        data.value("playthrough_id", nlohmann::json()) != origin.playthroughId ||
                        data.value("session_id", nlohmann::json()) != origin.sessionId ||
                        data.value("character_id", nlohmann::json()) != argCharacterId || data.value("offset", nlohmann::json()) != argOffset ||
                        !data.contains("entries") || !data["entries"].is_array() || data["entries"].size() > MAX_ENTRIES) {
                        sendHistory(argRead, "error");
                        return;
                    }
                    auto entries = nlohmann::json::array();
                    for (const auto& entry : data["entries"]) {
                        const auto kind = entry.is_object() ? entry.value("kind", nlohmann::json()) : nlohmann::json();
                        const auto id = entry.is_object() ? entry.value("id", nlohmann::json()) : nlohmann::json();
                        const auto text = entry.is_object() ? entry.value("text", nlohmann::json()) : nlohmann::json();
                        if (!kind.is_string() || !isEntryKind(kind.get<std::string>()) || !id.is_number_integer() || id.get<std::int64_t>() < 1 ||
                            !text.is_string()) {
                            sendHistory(argRead, "error");
                            return;
                        }
                        entries.push_back({
                            {"key", kind.get<std::string>() + ":" + std::to_string(id.get<std::int64_t>())},
                            {"kind", kind},
                            {"date", textOrNull(entry, "date", MAX_WORD * 2)},
                            {"time", textOrNull(entry, "time", MAX_WORD)},
                            {"text", Text::limit(text.get<std::string>(), MAX_ENTRY_TEXT)},
                            {"title", textOrNull(entry, "title", MAX_ENTRY_TITLE)},
                            {"note", textOrNull(entry, "note", MAX_ENTRY_NOTE)},
                        });
                    }
                    // Another page is offered only while it stays inside the server's window.
                    const auto next = data.value("next_offset", nlohmann::json());
                    const bool more = next.is_number_integer() && next.get<std::int64_t>() > argOffset &&
                                      next.get<std::int64_t>() + HISTORY_PAGE <= HISTORY_WINDOW;
                    const auto history = nlohmann::json{{"id", std::to_string(argCharacterId)},
                        {"name", textOrNull(data, "name", MAX_NAME)}, {"onRoster", flagOf(data, "on_roster")},
                        {"offset", std::to_string(argOffset)}, {"entries", std::move(entries)},
                        {"nextOffset", more ? nlohmann::json(std::to_string(next.get<std::int64_t>())) : nlohmann::json()},
                        {"capped", flagOf(data, "capped") || (next.is_number_integer() && !more)}};
                    sendHistory(argRead, "ready", history.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
                });
            }, origin.localEpoch);
        if (!queued) {
            sendHistory(argRead, "error");
        }
    }

    // Keep a delayed History reply tied to the original read and opening.
    void BackgroundLifeView::sendHistory(std::uint64_t argRead, const std::string& argStatus, const std::string& argData) {
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"history", std::to_string(argRead)},
                {"status", argStatus}, {"data", nlohmann::json::parse(argData, nullptr, false)}}
                                   .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            api(prisma)->InteropCall(view, "chimBglSetHistory", state.c_str());
        }
    }
}
