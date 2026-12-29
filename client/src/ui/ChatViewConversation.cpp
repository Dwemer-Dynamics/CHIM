// Submit chat turns and scene notes and report their outcomes to the requesting page.

#include "ui/ChatView.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "ui/ViewSupport.h"

#include <nlohmann/json.hpp>
#include <utility>

namespace chim {

    void ChatView::onSend(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, const std::string& argTarget, std::uint64_t argToken,
        std::uint64_t argOriginEpoch, bool argDirector, const std::string& argSpeech, bool argCompliance, bool argAutoChat, const std::string& argSuggestedRid) {
        // A request already decided (a repeated Enter, or an older one arriving late) is never sent
        // again; the remembered outcome of the newest one is repeated so the page can settle it.
        if (argPage == receiptPage && argRequest <= receiptRequest) {
            spdlog::info("chat_send_ignored reason=repeated_request request={}", argRequest);
            if (argRequest == receiptRequest) {
                reportOutcome(argPage, argRequest, receiptOutcome);
            }
            return;
        }
        receiptPage = argPage;
        receiptRequest = argRequest;

        // The game must be confirmed both when PrismaUI delivered the line and now, and be the one the
        // text was typed for. The same load, only not confirmed yet (or suspended), keeps the draft and
        // the window; another load closes it, and the next opening clears the old text.
        const auto text = argDirector ? argText : Text::limit(argText, MAX_LINE_LENGTH);
        std::string outcome;
        std::string refusal;
        if (LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch) {
            outcome = "not_sent";
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            // A Cheat Mode line is only an ordinary line to the NPCs, and only for a server that takes it. Otherwise
            // it is not sent at all, so the player never gets an ordinary answer to what was meant as an order.
            const bool compliance = argCompliance && !argDirector && argTarget == "npc";
            std::string currentRid;
            if (!argSuggestedRid.empty() && describeTarget) {
                std::uint32_t handle = 0;
                describeTarget(handle, currentRid);
            }
            if (!argSuggestedRid.empty() && (currentRid != argSuggestedRid || !session || !holdsChatPause() ||
                    NarratorDialogue::isTarget(*session) || AssistantDialogue::isTarget(*session))) {
                refusal = "The listener changed. Choose a new reply.";
            } else if (compliance && !ServerHandshake::get().playerCompliance()) {
                refusal = "This CHIM server does not offer Cheat Mode yet. Your line was kept.";
            } else if (!text.empty() && session) {
                // Set for every line, so an earlier Cheat Mode mark never reaches this one.
                PlayerLineDelivery::setComplianceNext(compliance);
                // A % or !! shortcut whispers or shouts this one line. It replaces the Speech mode only for the
                // line, which uses it up; a line that is not sent gives the earlier choice back.
                const auto previousSpeech = std::string(PlayerLineDelivery::speechMode());
                const bool speechShortcut = !argDirector && argTarget == "npc" && !argSpeech.empty() && PlayerLineDelivery::setSpeechMode(argSpeech);
                // Auto Chat (the mode or a ** line) marks this one NPC line; a line that is not sent clears the mark.
                const bool autoChat = argAutoChat && !argDirector && argTarget == "npc" && !NarratorDialogue::isTarget(*session) &&
                                      !AssistantDialogue::isTarget(*session);
                // Without the server's capability the line is not sent at all: it stays in the box with a status, so a
                // typed instruction is never spoken as the player's words.
                const bool autoChatRefused = autoChat && !ServerHandshake::get().autoChat();
                PlayerLineDelivery::setAutoChat(autoChat && !autoChatRefused);
                if (autoChatRefused) {
                    refusal = "Auto Chat needs a server that writes the player's line. Your line was kept.";
                    spdlog::info("chat_auto_chat_refused reason=server_capability");
                    if (speechShortcut) {
                        PlayerLineDelivery::setSpeechMode(previousSpeech);
                    }
                } else if (argTarget == "npc" && !NarratorDialogue::isTarget(*session) && !AssistantDialogue::isTarget(*session) && onSubmit &&
                           onSubmit(text, argOriginEpoch, argDirector)) {
                    // An NPC turn is newer than a narrator reading still waiting to start.
                    NarratorDialogue::retireBook("npc_turn");
                    outcome = "accepted";
                } else if (speechShortcut) {
                    PlayerLineDelivery::setSpeechMode(previousSpeech);
                }
                if (outcome != "accepted") {
                    PlayerLineDelivery::setComplianceNext(false);
                }
                if (outcome != "accepted") {
                    PlayerLineDelivery::setAutoChat(false);
                }
                // A line for the in-game assistant: typed while it is the target, or a ? line, which also makes it
                // the target, as choosing it does. It never reaches the NPCs or the narrator.
                if (outcome != "accepted" && !argDirector && argTarget == "assistant" && ActorCondition::onMainThread()) {
                    if (AssistantDialogue::available() && !AssistantDialogue::isTarget(*session)) {
                        switchTarget(*session, TalkTarget::ASSISTANT, {});
                    }
                    PushToTalk::get().cancel("typed_assistant_line");
                    std::string assistantRefusal;
                    if (AssistantDialogue::send(*session, text, "typed", assistantRefusal)) {
                        outcome = "accepted";
                    } else {
                        refusal = assistantRefusal;
                    }
                }
                if (outcome != "accepted" && !argDirector && !argTarget.empty() && argTarget != "npc" && NarratorDialogue::isTarget(*session) && ActorCondition::onMainThread()) {
                    const auto operation = NarratorDialogue::begin(*session, argTarget);
                    if (operation) {
                        PushToTalk::get().cancel("typed_narrator_line");
                        if (NarratorDialogue::sendLine(*operation, text)) {
                            outcome = "accepted";
                        }
                    } else if (!NarratorDialogue::targetObject(*session).empty()) {
                        // A refused line to an addressed narrator says why; the line itself stays in the box.
                        refusal = NarratorDialogue::status(*session);
                    }
                }
            }
        } else if (argToken != 0 && argToken == LoadEpoch::current() && (argOriginEpoch == 0 || argOriginEpoch == argToken)) {
            outcome = "not_ready";
        } else {
            outcome = "other_game";
        }
        receiptOutcome = outcome;
        spdlog::info("chat_send_decided request={} outcome={}", argRequest, outcome);
        reportOutcome(argPage, argRequest, outcome, refusal);
        // The window closes once the line is queued, so the player can watch the reply in the game.
        if (outcome == "accepted" || outcome == "other_game") {
            close();
        }
    }

    bool ChatView::sendTestLine(const std::string& argText, std::string& argReason) {
        // The same targets as onSend for an ordinary line: no Director, speech shortcut, Cheat Mode or Auto Chat.
        // The assistant and the narrator answer while either is the target; otherwise the NPC a typed line would reach.
        const auto epoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(epoch);
        const auto text = Text::limit(argText, MAX_LINE_LENGTH);
        if (!session || !ActorCondition::onMainThread()) {
            argReason = "no_game";
            return false;
        }
        if (text.empty()) {
            argReason = "empty";
            return false;
        }
        if (AssistantDialogue::isTarget(*session)) {
            PushToTalk::get().cancel("typed_assistant_line");
            std::string refusal;
            if (AssistantDialogue::send(*session, text, "typed", refusal)) {
                return true;
            }
            argReason = "assistant_refused";
            return false;
        }
        if (NarratorDialogue::isTarget(*session)) {
            const auto operation = NarratorDialogue::begin(*session);
            if (!operation) {
                argReason = "narrator_unavailable";
                return false;
            }
            PushToTalk::get().cancel("typed_narrator_line");
            if (NarratorDialogue::sendLine(*operation, text)) {
                return true;
            }
            argReason = "narrator_refused";
            return false;
        }
        PlayerLineDelivery::setComplianceNext(false);
        PlayerLineDelivery::setAutoChat(false);
        if (onSubmit && onSubmit(text, epoch, false)) {
            // An NPC turn is newer than a narrator reading still waiting to start.
            NarratorDialogue::retireBook("npc_turn");
            return true;
        }
        argReason = "no_target";
        return false;
    }

    void ChatView::onQuery(const std::string& argPage, std::uint64_t argRequest) {
        // Read back for a send whose outcome the page never got. An older request is no longer waited
        // on. A newer one never arrived here: it is recorded as not received, so if it arrives late it
        // is refused as repeated, and the page may offer to send the text again. Nothing is sent.
        if (argPage == receiptPage && argRequest < receiptRequest) {
            spdlog::info("chat_query_ignored reason=older_request request={}", argRequest);
            return;
        }
        if (argPage != receiptPage || argRequest > receiptRequest) {
            receiptPage = argPage;
            receiptRequest = argRequest;
            receiptOutcome = "not_received";
            spdlog::info("chat_query_marked_not_received request={}", argRequest);
        }
        reportOutcome(argPage, argRequest, receiptOutcome);
    }

    void ChatView::reportOutcome(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome,
        const std::string& argRefusal) {
        // Keep the reason with its request so a late refusal cannot replace an unrelated notice.
        callPage(SEND_RESULT_FUNCTION, nlohmann::json{{"page", argPage}, {"request", std::to_string(argRequest)},
                                           {"refusal", Text::limit(argRefusal, MAX_LINE_LENGTH)},
                                           {"opening", std::to_string(openingSequence)}, {"outcome", argOutcome}}
                                           .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }

    void ChatView::onContinue(std::uint64_t argToken, std::uint64_t argOriginEpoch, const std::string& argPage, std::uint64_t argNote) {
        // Like a typed line, it belongs to the game the opening was made in and goes to the NPCs only.
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch) {
            spdlog::info("chat_command_refused action=continue reason=other_game");
            setStatus("The game changed. Open the chat again to continue the conversation.");
            return;
        }
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (session && (NarratorDialogue::isTarget(*session) || AssistantDialogue::isTarget(*session))) {
            setStatus("Continue Speaking is for NPCs. Switch back to the NPCs first.");
            return;
        }
        // A push-to-talk take still being transcribed would answer after this turn, so it ends first.
        PushToTalk::get().cancel("continue_speaking");
        // Inject & Chat names the note it just posted; only the remembered, posted note of that page is named.
        std::string sceneNote;
        if (argNote != 0 && argPage == noteReceiptPage && argNote == noteReceiptRequest && noteReceiptOutcome == "posted") {
            sceneNote = noteReceiptId;
        } else if (argNote != 0) {
            spdlog::info("chat_continue_scene_note_unknown request={}", argNote);
        }
        if (DialogueRequests::sendContinue(session, sceneNote)) {
            // An NPC turn is newer than a narrator reading still waiting to start, as after a typed line.
            NarratorDialogue::retireBook("npc_turn");
            spdlog::info("chat_continue_speaking_queued");
            // Like a sent line, the chat closes so the player watches the reply in the game; it is not reopened.
            close();
        }
    }

    void ChatView::sendStandingNote(const char* argType, const std::string& argText) {
        // One note per playthrough, kept until cleared. The page shows "loading" until the answer, and the answer
        // counts only for this opening of this page load; a refusal keeps what the page holds.
        const auto page = domGeneration;
        const auto opening = openingSequence;
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto show = [](const char* argStatus, const nlohmann::json& argText, bool argDirector) {
            callPage(SET_STANDING_NOTE_FUNCTION, nlohmann::json{{"page", domPageId}, {"opening", std::to_string(openingSequence)}, {"status", argStatus},
                                                     {"text", argText}, {"director", argDirector}}
                                                     .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
        };
        if (!session) {
            show("error", nullptr, false);
            return;
        }
        auto body = nlohmann::json{{"type", argType}, {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}};
        if (!argText.empty()) {
            body["text"] = argText;
        }
        const bool queued = ApiClient::get().post("/api/v1/dialogue/scene-note", body, [page, opening, show](const ApiResponse& argResponse) {
            ViewSupport::onGameThread([page, opening, show, status = argResponse.status, answer = argResponse.body]() {
                if (page != domGeneration || opening != openingSequence || !isOpen) {
                    return;
                }
                const auto text = answer.is_object() ? answer.value("text", nlohmann::json()) : nlohmann::json();
                const auto director = answer.is_object() ? answer.value("director", nlohmann::json()) : nlohmann::json();
                if (status != 200 || answer.value("type", std::string()) != "scene.note" || !(text.is_null() || text.is_string()) ||
                    !director.is_boolean()) {
                    spdlog::info("chat_standing_note_failed status={}", status);
                    show("error", nullptr, false);
                    return;
                }
                show("ready", text.is_string() ? nlohmann::json(Text::limit(text.get<std::string>(), 500)) : nlohmann::json(), director.get<bool>());
            });
        }, session->localEpoch);
        if (!queued) {
            show("error", nullptr, false);
        }
    }

    void ChatView::onSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // A request already decided is never posted again; the newest one's outcome is repeated.
        if (argPage == noteReceiptPage && argRequest <= noteReceiptRequest) {
            spdlog::info("chat_scene_note_ignored reason=repeated_request request={}", argRequest);
            if (argRequest == noteReceiptRequest) {
                reportSceneNote(argPage, argRequest);
            }
            return;
        }
        noteReceiptPage = argPage;
        noteReceiptRequest = argRequest;
        noteReceiptMessage.clear();
        noteReceiptId.clear();

        // Like a typed line, the note must belong to the game still played when PrismaUI delivered it.
        if (LoadEpoch::isReady(argOriginEpoch) && argToken == argOriginEpoch) {
            noteReceiptOutcome = "not_sent";
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            std::string problem = "The scene note could not be sent.";
            auto onSettled = [page = argPage, request = argRequest](const std::string& argOutcome, const std::string& argMessage) {
                settleSceneNote(page, request, argOutcome, argMessage);
            };
            if (session && DialogueRequests::sendDirectorNote(argText, *session, std::move(onSettled), problem, &noteReceiptId)) {
                noteReceiptOutcome = "posting";
            } else {
                noteReceiptMessage = problem;
            }
        } else if (argToken != 0 && argToken == LoadEpoch::current() && (argOriginEpoch == 0 || argOriginEpoch == argToken)) {
            noteReceiptOutcome = "not_ready";
        } else {
            noteReceiptOutcome = "other_game";
        }
        spdlog::info("chat_scene_note_decided request={} outcome={}", argRequest, noteReceiptOutcome);
        reportSceneNote(argPage, argRequest);
    }

    void ChatView::onSceneNoteQuery(const std::string& argPage, std::uint64_t argRequest) {
        // Read back for a note whose outcome the page never got; a newer request never seen is closed off.
        if (argPage == noteReceiptPage && argRequest < noteReceiptRequest) {
            spdlog::info("chat_scene_note_query_ignored reason=older_request request={}", argRequest);
            return;
        }
        if (argPage != noteReceiptPage || argRequest > noteReceiptRequest) {
            noteReceiptPage = argPage;
            noteReceiptRequest = argRequest;
            noteReceiptOutcome = "not_received";
            noteReceiptMessage.clear();
            noteReceiptId.clear();
            spdlog::info("chat_scene_note_query_marked_not_received request={}", argRequest);
        }
        reportSceneNote(argPage, argRequest);
    }

    void ChatView::settleSceneNote(const std::string& argPage, std::uint64_t argRequest, const std::string& argOutcome, const std::string& argMessage) {
        // Only the note still remembered is settled; a later request of the page has replaced an older one.
        if (argPage != noteReceiptPage || argRequest != noteReceiptRequest || noteReceiptOutcome != "posting") {
            spdlog::info("chat_scene_note_settle_ignored request={} outcome={}", argRequest, argOutcome);
            return;
        }
        noteReceiptOutcome = argOutcome;
        noteReceiptMessage = argMessage;
        spdlog::info("chat_scene_note_settled request={} outcome={}", argRequest, argOutcome);
        if (isOpen && argPage == domPageId) {
            reportSceneNote(argPage, argRequest);
            return;
        }
        // The chat was closed while waiting: the Recent Context keeps the answer; the page asks again on opening.
        if (argOutcome == "posted") {
            addLine({}, "Scene note posted for eligible NPCs in this game.", "system");
        } else if (argOutcome == "unconfirmed") {
            addLine({}, "Not sure the note arrived. Reopen the chat to check.", "system");
        } else if (argOutcome != "other_game") {
            addLine({}, argMessage.empty() ? std::string("The scene note was not posted.") : "The scene note was not posted: " + argMessage, "system");
        }
    }

    void ChatView::reportSceneNote(const std::string& argPage, std::uint64_t argRequest) {
        // Carries the current opening; the page ignores an answer for another page, opening or request.
        callPage(SCENE_NOTE_RESULT_FUNCTION, nlohmann::json{{"page", argPage}, {"request", std::to_string(argRequest)},
                                                 {"opening", std::to_string(openingSequence)}, {"outcome", noteReceiptOutcome},
                                                 {"message", Text::limit(noteReceiptMessage, 200)}}
                                                 .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
    }
}
