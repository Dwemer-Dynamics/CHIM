// Host choice and the Magelight bridge. See UiHost.h. Both SDK headers need <Windows.h> with the Unicode
// API, so they are only included in source files.

#include "ui/UiHost.h"
#include "ui/ViewSupport.h"
#include "core/LoadEpoch.h"
#include "core/Config.h"
#include "skyrim/Papyrus.h"
#include "features/vision/WindowCapture.h"
#include <array>
#include "skyrim/GameTask.h"

#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>

#include "ui/MagelightUI_API.h"
#include "ui/PrismaUI_API.h"

#include <algorithm>
#include <atomic>
#include <chrono>
#include <filesystem>
#include <format>
#include <memory>
#include <mutex>
#include <string>
#include <unordered_map>
#include <utility>
#include <vector>

namespace chim {
    namespace {
        namespace ML = MAGELIGHT_API;

        // Oldest Magelight that has every call the bridge uses (page roots and content hit testing).
        constexpr std::uint32_t MIN_MAGELIGHT_VERSION = 10902;
        // Set once during data load, before the first view is created.
        bool openingPumpAvailable = false;

        // Some hosts have no backbuffer at registration time. Use the same scale on first show.
        float displayScale(std::int32_t argWidth, std::int32_t argHeight) {
            if (argHeight >= 2160 && argWidth >= 2240) {
                return 1.75F;
            }
            if (argHeight >= 1440 && argWidth >= 1600) {
                return 1.25F;
            }
            return 1.0F;
        }

        // The player's Menu Scale as a factor (1 to 2). An unreadable setting keeps the normal size.
        float menuScale() {
            const float percent = Papyrus::uiScale();
            if (!(percent >= 100.0F)) {
                return 1.0F;
            }
            return (std::min)(percent, 200.0F) / 100.0F;
        }

        // The bridged host's device scale for a view: the resolution's size times the Menu Scale, within the
        // 1 to 3 it accepts.
        float viewScale(std::int32_t argWidth, std::int32_t argHeight) {
            return std::clamp(displayScale(argWidth, argHeight) * menuScale(), 1.0F, 3.0F);
        }

        // Pages of the other host that have reported a document, so a Menu Scale change can zoom them again.
        std::mutex                 prismaPagesMutex;
        std::vector<std::uint64_t> prismaPages;

        // Sets argView's page zoom on the other host (game thread). A new document has no zoom, so the normal
        // size needs no script there; a live change back to 100% clears the zoom it set.
        void zoomPrismaPage(std::uint64_t argView, bool argLiveChange) {
            auto* prisma = static_cast<PRISMA_UI_API::IVPrismaUI1*>(UiHost::request());
            const float scale = menuScale();
            if (!prisma || !prisma->IsValid(argView) || (scale == 1.0F && !argLiveChange)) {
                return;
            }
            const auto zoom = scale == 1.0F ? std::string() : std::format("{:.2f}", scale);
            const auto script = std::format("document.documentElement.style.zoom = '{}';", zoom);
            prisma->Invoke(argView, script.c_str());
            spdlog::info("ui_scale_applied host=prismaui view={} scale={:.2f}", argView, scale);
        }

        constexpr auto MOD_ID = "CHIM";
        constexpr std::string_view PRISMA_FOCUS_MENU = "PrismaUI_FocusMenu";
        constexpr std::string_view MAGELIGHT_FOCUS_MENU = "MagelightFocus";

        // SKSEVR holds its queue lock while a game task can be waiting on PrismaUI. The UI thread
        // must be free to answer that call, even when it has another callback ready to post.
        class VrViewPosts {
        public:
            // One outstanding post covers the whole batch. Never wait for SKSE under this mutex.
            void enqueue(std::function<void()> argWork) {
                std::lock_guard lock(mutex);
                if (pending.size() >= MAX_PENDING) {
                    spdlog::warn("vr_view_post_refused reason=queue_full");
                    return;
                }
                pending.push_back(std::move(argWork));
                if (pending.size() == 1 && !TrySubmitThreadpoolCallback(post, this, nullptr)) {
                    pending.clear();
                    spdlog::error("vr_view_post_refused reason=worker_unavailable");
                }
            }

        private:
            // Only the Windows worker may block adding the task. All game and view access stays
            // inside SKSE's normal dispatch, with the original order and no lock held by CHIM.
            static void CALLBACK post(PTP_CALLBACK_INSTANCE, void* argContext) {
                auto* queue = static_cast<VrViewPosts*>(argContext);
                const auto* tasks = SKSE::GetTaskInterface();
                if (!tasks) {
                    std::lock_guard lock(queue->mutex);
                    queue->pending.clear();
                    spdlog::error("vr_view_post_refused reason=tasks_unavailable");
                    return;
                }
                GameTask::add(tasks, [queue]() {
                    std::vector<std::function<void()>> batch;
                    {
                        std::lock_guard lock(queue->mutex);
                        batch.swap(queue->pending);
                    }
                    for (const auto& work : batch) {
                        work();
                    }
                });
            }

            static constexpr std::size_t MAX_PENDING = 256;
            std::mutex mutex;
            std::vector<std::function<void()>> pending;
        };

        // True while Magelight runs one of the bridge's page callbacks on this thread.
        thread_local bool inPageCallback = false;

        // Marks the current thread as running a page callback for the lifetime of the object.
        class PageCallbackScope {
        public:
            PageCallbackScope() : outer(inPageCallback) {
                inPageCallback = true;
            }
            ~PageCallbackScope() {
                inPageCallback = outer;
            }
            PageCallbackScope(const PageCallbackScope&) = delete;
            PageCallbackScope& operator=(const PageCallbackScope&) = delete;

        private:
            bool outer;
        };

        // Returns argPath as UTF-8, the encoding Magelight takes every path in.
        std::string toUtf8(const std::filesystem::path& argPath) {
            const auto text = argPath.u8string();
            return std::string(reinterpret_cast<const char*>(text.data()), text.size());
        }

        // Offers PrismaUI's view interface on top of Magelight, so the views need no second code path.
        // Pages share their existing assets. Only one interactive view holds the host's UI mode.
        class MagelightBridge : public PRISMA_UI_API::IVPrismaUI1 {
        public:
            // Registers CHIM with Magelight. False when Magelight refuses it; PrismaUI is then used instead.
            bool start(const ML::MagelightApi4* argApi) {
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

            // Records what to run when Magelight ends argView's focus by itself.
            void setFocusLostHandler(PrismaView argView, void (*argHandler)()) {
                std::lock_guard lock(mutex);
                views[argView].onFocusLost = argHandler;
            }

            // Queues argWork for the game thread through Magelight, which is safe inside its callbacks.
            bool post(std::function<void()>& argWork) {
                auto box = std::make_unique<std::function<void()>>(std::move(argWork));
                const auto run = [](void* argUser) {
                    const std::unique_ptr<std::function<void()>> work(static_cast<std::function<void()>*>(argUser));
                    GameTask::run(*work);
                };
                if (api->PostGameTask(run, box.get()) != ML::Result::Ok) {
                    argWork = std::move(*box);
                    return false;
                }
                box.release();
                return true;
            }

            PrismaView CreateView(const char* argHtmlPath, PRISMA_UI_API::OnDomReadyCallback argOnDomReady) noexcept override {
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

            void Invoke(PrismaView argView, const char* argScript, PRISMA_UI_API::JSCallback argCallback) noexcept override {
                // EvalJS answers on the game thread, like an event; PrismaUI answered on its own thread.
                if (rendererDead) {
                    return;
                }
                if (!argCallback) {
                    api->InvokeJS(argView, argScript);
                    return;
                }
                api->EvalJS(argView, argScript, &MagelightBridge::onScriptResult, reinterpret_cast<void*>(argCallback));
            }

            void InteropCall(PrismaView argView, const char* argFunctionName, const char* argArgument) noexcept override {
                // Same name and behaviour on both hosts: calls window.<name>(argument).
                if (!rendererDead) {
                    api->InteropCall(argView, argFunctionName, argArgument);
                }
            }

            void RegisterJSListener(PrismaView argView, const char* argFunctionName, PRISMA_UI_API::JSListenerCallback argCallback) noexcept override {
                // Installs the same window.<name>(argument) global the page already calls.
                api->RegisterJSListenerEx(argView, argFunctionName, &MagelightBridge::onPageCall, reinterpret_cast<void*>(argCallback));
            }

            bool HasFocus(PrismaView argView) noexcept override {
                // Counts a request Magelight has not entered yet, as PrismaUI reports focus at once.
                if (!argView || focused.load() != argView || rendererDead) {
                    return false;
                }
                const auto owner = api->GetUIModeOwner();
                if (!owner) {
                    return entered.load() != argView;  // Only count an entry still in flight.
                }
                if (owner != mod) {
                    return false;
                }
                return api->hostVersionNumber < 11000 || api->QueryCapability("uiModeView") != 1 ||
                    api->GetUIModeView() == argView;
            }

            bool Focus(PrismaView argView, bool argPauseGame, bool) noexcept override {
                // Magelight always manages its own focus menu, so there is nothing to disable. The view is
                // raised first so it takes the pointer above any other CHIM view that is shown. Reclaim keeps
                // the mode when another CHIM window released it a moment ago and has not been processed yet.
                if (rendererDead || !api->IsViewValid(argView)) {
                    return false;
                }
                api->RaiseView(argView);
                const auto flags = (argPauseGame ? ML::kUIModeFlagPause : ML::kUIModeFlagNone) | ML::kUIModeFlagReclaim;
                if (const auto result = api->RequestUIMode(argView, flags); result != ML::Result::Ok) {
                    spdlog::warn("magelight_focus_refused view={} result={} reason={}", argView, static_cast<int>(result), lastError());
                    return false;
                }
                if (REL::Module::IsVR() && api->RecenterVRView(argView) != ML::Result::Ok) {
                    spdlog::warn("ui_vr_recenter_failed view={}", argView);
                }
                entered = 0;
                focused = argView;
                setPointerThrough(argView, false);
                return true;
            }

            void Unfocus(PrismaView argView) noexcept override {
                // An entry Magelight has not run yet is withdrawn; one that has run is released.
                auto expected = argView;
                if (argView == 0 || !focused.compare_exchange_strong(expected, 0)) {
                    return;
                }
                setPointerThrough(argView, true);
                api->CancelUIModeRequest(mod);
                api->ReleaseUIMode(mod);
            }

            void Show(PrismaView argView) noexcept override {
                // A zero-sized display at startup must not leave every window at the fallback scale.
                if (rendererDead) {
                    return;
                }
                resizeView(argView);
                api->ShowView(argView, true);
                setHidden(argView, false);
            }

            // Apply a new backbuffer size without showing hidden pages or rebuilding their documents.
            void resizeView(PrismaView argView) {
                bool needsSize = false;
                bool hud = false;
                {
                    std::lock_guard lock(mutex);
                    if (const auto it = views.find(argView); it != views.end()) {
                        needsSize = it->second.needsSize;
                        hud = it->second.hud;
                    }
                }
                if (needsSize) {
                    std::int32_t width = 0;
                    std::int32_t height = 0;
                    api->GetDisplaySize(&width, &height);
                    const float scale = viewScale(width, height);
                    if (width > 0 && height > 0 && api->SetViewScale(argView, scale) == ML::Result::Ok) {
                        if (hud) {
                            const int strip = (std::min)(width, static_cast<int>(320 * scale));
                            api->SetViewBounds(argView, width - strip, 0, strip, height);
                        }
                        std::lock_guard lock(mutex);
                        if (const auto it = views.find(argView); it != views.end()) {
                            it->second.needsSize = false;
                        }
                    }
                }
            }

            // Rescales every view to the current display size and Menu Scale (game thread). With argRebuild, a
            // hidden page that refuses the new scale is reloaded at it instead. A shown page is never reloaded,
            // so an open window and its text field keep their state; it retries when it is next shown.
            void rescaleViews(bool argRebuild) {
                if (rendererDead) {
                    return;
                }
                struct Change {
                    PrismaView view;
                    bool       hidden;
                    bool       hud;
                };
                std::vector<Change> changes;
                {
                    std::lock_guard lock(mutex);
                    for (auto& [id, state] : views) {
                        state.needsSize = true;
                        changes.push_back({id, state.hidden, state.hud});
                    }
                }
                std::int32_t width = 0;
                std::int32_t height = 0;
                api->GetDisplaySize(&width, &height);
                for (const auto& change : changes) {
                    resizeView(change.view);
                    // The HUD strip also needs its bounds, which only resizeView sets; it retries on show.
                    if (!argRebuild || !change.hidden || change.hud || width <= 0 || height <= 0) {
                        continue;
                    }
                    bool refused = false;
                    {
                        std::lock_guard lock(mutex);
                        if (const auto it = views.find(change.view); it != views.end()) {
                            refused = it->second.needsSize;
                        }
                    }
                    if (!refused) {
                        continue;
                    }
                    if (api->QueryCapability("rebuildscale") != 1 ||
                        api->RebuildViewAtScale(change.view, viewScale(width, height)) != ML::Result::Ok) {
                        spdlog::warn("ui_scale_failed view={} reason={}", change.view, lastError());
                        continue;
                    }
                    std::lock_guard lock(mutex);
                    if (const auto it = views.find(change.view); it != views.end()) {
                        it->second.needsSize = false;
                    }
                }
                spdlog::info("ui_scale_applied host=magelight scale={:.2f} views={}", viewScale(width, height), changes.size());
            }

            void Hide(PrismaView argView) noexcept override {
                // A hidden Magelight page pauses its animations until it is shown again.
                if (!rendererDead) {
                    api->ShowView(argView, false);
                }
                setHidden(argView, true);
            }

            bool IsHidden(PrismaView argView) noexcept override {
                // Unknown views count as hidden.
                std::lock_guard lock(mutex);
                const auto found = views.find(argView);
                return rendererDead || found == views.end() || found->second.hidden;
            }

            int GetScrollingPixelSize(PrismaView argView) noexcept override {
                // Magelight cannot be asked, so the last value set here is returned.
                std::lock_guard lock(mutex);
                const auto found = views.find(argView);
                return found == views.end() ? DEFAULT_SCROLL_STEP : found->second.scrollStep;
            }

            void SetScrollingPixelSize(PrismaView argView, int argPixelSize) noexcept override {
                // Pixels per mouse wheel notch.
                api->SetScrollStep(argView, argPixelSize);
                std::lock_guard lock(mutex);
                views[argView].scrollStep = argPixelSize;
            }

            bool IsValid(PrismaView argView) noexcept override {
                // True while the view exists.
                return !rendererDead && argView != 0 && api->IsViewValid(argView);
            }

            void Destroy(PrismaView argView) noexcept override {
                // Magelight refuses to destroy the view holding UI mode, so it gives the focus back first.
                Unfocus(argView);
                api->DestroyView(argView);
                std::lock_guard lock(mutex);
                views.erase(argView);
            }

            void SetOrder(PrismaView argView, int argOrder) noexcept override {
                // Magelight orders views within their layer from 0 up; PrismaUI's negative order means lowest.
                api->SetViewOrder(argView, static_cast<std::uint64_t>((std::max)(argOrder, 0)));
            }

            int GetOrder(PrismaView argView) noexcept override {
                // 0 when Magelight cannot answer.
                std::uint64_t order = 0;
                api->GetViewOrder(argView, &order);
                return static_cast<int>(order);
            }

            void CreateInspectorView(PrismaView) noexcept override {
                // Magelight creates its inspector when it is first shown.
            }

            void SetInspectorVisibility(PrismaView argView, bool argVisible) noexcept override {
                // Shows or hides Magelight's page inspector.
                api->ShowInspector(argView, argVisible);
            }

            bool IsInspectorVisible(PrismaView argView) noexcept override {
                // False when Magelight cannot answer.
                bool visible = false;
                api->IsInspectorVisible(argView, &visible);
                return visible;
            }

            void SetInspectorBounds(PrismaView, float, float, unsigned int, unsigned int) noexcept override {
                // Magelight places its inspector itself.
            }

            bool HasAnyActiveFocus() noexcept override {
                // Neither host sees the other's focus, so PrismaUI is asked too when it is also installed.
                return focused.load() != 0 || api->IsUIModeActive() || (otherHost && otherHost->HasAnyActiveFocus());
            }

            // Eight 192 x 256 textures use at most 1.5 MiB of pixel data. Only the game thread touches them.
            struct Portrait {
                ML::ImageId texture = 0;
                std::string image;
                std::uint32_t handle = 0;
                std::uint64_t epoch = 0;
            };
            std::array<Portrait, 8> portraits{};
            std::size_t nextPortrait = 0;

            bool supportsPortraits() const {
                return !rendererDead && !REL::Module::IsVR() && api->QueryCapability("textureImage") == 1 &&
                    api->IsGpuAccelerated();
            }

            const char* portraitUrl(ML::ImageId argId) const {
                return rendererDead ? nullptr : api->ImageUrl(argId);
            }

            void clearPortraits() {
                for (auto& portrait : portraits) {
                    if (portrait.texture) {
                        api->UnregisterImage(portrait.texture);
                    }
                    portrait = {};
                }
                nextPortrait = 0;
            }

            // Never associate a frame with a name alone. The server must have accepted that exact image.
            void updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels) {
                if (!argHandle || !LoadEpoch::ready() || !supportsPortraits()) {
                    return;
                }
                auto slot = portraits.size();
                for (std::size_t i = 0; i < portraits.size(); ++i) {
                    if (portraits[i].handle == argHandle) {
                        slot = i;
                        portraits[i].handle = 0;
                        portraits[i].image.clear();
                        break;
                    }
                }
                if (argImage.size() != 36 || argPixels.bytes.empty()) {
                    return;
                }
                auto* renderer = RE::BSGraphics::Renderer::GetRendererDataSingleton();
                auto resource = makePortraitTexture(renderer ? renderer->forwarder : nullptr, argPixels);
                if (!resource) {
                    return;
                }
                if (slot == portraits.size()) {
                    slot = nextPortrait++ % portraits.size();
                }
                auto& portrait = portraits[slot];
                if (portrait.texture) {
                    api->UpdateTextureImage(portrait.texture, resource.get());
                    api->InvalidateImage(portrait.texture);
                } else {
                    const auto name = "portrait" + std::to_string(slot);
                    if (api->RegisterTextureImageEx(mod, name.c_str(), resource.get(), PortraitPixels::WIDTH,
                        PortraitPixels::HEIGHT, &portrait.texture) != ML::Result::Ok) {
                        return;
                    }
                }
                portrait.image = argImage;
                portrait.handle = argHandle;
                portrait.epoch = LoadEpoch::ready();
            }

            // Only the root menu has a page that works without a loaded world.
            bool enableMainMenu(PrismaView argView) {
                return !REL::Module::IsVR() && api->QueryCapability("mainMenu") == 1 &&
                    api->SetViewMainMenu(argView, true) == ML::Result::Ok;
            }

            // Capability check on the game thread for the status page.
            bool supportsVr() const { return api && api->QueryCapability("vr") == 1; }

            void bindVrShortcut(PrismaView argView, UiHost::VrShortcut argShortcut, void (*argToggle)()) {
                if (!REL::Module::IsVR() || api->QueryCapability("vr") != 1) {
                    return;
                }
                const auto& config = Config::get();
                if ((argShortcut == UiHost::VrShortcut::Menu && !config.vrMenuChord) ||
                    (argShortcut == UiHost::VrShortcut::Chat && !config.vrChatChord) ||
                    (argShortcut == UiHost::VrShortcut::Utilities && !config.vrUtilitiesChord)) {
                    return;
                }
                ML::VRHotkeyDesc chord{};
                chord.size = sizeof(chord);
                chord.hand = argShortcut == UiHost::VrShortcut::Chat ? 2 : 1;
                chord.modifier = ML::kVRButtonGrip;
                chord.button = argShortcut == UiHost::VrShortcut::Utilities ? ML::kVRButtonA : ML::kVRButtonStickClick;
                const auto pressed = [](ML::ViewId argId, void* argUser) {
                    const PageCallbackScope scope;
                    const auto epoch = LoadEpoch::ready();
                    if (epoch) {
                        UiHost::postFromPageCallback([epoch, argId, argUser]() {
                            auto* bridge = current.load();
                            if (bridge && bridge->IsValid(argId) && LoadEpoch::isReady(epoch) &&
                                !UiHost::openingPending() && !ViewSupport::isGameMenuBlocking() &&
                                (!bridge->HasAnyActiveFocus() || bridge->HasFocus(argId))) {
                                reinterpret_cast<void (*)()>(argUser)();
                            }
                        });
                    }
                };
                if (api->BindVRHotkeyCallback(argView, &chord, pressed, reinterpret_cast<void*>(argToggle)) != ML::Result::Ok) {
                    spdlog::warn("ui_vr_chord_unavailable view={}", argView);
                }
            }

            // Use the normal CHIM opener after the host has released its launcher focus.
            void registerLauncher(PrismaView argView, void (*argOpen)(), void (*argToggle)()) {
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

            bool supportsGamepad(PrismaView argView) const {
                // Preserve the existing fallback when controller handling is disabled or disconnected.
                ML::GamepadState state{};
                state.size = sizeof(state);
                return api->QueryCapability("gamepad") == 1 &&
                    api->GetViewGamepadState(argView, &state) == ML::Result::Ok && state.enabled && state.connected;
            }

            // One interactive handoff at a time. Show starts a lazy load or wakes a sleeping page.
            void prepare(PrismaView argView, bool (*argReady)(), std::function<void()> argOpen) {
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
            void pollOpening() {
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
                auto opening = std::exchange(pending, PendingOpen{});
                Hide(opening.view);
                if (!cancelled && !expired) {
                    opening.open();
                } else if (!cancelled) {
                    RE::SendHUDMessage::ShowHUDMessage("CHIM window did not finish loading.", nullptr, false);
                }
            }

            // The input handler only signals cancellation. All view calls stay on the game thread.
            std::atomic<bool> cancelRequested{false};
            std::atomic<bool> openingActive{false};

            // The bridge in use, set once start() succeeded; null while PrismaUI (or nothing) is the host.
            static inline std::atomic<MagelightBridge*> current{nullptr};

        private:
            static constexpr int DEFAULT_SCROLL_STEP = 40;

            // What the bridge keeps per view.
            struct ViewState {
                PRISMA_UI_API::OnDomReadyCallback onDomReady = nullptr;
                void (*onFocusLost)() = nullptr;
                bool directional = false;
                bool retrying = false;
                bool hidden = false;
                bool needsSize = false;
                bool hud = false;
                int scrollStep = DEFAULT_SCROLL_STEP;
            };

            // Text of Magelight's last failure for CHIM, for the log.
            std::string lastError() const {
                const auto* text = api && mod ? api->GetLastErrorMessage(mod) : nullptr;
                return text ? text : "";
            }

            void setHidden(PrismaView argView, bool argHidden) {
                // Called by Show and Hide only.
                std::lock_guard lock(mutex);
                views[argView].hidden = argHidden;
            }

            void setPointerThrough(PrismaView argView, bool argThrough) {
                // A shown CHIM page without focus (the closed chat, the info HUD) lets the pointer reach any
                // window beneath its empty parts, so it never covers another mod's window. With the focus it
                // takes the whole screen, as on PrismaUI.
                if (api->QueryCapability("hitTest") == 1) {
                    api->SetViewHitTest(argView, argThrough ? ML::kHitTestContent : ML::kHitTestRect);
                }
            }

            // Page loaded (Magelight's page thread). Calls the view's PrismaUI callback there, as PrismaUI did.
            // Magelight's DOM ready carries no user pointer, so the one bridge is found through current.
            static void onDomReady(ML::ViewId argView) {
                auto* self = current.load();
                if (!self) {
                    return;
                }
                PRISMA_UI_API::OnDomReadyCallback callback = nullptr;
                bool directional = false;
                {
                    std::lock_guard lock(self->mutex);
                    if (const auto found = self->views.find(argView); found != self->views.end()) {
                        directional = found->second.directional;
                        found->second.retrying = false;
                        callback = found->second.onDomReady;
                    }
                }
                // An older page or a missing helper must retain keyboard emulation and cursor input.
                if (directional && self->api->QueryCapability("gamepad") == 1) {
                    self->api->EvalJS(argView, "window.chimPadReady === true ? 'ready' : ''",
                        [](ML::ViewId argId, const char* argValue, const char* argError, void*) {
                            auto* bridge = current.load();
                            if (!bridge || bridge->rendererDead || !bridge->IsValid(argId)) {
                                return;
                            }
                            const bool ready = argValue && (!argError || !*argError) && std::string_view(argValue) == "ready";
                            ML::GamepadConfig pad{};
                            pad.size = sizeof(pad);
                            pad.enabled = true;
                            pad.style = ready ? ML::kGamepadStyleNavigation : ML::kGamepadStyleKeys;
                            pad.startInCursorMode = !ready;
                            pad.allowCursor = true;
                            if (bridge->api->SetViewGamepad(argId, &pad) != ML::Result::Ok) {
                                spdlog::warn("ui_directional_input_unavailable view={}", argId);
                            }
                        }, nullptr);
                }
                if (callback) {
                    const PageCallbackScope scope;
                    callback(argView);
                }
            }

            // A page called a registered window function (Magelight's page thread).
            static void onPageCall(ML::ViewId, const char* argArgument, void* argUser) {
                const PageCallbackScope scope;
                reinterpret_cast<PRISMA_UI_API::JSListenerCallback>(argUser)(argArgument ? argArgument : "");
            }

            // An Invoke script finished (game thread). A script error is logged and reported as its text.
            static void onScriptResult(ML::ViewId argView, const char* argResult, const char* argException, void* argUser) {
                if (argException && *argException) {
                    spdlog::warn("ui_script_failed view={}", argView);
                }
                reinterpret_cast<PRISMA_UI_API::JSCallback>(argUser)(argResult ? argResult : "");
            }

            // Magelight events (game thread). A focus CHIM did not give up itself ended, so the view is told.
            static void onEvent(const ML::EventData* argEvent, void* argUser) {
                auto* self = static_cast<MagelightBridge*>(argUser);
                if (!argEvent || !self) {
                    return;
                }
                if (self->rendererDead) {
                    return;
                }
                const auto type = argEvent->type;
                const auto view = argEvent->view;
                if (type == ML::Event::ConsoleMessage) {
                    // Console payloads and URLs can contain private server or dialogue data.
                    if (argEvent->x == 2) {
                        spdlog::warn("ui_page_error view={} line={}", view, argEvent->y);
                    }
                    return;
                }
                if (type == ML::Event::DisplayResized && !REL::Module::IsVR()) {
                    self->rescaleViews(false);
                    return;
                }
                const bool dead = type == ML::Event::RenderDead;
                const bool failed = type == ML::Event::ViewLoadFailed;
                if (dead || failed) {
                    self->rendererDead = dead;
                    spdlog::warn("ui_unavailable event={} view={}", static_cast<int>(type), view);
                    if (self->pending.view && (dead || view == self->pending.view)) {
                        self->Hide(self->pending.view);
                        self->pending = {};
                        self->openingActive = false;
                        RE::SendHUDMessage::ShowHUDMessage("CHIM could not load the window.", nullptr, false);
                    }
                    if (failed) {
                        // Retry once per failed document. Never replay the player's command.
                        bool retry = false;
                        {
                            std::lock_guard lock(self->mutex);
                            if (auto it = self->views.find(view); it != self->views.end()) {
                                retry = !std::exchange(it->second.retrying, true);
                            }
                        }
                        if (retry && self->api->ReloadView(view) != ML::Result::Ok) {
                            spdlog::warn("ui_reload_refused view={}", view);
                        }
                    }
                }
                if (type == ML::Event::UIModeEntered) {
                    const auto requested = self->focused.load();
                    if (!requested) {
                        // An entry that ran after CHIM already closed its window.
                        self->api->ReleaseUIMode(self->mod);
                    } else if (requested == view) {
                        self->entered = view;
                    }
                    return;
                }
                if (!dead && !failed && type != ML::Event::UIModeExited && type != ML::Event::UIModeRefused) {
                    return;
                }
                auto lost = dead || !view ? self->focused.load() : view;
                if (lost == 0 || !self->focused.compare_exchange_strong(lost, 0)) {
                    return;
                }
                if (failed) {
                    self->api->CancelUIModeRequest(self->mod);
                    self->api->ReleaseUIMode(self->mod);
                }
                if (!dead) {
                    self->setPointerThrough(lost, true);
                }
                void (*handler)() = nullptr;
                {
                    std::lock_guard lock(self->mutex);
                    if (const auto found = self->views.find(lost); found != self->views.end()) {
                        handler = found->second.onFocusLost;
                    }
                }
                spdlog::info("ui_focus_lost view={} event={}", lost, static_cast<int>(type));
                if (handler) {
                    GameTask::run(handler);
                }
            }

            // Only the game thread owns the continuation. A page response carries no engine pointers.
            struct PendingOpen {
                PrismaView view = 0;
                std::uint64_t epoch = 0;
                std::uintptr_t ticket = 0;
                std::chrono::steady_clock::time_point deadline{};
                bool (*ready)() = nullptr;
                std::function<void()> open;
            };
            PendingOpen pending;
            std::uintptr_t nextTicket = 0;
            std::atomic<std::uintptr_t> waitingTicket{0};

            const ML::MagelightApi4*        api = nullptr;
            ML::ModId                       mod = 0;
            std::filesystem::path           viewsFolder;
            PRISMA_UI_API::IVPrismaUI1*     otherHost = nullptr;
            std::atomic<PrismaView>         focused{0};
            std::atomic<PrismaView>         entered{0};
            std::atomic<bool>               rendererDead{false};
            std::uint32_t                   createdViews = 0;
            std::mutex                      mutex;
            std::unordered_map<PrismaView, ViewState> views;

        };
    }

    void* UiHost::request() {
        // Decided once. A Magelight too old for the bridge, or one that refuses CHIM, leaves PrismaUI.
        static void* const host = []() -> void* {
            if (const auto* api = ML::RequestApi4()) {
                if (api->hostVersionNumber < MIN_MAGELIGHT_VERSION) {
                    spdlog::warn("ui_host_skipped host=magelight version={} needs=1.9.2", api->hostVersion ? api->hostVersion : "?");
                } else {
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

    bool UiHost::supportsPortraits() {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->supportsPortraits();
    }

    void UiHost::updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels) {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->updatePortrait(argHandle, argImage, argPixels);
        }
    }

    std::string UiHost::portraitFor(std::string_view argImage, std::uint32_t argHandle) {
        auto* bridge = MagelightBridge::current.load();
        if (bridge && (argHandle || !argImage.empty())) {
            for (const auto& portrait : bridge->portraits) {
                if (portrait.texture && portrait.handle && LoadEpoch::isReady(portrait.epoch) &&
                    (argHandle ? portrait.handle == argHandle : portrait.image == argImage)) {
                    const auto* url = bridge->portraitUrl(portrait.texture);
                    return url ? url : "";
                }
            }
        }
        return {};
    }

    void UiHost::clearPortraits() {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->clearPortraits();
        }
    }

    bool UiHost::enableMainMenu(std::uint64_t argView) {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->enableMainMenu(argView);
    }

    bool UiHost::supportsVr() {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->supportsVr();
    }

    void UiHost::bindVrShortcut(std::uint64_t argView, VrShortcut argShortcut, void (*argToggle)()) {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->bindVrShortcut(argView, argShortcut, argToggle);
        }
    }

    void UiHost::registerLauncher(std::uint64_t argView, void (*argOpen)(), void (*argToggle)()) {
        // Older hosts keep the menu key and title buttons.
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->registerLauncher(argView, argOpen, argToggle);
        }
    }

    bool UiHost::supportsGamepad(std::uint64_t argView) {
        // Never assume that installing a host also enabled controller input.
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->supportsGamepad(argView);
    }

    void UiHost::onFocusLost(std::uint64_t argView, void (*argHandler)()) {
        // Only Magelight takes the focus away by itself.
        if (auto* bridge = MagelightBridge::current.load(); bridge && argView != 0) {
            bridge->setFocusLostHandler(argView, argHandler);
        }
    }

    void UiHost::applyUiScale() {
        // VR panels are sized by [VR] PanelScale.
        if (REL::Module::IsVR()) {
            return;
        }
        postFromPageCallback([]() {
            if (auto* bridge = MagelightBridge::current.load()) {
                bridge->rescaleViews(true);
                return;
            }
            std::vector<std::uint64_t> pages;
            {
                std::lock_guard lock(prismaPagesMutex);
                pages = prismaPages;
            }
            for (const auto page : pages) {
                zoomPrismaPage(page, true);
            }
        });
    }

    void UiHost::scalePage(std::uint64_t argView) {
        if (argView == 0 || REL::Module::IsVR() || MagelightBridge::current.load()) {
            return;
        }
        postFromPageCallback([argView]() {
            {
                std::lock_guard lock(prismaPagesMutex);
                if (std::ranges::find(prismaPages, argView) == prismaPages.end()) {
                    prismaPages.push_back(argView);
                }
            }
            zoomPrismaPage(argView, false);
        });
    }

    void UiHost::postFromPageCallback(std::function<void()> argWork) {
        // Magelight forbids SKSE's AddTask inside its callbacks (it can hang Skyrim VR).
        auto* bridge = MagelightBridge::current.load();
        if (bridge && inPageCallback && bridge->post(argWork)) {
            return;
        }
        // A rejected in-frame post must still leave the callback before touching the task queue.
        if (!REL::Module::IsVR() && !(bridge && inPageCallback)) {
            GameTask::add(SKSE::GetTaskInterface(), std::move(argWork));
            return;
        }
        // Like the registered page callbacks, the queue must survive until process exit.
        static auto* const posts = new VrViewPosts();
        posts->enqueue(std::move(argWork));
    }
}
