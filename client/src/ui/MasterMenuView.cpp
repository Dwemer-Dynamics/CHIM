// Own the CHIM menu page, keyboard and focus handoffs, opening state and connection checks.

#include "ui/MasterMenuView.h"
#include "ui/MasterMenuViewInternal.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "features/connection/ConnectionNotice.h"
#include "features/connection/ServerHandshake.h"
#include "features/narrator/NarratorObject.h"
#include "features/npcs/CreatorPreviews.h"
#include "features/npcs/ObjectNpcs.h"
#include "features/references/ReferenceResolver.h"
#include "features/rpc/RpcDispatcher.h"
#include "features/vision/AutoPortraits.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include "skyrim/Crosshair.h"
#include "skyrim/Papyrus.h"
#include "skyrim/PlayerFollowers.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/StatusHudView.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>
#include <algorithm>
#include <cmath>
#include <format>
#include <string_view>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    using masterMenuViewDetail::api;
    using masterMenuViewDetail::atTitleScreen;
    using masterMenuViewDetail::creatorTicket;
    using masterMenuViewDetail::diaryWorker;
    using masterMenuViewDetail::draftWorker;
    using masterMenuViewDetail::handedAt;
    using masterMenuViewDetail::handedObject;
    using masterMenuViewDetail::objectNpcChoices;

    namespace masterMenuViewDetail {
        // Startup commands must not cross the transition into a save or cover another game dialog.
        bool atTitleScreen() {
            auto* ui = RE::UI::GetSingleton();
            return ui && ui->IsMenuOpen(RE::MainMenu::MENU_NAME) && !ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME) &&
                !ui->IsMenuOpen(RE::Console::MENU_NAME) && !ui->IsMenuOpen(RE::MessageBoxMenu::MENU_NAME);
        }

        // The public view header keeps the host pointer opaque.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }
    }

    namespace {
        // How far the list looks for items (about 15 m), and how many it offers.
        constexpr float       OBJECT_NPC_RADIUS = 1024.0f;
        constexpr std::size_t MAX_OBJECT_NPC_CHOICES = 24;
        // Skyrim units in one metre, for the distances the list shows.
        constexpr float UNITS_PER_METRE = 70.0f;
        constexpr auto HANDED_OBJECT_LIFETIME = std::chrono::seconds(3);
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
        // Replace any previous chat selection before the next opening.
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
                // An offline answer may come from a block inside the game; say so instead of the usual advice.
                sendConnection(health == "offline" ? ConnectionNotice::get().blockedNotice() : std::string());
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
}
