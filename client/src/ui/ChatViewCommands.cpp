// Route chat page and VR commands, switch targets and request reply previews.

#include "ui/ChatView.h"
#include "ui/ChatViewInternal.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/connection/ServerHandshake.h"
#include "features/context/ContextEvents.h"
#include "features/context/SmartWait.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PlayerLineDelivery.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/narrator/NarratorDialogue.h"
#include "features/saves/SaveState.h"
#include "features/songs/PlayerSong.h"
#include "net/ApiClient.h"
#include "skyrim/ActorCondition.h"
#include "ui/ChatHypnosis.h"
#include "ui/ChatProfilePanel.h"
#include "ui/ConfirmationView.h"
#include "ui/MasterMenuView.h"
#include "ui/ViewSupport.h"

// The SDK calls GetModuleHandle with a wide string, so this unit uses the Unicode Windows API.
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <limits>
#include <optional>
#include <utility>

namespace chim {
    using chatViewDetail::api;
    using chatViewDetail::menuObject;
    using chatViewDetail::objectEpoch;
    using chatViewDetail::suggestionGeneration;

    void ChatView::onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page: malformed ones, and those of an earlier opening or page, are
        // logged and ignored without any effect. A cancel of another game is refused before it can end a
        // push-to-talk take or reply of this one.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!command.is_object()) {
            spdlog::warn("chat_command_ignored reason=not_json");
            return;
        }
        const auto readText = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        const auto action = readText("action");
        if (!isCurrentPage(argGeneration)) {
            spdlog::info("chat_command_ignored action={} reason=other_page", action);
            return;
        }
        if (!isOpen || readText("opening") != std::to_string(openingSequence)) {
            spdlog::info("chat_command_ignored action={} reason=earlier_opening", action);
            return;
        }
        const auto token = LoadEpoch::parseToken(readText("token"));
        if (action == "close") {
            close();
        } else if (action == "menu") {
            if (!LoadEpoch::isReady(argOriginEpoch) || argOriginEpoch != objectEpoch ||
                !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
                return;
            }
            // The chat closes first; a menu that cannot open leaves the game running. The item aimed at when the
            // chat opened goes along for Make this an NPC.
            MasterMenuView::handObject(menuObject ? &*menuObject : nullptr);
            close();
            MasterMenuView::openAfterHandoff();
        } else if (action == "soulgaze") {
            onSoulgaze(readText("kind"), token, argOriginEpoch);
        } else if (action == "vanillaDialogue") {
            const auto enabled = command.find("enabled");
            onVanillaDialogue(enabled != command.end() ? *enabled : nlohmann::json());
        } else if (action == "spectator") {
            const auto enabled = command.find("enabled");
            onSpectatorCommand(enabled != command.end() ? *enabled : nlohmann::json());
        } else if (action == "cancel") {
            if (token != argOriginEpoch) {
                spdlog::info("chat_command_refused action=cancel reason=other_game");
            } else {
                cancelPlayerWork(argOriginEpoch);
            }
        } else if (action == "wait" || action == "follow" || action == "halt") {
            onOrderCommand(action, token, argOriginEpoch);
        } else if (action == "standingNoteSave" || action == "standingNoteClear") {
            // The standing scene note of the opening's game. The chat stays open; the page shows the answer.
            if (!LoadEpoch::isReady(argOriginEpoch) || token != argOriginEpoch) {
                setStatus("The game changed. Open the chat again to change the scene note.");
                return;
            }
            const auto text = readText("text");
            if (action == "standingNoteSave" && (text.empty() || text.size() > 500)) {
                setStatus("Write a short scene note first.");
                return;
            }
            sendStandingNote(action == "standingNoteSave" ? "scene.note.save" : "scene.note.clear", action == "standingNoteSave" ? text : std::string());
        } else if (action == "continue") {
            onContinue(token, argOriginEpoch, readText("page"), LoadEpoch::parseToken(readText("note")));
        } else if (action == "smartWait") {
            // Settled like a typed line: a request is a positive decimal number, unique within one page.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action=smartWait reason=bad_request");
                return;
            }
            onSmartWait(page, request, readText("text"), token, argOriginEpoch);
        } else if (action == "perform") {
            // Settled like a typed line, as Smart Wait.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action=perform reason=bad_request");
                return;
            }
            onPerform(page, request, readText("text"), token, argOriginEpoch);
        } else if (action == "lineDelivery") {
            onLineDeliveryCommand(readText("speech"), readText("mood"), readText("customMood"));
        } else if (action == "llmMode") {
            onModelCommand(readText("mode"));
        } else if (action == "deleteEvents" || action == "deleteLine") {
            onDeleteCommand(action, command, token, argOriginEpoch);
        } else if (ChatProfilePanel::onCommand(action, command, token, argOriginEpoch)) {
            // The Profile menu and Add BGL button: handled, refused or ignored there.
        } else if (ChatHypnosis::onCommand(action, command, token, argOriginEpoch)) {
            // Hypnosis and its Undo: handled, refused or ignored there.
        } else if (action == "assistantTarget") {
            // "assistant" addresses the in-game assistant and "npc" the NPCs again; the chat stays open and shows the
            // new target. Anything else, another game or a server without the assistant changes nothing.
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            const auto choice = readText("target");
            if (!ActorCondition::onMainThread() || token != argOriginEpoch || !session || (choice != "assistant" && choice != "npc")) {
                spdlog::info("chat_command_ignored action=assistantTarget reason=bad_request");
                return;
            }
            if (choice == "assistant" && !AssistantDialogue::available()) {
                setStatus("This CHIM server does not offer the assistant.");
                return;
            }
            switchTarget(*session, choice == "assistant" ? TalkTarget::ASSISTANT : TalkTarget::NPC, {});
            prepareOpening();
        } else if (action == "narratorTarget" || action == "narratorPick" || action == "narratorSelect" || action == "narratorEdit" ||
                   action == "narratorCommentary" || action == "narratorUpdateProfile" || action == "narratorRetire") {
            if (!ActorCondition::onMainThread() || token != argOriginEpoch) {
                return;
            }
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            if (!session) {
                return;
            }
            if (action == "narratorPick") {
                // The Narrator tab: talk to the chosen narrator. Another than the selected one is talked to in
                // private and stays unselected; Make active is the separate narratorSelect.
                // The chat stays open either way.
                const auto narrator = readText("narrator");
                const auto view = NarratorCheckpoint::view(*session);
                // "group" talks to the whole chorus: each line goes to the member it is for, the lead voice by default.
                if (narrator == NarratorDialogue::GROUP_TARGET) {
                    if (!ServerHandshake::get().narratorGroup()) {
                        setStatus("Update the CHIM server to use this narrator feature.");
                        return;
                    }
                    if (!view || view->narratorId.empty() || view->chorus.size() < 2) {
                        setStatus("Add another narrator to the chorus on the Narrators page first.");
                        return;
                    }
                    switchTarget(*session, TalkTarget::NARRATOR, {}, true);
                    prepareOpening();
                    return;
                }
                const auto entry = view && !narrator.empty() ? view->narrators.find(narrator) : nlohmann::json::const_iterator{};
                const bool ordinary = view && !narrator.empty() && entry != view->narrators.end() && entry->is_object();
                if (!ordinary) {
                    setStatus("Choose a narrator first.");
                    return;
                }
                if (view->narratorId == narrator) {
                    switchTarget(*session, TalkTarget::NARRATOR, {});
                } else {
                    if (view->token != readText("checkpoint")) {
                        setStatus("The narrators changed. Reopen chat and choose again.");
                        return;
                    }
                    switchTarget(*session, TalkTarget::NARRATOR, narrator);
                    NarratorDialogue::refreshObjectHistory(*session, narrator, view->token);
                }
                prepareOpening();
                return;
            }
            if (action == "narratorTarget") {
                const bool narrator = readText("target") == "narrator";
                const auto view = NarratorCheckpoint::view(*session);
                if (narrator && !view) {
                    setStatus("Create or select a ready narrator first.");
                    NarratorDialogue::onLoad(*session);
                    return;
                }
                if (narrator && view->narratorId.empty()) {
                    setStatus("Create or select a ready narrator first.");
                    return;
                }
                switchTarget(*session, narrator ? TalkTarget::NARRATOR : TalkTarget::NPC, {});
                // The chat stays open on the new target; only sending a line closes it.
                prepareOpening();
                return;
            }
            bool queued = false;
            if (action == "narratorUpdateProfile") {
                queued = NarratorDialogue::updateProfile(*session, readText("checkpoint"), readText("target"));
            } else if (action == "narratorSelect") {
                queued = NarratorDialogue::select(*session, readText("narrator"), readText("checkpoint"));
            } else if (action == "narratorRetire") {
                // The page confirmed in place; the default narrator and the capability are checked again here.
                const auto narrator = readText("narrator");
                if (narrator == NarratorDialogue::DEFAULT_NARRATOR_ID) {
                    setStatus("The default narrator cannot be retired.");
                    return;
                }
                if (!ServerHandshake::get().narratorRetire()) {
                    setStatus("Update the CHIM server to use this narrator feature.");
                    return;
                }
                queued = NarratorDialogue::retire(*session, narrator, readText("checkpoint"));
            } else if (action == "narratorEdit") {
                const auto settings = command.find("settings");
                if (settings != command.end() && settings->is_object() && settings->dump().size() <= 20000) {
                    const auto narrator = readText("narrator");
                    queued = NarratorDialogue::edit(*session, narrator.empty() ? Uuid::random() : narrator, *settings, readText("checkpoint"));
                }
            } else {
                const auto expected = readText("target");
                const auto operation = expected.empty() ? std::nullopt : NarratorDialogue::begin(*session, expected);
                queued = operation && NarratorDialogue::requestCommentary(*operation);
            }
            if (queued) {
                close();
            } else {
                setStatus("The narrator action could not be queued.");
            }
        } else if (action == "group") {
            // A choice made in a list shown for another game, or delivered after a load, changes nothing, and
            // neither does one from the list of a replaced server connection or another player cell. The member
            // is checked again by DialogueRequests, and the page gets the list as it is now.
            const auto session = LoadEpoch::isReady(argOriginEpoch) && token == argOriginEpoch ? LoadEpoch::sessionOf(argOriginEpoch) : std::nullopt;
            const auto rid = readText("rid");
            const auto selected = command.find("selected");
            const auto connection = LoadEpoch::parseToken(readText("connection"));
            const auto cell = LoadEpoch::parseToken(readText("cell"));
            if (!session) {
                spdlog::info("chat_command_refused action=group reason=other_game");
                setStatus("The game changed since the chat opened. Reopen the chat to choose a group.");
                return;
            }
            if (rid.empty() || rid.size() > MAX_RID_LENGTH || selected == command.end() || !selected->is_boolean() ||
                cell > (std::numeric_limits<RE::FormID>::max)()) {
                spdlog::warn("chat_command_ignored action=group reason=malformed");
                publishGroup(argOriginEpoch);
                return;
            }
            std::string problem;
            if (!DialogueRequests::setGroupMember(rid, selected->get<bool>(), *session, connection, static_cast<RE::FormID>(cell), problem)) {
                setStatus(problem);
            }
            publishGroup(argOriginEpoch);
        } else if (action == "refreshTargets") {
            // Only the visible Scene list needs live distances and a listener preview.
            if (token == argOriginEpoch && LoadEpoch::isReady(argOriginEpoch)) {
                publishGroup(argOriginEpoch, true);
            }
        } else if (action == "cancelSuggestions") {
            ++suggestionGeneration;
        } else if (action == "suggest") {
            const auto session = LoadEpoch::sessionOf(argOriginEpoch);
            const auto request = readText("request");
            if (session && token == argOriginEpoch && LoadEpoch::isReady(token) && holdsChatPause() && readText("page") == domPageId &&
                LoadEpoch::parseToken(request) && ServerHandshake::get().autoChatSuggestions() &&
                !NarratorDialogue::isTarget(*session) && !AssistantDialogue::isTarget(*session)) {
                requestSuggestions(*session, readText("rid"), request, readText("role"), readText("previous"));
            }
        } else if (action == "chooseTarget") {
            // The Scene drawer's NPC list: "" goes back to the NPC looked at, then the nearest. Only for this game.
            if (!LoadEpoch::isReady(argOriginEpoch) || token != argOriginEpoch) {
                setStatus("The game changed since the chat opened. Reopen the chat to choose who you talk to.");
                return;
            }
            const auto rid = readText("rid");
            std::string problem;
            if (rid.size() > MAX_RID_LENGTH || !DialogueRequests::chooseTarget(rid, problem)) {
                setStatus(problem.empty() ? std::string("That NPC cannot be chosen.") : problem);
            }
            // Who answers, Wait Here, Follow Me and the list are shown again; the chat stays open.
            prepareOpening();
            publishGroup(argOriginEpoch);
        } else if (action == "send" || action == "direct" || action == "query") {
            // A request is a positive decimal number, unique and increasing within one page.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action={} reason=bad_request", action);
                return;
            }
            if (action != "query") {
                onSend(page, request, readText("text"), readText("target"), token, argOriginEpoch, action == "direct", readText("speech"),
                    readText("compliance") == PlayerLineDelivery::COMPLIANCE_OBEY, readText("autoChat") == "1", readText("suggestedRid"));
            } else {
                onQuery(page, request);
            }
        } else if (action == "sceneNote" || action == "sceneNoteQuery") {
            // A scene note has its own requests and receipt; it never reaches onSend or the submit handler.
            const auto page = readText("page");
            const auto request = LoadEpoch::parseToken(readText("request"));
            if (page.empty() || page.size() > MAX_PAGE_ID_LENGTH || request == 0) {
                spdlog::warn("chat_command_ignored action={} reason=bad_request", action);
                return;
            }
            if (action == "sceneNote") {
                onSceneNote(page, request, readText("text"), token, argOriginEpoch);
            } else {
                onSceneNoteQuery(page, request);
            }
        } else {
            spdlog::warn("chat_command_ignored action={}", action);
        }
    }

    void ChatView::vrCommand(std::uint64_t argEpoch, bool argNarrator) {
        // The native question must belong to this load and receive an explicit positive answer.
        if (argNarrator) {
            if (const auto session = LoadEpoch::sessionOf(argEpoch)) {
                const bool leave = NarratorDialogue::isTarget(*session);
                switchTarget(*session, leave ? TalkTarget::NPC : TalkTarget::NARRATOR, {});
                RE::SendHUDMessage::ShowHUDMessage(leave ? "CHIM: NPC conversation." : "CHIM: Private narrator conversation.");
            }
        } else if (!ConfirmationView::openAction(argEpoch, argEpoch, "Stop all CHIM orders and replies?",
                       [](std::uint64_t token, std::uint64_t epoch, bool accepted) {
                           if (accepted) {
                               onOrderCommand("halt", token, epoch);
                           }
                       })) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: Cannot confirm Halt AI Actions right now.");
        }
    }

    void ChatView::cancelPlayerWork(std::uint64_t argEpoch) {
        // The same work as Cancel reply, refused for a game other than the one being played.
        if (!LoadEpoch::isReady(argEpoch)) {
            spdlog::info("chat_command_refused action=cancel reason=other_game");
            return;
        }
        if (const auto session = LoadEpoch::sessionOf(argEpoch)) {
            NarratorDialogue::cancel(*session);
            AssistantDialogue::cancel(*session, "player_cancel");
        }
        if (onCancel) {
            onCancel();
        }
    }

    void ChatView::switchTarget(const LoadSession& argSession, TalkTarget argTarget, const std::string& argObject, bool argGroup) {
        // A take recorded for the old target must not be sent to the new one.
        PushToTalk::get().cancel("chat_target_changed");
        const bool narrator = argTarget == TalkTarget::NARRATOR;
        if (!narrator) {
            NarratorDialogue::cancel(argSession);
        }
        // The assistant is cleared before the narrator is set, so the two are never addressed together.
        AssistantDialogue::setTarget(argSession, argTarget == TalkTarget::ASSISTANT);
        NarratorDialogue::setTarget(argSession, narrator, argObject, argGroup);
    }

    void ChatView::onSmartWait(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // Like a typed line, it belongs to the game the opening was made in. It needs the chat in front with no game
        // menu open, so the Wait menu never opens over another one.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch || !session) {
            spdlog::info("chat_command_refused action=smartWait reason=other_game");
            reportOutcome(argPage, argRequest, "other_game");
            setStatus("The game changed. Open the chat again to use Smart Wait.");
            return;
        }
        if (!api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            spdlog::info("chat_command_refused action=smartWait reason=not_focused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus("Smart Wait needs the chat in front with no other menu open.");
            return;
        }
        std::string problem;
        if (!SmartWait::begin(*session, argText, problem)) {
            spdlog::info("chat_command_refused action=smartWait reason=refused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus(problem);
            return;
        }
        // The page clears the box on "accepted"; the chat then gives the keyboard and the pause back, and the Wait
        // menu opens once the game runs again. A push-to-talk take would answer into the wait, so it ends first.
        reportOutcome(argPage, argRequest, "accepted");
        PushToTalk::get().cancel("smart_wait");
        close();
        RE::SendHUDMessage::ShowHUDMessage("CHIM: Smart Wait. Choose how long to wait.", nullptr, false);
    }

    void ChatView::onPerform(const std::string& argPage, std::uint64_t argRequest, const std::string& argText, std::uint64_t argToken,
        std::uint64_t argOriginEpoch) {
        // Like a typed line, it belongs to the game the opening was made in.
        const auto session = LoadEpoch::sessionOf(argOriginEpoch);
        if (!LoadEpoch::isReady(argOriginEpoch) || argToken != argOriginEpoch || !session) {
            spdlog::info("chat_command_refused action=perform reason=other_game");
            reportOutcome(argPage, argRequest, "other_game");
            setStatus("The game changed. Open the chat again to perform.");
            return;
        }
        std::string problem;
        if (!PlayerSong::begin(*session, argText, problem)) {
            spdlog::info("chat_command_refused action=perform reason=refused");
            reportOutcome(argPage, argRequest, "not_sent");
            setStatus(problem);
            return;
        }
        // The song takes a while to compose; the player waits in the game, where the notices and the song arrive.
        reportOutcome(argPage, argRequest, "accepted");
        close();
    }

    // Preview only. No dialogue turn, player speech or history entry until the player chooses a line.
    void ChatView::requestSuggestions(const LoadSession& argSession, const std::string& argRid, const std::string& argRequest,
        const std::string& argRole, const std::string& argPrevious) {
        std::uint32_t handle = 0;
        std::string rid;
        const auto name = describeTarget ? describeTarget(handle, rid) : std::string();
        if (rid.empty() || rid != argRid || name.empty() || argPrevious.size() > 1024 || argRole.size() > 256) {
            return;
        }
        const auto* player = RE::PlayerCharacter::GetSingleton();
        const auto* place = player ? player->GetCurrentLocation() : nullptr;
        const auto location = place ? Text::limit(Text::from(place->GetFullName()), MAX_LABEL_LENGTH) : std::string();
        const nlohmann::json body{{"playthrough_id", argSession.playthroughId}, {"session_id", argSession.sessionId},
            {"gamets", SaveState::currentGamets()}, {"gametm", ContextEvents::currentGametm()}, {"listener_rid", rid},
            {"listener", Text::limit(name, MAX_LABEL_LENGTH)}, {"role", argRole}, {"location", location}, {"previous", argPrevious}};
        const auto show = [page = domGeneration, opening = openingSequence, epoch = argSession.localEpoch, rid, argRequest]
            (const nlohmann::json& argReplies) {
            if (page == domGeneration && opening == openingSequence && isOpen && LoadEpoch::isReady(epoch)) {
                callPage("chimChatSuggestions", nlohmann::json{{"page", domPageId}, {"opening", std::to_string(opening)},
                    {"request", argRequest}, {"rid", rid}, {"replies", argReplies}}.dump());
            }
        };
        const auto generation = ++suggestionGeneration;
        const bool queued = ApiClient::get().post("/api/v1/dialogue/suggestions", body, [show](const ApiResponse& argResponse) {
            const auto& answer = argResponse.body;
            auto replies = answer.is_object() ? answer.value("replies", nlohmann::json()) : nlohmann::json();
            if (argResponse.status != 200 || !replies.is_array() || replies.size() != 2 ||
                !std::all_of(replies.begin(), replies.end(), [](const nlohmann::json& line) {
                    const auto* text = line.get_ptr<const std::string*>();
                    return text && !text->empty() && text->size() <= 480;
                })) {
                spdlog::info("chat_suggestions_failed status={}", argResponse.status);
                replies = nullptr;
            }
            ViewSupport::onGameThread([show, replies = std::move(replies)]() { show(replies); });
        }, argSession.localEpoch, [generation]() { return generation == suggestionGeneration.load(); });
        if (!queued) {
            spdlog::info("chat_suggestions_failed reason=queue");
            show(nullptr);
        }
    }
}
