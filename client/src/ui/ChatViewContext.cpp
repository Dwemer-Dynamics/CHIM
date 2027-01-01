// Publish chat history, visual context and group targets, and handle history deletion.

#include "ui/ChatView.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/context/VanillaDialogue.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/references/ReferenceResolver.h"
#include "features/vision/AutoPortraits.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"
#include "ui/BrowserView.h"
#include "ui/ChatEventDelete.h"
#include "ui/UiHost.h"
#include "ui/ViewSupport.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <optional>
#include <utility>

namespace chim {

    void ChatView::addLine(const std::string& argSpeaker, const std::string& argText, const char* argKind, bool argHistory,
        const std::string& argLineKey, const std::string& argThought) {
        // The log keeps lines even while the window is hidden, so they are there when it opens. Each
        // line carries the local epoch it is shown in, so the page can drop one of a game already ended.
        nlohmann::json payload{{"speaker", Text::limit(argSpeaker, 128)}, {"text", Text::limit(argText, MAX_LINE_LENGTH)}, {"kind", argKind},
            {"context", std::to_string(LoadEpoch::current())}, {"history", argHistory}, {"lineKey", argLineKey},
            {"vanillaDialogue", VanillaDialogue::isEnabled()}};
        if (!argThought.empty()) {
            payload["thought"] = Text::limit(argThought, MAX_THOUGHT_LENGTH);
        }
        callPage(ADD_LINE_FUNCTION, payload.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::attachThought(const std::string& argLineKey, const std::string& argThought) {
        // Updates an already-rendered NPC line once its private thought is stored and the line is confirmed played.
        if (argLineKey.empty() || argThought.empty()) {
            return;
        }
        callPage(ATTACH_THOUGHT_FUNCTION, nlohmann::json{{"context", std::to_string(LoadEpoch::current())},
            {"lineKey", argLineKey}, {"thought", Text::limit(argThought, MAX_THOUGHT_LENGTH)}}
            .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::showRecentLines(const LoadSession& argSession) {
        // The same public history read the deletion check makes; its items come newest first. Only the answer for
        // the game still being played is shown, at most RECENT_LINES of it.
        if (!pageCompatible || !isCurrentPage(domGeneration)) {
            return;
        }
        static constexpr std::size_t RECENT_LINES = 30;
        const auto body = nlohmann::json{{"type", "history.read"}, {"include_vanilla", true}, {"include_thoughts", true},
            {"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId}};
        ApiClient::get().post("/api/v1/context/history", body, [argSession, generation = domGeneration](const ApiResponse& argResponse) {
            const auto response = argResponse;
            ViewSupport::onGameThread([response, argSession, generation]() {
                if (!isCurrentPage(generation) || !LoadEpoch::matches(argSession)) {
                    return;
                }
                const auto& data = response.body;
                if (response.status != 200 || !data.is_object() || !data.contains("items") ||
                    !data["items"].is_array()) {
                    spdlog::warn("chat_history_read_failed status={}", response.status);
                    return;
                }
                const auto& items = data["items"];
                const auto count = (std::min)(items.size(), RECENT_LINES);
                for (std::size_t index = count; index-- > 0;) {
                    const auto& item = items[index];
                    if (!item.is_object() || !item.contains("speaker") || !item["speaker"].is_string() || !item.contains("text") ||
                        !item["text"].is_string()) {
                        continue;
                    }
                    const auto kind = item.find("kind");
                    if (kind == item.end() || (*kind != "player" && *kind != "npc" && *kind != "vanilla-player" && *kind != "vanilla-npc")) {
                        continue;
                    }
                    const auto id = item.find("id");
                    const auto key = id != item.end() && id->is_number_integer() && *id > 0 ? "event:" + id->dump() : std::string();
                    const auto thought = item.find("thought");
                    const auto thoughtText = thought != item.end() && thought->is_string() ? thought->get<std::string>() : std::string();
                    addLine(Text::limit(item["speaker"].get<std::string>(), 128), Text::limit(item["text"].get<std::string>(), MAX_LINE_LENGTH),
                        kind->get_ref<const std::string&>().c_str(), true, key, thoughtText);
                }
            });
        }, argSession.localEpoch);
    }

    void ChatView::clearContext() {
        // Only the public lines and their New context marker go; the private narrator, the status line
        // and a typed draft are left to their own rules. No page id is sent: it is unknown until the page
        // was checked, and lines shown before that must be cleared too.
        callPage(CLEAR_CONTEXT_FUNCTION, nlohmann::json{{"context", std::to_string(LoadEpoch::current())}}.dump());
    }

    void ChatView::setContextVisible(bool argVisible) {
        // The narrator cue and the focused chat live in the same page, so showIdlePage() decides whether it stays shown.
        contextVisible = argVisible;
        callPage(SET_CONTEXT_VISIBLE_FUNCTION, nlohmann::json{{"page", domPageId}, {"visible", argVisible},
            {"corner", Papyrus::contextCorner()}}.dump());
        showIdlePage();
    }

    // The HTTP callback only queues plain values. The current game and opening decide whether to show them.
    void ChatView::refreshObjectHistory(std::uint64_t argEpoch, std::string argCheckpoint, std::string argObject) {
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        GameTask::add(tasks, [epoch = argEpoch, checkpoint = std::move(argCheckpoint), object = std::move(argObject)]() {
            const auto session = LoadEpoch::sessionOf(epoch);
            const auto current = session ? NarratorCheckpoint::view(*session) : nullptr;
            if (!isOpen || !isCurrentPage(domGeneration) || !current || current->token != checkpoint ||
                current->addressedId != object || NarratorDialogue::targetObject(*session) != object) {
                return;
            }
            const nlohmann::json data{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                {"token", std::to_string(epoch)}, {"checkpoint", checkpoint}, {"object", object},
                {"history", current->addressedHistory}};
            callPage("chimChatSetObjectHistory", data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        });
    }

    void ChatView::onDeleteCommand(const std::string& argAction, const nlohmann::json& argCommand, std::uint64_t argToken, std::uint64_t argOriginEpoch) {
        // The page asks only after the player pressed twice. The result goes to the Recent Context as a
        // system line, and to the page so it can take the deleted lines out and free its controls.
        const auto request = argCommand.value("request", nlohmann::json());
        const auto session = LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch ? LoadEpoch::sessionOf(argOriginEpoch) : std::nullopt;
        const auto page = domPageId;
        const auto opening = std::to_string(openingSequence);
        auto report = [page, opening, request](const nlohmann::json& argResult) {
            const auto message = argResult.value("message", std::string());
            if (!message.empty()) {
                addLine({}, message, "system");
            }
            auto data = argResult;
            data["page"] = page;
            data["opening"] = opening;
            data["request"] = request;
            callPage(DELETE_RESULT_FUNCTION, data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        };
        if (!session || !request.is_string() || request.get<std::string>().size() > MAX_PAGE_ID_LENGTH) {
            spdlog::info("chat_command_refused action={} reason=other_game", argAction);
            report({{"mode", argAction == "deleteLine" ? "line" : "recent"}, {"outcome", "other_game"}, {"deleted", nlohmann::json::array()},
                {"message", "Load a game before deleting conversation lines."}});
            return;
        }
        if (argAction == "deleteEvents") {
            const auto count = argCommand.value("count", nlohmann::json());
            ChatEventDelete::deleteRecent(*session, count.is_number_integer() ? count.get<int>() : 0, report);
            return;
        }
        const auto kind = argCommand.value("kind", nlohmann::json());
        const auto text = argCommand.value("text", nlohmann::json());
        const auto key = argCommand.find("lineKey");
        ChatEventDelete::deleteLine(*session,
            {kind.is_string() ? kind.get<std::string>() : std::string(), text.is_string() ? Text::limit(text.get<std::string>(), MAX_LINE_LENGTH) : std::string()},
            key != argCommand.end() && key->is_string() ? key->get<std::string>() : std::string(), report);
    }

    void ChatView::readVisualContext() {
        // Asked once per opening. The answer counts only for this opening of this page load; without a game,
        // a location or an answer the page keeps the dim "not said" dot rather than guessing.
        const auto page = domGeneration;
        const auto opening = openingSequence;
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* place = player ? player->GetCurrentLocation() : nullptr;
        if (!session || !place) {
            showVisualContext("unknown", {});
            return;
        }
        const auto name = Text::limit(Text::from(place->GetFullName()), MAX_LABEL_LENGTH);
        const auto path = "/api/v1/vision/status?playthrough_id=" + session->playthroughId + "&location_rid=" + ReferenceResolver::toRid(place->GetFormID());
        const bool queued = ApiClient::get().get(path, [page, opening, name](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, opening, name, status = argResponse.status, body = argResponse.body]() {
                if (page != domGeneration || opening != openingSequence || !isOpen) {
                    return;
                }
                const auto location = body.is_object() && body.value("type", std::string()) == "vision.status" ? body.value("location", nlohmann::json()) : nlohmann::json();
                const auto stored = location.is_object() ? location.value("stored", nlohmann::json()) : nlohmann::json();
                if (status != 200 || !stored.is_boolean()) {
                    // A server without the route, a place it does not know, or a refusal: not said.
                    spdlog::info("chat_visual_context_unknown status={}", status);
                    showVisualContext("unknown", name);
                    return;
                }
                const auto known = location.value("name", std::string());
                showVisualContext(stored.get<bool>() ? "stored" : "missing", known.empty() ? name : Text::limit(known, MAX_LABEL_LENGTH));
            });
        }, session->localEpoch);
        if (!queued) {
            showVisualContext("unknown", name);
        }
    }

    void ChatView::showVisualContext(const char* argState, const std::string& argLocation) {
        // "stored", "missing" or "unknown", with the place's name for the tooltip.
        callPage(SET_VISUAL_CONTEXT_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)},
                                                  {"state", argState}, {"location", argLocation}}
                                                  .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::publishGroup(std::uint64_t argEpoch, bool argTargetsOnly) {
        // The page keeps the list only for this page, opening and game token, so a list of an earlier opening
        // or game can never be clicked. Choosing members can change who answers, so the target goes along.
        const auto session = LoadEpoch::sessionOf(argEpoch);
        if (!session) {
            return;
        }
        auto data = DialogueRequests::groupChoices(*session, argTargetsOnly);
        data["page"] = domPageId;
        data["opening"] = std::to_string(openingSequence);
        data["token"] = std::to_string(argEpoch);
        std::uint32_t targetHandle = 0;
        std::string targetRid;
        data["target"] = describeTarget ? describeTarget(targetHandle, targetRid) : std::string();
        data["answerRid"] = targetRid;
        data["targetsOnly"] = argTargetsOnly;
        if (!argTargetsOnly) {
            data["livePortrait"] = UiHost::portraitFor({}, targetHandle);
        }
        // The NPCs the Scene drawer offers to talk to.
        auto targets = DialogueRequests::targetChoices(targetHandle);
        for (auto& row : targets) {
            if (!row.contains("handle")) {
                continue;
            }
            // Reuse the live texture and stored gallery image without requesting new captures.
            const auto image = AutoPortraits::get().imageFor(row.at("rid").get<std::string>());
            row["portrait"] = UiHost::portraitFor(image, row.at("handle").get<std::uint32_t>());
            row.erase("handle");
            if (!image.empty()) {
                row["portraitUrl"] = BrowserView::portraitUrl({{"portrait_image_id", image}}, {});
            }
        }
        data["targets"] = std::move(targets);
        callPage(SET_GROUP_FUNCTION, data.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }
}
