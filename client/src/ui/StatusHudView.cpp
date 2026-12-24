// CHIM Info HUD. See StatusHudView.h. Built like the other views: the PrismaUI SDK header
// needs <Windows.h> with the Unicode API, so it is only included here.

#include "ui/StatusHudView.h"
#include "skyrim/Crosshair.h"

#include "audio/AudioManager.h"
#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "skyrim/Papyrus.h"
#include "ui/ChatView.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"
#include "ui/ViewSupport.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/PrismaUI_API.h"

#include <nlohmann/json.hpp>

#include <string_view>

namespace chim {
    namespace {
        // The SDK stays confined to this file; the header stores only its opaque pointer.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // The actor under the crosshair, read from the settled pick; never the player.
        RE::TESObjectREFRPtr crosshairActor() {
            const auto* pick = RE::CrosshairPickData::GetSingleton();
            auto ref = Crosshair::target(pick);
            if (!ref || ref.get() == RE::PlayerCharacter::GetSingleton() || !ref->As<RE::Actor>()) {
                return {};
            }
            return ref;
        }

        // Where argRef stands with the server in the load of argSession: "active" (AI-driven),
        // "inactive" (registered, not AI-driven), "pending" (sent, no answer yet) or "none". A record
        // of another load, or of the actor that used a runtime FormID before, counts as "none".
        const char* registrationOf(RE::TESObjectREFR& argRef, const LoadSession& argSession) {
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argRef.GetFormID()));
            if (!agent || agent->sessionId != argSession.sessionId ||
                (ReferenceResolver::isRuntimeForm(argRef.GetFormID()) && agent->name != Text::from(argRef.GetDisplayFullName()))) {
                return "none";
            }
            if (agent->state == Agent::State::MANAGED) {
                return agent->active ? "active" : "inactive";
            }
            return agent->state == Agent::State::SENT ? "pending" : "none";
        }

        // The server's character id of argRef in the load of argSession, or 0 when it is not registered
        // there; the same record checks as registrationOf(). Only such an NPC has a profile to show.
        std::int64_t registeredCharacter(RE::TESObjectREFR& argRef, const LoadSession& argSession) {
            const auto agent = AgentRegistry::get().find(ReferenceResolver::toRid(argRef.GetFormID()));
            if (!agent || agent->state != Agent::State::MANAGED || agent->sessionId != argSession.sessionId ||
                (ReferenceResolver::isRuntimeForm(argRef.GetFormID()) && agent->name != Text::from(argRef.GetDisplayFullName()))) {
                return 0;
            }
            return agent->characterId > 0 ? agent->characterId : 0;
        }
    }

    void StatusHudView::init() {
        // Without PrismaUI the HUD does not exist, and the master menu that offers it does not either.
        prisma = UiHost::request();
        if (!prisma) {
            spdlog::warn("status_hud_disabled reason=prisma_missing");
            return;
        }
        createPanel(status, STATUS_PATH, [](PrismaView argView) {
            UiHost::scalePage(argView);
            onPageLoaded(status);
        });
        // Shown by poll() once a game is loaded and the page answered its version.
        enabled = Config::get().menuShowInfoHud;
        spdlog::info("info_hud_startup enabled={}", enabled.load());
    }

    void StatusHudView::createPanel(Panel& argPanel, const char* argPath, void (*argOnPageLoaded)(std::uint64_t argView)) {
        // No listener is registered: the pages send nothing. The view sits below the CHIM windows, so
        // the master menu that hides it again is always on top.
        argPanel.view = api(prisma)->CreateView(argPath, argOnPageLoaded);
        if (!argPanel.view || !api(prisma)->IsValid(argPanel.view)) {
            spdlog::error("status_hud_disabled panel={} reason=view_create_failed path={}", argPanel.name, argPath);
            argPanel.view = 0;
            return;
        }
        api(prisma)->SetOrder(argPanel.view, -1);
        api(prisma)->Hide(argPanel.view);
        spdlog::info("status_hud_view_created panel={} path={}", argPanel.name, argPath);
    }

    void StatusHudView::onPageLoaded(Panel& argPanel) {
        // The panels are static, so the reference outlives the queued task.
        const auto generation = argPanel.latestPage.fetch_add(1) + 1;
        UiHost::postFromPageCallback([&argPanel, generation]() { onDomReady(argPanel, generation); });
    }

    void StatusHudView::onDomReady(Panel& argPanel, std::uint64_t argGeneration) {
        // Only the newest reported load is taken in. A HUD left on a reloaded page is hidden; while the
        // player keeps it on, poll() shows it again once the new page answered its version.
        if (!argPanel.view || argGeneration <= argPanel.page || argGeneration != argPanel.latestPage.load()) {
            return;
        }
        hide(argPanel);
        argPanel.page = argGeneration;
        argPanel.compatible = false;
        // The answer names the panel and the load, because the callback cannot carry either.
        const auto script = "'" + std::string(argPanel.name) + "/' + String(window." + argPanel.versionGlobal + ") + '/" +
            std::to_string(argGeneration) + "'";
        api(prisma)->Invoke(argPanel.view, script.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() { onPageChecked(result); });
        });
    }

    void StatusHudView::onPageChecked(const std::string& argAnswer) {
        // The result may come back as plain text or as a JSON string. An answer of a replaced page or
        // of another version matches nothing, and the HUD stays unusable.
        std::string_view answer = argAnswer;
        if (answer.size() >= 2 && answer.front() == '"' && answer.back() == '"') {
            answer = answer.substr(1, answer.size() - 2);
        }
        const auto prefix = std::string(status.name) + "/";
        if (!answer.starts_with(prefix) || status.page != status.latestPage.load()) {
            return;
        }
        const auto expected = prefix + PAGE_VERSION + "/" + std::to_string(status.page);
        if (answer == expected) {
            status.compatible = true;
        } else {
            spdlog::error("status_hud_disabled panel={} reason=page_version_mismatch expected={} found={}", status.name, expected, argAnswer);
        }
    }

    void StatusHudView::toggleFromMenu() {
        // The CHIM menu checked its own focus before calling, which is the proof that the player asked.
        // The menu stays open; the HUD is passive and takes nothing. The choice lasts until the game is closed.
        if (enabled) {
            enabled = false;
            hide(status);
            nextPoll = {};
            return;
        }
        if (!show()) {
            RE::SendHUDMessage::ShowHUDMessage((std::string(status.title) + " is unavailable.").c_str(), nullptr, false);
            return;
        }
        enabled = true;
    }

    bool StatusHudView::show() {
        const auto load = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!prisma || !status.view || !status.compatible || status.page != status.latestPage.load() || !load ||
            ViewSupport::isGameMenuBlocking()) {
            return false;
        }
        // A HUD still on from an earlier load is closed before this load's session is taken.
        if (session != *load) {
            closeAll();
            session = *load;
        }
        // It starts masked, so the first refresh fills the page before the view is shown and asks the
        // server for the mode and profile once.
        ++status.opening;
        status.shown = true;
        status.masked = true;
        status.lastSent.clear();
        refresh();
        nextPoll = {};
        return true;
    }

    void StatusHudView::closeAll() {
        // Also the load and revert path, so it never assumes the HUD is shown. enabled is kept.
        hide(status);
        session = {};
        // A read still on its way belongs to the closed showing; its answer is dropped.
        ++readGeneration;
        reading = false;
        readWanted = false;
        serverFacts = {};
        nextRead = {};
    }

    void StatusHudView::poll() {
        // Rate-limit game reads identically for player updates and the input fallback.
        if (!enabled) {
            return;
        }
        const auto now = Clock::now();
        if (now < nextPoll) {
            return;
        }
        nextPoll = now + POLL_INTERVAL;
        // On but not shown: a new load, a reloaded page or a menu at the last try. Tried again each poll.
        if (!status.shown) {
            show();
            return;
        }
        if (!LoadEpoch::matches(session)) {
            closeAll();
            return;
        }
        refresh();
    }

    void StatusHudView::onGameMenuChanged() {
        // The menu listener may run on a UI thread, so nothing is read here; the game thread decides.
        ViewSupport::onGameThread([]() {
            if (status.shown && LoadEpoch::matches(session)) {
                refresh();
            }
        });
    }

    void StatusHudView::refresh() {
        // One short read per call: the crosshair pick, one registry lookup by rid and the audio player's
        // line id. Nothing is scanned, and nothing is read while masked.
        auto* ui = RE::UI::GetSingleton();
        const bool masked = ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused());
        nlohmann::json facts;
        std::int64_t character = 0;
        if (!masked) {
            const auto corner = Papyrus::infoHudCorner();
            const bool stacked = ChatView::isContextVisible() && corner == Papyrus::contextCorner();
            facts = {{"speaking", AudioManager::get().playingId() != 0}, {"target", nullptr}, {"corner", corner}, {"stacked", stacked}};
            if (const auto ref = crosshairActor()) {
                facts["target"] = {{"name", Text::limit(Text::from(ref->GetDisplayFullName()), MAX_NAME_BYTES)},
                    {"registration", registrationOf(*ref, session)}};
                character = registeredCharacter(*ref, session);
            }
            // A new registered NPC needs its profile read; with none, the old profile is just dropped.
            if (character != serverFacts.character) {
                serverFacts.character = character;
                serverFacts.profile.clear();
                serverFacts.profileKnown = false;
                readWanted = readWanted || character > 0;
            }
            // The server's words are sent as plain text; the page shows them, never as markup.
            facts["mode"] = serverFacts.mode.empty() ? nlohmann::json() : nlohmann::json(serverFacts.mode);
            facts["profile"] = character > 0 && serverFacts.profileKnown ? nlohmann::json(serverFacts.profile) : nlohmann::json();
        }
        if (status.shown && masked && !status.masked) {
            push(status, {});
            api(prisma)->Hide(status.view);
            status.masked = true;
        } else if (status.shown && !masked) {
            // A game name that is not valid UTF-8 is sent with replacement characters instead of
            // failing the whole state.
            push(status, facts.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace));
            if (status.masked) {
                api(prisma)->Show(status.view);
                status.masked = false;
                // Back from behind a menu, such as the chat where the mode may have changed.
                readWanted = true;
            }
        }
        if (!masked && readWanted) {
            readServer(character);
        }
    }

    void StatusHudView::readServer(std::int64_t argCharacter) {
        // At most one read at a time and one per SERVER_READ_INTERVAL; a request made meanwhile stays
        // wanted and is taken by a later refresh.
        const auto now = Clock::now();
        if (reading || now < nextRead || !LoadEpoch::matches(session)) {
            return;
        }
        readWanted = false;
        reading = true;
        nextRead = now + SERVER_READ_INTERVAL;
        const auto generation = ++readGeneration;
        const auto origin = session;
        // Each answer is checked on the game thread against the read that asked for it.
        const auto current = [generation, origin]() { return generation == readGeneration && LoadEpoch::matches(origin); };
        const auto finish = [current]() {
            if (current()) {
                reading = false;
                refresh();
            }
        };
        const auto textOf = [](const nlohmann::json& argItem, const char* argKey) {
            const auto found = argItem.is_object() ? argItem.find(argKey) : argItem.end();
            return argItem.is_object() && found != argItem.end() && found->is_string() ? found->get<std::string>() : std::string();
        };
        const auto onMode = [current, finish, textOf, argCharacter, origin](const ApiResponse& argMode) {
            ViewSupport::onGameThread([argMode, current, finish, textOf, argCharacter, origin]() {
                if (!current()) {
                    return;
                }
                // The name of the chat mode in use, from the server's list, or Rotate; anything else shows nothing.
                const auto item = argMode.status == 200 && argMode.body.is_object() ? argMode.body.value("item", nlohmann::json()) : nlohmann::json();
                const auto value = textOf(item, "value");
                std::string name = value == "rotate" ? "Rotate" : std::string();
                const auto modes = argMode.status == 200 && argMode.body.is_object() ? argMode.body.value("modes", nlohmann::json()) : nlohmann::json();
                for (const auto& mode : modes.is_array() && name.empty() ? modes : nlohmann::json::array()) {
                    if (!value.empty() && textOf(mode, "key") == value) {
                        name = Text::limit(textOf(mode, "name"), MAX_MODE_BYTES);
                        break;
                    }
                }
                serverFacts.mode = textOf(item, "key") == MODE_KEY ? name : std::string();
                if (argCharacter <= 0 || serverFacts.character != argCharacter) {
                    finish();
                    return;
                }
                const auto npcPath = "/api/v1/edit/npc/" + std::to_string(argCharacter);
                const bool queued = ApiClient::get().get(npcPath, [current, finish, textOf, argCharacter, origin](const ApiResponse& argNpc) {
                    ViewSupport::onGameThread([argNpc, current, finish, textOf, argCharacter, origin]() {
                        if (!current() || serverFacts.character != argCharacter) {
                            finish();
                            return;
                        }
                        const auto npc = argNpc.status == 200 && argNpc.body.is_object() ? argNpc.body.value("item", nlohmann::json()) : nlohmann::json();
                        const auto stored = npc.is_object() ? npc.value("profile_id", nlohmann::json()) : nlohmann::json();
                        if (!npc.is_object() || npc.value("character_id", nlohmann::json()) != argCharacter ||
                            !(stored.is_null() || stored.is_number_integer())) {
                            finish();
                            return;
                        }
                        // No profile of its own: the NPC uses the server's default profile.
                        if (stored.is_null()) {
                            serverFacts.profile = "Default";
                            serverFacts.profileKnown = true;
                            finish();
                            return;
                        }
                        const auto profilePath = "/api/v1/edit/profile/" + std::to_string(stored.get<std::int64_t>());
                        const bool profileQueued = ApiClient::get().get(profilePath, [current, finish, textOf, argCharacter](const ApiResponse& argProfile) {
                            ViewSupport::onGameThread([argProfile, current, finish, textOf, argCharacter]() {
                                if (current() && serverFacts.character == argCharacter) {
                                    const auto profile = argProfile.status == 200 && argProfile.body.is_object()
                                        ? argProfile.body.value("item", nlohmann::json()) : nlohmann::json();
                                    const auto label = Text::limit(textOf(profile, "label"), MAX_PROFILE_BYTES);
                                    serverFacts.profile = label;
                                    serverFacts.profileKnown = !label.empty();
                                }
                                finish();
                            });
                        }, origin.localEpoch);
                        if (!profileQueued) {
                            finish();
                        }
                    });
                }, origin.localEpoch);
                if (!queued) {
                    finish();
                }
            });
        };
        if (!ApiClient::get().get(std::string("/api/v1/edit/config/") + MODE_KEY, onMode, origin.localEpoch)) {
            reading = false;
        }
    }

    void StatusHudView::push(Panel& argPanel, const std::string& argFacts) {
        // Only a change is sent. A page that is not the checked, newest load gets nothing; its
        // replacement starts empty anyway.
        if (!argPanel.view || !argPanel.compatible || argPanel.page != argPanel.latestPage.load() ||
            (argFacts == argPanel.lastSent && !argFacts.empty())) {
            return;
        }
        argPanel.lastSent = argFacts;
        const auto state = "{\"opening\":\"" + std::to_string(argPanel.opening) + "\",\"status\":\"" + (argFacts.empty() ? "hidden" : "shown") +
            "\",\"facts\":" + (argFacts.empty() ? "null" : argFacts) + "}";
        api(prisma)->InteropCall(argPanel.view, argPanel.setStateFunction, state.c_str());
    }

    void StatusHudView::hide(Panel& argPanel) {
        // The page is cleared before the opening number moves on, so a state still on its way from the
        // closed showing is an earlier opening and is ignored.
        if (argPanel.shown) {
            push(argPanel, {});
        }
        if (prisma && argPanel.view) {
            api(prisma)->Hide(argPanel.view);
        }
        ++argPanel.opening;
        argPanel.shown = false;
        argPanel.masked = false;
        argPanel.lastSent.clear();
    }
}
