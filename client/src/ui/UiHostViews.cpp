// Tracks Magelight visibility, focus and view options, including focus loss and renderer failures.
#include "ui/UiHostBridge.h"
#include "skyrim/GameTask.h"
#include <algorithm>
#include <utility>

namespace chim {
    // Records what to run when Magelight ends argView's focus by itself.
    void MagelightBridge::setFocusLostHandler(PrismaView argView, void (*argHandler)()) {
        std::lock_guard lock(mutex);
        views[argView].onFocusLost = argHandler;
    }

    bool MagelightBridge::HasFocus(PrismaView argView) noexcept {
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

    bool MagelightBridge::Focus(PrismaView argView, bool argPauseGame, bool) noexcept {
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

    void MagelightBridge::Unfocus(PrismaView argView) noexcept {
        // An entry Magelight has not run yet is withdrawn; one that has run is released.
        auto expected = argView;
        if (argView == 0 || !focused.compare_exchange_strong(expected, 0)) {
            return;
        }
        setPointerThrough(argView, true);
        api->CancelUIModeRequest(mod);
        api->ReleaseUIMode(mod);
    }

    bool MagelightBridge::HasAnyActiveFocus() noexcept {
        // Neither host sees the other's focus, so PrismaUI is asked too when it is also installed.
        return focused.load() != 0 || api->IsUIModeActive() || (otherHost && otherHost->HasAnyActiveFocus());
    }

    void MagelightBridge::setPointerThrough(PrismaView argView, bool argThrough) {
        // A shown CHIM page without focus (the closed chat, the info HUD) lets the pointer reach any
        // window beneath its empty parts, so it never covers another mod's window. With the focus it
        // takes the whole screen, as on PrismaUI.
        if (api->QueryCapability("hitTest") == 1) {
            api->SetViewHitTest(argView, argThrough ? ML::kHitTestContent : ML::kHitTestRect);
        }
    }

    void MagelightBridge::Show(PrismaView argView) noexcept {
        // A zero-sized display at startup must not leave every window at the fallback scale.
        if (rendererDead) {
            return;
        }
        resizeView(argView);
        api->ShowView(argView, true);
        setHidden(argView, false);
    }

    void MagelightBridge::Hide(PrismaView argView) noexcept {
        // A hidden Magelight page pauses its animations until it is shown again.
        if (!rendererDead) {
            api->ShowView(argView, false);
        }
        setHidden(argView, true);
    }

    void MagelightBridge::setHidden(PrismaView argView, bool argHidden) {
        // Called by Show and Hide only.
        std::lock_guard lock(mutex);
        views[argView].hidden = argHidden;
    }

    bool MagelightBridge::IsHidden(PrismaView argView) noexcept {
        // Unknown views count as hidden.
        std::lock_guard lock(mutex);
        const auto found = views.find(argView);
        return rendererDead || found == views.end() || found->second.hidden;
    }

    bool MagelightBridge::IsValid(PrismaView argView) noexcept {
        // True while the view exists.
        return !rendererDead && argView != 0 && api->IsViewValid(argView);
    }

    void MagelightBridge::Destroy(PrismaView argView) noexcept {
        // Magelight refuses to destroy the view holding UI mode, so it gives the focus back first.
        Unfocus(argView);
        api->DestroyView(argView);
        std::lock_guard lock(mutex);
        views.erase(argView);
    }

    int MagelightBridge::GetScrollingPixelSize(PrismaView argView) noexcept {
        // Magelight cannot be asked, so the last value set here is returned.
        std::lock_guard lock(mutex);
        const auto found = views.find(argView);
        return found == views.end() ? DEFAULT_SCROLL_STEP : found->second.scrollStep;
    }

    void MagelightBridge::SetScrollingPixelSize(PrismaView argView, int argPixelSize) noexcept {
        // Pixels per mouse wheel notch.
        api->SetScrollStep(argView, argPixelSize);
        std::lock_guard lock(mutex);
        views[argView].scrollStep = argPixelSize;
    }

    void MagelightBridge::SetOrder(PrismaView argView, int argOrder) noexcept {
        // Magelight orders views within their layer from 0 up; PrismaUI's negative order means lowest.
        api->SetViewOrder(argView, static_cast<std::uint64_t>((std::max)(argOrder, 0)));
    }

    int MagelightBridge::GetOrder(PrismaView argView) noexcept {
        // 0 when Magelight cannot answer.
        std::uint64_t order = 0;
        api->GetViewOrder(argView, &order);
        return static_cast<int>(order);
    }

    void MagelightBridge::CreateInspectorView(PrismaView) noexcept {
        // Magelight creates its inspector when it is first shown.
    }

    void MagelightBridge::SetInspectorVisibility(PrismaView argView, bool argVisible) noexcept {
        // Shows or hides Magelight's page inspector.
        api->ShowInspector(argView, argVisible);
    }

    bool MagelightBridge::IsInspectorVisible(PrismaView argView) noexcept {
        // False when Magelight cannot answer.
        bool visible = false;
        api->IsInspectorVisible(argView, &visible);
        return visible;
    }

    void MagelightBridge::SetInspectorBounds(PrismaView, float, float, unsigned int, unsigned int) noexcept {
        // Magelight places its inspector itself.
    }

    bool MagelightBridge::supportsGamepad(PrismaView argView) const {
        // Preserve the existing fallback when controller handling is disabled or disconnected.
        ML::GamepadState state{};
        state.size = sizeof(state);
        return api->QueryCapability("gamepad") == 1 &&
            api->GetViewGamepadState(argView, &state) == ML::Result::Ok && state.enabled && state.connected;
    }

    // Magelight events (game thread). A focus CHIM did not give up itself ended, so the view is told.
    void MagelightBridge::onEvent(const ML::EventData* argEvent, void* argUser) {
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
}
