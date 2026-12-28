// Keeps navigation inside an unprivileged remote frame and closes it on the current game's lifecycle.
#include "ui/BrowserView.h"
#include "core/Config.h"
#include "core/Text.h"
#include "ui/ChatView.h"
#include "ui/ConfigManagerView.h"
#include "ui/ConfirmationView.h"
#include "ui/DiariesView.h"
#include "ui/BackgroundLifeView.h"
#include "ui/InteractView.h"
#include "ui/MasterMenuView.h"
#include "ui/PluginsView.h"
#include "ui/UtilitiesView.h"
#include "ui/ViewSupport.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/PrismaUI_API.h"
#include <nlohmann/json.hpp>
#include <cctype>
#include <map>
#include <regex>
#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // Keep the external SDK type out of the public header.
        PRISMA_UI_API::IVPrismaUI1* api(void* argPrisma) {
            return static_cast<PRISMA_UI_API::IVPrismaUI1*>(argPrisma);
        }

        // The allow-list: the server-relative path of each page, as chim routes it (ui/public/index.php,
        // the Control and Roleplay tab tables). Anything not listed here is never opened. browser.js
        // checks the same list again before it loads a frame.
        const char* pagePath(BrowserView::Page argPage) {
            switch (argPage) {
            case BrowserView::Page::HOME:
                return "/ui/";
            case BrowserView::Page::BACKGROUND_LIFE:
                return "/ui/?section=roleplay&tab=backgroundlife";
            case BrowserView::Page::BACKGROUND_LIFE_HISTORY:
                return "/ui/?section=roleplay&tab=backgroundlife&bgl_tab=history";
            case BrowserView::Page::MODELS:
                return "/ui/configuration?tab=settings&settings_tab=global-connectors";
            case BrowserView::Page::PROFILES:
                return "/ui/configuration?tab=profiles";
            case BrowserView::Page::PLAYER_DIARY:
                return "/ui/configuration?tab=player&ingame=1&diary=1";
            case BrowserView::Page::NARRATOR_DIARY:
                return "/ui/?section=roleplay&tab=diaries#narrator";
            case BrowserView::Page::PLAYER:
                return "/ui/configuration?tab=player&ingame=1";
            case BrowserView::Page::NARRATORS:
                return "/ui/configuration?tab=narration";
            case BrowserView::Page::PROMPTS:
                return "/ui/configuration?tab=prompts";
            case BrowserView::Page::NPCS:
                return "/ui/configuration?tab=npc#entity/npc";
            case BrowserView::Page::SETTINGS:
                return "/ui/configuration?tab=settings";
            case BrowserView::Page::PLUGIN_PAGE:
                // openReady() adds the checked plugin path.
                return "/ui/";
            }
            return nullptr;
        }

        // A CHIM window that opened while an open was waiting keeps the keyboard and the screen.
        bool isOtherWindowOpen() {
            return ChatView::isVisible() || UtilitiesView::isVisible() || MasterMenuView::isVisible() || DiariesView::isVisible() || BackgroundLifeView::isVisible() ||
                ConfirmationView::isVisible() || InteractView::isVisible() || ConfigManagerView::isVisible() || PluginsView::isVisible();
        }
    }

    void BrowserView::init() {
        // The local shell can load without contacting the configured server.
        prisma = UiHost::request();
        if (!prisma) {
            return;
        }
        view = api(prisma)->CreateView("CHIM/browser.html", [](PrismaView argView) {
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
        api(prisma)->RegisterJSListener(view, "chimBrowserCommand", [](const char* argJson) {
            const auto page = latestGeneration.load();
            auto json = Text::from(argJson);
            if (json.size() <= 256) {
                UiHost::postFromPageCallback([json = std::move(json), page]() { onCommand(json, page); });
            }
        });
    }

    void BrowserView::onDomReady(std::uint64_t argGeneration) {
        // A replaced document invalidates the old open, including commands already queued by it.
        if (argGeneration <= generation || argGeneration != latestGeneration.load()) {
            return;
        }
        close();
        generation = argGeneration;
        compatible = false;
        const auto check = "String(window.chimBrowserVersion) + '/" + std::to_string(generation) + "'";
        api(prisma)->Invoke(view, check.c_str(), [](const char* argResult) {
            UiHost::postFromPageCallback([result = Text::from(argResult)]() {
                const auto expected = std::string(PAGE_VERSION) + "/" + std::to_string(generation);
                if (generation == latestGeneration.load() && (result == expected || result == "\"" + expected + "\"")) {
                    compatible = true;
                }
            });
        });
    }

    // Match the gallery link, never a character name or a path provided by the server.
    std::string BrowserView::livePortrait(const nlohmann::json& argItem) {
        const auto image = argItem.find("portrait_image_id");
        return image != argItem.end() && image->is_string() ? UiHost::portraitFor(image->get_ref<const std::string&>()) : std::string{};
    }

    // The picture the server's own NPC cards show for an NPC (ui/assets/app.js): its Soulgaze gallery portrait, else
    // the bundled art of its race, else the default picture. "" while the server address is not a plain http one.
    std::string BrowserView::portraitUrl(const nlohmann::json& argItem, std::string_view argRace, bool argPlayer) {
        const auto home = BrowserView::homeUrl();
        if (!home.ends_with("/ui/")) {
            return {};
        }
        const auto root = home.substr(0, home.size() - 3);
        const auto image = argItem.find("portrait_image_id");
        static const std::regex galleryId("^[0-9a-f-]{36}$");
        if (image != argItem.end() && image->is_string() && std::regex_match(image->get_ref<const std::string&>(), galleryId)) {
            return root + "api/v1/gallery/file/" + image->get<std::string>() + (argPlayer ? "" : "?npc_portrait=1");
        }
        // "KhajiitRaceVampire" and "khajiit" both read as khajiit, as the server reduces race names.
        std::string key;
        for (const unsigned char character : argRace) {
            if (std::isalnum(character)) {
                key += static_cast<char>(std::tolower(character));
            }
        }
        static const std::regex suffix("(race(child|vampire)*|vampire)$");
        key = std::regex_replace(key, suffix, "");
        static const std::map<std::string, std::string, std::less<>> RACE_ART = {{"argonian", "argonian"}, {"breton", "breton"},
            {"orc", "orc"}, {"orsimer", "orc"}, {"khajiit", "khajit"}, {"khajit", "khajit"}, {"highelf", "highelf"}, {"altmer", "highelf"}};
        const auto art = RACE_ART.find(key);
        return root + (art != RACE_ART.end() ? "ui/assets/npc-races/" + art->second + ".png" : std::string("ui/assets/npc-default.png"));
    }

    std::string BrowserView::serverUrl(Page argPage) {
        // Match the HTTP-only native client. Reject credentials, encoded separators and ambiguous paths.
        const auto* page = pagePath(argPage);
        if (!page) {
            return {};
        }
        auto base = Config::get().apiUrl;
        if (base.size() > 2048) {
            return {};
        }
        static const std::regex address(R"(^http://([A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*|\[[A-Fa-f0-9:]+\])(:([0-9]{1,5}))?((/[A-Za-z0-9_.-]+)*/?)$)");
        std::smatch match;
        if (!std::regex_match(base, match, address)) {
            return {};
        }
        if (match[4].matched) {
            const auto port = std::stoul(match[4].str());
            if (port == 0 || port > 65535) {
                return {};
            }
        }
        const auto path = match[5].str();
        std::size_t start = 1;
        while (start < path.size()) {
            const auto end = path.find('/', start);
            const auto segment = path.substr(start, end == std::string::npos ? end : end - start);
            if (segment == "." || segment == "..") {
                return {};
            }
            if (end == std::string::npos) {
                break;
            }
            start = end + 1;
        }
        while (!base.empty() && base.back() == '/') {
            base.pop_back();
        }
        if (base.ends_with("/api/v1")) {
            base.resize(base.size() - 7);
        }
        return base + page;
    }

    void BrowserView::openFromMenu(Page argPage) {
        // Failed handoffs stay closed and do not steal focus back from another menu.
        if (!MasterMenuView::releaseFocus()) {
            return;
        }
        requestOpen({argPage});
    }

    void BrowserView::openAfterHandoff(Page argPage, std::int64_t argRecord) {
        // The caller has already closed its own window and checked that it owned the keyboard.
        requestOpen({argPage, argRecord});
    }

    bool BrowserView::isPluginPagePath(const std::string& argPath) {
        // The server's own form (PluginManager::summaryOf): a plugin id, then plain segments without dot names.
        static const std::regex path(R"(^plugin/[a-z][a-z0-9]*(-[a-z0-9]+)*/web/([A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*)?$)");
        return argPath.size() <= 512 && std::regex_match(argPath, path);
    }

    void BrowserView::openPluginPage(const std::string& argPath) {
        // The Plugins window has already closed and released the keyboard.
        if (!isPluginPagePath(argPath)) {
            spdlog::warn("browser_open_refused reason=plugin_path");
            return;
        }
        requestOpen({Page::PLUGIN_PAGE, 0, argPath});
    }

    void BrowserView::requestOpen(Destination argPage) {
        // The menu that asked was focused with a pause. Its release may only take effect on a later
        // frame, so a short wait off the game thread asks the game thread to look again; it touches
        // no game object and ends as soon as the open was started, dropped or replaced. The check
        // queued last runs after the deadline and reports that the game did not come back in time.
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening server pages.", nullptr, false);
            return;
        }
        const auto ticket = pendingOpen.fetch_add(1) + 1;
        const auto deadline = std::chrono::steady_clock::now() + SETTLE_TIMEOUT;
        const auto origin = *session;
        try {
            std::thread([ticket, argPage, origin, deadline]() {
                while (pendingOpen.load() == ticket) {
                    std::this_thread::sleep_for(SETTLE_INTERVAL);
                    ViewSupport::onGameThread([ticket, argPage, origin, deadline]() { settleOpen(ticket, argPage, origin, deadline); });
                    if (std::chrono::steady_clock::now() >= deadline) {
                        break;
                    }
                }
            }).detach();
        } catch (const std::system_error&) {
            pendingOpen.fetch_add(1);
            spdlog::warn("browser_open_failed reason=thread_start");
            RE::SendHUDMessage::ShowHUDMessage("Server browser is unavailable.", nullptr, false);
        }
    }

    void BrowserView::settleOpen(std::uint64_t argTicket, Destination argPage, const LoadSession& argSession,
        std::chrono::steady_clock::time_point argDeadline) {
        // A newer request, a close or a load changed the ticket: this open is over. Every way out
        // below except waiting changes the ticket too, so the checks still queued do nothing.
        if (pendingOpen.load() != argTicket) {
            return;
        }
        // The clock decides first, so a check that waited in the queue never acts late.
        if (std::chrono::steady_clock::now() >= argDeadline) {
            pendingOpen.fetch_add(1);
            spdlog::warn("browser_open_dropped reason=release_not_settled");
            RE::SendHUDMessage::ShowHUDMessage("Server browser is unavailable.", nullptr, false);
            return;
        }
        // The game the menu was opened in must still be played; after a load nothing is said.
        if (!LoadEpoch::matches(argSession)) {
            pendingOpen.fetch_add(1);
            spdlog::info("browser_open_dropped reason=game_changed");
            return;
        }
        if (ViewSupport::isGameMenuBlocking() || isOtherWindowOpen()) {
            pendingOpen.fetch_add(1);
            spdlog::info("browser_open_dropped reason=menu_or_window_open");
            RE::SendHUDMessage::ShowHUDMessage("Server browser is unavailable.", nullptr, false);
            return;
        }
        // Still paused or focused: the next check looks again.
        auto* ui = RE::UI::GetSingleton();
        if ((ui && ui->GameIsPaused()) || (prisma && api(prisma)->HasAnyActiveFocus())) {
            return;
        }
        pendingOpen.fetch_add(1);
        open(argPage);
    }

    void BrowserView::open(Destination argPage) {
        UiHost::openWhenReady(view, []() { return compatible && generation == latestGeneration.load(); },
            [argPage]() { openReady(argPage); });
    }

    void BrowserView::openReady(Destination argPage) {
        // Recheck the opening conditions after the document has loaded.
        auto* ui = RE::UI::GetSingleton();
        if (!prisma || !view || !compatible || generation != latestGeneration.load() ||
            ViewSupport::isGameMenuBlocking() || (ui && ui->GameIsPaused()) || api(prisma)->HasAnyActiveFocus()) {
            RE::SendHUDMessage::ShowHUDMessage("Server browser is unavailable.", nullptr, false);
            return;
        }
        const auto current = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!current) {
            RE::SendHUDMessage::ShowHUDMessage("Load a game before opening server pages.", nullptr, false);
            return;
        }
        auto url = serverUrl(argPage.page);
        if (url.empty()) {
            RE::SendHUDMessage::ShowHUDMessage("Server browser needs a valid HTTP server address.", nullptr, false);
            return;
        }
        if (argPage.page == Page::PLAYER || argPage.page == Page::PLAYER_DIARY) {
            url += "&playthrough=" + current->playthroughId;
        }
        if (argPage.page == Page::NARRATOR_DIARY) {
            // The frame must see this exact game load, even if another client connects before it opens.
            url += "/" + current->playthroughId + "/" + current->sessionId;
        }
        if (argPage.page == Page::PLUGIN_PAGE) {
            if (!isPluginPagePath(argPage.pluginPath)) {
                return;
            }
            // chim_embed=1: the server draws the page without its own menus, as Server Plugins frames it.
            url += argPage.pluginPath + "?chim_embed=1";
        }
        if (argPage.record > 0 && (argPage.page == Page::NPCS || argPage.page == Page::PROFILES)) {
            url += (argPage.page == Page::NPCS ? "/" : "&profile=") + std::to_string(argPage.record);
        }
        ++opening;
        isOpen = true;
        api(prisma)->Show(view);
        if (!api(prisma)->Focus(view, true, false)) {
            close();
            return;
        }
        sendState("open", url);
    }

    void BrowserView::onCommand(std::string argJson, std::uint64_t argGeneration) {
        // Remote documents have no listener; local commands must still match this opening and page.
        const auto command = nlohmann::json::parse(argJson, nullptr, false);
        if (!isOpen || argGeneration != generation || argGeneration != latestGeneration.load() || !command.is_object() ||
            command.value("opening", nlohmann::json()) != std::to_string(opening)) {
            return;
        }
        if (command.value("action", nlohmann::json()) == "close") {
            close();
        }
    }

    void BrowserView::sendState(const char* argStatus, const std::string& argUrl) {
        // JSON carries the configured address as data, never as executable script.
        if (prisma && view && compatible && generation == latestGeneration.load()) {
            const auto state = nlohmann::json{{"opening", std::to_string(opening)}, {"status", argStatus}, {"url", argUrl}}.dump();
            api(prisma)->InteropCall(view, "chimBrowserSetState", state.c_str());
        }
    }

    void BrowserView::close() {
        // Clear the frame before hiding; a late command cannot close a subsequent opening. An open
        // still waiting for the game to run again is dropped too.
        sendState("closed");
        ++opening;
        pendingOpen.fetch_add(1);
        // The shell starts hidden. Avoid a synchronous VR focus query when there is no open to close.
        if (prisma && view && (isOpen || !REL::Module::IsVR())) {
            if (api(prisma)->HasFocus(view)) {
                api(prisma)->Unfocus(view);
            }
            api(prisma)->Hide(view);
        }
        isOpen = false;
    }

    void BrowserView::onGameEnding() {
        // Forced game transitions discard drafts. A submitted server write has its own outcome.
        close();
    }
}
