// Settings window lifetime, focus, command dispatch and main read tracking. Keep the PrismaUI SDK here.

#include "ui/ConfigManagerView.h"
#include "ui/ConfigManagerViewInternal.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/dialogue/ConversationManners.h"
#include "features/dialogue/OpenMic.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/Crosshair.h"
#include "ui/BrowserView.h"
#include "ui/MasterMenuView.h"
#include "ui/UiHost.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <map>
#include <string_view>
#include <utility>

namespace chim {
    using namespace configView;

    namespace {
        // Keep the SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }
    }

    void ConfigManagerView::init() {
        // Without PrismaUI no command is registered and the window is never offered.
        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("config_manager_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            // Counted here, not on the game thread, so the old page is refused from this moment on.
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("config_manager_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            // The page load and the game are noted now, so a click that waits across either is
            // refused. The text is copied: the page's string is not ours to keep.
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() > MAX_COMMAND_LENGTH) {
                spdlog::warn("config_manager_command_ignored reason=too_long");
                return;
            }
            UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
        });
        spdlog::info("config_manager_view_created path={}", VIEW_PATH);
    }

    void ConfigManagerView::onDomReady(std::uint64_t argGeneration) {
        // Only the newest reported load is taken in. A window left open over a reloaded page is closed
        // to give the keyboard back, and the new page must answer with its version before it can open.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimConfigVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                // The result may come back as plain text or as a JSON string.
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void ConfigManagerView::openFromMenu() {
        // A failed handoff stays closed; it never restores the menu or takes another window's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            openReady);
    }

    void ConfigManagerView::openReady() {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() ||
            ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM Settings are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening CHIM Settings.", nullptr, false);
            return;
        }
        session = *current;
        // Open mic lists the microphones again for the picker; the list is ready by the next opening at the latest.
        OpenMic::get().requestDeviceList();
        ++opening;
        ++request;
        isOpen = true;
        reading = "globals";
        readingId = 0;
        loaded = {};
        admission.fetch_add(1);
        sendState("loading");
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("config_manager_open_failed reason=focus_refused");
            return;
        }
        readGlobals();
    }

    void ConfigManagerView::openNpcEditorFromKey(RE::FormID argActorId, const std::string& argTab) {
        // The same gates as the menu's Settings button, but without a menu to take the focus from: any
        // other CHIM window that owns the keyboard, a game menu or a pause refuses the key.
        auto* ui = RE::UI::GetSingleton();
        if (isOpen) {
            return;
        }
        if (!prisma || !view || ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) ||
            api(prisma)->HasAnyActiveFocus()) {
            spdlog::info("npc_editor_key_ignored reason=unavailable");
            RE::SendHUDMessage::ShowHUDMessage("CHIM Settings are unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening CHIM Settings.", nullptr, false);
            return;
        }
        // The NPC the CHIM menu noted when it opened, else the crosshair actor; with nobody there, the NPC the
        // player spoke to last.
        const auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto target = Crosshair::target(pick);
        auto* actor = argActorId != 0 ? RE::TESForm::LookupByID<RE::Actor>(argActorId) : (target ? target->As<RE::Actor>() : nullptr);
        const char* source = argActorId != 0 ? "menu" : "crosshair";
        if (!actor || actor->IsPlayerRef()) {
            const auto last = ConversationManners::lastListener();
            actor = last != 0 ? RE::TESForm::LookupByID<RE::Actor>(last) : nullptr;
            source = "last_listener";
        }
        if (!actor || actor->IsDeleted() || actor->IsPlayerRef()) {
            spdlog::info("npc_editor_key_ignored reason=no_npc");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: look at an NPC, or speak to one, to edit it.", nullptr, false);
            return;
        }
        // Only an NPC the server manages in this load has a record to edit; the record checks are those
        // of the Info HUD's profile read.
        const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(actor->GetFormID()));
        const bool isManaged = agent && agent->state == Agent::State::MANAGED && agent->sessionId == current->sessionId &&
            agent->characterId > 0 && agent->characterId <= MAX_RECORD_ID &&
            !(ReferenceResolver::isRuntimeForm(actor->GetFormID()) && agent->name != Text::from(actor->GetDisplayFullName()));
        if (!isManaged) {
            spdlog::info("npc_editor_key_ignored reason=not_registered actor={:08X} source={}", actor->GetFormID(), source);
            const auto notice = "CHIM: " + Text::from(actor->GetDisplayFullName()) + " is not registered with the CHIM server yet.";
            RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
            return;
        }
        const auto characterId = agent->characterId;
        spdlog::info("npc_editor_key_open actor={:08X} character={} source={}", actor->GetFormID(), characterId, source);
        // Preserve the selection at key-down without carrying an actor pointer across a page load.
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            [characterId, origin = *current, argTab]() {
                if (isOpen || !compatible || generation != latestGeneration.load() ||
                    !LoadEpoch::isReady(origin.localEpoch) || api(prisma)->HasAnyActiveFocus()) {
                    return;
                }
                startTab = argTab;
                openEditorReady(origin, characterId);
            });
    }

    void ConfigManagerView::openEditorReady(const LoadSession& argSession, std::int64_t characterId) {
        // Start the editor read only once the page can receive its state.
        session = argSession;
        OpenMic::get().requestDeviceList();
        ++opening;
        ++request;
        isOpen = true;
        // The page opens the editor itself when the first state of an opening is a read of one NPC.
        reading = "npc";
        readingId = characterId;
        loaded = {};
        admission.fetch_add(1);
        sendState("loading");
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("config_manager_open_failed reason=focus_refused");
            return;
        }
        readNpc(characterId);
    }

    void ConfigManagerView::onCommand(const std::string& argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Commands are data from the page. Close stays possible during a load; reading and saving
        // need the game the window was opened in and the window's own keyboard focus.
        const auto command = Json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            textOf(command, "opening") != std::to_string(opening)) {
            return;
        }
        const auto action = textOf(command, "action");
        if (action == "close") {
            close();
            return;
        }
        const bool current = argEpoch == session.localEpoch && LoadEpoch::matches(session) &&
            api(prisma)->HasFocus(view) && !ViewSupport::isGameMenuBlocking();
        if (action == "web" && current && !pendingWrite && !pendingProfileWrite) {
            // Accept only named destinations, never a URL supplied by the page.
            using Page = BrowserView::Page;
            static const std::map<std::string, Page> pages = {{"models", Page::MODELS}, {"profiles", Page::PROFILES},
                {"narrators", Page::NARRATORS}, {"prompts", Page::PROMPTS}, {"npcs", Page::NPCS}, {"settings", Page::SETTINGS}};
            const auto found = pages.find(textOf(command, "destination"));
            if (found != pages.end()) {
                const auto page = found->second;
                const bool selected = (page == Page::NPCS && loaded.owner.starts_with("npc:")) ||
                    (page == Page::PROFILES && loaded.owner.starts_with("profile:"));
                const auto record = selected ? loaded.id : 0;
                close();
                BrowserView::openAfterHandoff(page, record);
            }
            return;
        }
        if (action == "read") {
            // No read starts while a save of this opening is in flight: its answer belongs to the
            // record on screen, and the page keeps that record there until the answer came.
            const auto next = LoadEpoch::parseToken(textOf(command, "request"));
            if (pendingWrite != 0 && pendingOpening == opening) {
                spdlog::warn("config_manager_command_ignored reason=read_during_save");
            } else if (current && next > request) {
                read(command, next);
            }
        } else if (action == "save") {
            // Every save gets an answer, so the page never waits on one that was not sent.
            const auto next = LoadEpoch::parseToken(textOf(command, "write"));
            if (next <= write) {
                return;
            }
            write = next;
            if (!current) {
                sendSaveResult(next, "not_sent");
            } else {
                save(command);
            }
        } else if (action == "relation") {
            readRelation(command, current);
        } else if (action == "historyInject") {
            injectHistory(command, current);
        } else if (action == "profileAction") {
            profileAction(command, current);
        } else if (action == "npcMove") {
            moveNpc(command, current);
        } else if (action == "mcm") {
            mcmCommand(command, current);
        } else {
            spdlog::warn("config_manager_command_ignored reason=unknown_action");
        }
    }

    void ConfigManagerView::read(const nlohmann::json& argCommand, std::uint64_t argRequest) {
        // The page is told at once, so the values of the previous read leave the screen before the
        // new ones are asked for. A record is named by its ID only. From here on nothing of the
        // previous read may be saved, also when this read fails, and a save still waiting is withdrawn.
        request = argRequest;
        loaded = {};
        admission.fetch_add(1);
        reading = textOf(argCommand, "what");
        const auto id = recordId(member(argCommand, "id"));
        readingId = id.value_or(0);
        sendState("loading");
        if (reading == "globals") {
            readGlobals();
        } else if (reading == "profiles") {
            readProfiles();
        } else if (reading == "profile" && id) {
            readProfile(*id);
        } else if (reading == "npcs") {
            readNpcs(argCommand);
        } else if (reading == "npc" && id) {
            readNpc(*id);
        } else {
            sendState("error");
        }
    }

    void ConfigManagerView::fetch(const std::string& argPath, BodyHandler argOnBody, bool argOptional) {
        // The answer keeps the opening, read, page and game it was asked for. It is dropped when any
        // of them moved on, and nothing but a 200 JSON object is handed on. An optional read hands on
        // null instead of failing the whole read. No page call or engine read happens on the HTTP worker.
        const auto origin = session;
        const auto originOpening = opening;
        const auto originRequest = request;
        const auto originPage = generation;
        const bool queued = ApiClient::get().get(argPath,
            [origin, originOpening, originRequest, originPage, argOptional, onBody = std::move(argOnBody)](const ApiResponse& argResponse) {
                ViewSupport::onGameThread([response = argResponse, origin, originOpening, originRequest, originPage, argOptional, onBody]() {
                    if (!isOpen || opening != originOpening || request != originRequest || generation != originPage ||
                        latestGeneration.load() != originPage || !LoadEpoch::matches(origin)) {
                        return;
                    }
                    if (response.status != 200 || !response.body.is_object()) {
                        if (argOptional) {
                            onBody(Json());
                        } else {
                            sendState("error");
                        }
                        return;
                    }
                    onBody(response.body);
                });
            }, origin.localEpoch);
        if (!queued) {
            sendState("error");
        }
    }

    void ConfigManagerView::sendToPage(const char* argFunction, const char* argJson) {
        // Call synchronously while the sender still owns the serialized result.
        api(prisma)->InteropCall(view, argFunction, argJson);
    }

    std::string ConfigManagerView::readingOwner() {
        // List reads have no editable owner to check against the save fences.
        if (reading == "globals") {
            return "globals";
        }
        return (reading == "profile" || reading == "npc") && readingId > 0 ? reading + ":" + std::to_string(readingId) : std::string();
    }

    void ConfigManagerView::sendState(const char* argStatus, const nlohmann::json& argData) {
        // Receipts travel as text, because JavaScript numbers lose precision above 2^53.
        if (!prisma || !view || !compatible || generation != latestGeneration.load()) {
            return;
        }
        // The page only says the read failed, so the log names which one.
        if (std::string_view(argStatus) == "error") {
            spdlog::warn("config_read_failed what={} id={}", reading, readingId);
        }
        // "write" lets a reloaded page continue the save numbers. "fenced" is true while the record
        // this read is of has a save of unknown outcome that no later read has cleared.
        const auto owner = readingOwner();
        const auto state = Json{{"opening", std::to_string(opening)}, {"request", std::to_string(request)},
            {"write", std::to_string(write)}, {"status", argStatus},
            {"what", reading}, {"id", readingId}, {"tab", startTab}, {"canSave", WRITE_AVAILABLE},
            {"fenced", !owner.empty() && isFenced(owner)}, {"data", argData}}
                               .dump(-1, ' ', false, Json::error_handler_t::replace);
        sendToPage(SET_STATE_FUNCTION, state.c_str());
    }

    void ConfigManagerView::close() {
        // The page's receipts are retired before it is hidden, so a late answer cannot fill it again.
        // A save still waiting in the queue is withdrawn by the new admission number. One already
        // sent cannot be recalled: it stays the save in flight, and finishWrite() fences its record
        // unless the answer confirms or refuses it.
        if (pendingWrite != 0) {
            spdlog::warn("config_manager_closed_during_save");
        }
        sendState("closed");
        ++opening;
        ++request;
        admission.fetch_add(1);
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        isOpen = false;
        session = {};
        reading.clear();
        readingId = 0;
        loaded = {};
        // The next opening numbers its side reads from the start again.
        historyRequest = 0;
        schedulesRequest = 0;
        // The page counts history events and profile actions from 1 again after a close or reload.
        injectWrite = 0;
        profileWrite = 0;
        moveWrite = 0;
        mcmWrite = 0;
        presetRevisions.clear();
        copyProfile = 0;
        copyKey.clear();
        copyDigest.clear();
    }

    void ConfigManagerView::onGameEnding() {
        // Called through the existing save invalidation on the game thread.
        close();
    }
}
