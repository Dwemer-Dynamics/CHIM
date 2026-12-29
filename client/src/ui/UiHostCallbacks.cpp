// Routes page and VR callbacks to the correct thread and keeps the callback scope beside its queue.
#include "ui/UiHostBridge.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "skyrim/GameTask.h"
#include "ui/ViewSupport.h"
#include <memory>
#include <utility>
#include <vector>

namespace chim {
    namespace {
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
            // A nested callback must leave the outer callback marked active.
            PageCallbackScope() : outer(inPageCallback) {
                inPageCallback = true;
            }
            // Restore this thread's previous dispatch path on every return.
            ~PageCallbackScope() {
                inPageCallback = outer;
            }
            PageCallbackScope(const PageCallbackScope&) = delete;
            PageCallbackScope& operator=(const PageCallbackScope&) = delete;

        private:
            bool outer;
        };
    }

    void MagelightBridge::Invoke(PrismaView argView, const char* argScript, PRISMA_UI_API::JSCallback argCallback) noexcept {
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

    void MagelightBridge::InteropCall(PrismaView argView, const char* argFunctionName, const char* argArgument) noexcept {
        // Same name and behaviour on both hosts: calls window.<name>(argument).
        if (!rendererDead) {
            api->InteropCall(argView, argFunctionName, argArgument);
        }
    }

    void MagelightBridge::RegisterJSListener(PrismaView argView, const char* argFunctionName, PRISMA_UI_API::JSListenerCallback argCallback) noexcept {
        // Installs the same window.<name>(argument) global the page already calls.
        api->RegisterJSListenerEx(argView, argFunctionName, &MagelightBridge::onPageCall, reinterpret_cast<void*>(argCallback));
    }

    // Page loaded (Magelight's page thread). Calls the view's PrismaUI callback there, as PrismaUI did.
    // Magelight's DOM ready carries no user pointer, so the one bridge is found through current.
    void MagelightBridge::onDomReady(ML::ViewId argView) {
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
    void MagelightBridge::onPageCall(ML::ViewId, const char* argArgument, void* argUser) {
        const PageCallbackScope scope;
        reinterpret_cast<PRISMA_UI_API::JSListenerCallback>(argUser)(argArgument ? argArgument : "");
    }

    // An Invoke script finished (game thread). A script error is logged and reported as its text.
    void MagelightBridge::onScriptResult(ML::ViewId argView, const char* argResult, const char* argException, void* argUser) {
        if (argException && *argException) {
            spdlog::warn("ui_script_failed view={}", argView);
        }
        reinterpret_cast<PRISMA_UI_API::JSCallback>(argUser)(argResult ? argResult : "");
    }

    // Capability check on the game thread for the status page.
    bool MagelightBridge::supportsVr() const { return api && api->QueryCapability("vr") == 1; }

    // Use the configured VR chord only while the same game and view can take focus.
    void MagelightBridge::bindVrShortcut(PrismaView argView, UiHost::VrShortcut argShortcut, void (*argToggle)()) {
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
        // Defer the toggle and recheck focus after the host finishes handling the button.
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

    // A loaded bridge still has to advertise headset rendering.
    bool UiHost::supportsVr() {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->supportsVr();
    }

    // Leave shortcut handling to the host when it supports VR.
    void UiHost::bindVrShortcut(std::uint64_t argView, VrShortcut argShortcut, void (*argToggle)()) {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->bindVrShortcut(argView, argShortcut, argToggle);
        }
    }

    // Queues argWork for the game thread through Magelight, which is safe inside its callbacks.
    bool MagelightBridge::post(std::function<void()>& argWork) {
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
