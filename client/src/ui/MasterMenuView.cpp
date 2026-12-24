// CHIM menu. See MasterMenuView.h. Built like ChatView and UtilitiesView: the PrismaUI SDK header
// needs <Windows.h> with the Unicode API, so it is only included here.

#include "ui/MasterMenuView.h"
#include "features/npcs/CharacterCreator.h"
#include "features/npcs/CharacterAssets.h"
#include "features/npcs/CreatorPreviews.h"

#include "core/AgentRegistry.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "ui/ChatView.h"
#include "ui/DiariesView.h"
#include "ui/PluginsView.h"
#include "ui/InteractView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/BrowserView.h"
#include "ui/StatusHudView.h"
#include "ui/ConfirmationView.h"
#include "core/Config.h"
#include "ui/ConfigManagerView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"
#include "net/ServerSocket.h"
#include "features/bgl/BglRoster.h"
#include "net/ApiClient.h"
#include "features/connection/ConnectionNotice.h"
#include "features/connection/ServerHandshake.h"
#include "skyrim/Papyrus.h"
#include "core/Uuid.h"
#include "features/rpc/RpcDispatcher.h"
#include "features/narrator/NarratorObject.h"
#include "features/npcs/NpcRegistration.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/orders/CompanionOrders.h"
#include "features/vision/AutoPortraits.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/Crosshair.h"
#include "skyrim/PlayerFollowers.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <array>
#include <format>
#include <thread>
#include <optional>
#include <string_view>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        // Startup commands must not cross the transition into a save or cover another game dialog.
        bool atTitleScreen() {
            auto* ui = RE::UI::GetSingleton();
            return ui && ui->IsMenuOpen(RE::MainMenu::MENU_NAME) && !ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME) &&
                !ui->IsMenuOpen(RE::Console::MENU_NAME) && !ui->IsMenuOpen(RE::MessageBoxMenu::MENU_NAME);
        }

        // The SDK stays confined to this file; the header stores only its opaque pointer.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // The items Make this an NPC offers, in the page's list order: the one under the crosshair when the menu
        // opened first, then named items nearby, nearest first. The type belongs to the narrator feature, so it stays
        // out of the header. Game thread only.
        std::vector<NarratorObjectSelection> objectNpcChoices;
        // How far the list looks for items (about 15 m), and how many it offers.
        constexpr float       OBJECT_NPC_RADIUS = 1024.0f;
        constexpr std::size_t MAX_OBJECT_NPC_CHOICES = 24;
        // Skyrim units in one metre, for the distances the list shows.
        constexpr float UNITS_PER_METRE = 70.0f;
        // The item the chat handed over and when, for the opening that follows its title press.
        std::optional<NarratorObjectSelection> handedObject;
        std::chrono::steady_clock::time_point handedAt;
        constexpr auto HANDED_OBJECT_LIFETIME = std::chrono::seconds(3);
        // NPC editor tabs the wheel may open; anything else from the page is refused.
        constexpr std::array<std::string_view, 5> NPC_WHEEL_TABS = {"roleplay", "history", "schedules", "info", "actions"};
        // Game-thread only. Never send the one-use approval back to the HTML page.
        std::jthread packWorker;
        bool scanning = false;
        // One write can continue after the wheel closes.
        std::jthread diaryWorker;
        bool diaryRunning = false;
        bool profileRefreshPending = false;
        std::jthread draftWorker;
        bool draftRunning = false;
        std::string creatorTicket;
        std::string creatorOperation;
        std::chrono::steady_clock::time_point creatorDeadline;

        // The wheel selection requests one entry. Resolve the exact conversation and destination
        // on the worker, then let the server reject any change between preview and submit.
        std::string writeDiary(const LoadSession& argOrigin, std::int64_t argCharacter, const std::string& argName, std::stop_token argStop) {
            auto body = nlohmann::json{{"playthrough_id", argOrigin.playthroughId}, {"session_id", argOrigin.sessionId},
                {"character_id", argCharacter}};
            const auto preview = ApiClient::get().postDiary(false, body.dump(), argStop);
            const auto& data = preview.body;
            if (preview.status != 200 || !data.is_object() || data.value("type", "") != "diary.preview" ||
                data.value("playthrough_id", "") != argOrigin.playthroughId || data.value("session_id", "") != argOrigin.sessionId ||
                data.value("character_id", 0LL) != argCharacter || !data.contains("entry") || !data.contains("sources") ||
                !data["sources"].is_array() || data["sources"].size() > 64 || data.value("source_fingerprint", "").size() != 64) {
                spdlog::warn("diary_preview_failed status={}", preview.status);
                if (data.is_object() && (data.value("code", "") == "no_diary_connector" || data.value("code", "") == "connector_unusable")) {
                    return "Set up a diary model in CHIM Settings first.";
                }
                return "Could not load the conversation for this diary.";
            }
            if (data["sources"].empty()) {
                return "No recent dialogue. Have a conversation first.";
            }
            const auto alreadyWritten = argName + " already wrote about this conversation.";
            if (!data["entry"].is_null()) {
                return alreadyWritten;
            }
            if (!data.contains("connector_id") || !data["connector_id"].is_number_integer() || !data.contains("connector_host") ||
                !data["connector_host"].is_string() || data["connector_host"].get_ref<const std::string&>().empty()) {
                return "Set up a diary model in CHIM Settings first.";
            }
            if (argStop.stop_requested() || !LoadEpoch::matches(argOrigin)) {
                return {};
            }
            body["source_fingerprint"] = data["source_fingerprint"];
            body["operation_id"] = Uuid::random();
            body["consent"] = true;
            const auto result = ApiClient::get().postDiary(true, body.dump(), argStop);
            if (result.status == 200 && result.body.is_object() && result.body.value("type", "") == "diary.entry" &&
                result.body.contains("created") && result.body["created"].is_boolean()) {
                return result.body["created"].get<bool>() ? argName + " has written a diary entry." : alreadyWritten;
            }
            spdlog::warn("diary_request_failed status={}", result.status);
            const auto code = result.body.is_object() ? result.body.value("code", "") : std::string();
            if (code == "busy") {
                return "Another diary entry is being written.";
            }
            if (code == "stale_source" || code == "stale_load" || code == "no_sources") {
                return "The conversation or game changed. Select Write Diary again.";
            }
            if (code == "no_diary_connector" || code == "connector_unusable") {
                return "Set up a diary model in CHIM Settings first.";
            }
            return code == "provider_failed" ? "The diary model could not write an entry." : "Could not confirm the diary entry. Check Diaries.";
        }
    }

    bool MasterMenuView::consumeCreatorRequest(const std::string& requestId, const std::string& operation) {
        if (!isOpen || !prisma || domGeneration != latestDomGeneration.load() || LoadEpoch::current() != openEpoch ||
            requestId.empty() || requestId != creatorTicket || operation != creatorOperation ||
            std::chrono::steady_clock::now() >= creatorDeadline || !api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking()) {
            return false;
        }
        creatorTicket.clear();
        return true;
    }

    void MasterMenuView::init() {
        // The key is listened to even without PrismaUI, so pressing it can say why nothing opens, and even
        // without a key, since the MCM can bind [Menu] ToggleKey while the game runs.
        ViewSupport::listenForKeyEdges([](std::uint32_t argKey, bool argDown, bool argUp, float argHeldSeconds) {
            // On 1.6.1170 the input sink can run off the game thread, where the Make this an NPC item capture
            // refuses to read anything, so the key is handled as a game task, as the Interact key is.
            if (const auto toggleKey = Config::key(Hotkey::MenuToggle); toggleKey != 0 && argKey == toggleKey) {
                ViewSupport::onGameThread([argDown, argUp, argHeldSeconds]() { onMenuKey(argDown, argUp, argHeldSeconds); });
            }
        });
        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("master_menu_disabled reason=prisma_missing");
            return;
        }
        view = api(prisma)->CreateView(VIEW_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            // Counted here, not on the game thread, so the old page is refused from this moment on.
            const auto generation = latestDomGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([generation]() { onDomReady(generation); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            spdlog::error("master_menu_disabled reason=view_create_failed path={}", VIEW_PATH);
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        startupAvailable = UiHost::enableMainMenu(view);
        UiHost::registerLauncher(view, &MasterMenuView::openAfterHandoff, &MasterMenuView::toggleFromKey);
        UiHost::onFocusLost(view, []() { close(); });
        // Check a pending profile write against the game that actually opened the creator.
        RpcDispatcher::get().add("character.menu", RpcDispatcher::Thread::BoundTask, [](const nlohmann::json& params) {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto operation = params.value("operation", "");
            const auto ticket = params.value("request_id", "");
            if (!session || params.value("session_id", "") != session->sessionId ||
                params.value("playthrough_id", "") != session->playthroughId ||
                (operation != "create" && operation != "save" && operation != "generate") || !consumeCreatorRequest(ticket, operation)) {
                return RpcOutcome::failure("menu_closed", "Open Create Character in CHIM.");
            }
            return RpcOutcome::success({{"playthrough_id", session->playthroughId}, {"session_id", session->sessionId},
                {"request_id", ticket}, {"operation", operation}});
        });
        api(prisma)->RegisterJSListener(view, COMMAND_FUNCTION, [](const char* argJson) {
            // The game being played and the page load are noted now, so a click that waits across a
            // game load or a page load is refused. The text is copied: the page's string is not ours.
            const auto originEpoch = LoadEpoch::current();
            const auto generation = latestDomGeneration.load();
            auto json = Text::from(argJson);
            if (json.size() > MAX_COMMAND_LENGTH) {
                spdlog::warn("master_menu_command_ignored reason=too_long");
                return;
            }
            UiHost::postFromPageCallback([json = std::move(json), originEpoch, generation]() { onCommand(json, originEpoch, generation); });
        });
        spdlog::info("master_menu_view_created path={}", VIEW_PATH);
    }

    void MasterMenuView::onDomReady(std::uint64_t argGeneration) {
        creatorTicket.clear();
        // Only the newest reported load is taken in. A menu left open over a reloaded page is closed to
        // give the keyboard back, and the new opening number retires every click of the previous page.
        if (argGeneration <= domGeneration || argGeneration != latestDomGeneration.load()) {
            return;
        }
        pageCompatible = false;
        pageChecked = false;
        domGeneration = argGeneration;
        if (isOpen) {
            close();
        } else {
            ++openingSequence;
        }
        // As for the chat, a page from another CHIM version is never focused: it could not be closed.
        // PrismaUI's callback cannot carry data, so the script echoes this load's generation ("1/3").
        const auto script = std::string(PAGE_CHECK_SCRIPT) + " + '/" + std::to_string(domGeneration) + "'";
        api(prisma)->Invoke(view, script.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                // The result may come back as plain text or as a JSON string.
                std::string_view answer = result;
                if (answer.size() >= 2 && answer.front() == '"' && answer.back() == '"') {
                    answer = answer.substr(1, answer.size() - 2);
                }
                const auto expected = "/" + std::to_string(domGeneration);
                if (!answer.ends_with(expected) || domGeneration != latestDomGeneration.load()) {
                    return;
                }
                pageCompatible = answer.substr(0, answer.size() - expected.size()) == PAGE_VERSION;
                pageChecked = true;
                if (!pageCompatible) {
                    spdlog::error("master_menu_disabled reason=page_version_mismatch expected={} found={}", PAGE_VERSION, result);
                }
            });
        });
    }

    void MasterMenuView::toggleFromKey() {
        // An open menu owns the keyboard, so the key closes it. Otherwise it opens only while the player
        // is playing: the checks in openFromWindow() refuse a game menu, a pause or another focused view.
        if (isOpen) {
            close();
            return;
        }
        openFromWindow();
    }

    void MasterMenuView::onMenuKey(bool argDown, bool argUp, float argHeldSeconds) {
        // The NPC is noted at the press: once a view has focus the crosshair pick is gone. VR sends no
        // release, so it always toggles the full menu.
        if (argDown) {
            tapNpcId = 0;
            if (!isOpen && !Config::get().vr) {
                if (const auto aimed = Crosshair::target(RE::CrosshairPickData::GetSingleton())) {
                    if (const auto* actor = aimed->As<RE::Actor>(); actor && !actor->IsPlayerRef() && !actor->IsDeleted()) {
                        tapNpcId = actor->GetFormID();
                    }
                }
            }
            const auto ticket = ++tapTicket;
            if (tapNpcId == 0) {
                toggleFromKey();
                return;
            }
            spdlog::info("menu_key_pressed npc={:08X}", tapNpcId);
            // Without a release or a long hold the press still ends as a tap; the timer only asks the game thread.
            try {
                std::thread([ticket]() {
                    std::this_thread::sleep_for(NPC_TAP_FALLBACK);
                    ViewSupport::onGameThread([ticket]() {
                        if (ticket == tapTicket && tapNpcId != 0) {
                            spdlog::info("menu_key_tap npc={:08X} by=timer", tapNpcId);
                            openForNpc(std::exchange(tapNpcId, 0));
                        }
                    });
                }).detach();
            } catch (const std::system_error&) {
                spdlog::warn("menu_key_tap_timer_failed");
            }
            return;
        }
        // Still a tap: wait for the release, or for the hold to pass the threshold.
        if (tapNpcId == 0 || (!argUp && argHeldSeconds < NPC_TAP_SECONDS)) {
            return;
        }
        const auto actorId = std::exchange(tapNpcId, 0);
        if (argUp && argHeldSeconds < NPC_TAP_SECONDS) {
            spdlog::info("menu_key_tap npc={:08X} by=release", actorId);
            openForNpc(actorId);
        } else {
            spdlog::info("menu_key_hold npc={:08X}", actorId);
            openFromWindow();
        }
    }

    void MasterMenuView::openForNpc(RE::FormID argActorId) {
        // The page opens on the wheel for this opening only; close() forgets the NPC again.
        if (isOpen) {
            return;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        if (!actor || actor->IsDeleted()) {
            return;
        }
        wheelActor = actor->GetHandle();
        npcWheelId = argActorId;
        openFromWindow();
        if (!isOpen) {
            npcWheelId = 0;
            wheelActor.reset();
        }
    }

    void MasterMenuView::openFromWindow() {
        // From a title, the caller gave up its own focus a moment ago, so the keyboard is free; from the
        // key, nothing had it. The game pauses while the menu is open, as with the chat. Any early return
        // leaves the game running.
        if (isOpen) {
            return;
        }
        if (!prisma || !view) {
            RE::SendHUDMessage::ShowHUDMessage("The CHIM menu needs Magelight UI or PrismaUI.", nullptr, false);
            return;
        }
        if (!pageChecked || domGeneration != latestDomGeneration.load()) {
            RE::SendHUDMessage::ShowHUDMessage("The CHIM menu is still loading.", nullptr, false);
            return;
        }
        if (!pageCompatible) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM menu files are outdated: reinstall PrismaUI/views/CHIM from this CHIM version.", nullptr, false);
            return;
        }
        if (startupAvailable && atTitleScreen()) {
            if (api(prisma)->HasAnyActiveFocus()) {
                return;
            }
            ++openingSequence;
            openEpoch = LoadEpoch::current();
            startup = true;
            isOpen = true;
            api(prisma)->Show(view);
            if (!api(prisma)->Focus(view, false, false)) {
                close();
                return;
            }
            checkConnection();
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if (ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            return;
        }
        // A handoff still waiting from an earlier opening must not open a window over this one.
        handoffTicket.fetch_add(1);
        ++openingSequence;
        openEpoch = LoadEpoch::current();
        // The item under the crosshair now is the one Make this an NPC offers first, named as the game shows it.
        objectNpcChoices.clear();
        objectNpcItems.clear();
        objectNpcReason.clear();
        NarratorObjectSelection selection;
        bool found = !NarratorObject::capture(objectNpcReason, &selection, true).is_null();
        // Nothing under the crosshair now: the item the chat noted, while it is fresh and still in the world.
        if (!found && handedObject && std::chrono::steady_clock::now() - handedAt < HANDED_OBJECT_LIFETIME) {
            const auto* handed = RE::TESForm::LookupByID<RE::TESObjectREFR>(handedObject->reference);
            if (handed && !handed->IsDeleted() && handed->Is3DLoaded()) {
                selection = *handedObject;
                found = true;
            }
        }
        handedObject.reset();
        if (found) {
            auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(selection.reference);
            auto name = reference ? Text::limit(Text::from(reference->GetDisplayFullName()), 100) : std::string();
            objectNpcItems.push_back((name.empty() ? std::string("This item") : name) + " (aimed at)");
            objectNpcChoices.push_back(std::move(selection));
        }
        // Then the named items around, so an item the crosshair will not pick can still be chosen. One already an
        // object NPC is left out.
        const auto* player = RE::PlayerCharacter::GetSingleton();
        for (auto& nearby : NarratorObject::nearby(OBJECT_NPC_RADIUS, MAX_OBJECT_NPC_CHOICES)) {
            if (objectNpcChoices.size() >= MAX_OBJECT_NPC_CHOICES) {
                break;
            }
            const bool listed = std::ranges::any_of(objectNpcChoices, [&nearby](const NarratorObjectSelection& argChoice) {
                return argChoice.reference == nearby.reference;
            });
            auto* reference = RE::TESForm::LookupByID<RE::TESObjectREFR>(nearby.reference);
            if (listed || !reference || !player || ObjectNpcs::isBound(nearby.binding)) {
                continue;
            }
            const auto metres = std::max(1L, std::lround(player->GetPosition().GetDistance(reference->GetPosition()) / UNITS_PER_METRE));
            objectNpcItems.push_back(Text::limit(Text::from(reference->GetDisplayFullName()), 100) + ", " + std::to_string(metres) + " m away");
            objectNpcChoices.push_back(std::move(nearby));
        }
        if (!objectNpcChoices.empty()) {
            objectNpcReason.clear();
        } else if (objectNpcReason.empty()) {
            objectNpcReason = "No item here can become an NPC. Aim at one item, then open the CHIM menu.";
        }
        if (!found) {
            const auto aimed = Crosshair::target(RE::CrosshairPickData::GetSingleton());
            const auto* aimedBase = aimed ? aimed->GetBaseObject() : nullptr;
            spdlog::info("object_npc_no_item reason=\"{}\" power={} crosshair={:08X} base_type={} nearby={}", objectNpcReason, objectNpcOpen,
                aimed ? aimed->GetFormID() : 0, aimedBase ? static_cast<int>(aimedBase->GetFormType()) : -1, objectNpcChoices.size());
        } else {
            spdlog::info("object_npc_item_found reference={:08X} power={} nearby={}", objectNpcChoices.front().reference, objectNpcOpen,
                objectNpcChoices.size() - 1);
        }
        sendState();
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            spdlog::warn("master_menu_open_failed reason=focus_refused");
            return;
        }
        isOpen = true;
    }

    void MasterMenuView::openAfterHandoff() {
        // The window that asked has closed and given up the keyboard; its pause lifts a little later.
        if (startupAvailable && atTitleScreen()) {
            openFromWindow();
            return;
        }
        afterPauseLifts("menu", []() { openFromWindow(); });
    }

    void MasterMenuView::handObject(const NarratorObjectSelection* argSelection) {
        handedObject.reset();
        if (argSelection) {
            handedObject = *argSelection;
            handedAt = std::chrono::steady_clock::now();
        }
    }

    void MasterMenuView::openForObjectNpc() {
        // The page opens on the section for this opening only; close() clears the flag again.
        if (isOpen) {
            return;
        }
        objectNpcOpen = true;
        openFromWindow();
        if (!isOpen) {
            objectNpcOpen = false;
        }
    }

    bool MasterMenuView::releaseFocus() {
        // The window that takes over focuses itself right after; if it cannot, the game simply goes on.
        if (handingOver) {
            // The menu checked its focus when the button was pressed and has closed since.
            handingOver = false;
            return true;
        }
        if (!isOpen) {
            return false;
        }
        const bool owned = prisma && view && api(prisma)->HasFocus(view) &&
            openEpoch == LoadEpoch::current() && !ViewSupport::isGameMenuBlocking();
        close();
        return owned;
    }

    void MasterMenuView::onTitleClosed() {
        // A late menu event must not dismiss a game window that opened since.
        if (startup && !atTitleScreen()) {
            close();
        }
    }

    void MasterMenuView::onGameEnding() {
        diaryWorker.request_stop();
        // No child is opened when its game ends; closing also retires the opening receipt.
        handoffTicket.fetch_add(1);
        tapNpcId = 0;
        if (isOpen) {
            close();
        }
    }

    void MasterMenuView::close() {
        draftWorker.request_stop();
        creatorTicket.clear();
        // Creator pictures still being drawn are dropped with the page.
        CreatorPreviews::get().reset();
        // Also used when focus was refused or the page reloaded, so it never assumes the menu is open.
        // The new opening number makes every click still on its way from the closed menu a stale one.
        if (prisma && view) {
            api(prisma)->Unfocus(view);
            api(prisma)->Hide(view);
        }
        isOpen = false;
        startup = false;
        checking = false;
        ++openingSequence;
        objectNpcOpen = false;
        objectNpcChoices.clear();
        npcWheelId = 0;
        wheelActor.reset();
    }

    // Send active diagnostics separately from the addresses saved for the next start.
    void MasterMenuView::sendConnection(std::string_view argNotice) {
        // The header shows the mod version as plain "4.0.0", so send it without the commit.
        const auto* plugin = SKSE::PluginDeclaration::GetSingleton();
        const auto json = nlohmann::json{{"opening", std::to_string(openingSequence)}, {"startup", true},
            {"build", plugin ? std::format("{}.{}.{}", plugin->GetVersion().major(), plugin->GetVersion().minor(), plugin->GetVersion().patch()) : std::string()}, {"socket", !ServerSocket::get().clientId().empty()},
            {"health", health}, {"version", serverBuild}, {"notice", argNotice},
            {"apiUrl", Papyrus::getConfigText(nullptr, "Connection.ApiUrl")},
            {"socketUrl", Papyrus::getConfigText(nullptr, "Connection.SocketUrl")}}
            .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_STATE_FUNCTION, json.c_str());
    }

    // The ordinary health endpoint needs no player or save. Never adopt this probe as a socket handshake.
    void MasterMenuView::checkConnection() {
        if (checking) {
            return;
        }
        checking = true;
        health = "checking";
        serverBuild.clear();
        sendConnection();
        const auto ticket = openingSequence;
        if (!ApiClient::get().get(ConnectionNotice::HEALTH_PATH, [ticket](const ApiResponse& argResponse) {
            const auto result = ServerHandshake::classify(argResponse);
            ViewSupport::onGameThread([ticket, state = result.state, version = result.version]() {
                if (!startup || openingSequence != ticket || domGeneration != latestDomGeneration.load() ||
                    openEpoch != LoadEpoch::current()) {
                    return;
                }
                if (!atTitleScreen()) {
                    close();
                    return;
                }
                checking = false;
                health = ServerHandshake::stateName(state);
                serverBuild = version;
                sendConnection();
            });
        })) {
            checking = false;
            health = "offline";
            sendConnection("Could not queue a connection check.");
        }
    }

    void MasterMenuView::sendState(bool argCornerSaveFailed) {
        // Plain values only; the page shows them as text and attributes, never as markup. The version is
        // the one the CHIM MCM shows: the plugin version as plain "4.0.0". The startup log keeps the commit.
        const auto version = Papyrus::getChimVersion(nullptr);
        // The NPC wheel's card: what the game shows of the NPC, and whether the server manages it in this
        // load (only then does it have a record to edit). null opens the full menu.
        nlohmann::json npc = nullptr;
        if (auto* actor = npcWheelId != 0 ? RE::TESForm::LookupByID<RE::Actor>(npcWheelId) : nullptr; actor && !actor->IsDeleted()) {
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(actor->GetFormID()));
            const bool managed = session && agent && agent->state == Agent::State::MANAGED && agent->sessionId == session->sessionId;
            const auto* race = actor->GetRace();
            const auto* location = actor->GetCurrentLocation();
            // The live picture of this session when there is one, else the stored portrait (or the race art) from the server.
            const auto image = AutoPortraits::get().imageFor(ReferenceResolver::toRid(actor->GetFormID()));
            const auto raceName = race ? Text::from(race->GetFormEditorID()) : std::string();
            npc = {{"name", Text::limit(Text::from(actor->GetDisplayFullName()), 128)},
                {"race", race ? Text::limit(Text::from(race->GetFullName()), 64) : std::string()},
                {"location", location ? Text::limit(Text::from(location->GetFullName()), 96) : std::string()},
                {"settingsId", managed && agent->characterId > 0 && actor->HasKeywordString("ActorTypeNPC") &&
                    !actor->IsDead() ? std::to_string(agent->characterId) : ""},
                {"managed", managed}, {"active", managed && agent->active}, {"follower", PlayerFollowers::isFollower(*actor)},
                {"dead", actor->IsDead()}, {"portrait", UiHost::portraitFor(image, actor->GetHandle().native_handle())},
                {"portraitUrl", BrowserView::portraitUrl({{"portrait_image_id", image}}, raceName)},
                {"canRefresh", managed && AutoPortraits::available()}};
        }
        const auto json = nlohmann::json{{"opening", std::to_string(openingSequence)},
            {"contextVisible", ChatView::isContextVisible()},
            {"infoHudVisible", StatusHudView::isEnabled()},
            {"contextCorner", Papyrus::contextCorner()}, {"infoHudCorner", Papyrus::infoHudCorner()},
            {"cornerSaveFailed", argCornerSaveFailed},
            // A socket client id means the plugin is connected to the CHIM server now.
            {"server", !ServerSocket::get().clientId().empty()},
            // Make this an NPC: the items it offers, or why there is none, and whether the page opens on that section.
            {"objectNpc", {{"items", objectNpcItems}, {"reason", objectNpcReason}, {"open", objectNpcOpen}}},
            {"npc", npc}, {"version", version},
            // What Create Character may ask Phantasm for: worn outfit stills and a full-body picture of a placed character.
            {"phantasm", {{"stills", CreatorPreviews::stillsAvailable()}, {"figures", CreatorPreviews::figuresAvailable()}}}}
                              .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
        api(prisma)->InteropCall(view, SET_STATE_FUNCTION, json.c_str());
    }

    void MasterMenuView::onCommand(const std::string& argJson, std::uint64_t argOriginEpoch, std::uint64_t argGeneration) {
        // Commands are data from the page: malformed ones, and those of an earlier opening or page, are
        // logged and ignored without any effect. Only an open menu acts, so a late second click can
        // never reopen a window after the first one already handed the keyboard over.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!command.is_object()) {
            spdlog::warn("master_menu_command_ignored reason=not_json");
            return;
        }
        // Treat missing or non-string fields as malformed, without JSON conversion exceptions.
        const auto readText = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        const auto action = readText("action");
        if (action != "creator" && argJson.size() > 8192) {
            return;
        }
        // A window button closes the menu now, while it still owns the keyboard, and opens its window
        // once the menu's pause has lifted. The window's own openFromMenu() runs then, as before.
        const auto handOff = [](const char* argTo, std::function<void()> argOpen) {
            close();
            afterPauseLifts(argTo, [argOpen = std::move(argOpen)]() {
                handingOver = true;
                argOpen();
                handingOver = false;
            });
        };
        if (argGeneration != domGeneration || argGeneration != latestDomGeneration.load()) {
            spdlog::info("master_menu_command_ignored reason=other_page");
            return;
        }
        if (!isOpen || readText("opening") != std::to_string(openingSequence)) {
            spdlog::info("master_menu_command_ignored reason=earlier_opening");
            return;
        }
        if (action == "close") {
            close();
        } else if (startup) {
            // No game actions, arbitrary setting names or save-scoped requests are accepted here.
            if (!atTitleScreen() || !api(prisma)->HasFocus(view) || argOriginEpoch != openEpoch || LoadEpoch::current() != openEpoch) {
                close();
                return;
            }
            if (action == "check") {
                checkConnection();
            } else if (action == "saveApi" || action == "saveSocket") {
                const auto value = command.find("value");
                if (value == command.end() || !value->is_string() || value->get_ref<const std::string&>().size() > 512) {
                    return;
                }
                const auto code = Papyrus::setConfigText(nullptr, action == "saveApi" ? "Connection.ApiUrl" : "Connection.SocketUrl",
                    value->get<std::string>());
                sendConnection(code == 1 ? "Saved. Restart the game to use this address." :
                    code == 0 ? "Could not write chim.ini." : "Invalid address. Use http for the API and ws or http for the socket.");
            }
        } else if (!(action == "wheelSettings" && readText("key").empty()) &&
            (!api(prisma)->HasFocus(view) || ViewSupport::isGameMenuBlocking())) {
            // A visible flag is not proof that this menu still owns input. The NPC wheel reads its settings the
            // moment it shows, before the UI host may report the focus it was just given; closing then made a tap
            // on an NPC flash the wheel shut. That read changes nothing in the game, so it skips this check.
            spdlog::info("master_menu_command_refused reason=no_focus action={}", action);
            close();
        } else if (argOriginEpoch != openEpoch || LoadEpoch::current() != openEpoch) {
            // A menu opened in another game only closes: its buttons never act on the new one.
            spdlog::info("master_menu_command_refused reason=other_game");
            close();
        } else if (npcWheelId != 0 && (action == "wheelSettings" || action == "diaryWrite" || action == "npcUpdate" ||
            action == "npcWait" || action == "npcFollow")) {
            // Bind every request to the actor shown at opening, even if a runtime form was reused.
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(npcWheelId));
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(npcWheelId);
            const auto key = readText("key");
            const auto reply = [argGeneration, opening = openingSequence, key](const nlohmann::json& argData) {
                // A late reply cannot change another opening or a reloaded page.
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() ||
                    argGeneration != domGeneration || openEpoch != LoadEpoch::current()) {
                    return;
                }
                const auto result = nlohmann::json{{"opening", std::to_string(opening)}, {"key", key}, {"settings", argData}}
                    .dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, "chimWheelSettings", result.c_str());
            };
            if (!session || !agent || agent->state != Agent::State::MANAGED || agent->sessionId != session->sessionId ||
                agent->characterId <= 0 || readText("id") != std::to_string(agent->characterId) || !actor || actor->IsDeleted() ||
                actor->IsDead() || !actor->HasKeywordString("ActorTypeNPC") ||
                (agent->actorHandle != 0 && agent->actorHandle != actor->GetHandle().native_handle()) ||
                (ReferenceResolver::isRuntimeForm(npcWheelId) && agent->name != Text::from(actor->GetDisplayFullName()))) {
                if (action != "wheelSettings") {
                    close();
                    RE::SendHUDMessage::ShowHUDMessage("That character is no longer available.", nullptr, false);
                } else {
                    reply(nullptr);
                }
                return;
            }
            if (action == "npcWait" || action == "npcFollow") {
                const bool wait = action == "npcWait";
                const auto verb = wait ? CompanionOrderCommand::Verb::WAIT : CompanionOrderCommand::Verb::FOLLOW;
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const bool queued = CompanionOrders::get().queuePlayerOrder(*actor, verb, *session);
                close();
                const auto notice = name + (queued ? (wait ? " will wait here." : " will follow you.") : " can't take that order right now.");
                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                return;
            }
            if (action == "npcUpdate") {
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const auto character = agent->characterId;
                close();
                if (profileRefreshPending) {
                    RE::SendHUDMessage::ShowHUDMessage("A profile request is already pending.", nullptr, false);
                    return;
                }
                // The server queues the biography worker. Acceptance does not mean the profile has changed.
                profileRefreshPending = ApiClient::get().refreshNpcProfile(character, session->playthroughId, session->sessionId,
                    session->localEpoch, [origin = *session, character, name](const ApiResponse& argResponse) {
                        const auto& data = argResponse.body;
                        const bool accepted = argResponse.status == 202 && data.contains("item") && data["item"].contains("character_id") &&
                            data["item"]["character_id"] == character;
                        std::string notice = "Could not queue the profile update.";
                        if (accepted) {
                            notice = "Profile update queued for " + name + ".";
                        } else if (!argResponse.withdrawn) {
                            spdlog::warn("wheel_profile_refresh_failed status={}", argResponse.status);
                            const auto reason = data.contains("reason") && data["reason"].is_string() ? data["reason"].get<std::string>() : std::string();
                            if (reason == "disabled" || reason == "not_dynamic") {
                                notice = "Dynamic profiles are off for " + name + ".";
                            } else if (reason == "profile_locked") {
                                notice = name + "'s profile is locked.";
                            } else if (reason == "no_connector" || reason == "no_fields") {
                                notice = "Check the dynamic profile model and fields in CHIM Settings.";
                            }
                        }
                        ViewSupport::onGameThread([origin, notice = std::move(notice)]() {
                            profileRefreshPending = false;
                            if (LoadEpoch::matches(origin)) {
                                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                            }
                        });
                    });
                if (!profileRefreshPending) {
                    RE::SendHUDMessage::ShowHUDMessage("Could not send the profile request.", nullptr, false);
                }
                return;
            }
            if (action == "diaryWrite") {
                const auto name = Text::limit(Text::from(actor->GetDisplayFullName()), 128);
                const auto character = agent->characterId;
                close();
                if (diaryRunning) {
                    RE::SendHUDMessage::ShowHUDMessage("Another diary entry is being written.", nullptr, false);
                    return;
                }
                try {
                    diaryRunning = true;
                    diaryWorker = std::jthread([origin = *session, character, name](std::stop_token stop) {
                        std::string notice;
                        try {
                            notice = writeDiary(origin, character, name, stop);
                        } catch (const std::exception&) {
                            notice = "Could not confirm the diary entry. Check Diaries.";
                        }
                        ViewSupport::onGameThread([origin, stop, notice = std::move(notice)]() {
                            diaryRunning = false;
                            if (!stop.stop_requested() && LoadEpoch::matches(origin)) {
                                RE::SendHUDMessage::ShowHUDMessage(notice.c_str(), nullptr, false);
                            }
                        });
                    });
                    RE::SendHUDMessage::ShowHUDMessage("Writing diary entry...", nullptr, false);
                } catch (const std::exception&) {
                    diaryRunning = false;
                    RE::SendHUDMessage::ShowHUDMessage("Could not start the diary request.", nullptr, false);
                }
                return;
            }
            const auto path = "/api/v1/edit/npc/" + std::to_string(agent->characterId);
            const auto receive = [reply, key, origin = *session](const ApiResponse& argResponse) {
                // Older servers may return the whole catalog. Never forward that to the wheel.
                const auto& body = argResponse.body;
                const bool valid = argResponse.status == 200 && body.contains("wheel") &&
                    (body["wheel"].is_null() || (body["wheel"].is_object() && body["wheel"].size() == 8 && body["wheel"].dump().size() <= 2048));
                if (!valid) {
                    spdlog::warn("npc_wheel_settings_failed status={}", argResponse.status);
                }
                ViewSupport::onGameThread([reply, origin, key, data = valid ? nlohmann::json{{"wheel", body["wheel"]}} : nlohmann::json(nullptr)]() {
                    if (LoadEpoch::matches(origin)) {
                        if (key == "bgl.enabled" && !data.is_null()) {
                            BglRoster::synchronize();
                        }
                        reply(data);
                    }
                });
            };
            if (key.empty()) {
                if (!ApiClient::get().get(path + "/settings?wheel=1", receive, session->localEpoch)) {
                    reply(nullptr);
                }
                return;
            }
            // Only these eight fields can be written. Never accept a path or arbitrary record from the page.
            if (!command.contains("on") || !command.contains("expected")) {
                reply(nullptr);
                return;
            }
            const auto& value = command["on"];
            const auto& expected = command["expected"];
            if (!value.is_boolean()) {
                reply(nullptr);
                return;
            }
            auto target = path;
            nlohmann::json body;
            if (key == "dynamic_profile" && (expected.is_null() || expected == 0 || expected == 1)) {
                body = {{"dynamic_profile", value.get<bool>() ? 1 : 0}, {"expected_dynamic_profile", expected}};
            } else if (key == "individual_memory_enabled" && expected.is_boolean()) {
                body = {{"individual_memory_enabled", value}, {"expected_individual_memory_enabled", expected}};
            } else if ((key == "bgl.enabled" || key == "diary.auto.enabled" || key == "dialogue.private_thoughts.enabled" ||
                key == "memory.middle_term.enabled" || key == "memory.compact_scene_history" || key == "dialogue.auto_greeting.enabled") &&
                expected.is_string() && expected.get_ref<const std::string&>().size() == 64) {
                target += "/settings/" + key;
                body = {{"present", true}, {"value", value}, {"expected", expected}};
            } else {
                reply(nullptr);
                return;
            }
            if (!ApiClient::get().patch(target + "?wheel=1", std::move(body), receive, session->localEpoch,
                    [origin = *session]() { return LoadEpoch::matches(origin); })) {
                reply(nullptr);
            }
        } else if (action == "creatorBack") {
            draftWorker.request_stop();
            creatorTicket.clear();
            CreatorPreviews::get().reset();
        } else if (action == "creatorPreview") {
            // Phantasm pictures for the creator; only answers for this opening and page reach the view.
            CreatorPreviews::get().handle(command, [argGeneration, opening = openingSequence](const char* argFunction, const nlohmann::json& argData) {
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() || argGeneration != domGeneration) {
                    return;
                }
                const auto json = argData.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, argFunction, json.c_str());
            });
        } else if (action == "creator") {
            // One fixed API destination. Only an answer for this opening and load reaches the view.
            const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
            const auto operation = readText("operation");
            const auto sequence = readText("sequence");
            if (sequence.empty() || sequence.size() > 20 || !command.contains("payload") || !command["payload"].is_object()) {
                return;
            }
            const auto ticket = Uuid::random();
            const auto reply = [sequence, argGeneration, opening = openingSequence, ticket](int status, const nlohmann::json& body) {
                if (creatorTicket == ticket) {
                    creatorTicket.clear();
                }
                if (!isOpen || opening != openingSequence || argGeneration != latestDomGeneration.load() ||
                    argGeneration != domGeneration || openEpoch != LoadEpoch::current()) {
                    return;
                }
                const auto result = nlohmann::json{{"opening", std::to_string(opening)}, {"sequence", sequence},
                    {"status", status}, {"body", body}}.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                api(prisma)->InteropCall(view, "chimCreatorReply", result.c_str());
            };
            if (!session) {
                reply(409, {{"error", "Load a game and connect to CHIM first."}});
                return;
            }
            if (operation == "create" || operation == "save" || operation == "spawn" || operation == "generate") {
                if (!creatorTicket.empty() && creatorDeadline > std::chrono::steady_clock::now()) {
                    reply(409, {{"error", "Wait for the previous character request."}});
                    return;
                }
                creatorTicket = ticket;
                creatorOperation = operation;
                creatorDeadline = std::chrono::steady_clock::now() + std::chrono::seconds(15);
            }
            nlohmann::json body{{"operation", operation}, {"payload", command["payload"]}, {"request_id", ticket},
                {"playthrough_id", session->playthroughId}, {"session_id", session->sessionId}};
            const bool scan = operation == "catalog" && command["payload"].empty();
            if (!scan && operation != "list" && operation != "state" && !CharacterCreator::assets().empty()) {
                body["assets"] = CharacterCreator::assets();
            }
            if (operation == "generate") {
                // Keep the ordinary request queue free while the model drafts the profile.
                if (draftRunning) {
                    reply(409, {{"error", "Wait for the previous generation to finish."}});
                    return;
                }
                auto* player = RE::PlayerCharacter::GetSingleton();
                auto* location = player ? player->GetCurrentLocation() : nullptr;
                if (location && location->GetName()) {
                    body["location"] = location->GetName();
                }
                try {
                    draftRunning = true;
                    draftWorker = std::jthread([reply, origin = *session, data = body.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace)](std::stop_token stop) {
                        ApiResponse response;
                        try {
                            response = ApiClient::get().postCharacterDraft(data, stop);
                        } catch (const std::exception&) {
                            response.status = 0;
                        }
                        ViewSupport::onGameThread([reply, origin, stop, response = std::move(response)]() {
                            draftRunning = false;
                            if (!stop.stop_requested() && LoadEpoch::matches(origin)) {
                                reply(response.status, response.body);
                            }
                        });
                    });
                } catch (const std::exception&) {
                    draftRunning = false;
                    reply(503, {{"error", "Could not start character generation."}});
                }
                return;
            }
            const auto send = [origin = *session, reply](const nlohmann::json& body) {
                const bool queued = ApiClient::get().post("/api/v1/edit/npc/creator", body,
                    [reply, origin](const ApiResponse& response) {
                        ViewSupport::onGameThread([reply, origin, status = response.status, data = response.body]() {
                            if (LoadEpoch::matches(origin)) {
                                reply(status, data);
                            }
                        });
                    }, origin.localEpoch);
                if (!queued) {
                    reply(503, {{"error", "CHIM is busy. Try again."}});
                }
            };
            // Scan only when the editor asks for the full catalog, never on each search keystroke.
            if (!scan) {
                send(body);
                return;
            }
            if (scanning) {
                reply(409, {{"error", "Asset scan in progress. Reopen the creator shortly."}});
                return;
            }
            try {
                scanning = true;
                packWorker = std::jthread([send, body, origin = *session, opening = openingSequence, argGeneration]() {
                    unsigned skipped = 0;
                    std::vector<CharacterAssets::Pack> packs;
                    try {
                        packs = CharacterAssets::scan("Data/CHIM/CharacterAssets", skipped);
                    } catch (const std::exception&) {
                        packs.push_back({"CharacterAssets", {}, "Cannot scan folder. Check file access."});
                    }
                    ViewSupport::onGameThread([send, body, origin, opening, argGeneration, skipped, packs = std::move(packs)]() {
                        scanning = false;
                        if (!isOpen || opening != openingSequence || argGeneration != domGeneration ||
                            argGeneration != latestDomGeneration.load() || !LoadEpoch::matches(origin)) {
                            return;
                        }
                        CharacterCreator::resolveAssets(packs);
                        auto request = body;
                        request["assets"] = CharacterCreator::assets();
                        request["assets"]["skippedPacks"] = skipped;
                        // Installed mod armour and outfits travel only with the full scan; the server keeps them per scan.
                        request["detected"] = CharacterCreator::detected();
                        send(request);
                    });
                });
            } catch (const std::exception&) {
                scanning = false;
                reply(503, {{"error", "Could not start asset scan."}});
            }
        } else if (action == "player") {
            handOff("player", []() { BrowserView::openFromMenu(BrowserView::Page::PLAYER); });
        } else if (action == "chat") {
            handOff("chat", []() { ChatView::openFromMenu(); });
        } else if (action == "utilities") {
            handOff("utilities", []() { UtilitiesView::openFromMenu(); });
        } else if (action == "customLocation") {
            handOff("custom_location", []() { UtilitiesView::openFromMenu(true); });
        } else if (action == "browserHome") {
            // The server home page opens in the in-game browser, like the other server pages.
            handOff("browser_home", []() { BrowserView::openFromMenu(BrowserView::Page::HOME); });
        } else if (action == "plugins") {
            handOff("plugins", []() { PluginsView::openFromMenu(); });
        } else if (action == "diaries") {
            handOff("diaries", []() { DiariesView::openFromMenu(); });
        } else if (action == "backgroundLife") {
            handOff("background_life", []() { BackgroundLifeView::openFromMenu(); });
        } else if (action == "npcBackgroundLife" && npcWheelId != 0) {
            handOff("background_life", [actorId = npcWheelId]() { BackgroundLifeView::openFromMenu(actorId); });
        } else if (action == "contextCorner" || action == "infoHudCorner") {
            const auto value = readText("value");
            if (value.size() != 1 || value.front() < '0' || value.front() > '3') {
                return;
            }
            const bool context = action == "contextCorner";
            const auto code = Papyrus::setConfigNumber(nullptr, context ? "Chat.ContextCorner" : "Menu.InfoHudCorner",
                static_cast<float>(value.front() - '0'));
            // The HUD polls the saved positions. The passive viewer needs a push without changing visibility.
            if (code == 1 && context) {
                ChatView::setContextVisible(ChatView::isContextVisible());
            }
            sendState(code != 1);
        } else if (action == "infoHud") {
            // A passive display: the menu stays open and shows the new state.
            StatusHudView::toggleFromMenu();
            sendState();
        } else if (action == "interact") {
            handOff("interact", []() {
                if (releaseFocus()) {
                    InteractView::openFromCurrentCrosshair();
                }
            });
        } else if (action == "npcTab") {
            // The NPC wheel: CHIM Settings opens on one tab of the wheel's NPC editor. The tab is checked here.
            const auto tab = readText("tab");
            if (npcWheelId == 0 || std::find(NPC_WHEEL_TABS.begin(), NPC_WHEEL_TABS.end(), tab) == NPC_WHEEL_TABS.end()) {
                spdlog::warn("master_menu_command_ignored reason=bad_npc_tab");
                return;
            }
            handOff("npc_editor", [actorId = npcWheelId, tab]() { ConfigManagerView::openNpcEditorFromKey(actorId, tab); });
        } else if (action == "npcActivate" || action == "npcDeactivate") {
            // A delayed wheel command must never toggle the NPC in the opposite direction.
            const auto actor = wheelActor.get();
            close();
            if (!actor || actor->IsDeleted() || actor->IsDead()) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: that NPC is no longer available.", nullptr, false);
                return;
            }
            const auto direction = action == "npcDeactivate" ? NpcRegistration::ManualAction::DISABLE : NpcRegistration::ManualAction::ENABLE;
            NpcRegistration::activateManually(actor.get(), direction);
        } else if (action == "npcPortrait") {
            // The NPC wheel's New portrait: the menu closes and the headshot is taken once the game runs again.
            auto* actor = npcWheelId != 0 ? RE::TESForm::LookupByID<RE::Actor>(npcWheelId) : nullptr;
            close();
            if (!actor || actor->IsDeleted() || !AutoPortraits::available()) {
                RE::SendHUDMessage::ShowHUDMessage("CHIM: a new portrait needs Phantasm and the NPC nearby.", nullptr, false);
                return;
            }
            AutoPortraits::get().requestRefresh(ReferenceResolver::toRid(actor->GetFormID()));
        } else if (action == "settings") {
            handOff("settings", []() { ConfigManagerView::openFromMenu(); });
        } else if (action == "objectNpcCreate") {
            // The list position the page chose; anything but a whole number in the list is refused by createObjectNpc.
            const auto item = command.find("item");
            const auto index = item != command.end() && item->is_number_unsigned() ? item->get<std::size_t>() : objectNpcChoices.size();
            const auto isPrivate = command.find("private");
            createObjectNpc(readText("name"), readText("bio"), readText("voice"), isPrivate != command.end() && isPrivate->is_boolean() &&
                isPrivate->get<bool>(), index);
        } else if (action == "context") {
            // Only the passive viewer is shown or hidden; the menu stays open and shows the new state.
            ChatView::setContextVisible(!ChatView::isContextVisible());
            sendState();
        } else {
            spdlog::warn("master_menu_command_ignored reason=unknown_action");
        }
    }

    void MasterMenuView::afterPauseLifts(const char* argTo, std::function<void()> argOpen) {
        // A short wait off the game thread asks the game thread to look again; it touches no game
        // object and ends as soon as the handoff was started, dropped or replaced. The check queued
        // last runs after the deadline and reports that the game did not come back in time.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            return;
        }
        const auto ticket = handoffTicket.fetch_add(1) + 1;
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        const auto origin = *session;
        try {
            std::thread([ticket, argTo, argOpen = std::move(argOpen), origin, deadline]() {
                while (handoffTicket.load() == ticket) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([ticket, argTo, argOpen, origin, deadline]() { settleHandoff(ticket, argTo, argOpen, origin, deadline); });
                    if (std::chrono::steady_clock::now() >= deadline) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            handoffTicket.fetch_add(1);
            spdlog::warn("master_menu_handoff_failed to={} reason=thread_start", argTo);
            RE::SendHUDMessage::ShowHUDMessage("CHIM: the window could not open.", nullptr, false);
        }
    }

    void MasterMenuView::settleHandoff(std::uint64_t argTicket, const char* argTo, const std::function<void()>& argOpen,
        const LoadSession& argSession, std::chrono::steady_clock::time_point argDeadline) {
        // A newer handoff, an opening or a load changed the ticket: this handoff is over. Every way out
        // below except waiting changes the ticket too, so the checks still queued do nothing.
        if (handoffTicket.load() != argTicket) {
            return;
        }
        // The clock decides first, so a check that waited in the queue never acts late.
        if (std::chrono::steady_clock::now() >= argDeadline) {
            handoffTicket.fetch_add(1);
            spdlog::warn("master_menu_handoff_dropped to={} reason=release_not_settled", argTo);
            RE::SendHUDMessage::ShowHUDMessage("CHIM: the window could not open.", nullptr, false);
            return;
        }
        // The game the menu was opened in must still be played; after a load nothing is said.
        if (!LoadEpoch::matches(argSession)) {
            handoffTicket.fetch_add(1);
            spdlog::info("master_menu_handoff_dropped to={} reason=game_changed", argTo);
            return;
        }
        // A game menu opened meanwhile keeps the keyboard and the screen.
        if (ViewSupport::isGameMenuBlocking()) {
            handoffTicket.fetch_add(1);
            spdlog::info("master_menu_handoff_dropped to={} reason=game_menu_open", argTo);
            return;
        }
        // Still paused or focused: the next check looks again.
        auto* ui = RE::UI::GetSingleton();
        if ((ui && ui->GameIsPaused()) || (prisma && api(prisma)->HasAnyActiveFocus())) {
            return;
        }
        handoffTicket.fetch_add(1);
        argOpen();
    }

    void MasterMenuView::createObjectNpc(const std::string& argName, const std::string& argBio, const std::string& argVoice, bool argPrivate,
        std::size_t argIndex) {
        // The item chosen from the list noted at opening is checked again now. A listed item need not be the one under
        // the crosshair.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || argIndex >= objectNpcChoices.size()) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: aim at one item, then open the CHIM menu to make it an NPC.", nullptr, false);
            return;
        }
        const auto target = objectNpcChoices[argIndex];
        if (!NarratorObject::revalidate(target, true)) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: aim at one item, then open the CHIM menu to make it an NPC.", nullptr, false);
            return;
        }
        const auto problem = ObjectNpcs::create(*session, target.binding, argName, argBio, argPrivate, argVoice);
        if (!problem.empty()) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + problem).c_str(), nullptr, false);
            return;
        }
        close();
        RE::SendHUDMessage::ShowHUDMessage(("CHIM: making " + argName + " an NPC...").c_str(), nullptr, false);
    }
}
