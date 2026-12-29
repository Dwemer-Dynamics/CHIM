// Owns page lifetime, focus and command dispatch for the current load and opening.
#include "ui/BackgroundLifeView.h"
#include "features/bgl/BglLocalMap.h"
#include "features/bgl/BglTerrain.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/Crosshair.h"
#include "ui/BrowserView.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/PluginsView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"
#include "ui/BackgroundLifeViewInternal.h"
#include <optional>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    using backgroundLifeViewDetail::api;
    using backgroundLifeViewDetail::MAX_NAME;

    namespace {
        // A CHIM window that opened while an open was waiting keeps the keyboard and the screen.
        bool isOtherWindowOpen() {
            return ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || PluginsView::isVisible() ||
                ConfirmationView::isVisible() || InteractView::isVisible() || ConfigManagerView::isVisible() ||
                BrowserView::isVisible();
        }

        // The actor under the crosshair, read from the settled pick; never the player.
        RE::Actor* crosshairActor() {
            const auto* pick = RE::CrosshairPickData::GetSingleton();
            const auto ref = Crosshair::target(pick);
            auto* actor = ref ? ref->As<RE::Actor>() : nullptr;
            return actor && actor != RE::PlayerCharacter::GetSingleton() ? actor : nullptr;
        }
    }

    void BackgroundLifeView::init() {
        // No commands are registered when Prisma is unavailable.
        prisma = UiHost::request();
        if (!prisma) {
            return;
        }
        view = api(prisma)->CreateView("CHIM/background_life.html", [](PrismaView argView) {
            UiHost::scalePage(argView);
            const auto next = latestGeneration.fetch_add(1) + 1;
            UiHost::postFromPageCallback([next]() { onDomReady(next); });
        });
        if (!view || !api(prisma)->IsValid(view)) {
            view = 0;
            return;
        }
        api(prisma)->Hide(view);
        UiHost::onFocusLost(view, []() { close(); });
        // Terrain tiles reach the page whenever they are ready; an answer for a closed page is dropped.
        BglTerrain::setSink([](const std::vector<BglTerrain::Tile>& argTiles) { sendTerrain(argTiles); });
        api(prisma)->RegisterJSListener(view, "chimBglCommand", [](const char* argJson) {
            const auto page = latestGeneration.load();
            const auto epoch = LoadEpoch::ready();
            auto json = Text::from(argJson);
            if (json.size() <= 256) {
                UiHost::postFromPageCallback([json = std::move(json), page, epoch]() { onCommand(json, page, epoch); });
            }
        });
    }

    void BackgroundLifeView::onDomReady(std::uint64_t argGeneration) {
        // A newer DOM closes the old opening and must answer its own page version.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        // Pair the version with this document so a delayed reply cannot approve a reload.
        const auto check = "String(window.chimBglVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    void BackgroundLifeView::openFromMenu(RE::FormID argActorId) {
        // A failed handoff stays closed; it never restores the menu or steals another owner's focus.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        requestOpen(argActorId);
    }

    void BackgroundLifeView::openAfterHandoff() {
        // The caller has already closed its own window and checked that it owned the keyboard.
        requestOpen(0);
    }

    void BackgroundLifeView::requestOpen(RE::FormID argActorId) {
        // The window that asked was focused with a pause, which may only lift on a later frame. A short
        // wait off the game thread asks the game thread to look again; it touches no game object.
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Background Life.", nullptr, false);
            return;
        }
        const auto ticket = pendingOpen.fetch_add(1) + 1;
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        const auto origin = *current;
        try {
            std::thread([ticket, origin, deadline, argActorId]() {
                while (pendingOpen.load() == ticket) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([ticket, origin, deadline, argActorId]() {
                        settleOpen(ticket, origin, deadline, argActorId);
                    });
                    if (std::chrono::steady_clock::now() >= deadline) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            pendingOpen.fetch_add(1);
            spdlog::warn("bgl_page_open_failed reason=thread_start");
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
        }
    }

    void BackgroundLifeView::settleOpen(std::uint64_t argTicket, const LoadSession& argSession, std::chrono::steady_clock::time_point argDeadline,
        RE::FormID argActorId) {
        // Every way out except waiting changes the ticket, so the checks still queued do nothing.
        if (pendingOpen.load() != argTicket) {
            return;
        }
        if (std::chrono::steady_clock::now() >= argDeadline) {
            pendingOpen.fetch_add(1);
            spdlog::warn("bgl_page_open_dropped reason=release_not_settled");
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        if (!LoadEpoch::matches(argSession)) {
            pendingOpen.fetch_add(1);
            return;
        }
        if (ViewSupport::isGameMenuBlocking() || isOtherWindowOpen()) {
            pendingOpen.fetch_add(1);
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        if ((ui && ui->GameIsPaused()) || (prisma && api(prisma)->HasAnyActiveFocus())) {
            return;
        }
        pendingOpen.fetch_add(1);
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            [argSession, argActorId]() {
                if (LoadEpoch::matches(argSession)) {
                    openReady(argActorId);
                }
            });
    }

    void BackgroundLifeView::openReady(RE::FormID argActorId) {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() || ViewSupport::isGameMenuBlocking() ||
            (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("Background Life is unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening Background Life.", nullptr, false);
            return;
        }
        session = *current;
        // The target is taken now and kept for this opening: the game pauses while the page is shown.
        // Never substitute a different crosshair pick while the wheel is handing over focus.
        fromWheel = argActorId != 0;
        auto* target = fromWheel ? RE::TESForm::LookupByID<RE::Actor>(argActorId) : crosshairActor();
        if (fromWheel && (!target || target->IsDeleted() || target->IsPlayerRef())) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM: that NPC is no longer here.", nullptr, false);
            return;
        }
        targetActor = target ? target->GetFormID() : 0;
        targetName = target ? Text::limit(Text::from(target->GetDisplayFullName()), MAX_NAME) : std::string();
        actorsById.clear();
        rosterIds.clear();
        // Run now and History receipts start again with each opening; the page's do too.
        run = 0;
        historyRead = 0;
        ++opening;
        isOpen = true;
        // Background Life is in use for this load: the game's local maps are saved from now on.
        BglLocalMap::onPageOpened();
        sendState("loading");
        // The places are walked on the first opening of the process; later openings reuse them.
        sendPlaces();
        readMaps();
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            return;
        }
        refresh();
    }

    void BackgroundLifeView::onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch) {
        // Close stays available during a load; everything else needs the exact ready session and focus.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            command.value("opening", nlohmann::json()) != std::to_string(opening)) {
            return;
        }
        const auto action = command.value("action", nlohmann::json());
        if (action == "close") {
            close();
            return;
        }
        const bool owned = argEpoch == session.localEpoch && LoadEpoch::matches(session) && api(prisma)->HasFocus(view) &&
            !ViewSupport::isGameMenuBlocking();
        if (action == "server" || action == "serverHistory") {
            if (owned) {
                openOnServer(action == "serverHistory");
            } else {
                close();
            }
            return;
        }
        if (!owned) {
            return;
        }
        const auto readToken = [&command](const char* argKey) {
            const auto found = command.find(argKey);
            return found != command.end() && found->is_string() ? LoadEpoch::parseToken(found->get<std::string>()) : 0;
        };
        if (action == "terrain") {
            // One range of terrain tiles of one level; BglTerrain checks it and answers through sendTerrain.
            const auto number = [&command](const char* argKey, int& argOut) {
                const auto found = command.find(argKey);
                if (found == command.end() || !found->is_number_integer()) {
                    return false;
                }
                const auto value = found->get<std::int64_t>();
                if (value < -1024 || value > 1024) {
                    return false;
                }
                argOut = static_cast<int>(value);
                return true;
            };
            // The map's worldspace, as the page got it from chimBglSetMaps; Tamriel when it names none.
            RE::FormID world = BglTerrain::TAMRIEL;
            if (const auto found = command.find("world"); found != command.end()) {
                const auto text = found->is_string() ? found->get<std::string>() : std::string();
                const auto parsed = text.size() == 8 ? ReferenceResolver::parseRid(text) : std::nullopt;
                if (!parsed) {
                    return;
                }
                world = *parsed;
            }
            int level = 0, x0 = 0, y0 = 0, x1 = 0, y1 = 0;
            if (number("level", level) && number("x0", x0) && number("y0", y0) && number("x1", x1) && number("y1", y1)) {
                BglTerrain::request(world, level, x0, y0, x1, y1);
            }
        } else if (action == "refresh") {
            const auto next = readToken("request");
            if (next > request) {
                refresh(next);
            }
        } else if (action == "enrol" || action == "remove") {
            const auto next = readToken("write");
            if (next <= write) {
                return;
            }
            RE::FormID actor = 0;
            if (action == "enrol") {
                actor = targetActor;
            } else {
                const auto id = command.value("id", nlohmann::json());
                const auto characterId = id.is_string() ? LoadEpoch::parseToken(id.get<std::string>()) : 0;
                const auto found = actorsById.find(static_cast<std::int64_t>(characterId));
                actor = found != actorsById.end() ? found->second : 0;
            }
            if (actor == 0) {
                write = next;
                sendWrite(next, "refused", "That NPC isn't in this game.");
                return;
            }
            writeEnabled(next, actor, action == "enrol");
        } else if (action == "run") {
            const auto next = readToken("run");
            if (next <= run) {
                return;
            }
            const auto characterId = static_cast<std::int64_t>(readToken("id"));
            if (!rosterIds.contains(characterId)) {
                run = next;
                sendRun(next, characterId, "refused", "They're not on the roster this page read. Refresh and try again.");
                return;
            }
            runNow(next, characterId);
        } else if (action == "history") {
            const auto next = readToken("history");
            if (next <= historyRead) {
                return;
            }
            const auto characterId = static_cast<std::int64_t>(readToken("id"));
            // "0" is the first page; any other offset must parse and stay inside the server's window.
            const auto offsetValue = command.value("offset", nlohmann::json());
            const bool first = offsetValue == "0";
            const auto offset = first ? 0 : readToken("offset");
            if (!rosterIds.contains(characterId) || (!first && (offset == 0 || offset + HISTORY_PAGE > HISTORY_WINDOW))) {
                historyRead = next;
                sendHistory(next, "error");
                return;
            }
            readHistory(next, characterId, static_cast<int>(offset));
        }
    }

    void BackgroundLifeView::openOnServer(bool argHistory) {
        // The page gives up the keyboard first; the browser waits for the pause to lift.
        close();
        BrowserView::openAfterHandoff(argHistory ? BrowserView::Page::BACKGROUND_LIFE_HISTORY : BrowserView::Page::BACKGROUND_LIFE);
    }

    void BackgroundLifeView::close() {
        // Retire the page receipt before hiding, so delayed answers cannot fill its rows again.
        sendState("closed");
        // No terrain is read from the game once the page is closed; the page asks again when it reopens.
        BglTerrain::cancel();
        ++opening;
        ++request;
        pendingOpen.fetch_add(1);
        if (prisma && view) {
            if (api(prisma)->HasFocus(view)) {
                api(prisma)->Unfocus(view);
            }
            api(prisma)->Hide(view);
        }
        isOpen = false;
        session = {};
        targetActor = 0;
        targetName.clear();
        actorsById.clear();
        rosterIds.clear();
    }

    void BackgroundLifeView::onGameEnding() {
        // Called through the save invalidation callback on the game thread.
        close();
    }
}
