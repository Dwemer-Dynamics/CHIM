// Selects the host once, registers CHIM and its views, and manages pending opens on the game thread.
#include "ui/UiHostBridge.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "skyrim/GameTask.h"
#include "ui/ViewSupport.h"
#include <algorithm>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        // Oldest Magelight that has every call the bridge uses (page roots and content hit testing).
        constexpr std::uint32_t MIN_MAGELIGHT_VERSION = 10902;
        // Set once during data load, before the first view is created.
        bool openingPumpAvailable = false;
        constexpr auto MOD_ID = "CHIM";
        constexpr std::string_view PRISMA_FOCUS_MENU = "PrismaUI_FocusMenu";
        constexpr std::string_view MAGELIGHT_FOCUS_MENU = "MagelightFocus";

        // Returns argPath as UTF-8, the encoding Magelight takes every path in.
        std::string toUtf8(const std::filesystem::path& argPath) {
            const auto text = argPath.u8string();
            return std::string(reinterpret_cast<const char*>(text.data()), text.size());
        }
    }

    void* UiHost::request() {
        // Decided once. A Magelight too old for the bridge, or one that refuses CHIM, leaves PrismaUI.
        static void* const host = []() -> void* {
            if (const auto* api = ML::RequestApi4()) {
                if (api->hostVersionNumber < MIN_MAGELIGHT_VERSION) {
                    spdlog::warn("ui_host_skipped host=magelight version={} needs=1.9.2", api->hostVersion ? api->hostVersion : "?");
                } else {
                    // Keep the registered callback target alive for the rest of the session.
                    static MagelightBridge bridge;
                    if (bridge.start(api)) {
                        spdlog::info("ui_host host=magelight version={}", api->hostVersion ? api->hostVersion : "?");
                        return static_cast<PRISMA_UI_API::IVPrismaUI1*>(&bridge);
                    }
                }
            }
            void* prisma = PRISMA_UI_API::RequestPluginAPI(PRISMA_UI_API::InterfaceVersion::V1);
            spdlog::info("ui_host host={}", prisma ? "prismaui" : "none");
            return prisma;
        }();
        return host;
    }

    std::string_view UiHost::focusMenuName() {
        // Each host opens its own engine menu while a view has the focus.
        return MagelightBridge::current.load() ? MAGELIGHT_FOCUS_MENU : PRISMA_FOCUS_MENU;
    }

    bool UiHost::isMagelight() {
        return MagelightBridge::current.load() != nullptr;
    }

    // Registers CHIM with Magelight. False when Magelight refuses it; PrismaUI is then used instead.
    bool MagelightBridge::start(const ML::MagelightApi4* argApi) {
        api = argApi;
        ML::ModDesc desc{};
        desc.size = sizeof(desc);
        desc.modId = MOD_ID;
        desc.displayName = "CHIM";
        desc.minHostVersion = MIN_MAGELIGHT_VERSION;
        desc.callbackThread = ML::CallbackThread::GameThread;
        desc.onEvent = &MagelightBridge::onEvent;
        desc.user = this;
        if (const auto result = api->RegisterMod(&desc, &mod); result != ML::Result::Ok) {
            spdlog::warn("magelight_register_failed result={} reason={}", static_cast<int>(result), lastError());
            return false;
        }
        if (rendererDead) {
            api->UnregisterMod(mod);
            return false;
        }
        // The browser window frames the CHIM server's pages and the map loads its tiles, as on
        // PrismaUI. The server need not run on this machine, so any address is allowed.
        api->SetNetworkPolicy(mod, ML::NetworkPolicy::Any);
        wchar_t exe[MAX_PATH]{};
        GetModuleFileNameW(nullptr, exe, MAX_PATH);
        viewsFolder = std::filesystem::path(exe).parent_path() / L"Data" / L"PrismaUI" / L"views";
        // Pages read only their own folder unless told otherwise; the CHIM pages share theme and images.
        std::error_code error;
        if (const auto pages = viewsFolder / L"CHIM"; std::filesystem::is_directory(pages, error) &&
            api->AddPageRoot(mod, toUtf8(pages).c_str()) != ML::Result::Ok) {
            spdlog::warn("magelight_page_root_failed reason={}", lastError());
        }
        // The Plugins window shows a plugin's own in-game page from its mod folder, Data/CHIM/Plugins/<id>/ingame/.
        if (const auto plugins = viewsFolder.parent_path().parent_path() / L"CHIM" / L"Plugins"; std::filesystem::is_directory(plugins, error) &&
            api->AddPageRoot(mod, toUtf8(plugins).c_str()) != ML::Result::Ok) {
            spdlog::warn("magelight_page_root_failed folder=plugins reason={}", lastError());
        }
        current = this;
        otherHost = static_cast<PRISMA_UI_API::IVPrismaUI1*>(PRISMA_UI_API::RequestPluginAPI(PRISMA_UI_API::InterfaceVersion::V1));
        return true;
    }

    // Text of Magelight's last failure for CHIM, for the log.
    std::string MagelightBridge::lastError() const {
        const auto* text = api && mod ? api->GetLastErrorMessage(mod) : nullptr;
        return text ? text : "";
    }

    PrismaView MagelightBridge::CreateView(const char* argHtmlPath, PRISMA_UI_API::OnDomReadyCallback argOnDomReady) noexcept {
        // Keep frequent windows ready and let occasional tools load on their first opening.
        const auto path = toUtf8(viewsFolder / std::filesystem::path(argHtmlPath ? argHtmlPath : ""));
        const auto name = std::string(argHtmlPath ? argHtmlPath : "") + "#" + std::to_string(++createdViews);
        ML::ViewDesc desc{};
        desc.size = sizeof(desc);
        desc.name = name.c_str();
        desc.htmlPath = path.c_str();
        const std::string_view page(argHtmlPath ? argHtmlPath : "");
        const bool hud = page == "CHIM/status_hud.html";
        const bool popup = page == "CHIM/confirmation.html";
        const bool vr = REL::Module::IsVR();
        std::uint32_t idleMs = 0;
        if (page == "CHIM/diaries.html" || page == "CHIM/background_life.html" || page == "CHIM/browser.html" || page == "CHIM/plugins.html") {
            idleMs = 60000;
        } else if (page == "CHIM/utilities.html") {
            idleMs = 120000;
        } else if (page == "CHIM/config_manager.html") {
            idleMs = 180000;
        }

        // Only defer when a game task can complete or expire the opening.
        if (!openingPumpAvailable) {
            idleMs = 0;
        }
        desc.fullscreen = true;
        desc.startVisible = idleMs == 0;
        desc.layer = popup ? ML::Layer::Popup : ML::Layer::Panel;
        if (hud) {
            desc.layer = ML::Layer::Hud;
            desc.clickThrough = true;
        }
        bool needsSize = false;
        if (!vr) {
            // Use the initial device scale so no loaded document has to be rebuilt.
            std::int32_t width = 0;
            std::int32_t height = 0;
            api->GetDisplaySize(&width, &height);
            needsSize = width <= 0 || height <= 0;
            desc.uiScale = viewScale(width, height);
            if (hud && width > 0 && height > 0) {
                // The card is at most 280 CSS pixels wide. Keep the full height for long status lines.
                desc.fullscreen = false;
                desc.anchor = ML::Anchor::TopRight;
                desc.w = (std::min)(width, static_cast<int>(320 * desc.uiScale));
                desc.h = height;
            }
        }
        desc.onDomReady = &MagelightBridge::onDomReady;
        ML::ViewId view = 0;
        if (const auto result = api->CreateViewEx(mod, &desc, &view); result != ML::Result::Ok) {
            spdlog::error("magelight_view_create_failed path={} result={} reason={}", path, static_cast<int>(result), lastError());
            return 0;
        }
        {
            std::lock_guard lock(mutex);
            views[view].onDomReady = argOnDomReady;
            views[view].hidden = !desc.startVisible;
            views[view].needsSize = needsSize;
            views[view].hud = hud;
            views[view].directional = !vr && (page == "CHIM/master_menu.html" || page == "CHIM/chat.html" ||
                page == "CHIM/config_manager.html" || page == "CHIM/utilities.html" ||
                page == "CHIM/diaries.html" || page == "CHIM/background_life.html" || page == "CHIM/plugins.html");
        }
        if (idleMs != 0) {
            // A host that has already loaded the page still supports the same wake-up path.
            const auto defer = api->SetViewLoadOnShow(view, true);
            const auto idle = api->SetViewHibernate(view, idleMs);
            if (defer != ML::Result::Ok || idle != ML::Result::Ok) {
                spdlog::warn("ui_view_memory_policy_failed page={} defer={} idle={}", page,
                    static_cast<int>(defer), static_cast<int>(idle));
            }
        }
        if (vr) {
            // Keep passive information head locked. Interactive pages follow a moving player.
            ML::VRPlacementDesc placement{};
            placement.size = sizeof(placement);
            placement.mode = hud ? 0 : 3;
            placement.distanceMeters = 1.2F;
            placement.widthMeters = 1.6F;
            if (page == "CHIM/chat.html") {
                placement.heightOffset = -0.12F;
                placement.widthMeters = 1.35F;
            } else if (popup || page == "CHIM/interact.html") {
                placement.widthMeters = 1.15F;
            }
            if (!hud) {
                const auto& config = Config::get();
                placement.distanceMeters = config.vrPanelDistance;
                placement.widthMeters *= config.vrPanelScale;
                placement.heightOffset += config.vrPanelOffset;
                if (config.vrPlaceAtGaze && api->QueryCapability("vrGaze") == 1) {
                    placement.mode = 1;  // World locked until the next focus and recenter.
                    placement.flags = ML::kVRPlacementAtGaze;
                }
            }
            if (api->SetViewVRPlacement(view, &placement) != ML::Result::Ok) {
                spdlog::warn("ui_vr_placement_failed page={}", page);
            }
        } else if (!hud && api->QueryCapability("gamepad") == 1) {
            // Cursor mode reaches custom controls as well as standard buttons. B sends Escape.
            ML::GamepadConfig pad{};
            pad.size = sizeof(pad);
            pad.enabled = true;
            pad.style = ML::kGamepadStyleKeys;
            pad.allowCursor = true;
            pad.startInCursorMode = !popup;
            if (api->SetViewGamepad(view, &pad) != ML::Result::Ok) {
                spdlog::warn("ui_gamepad_unavailable page={}", page);
            }
        }
        if (hud) {
            return view;
        }
        // Only the small, frequently opened menu gets a warm texture. Leave sleeping tools cold.
        if (!vr && page == "CHIM/master_menu.html" && api->QueryCapability("prepaint") == 1) {
            api->SetViewPrepaint(view, true);
        }
        if (api->QueryCapability("sound") == 1) {
            api->SetViewSounds(view, "open", "close");
        }
        if (api->QueryCapability("cursorTint") == 1) {
            ML::CursorTint tint{};
            tint.size = sizeof(tint);
            tint.lit = 0xFFF3EAD6;
            tint.shade = 0xFFA28D69;
            tint.glow = 0xFFFFD989;
            tint.ink = 0xFF161513;
            api->SetViewCursorTint(view, &tint);
        }
        if (vr && api->QueryCapability("keyboardTheme") == 1) {
            ML::KeyboardTheme theme{};
            theme.size = sizeof(theme);
            theme.panel = 0xFF17191C;
            theme.panelBorder = 0xFF998862;
            theme.key = 0xFF24272B;
            theme.keyBorder = 0xFF665D4D;
            theme.keyHover = 0xFF434039;
            theme.text = 0xFFF3EAD6;
            theme.muted = 0xFFCCC2AD;
            theme.accent = 0xFFFFD989;
            api->SetViewKeyboardTheme(view, &theme);
        }
        // The pages handle Escape themselves (closing a dialog before the window), as on PrismaUI.
        api->SetEscapeCapture(view, true);
        setPointerThrough(view, true);
        return view;
    }

    // Only the root menu has a page that works without a loaded world.
    bool MagelightBridge::enableMainMenu(PrismaView argView) {
        return !REL::Module::IsVR() && api->QueryCapability("mainMenu") == 1 &&
            api->SetViewMainMenu(argView, true) == ML::Result::Ok;
    }

    // Use the normal CHIM opener after the host has released its launcher focus.
    void MagelightBridge::registerLauncher(PrismaView argView, void (*argOpen)(), void (*argToggle)()) {
        // The VR shortcut remains available even when the launcher entry is unsupported.
        bindVrShortcut(argView, UiHost::VrShortcut::Menu, argToggle);
        if (api->hostVersionNumber < 11100 || api->QueryCapability("launcher") != 1) {
            return;
        }
        const auto icon = toUtf8(viewsFolder / "CHIM" / "images" / "chim-icon.png");
        ML::LauncherEntryDesc entry{};
        entry.size = sizeof(entry);
        entry.title = "CHIM";
        entry.iconPath = icon.c_str();
        entry.open = [](ML::ViewId, void* argUser) {
            GameTask::run(reinterpret_cast<void (*)()>(argUser));
        };
        entry.user = reinterpret_cast<void*>(argOpen);
        if (api->SetViewLauncherEntry(argView, &entry) != ML::Result::Ok) {
            spdlog::warn("ui_launcher_failed reason={}", lastError());
        }
    }

    // Only the bridged root menu can appear before a game is loaded.
    bool UiHost::enableMainMenu(std::uint64_t argView) {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->enableMainMenu(argView);
    }

    void UiHost::registerLauncher(std::uint64_t argView, void (*argOpen)(), void (*argToggle)()) {
        // Older hosts keep the menu key and title buttons.
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->registerLauncher(argView, argOpen, argToggle);
        }
    }

    void UiHost::enableOpeningPump() {
        // GameEvents has installed either the player update or the input fallback.
        openingPumpAvailable = true;
    }

    bool UiHost::openingPending() {
        // The input thread can check this flag without touching game-thread window state.
        const auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->openingActive.load();
    }

    void UiHost::openWhenReady(std::uint64_t argView, bool (*argReady)(), std::function<void()> argOpen) {
        // The existing opener still checks focus, session and compatibility for both hosts.
        if (auto* bridge = MagelightBridge::current.load(); bridge && argView && openingPumpAvailable) {
            bridge->prepare(argView, argReady, std::move(argOpen));
        } else {
            argOpen();
        }
    }

    void UiHost::cancelOpening() {
        // Escape can arrive before the page has a document to receive it.
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->cancelRequested.store(true);
        }
    }

    void UiHost::pollOpening() {
        // No per-frame page work when there is no handoff.
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->pollOpening();
        }
    }

    // One interactive handoff at a time. Show starts a lazy load or wakes a sleeping page.
    void MagelightBridge::prepare(PrismaView argView, bool (*argReady)(), std::function<void()> argOpen) {
        if (rendererDead) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM windows are unavailable until restart.", nullptr, false);
            return;
        }
        if (pending.view) {
            const bool repeated = pending.view == argView;
            Hide(pending.view);
            pending = {};
            openingActive = false;
            if (repeated) {
                return;
            }
        }
        const auto epoch = LoadEpoch::ready();
        if (!epoch || HasAnyActiveFocus() || ViewSupport::isGameMenuBlocking()) {
            return;
        }
        pending = {argView, epoch, ++nextTicket, std::chrono::steady_clock::now() + std::chrono::seconds(5),
            argReady, std::move(argOpen)};
        openingActive = true;
        cancelRequested.store(false);
        waitingTicket.store(pending.ticket);
        Show(argView);
        // A previously compatible document may have hibernated. Wait for a response from the
        // current page as well as its owner's generation and version checks before taking focus.
        const auto answered = [](ML::ViewId, const char* argResult, const char* argError, void* argUser) {
            if (auto* bridge = current.load(); bridge && argResult && *argResult && (!argError || !*argError)) {
                // An older answer must never overwrite a newer window's acknowledgement.
                auto expected = reinterpret_cast<std::uintptr_t>(argUser);
                bridge->waitingTicket.compare_exchange_strong(expected, 0);
            }
        };
        if (api->EvalJS(argView, "1", answered, reinterpret_cast<void*>(pending.ticket)) != ML::Result::Ok) {
            Hide(argView);
            pending = {};
            openingActive = false;
            RE::SendHUDMessage::ShowHUDMessage("CHIM could not load the window.", nullptr, false);
        }
    }

    // Run from the player update or the fallback game task. Never block a UI callback or hold focus while waiting.
    void MagelightBridge::pollOpening() {
        if (!pending.view) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        const bool expired = std::chrono::steady_clock::now() >= pending.deadline;
        const bool cancelled = cancelRequested.load() || !LoadEpoch::isReady(pending.epoch) ||
            ViewSupport::isGameMenuBlocking() ||
            (ui && ui->GameIsPaused()) || HasAnyActiveFocus();
        if (!expired && !cancelled && (waitingTicket.load() != 0 || !pending.ready())) {
            return;
        }
        openingActive = false;
        // Clear the pending slot before the continuation can request another window.
        auto opening = std::exchange(pending, PendingOpen{});
        Hide(opening.view);
        if (!cancelled && !expired) {
            opening.open();
        } else if (!cancelled) {
            RE::SendHUDMessage::ShowHUDMessage("CHIM window did not finish loading.", nullptr, false);
        }
    }
}
