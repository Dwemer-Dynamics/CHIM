// Hides Skyrim's interface around one Soulgaze capture; see InterfaceHide.h.
#include "features/vision/InterfaceHide.h"

#include "features/vision/WindowCapture.h"
#include "skyrim/GameTask.h"

#include <chrono>
#include <cmath>
#include <condition_variable>
#include <memory>
#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // How long the worker waits for the game thread to hide the interface before capturing anyway.
        constexpr auto HIDE_WAIT = std::chrono::milliseconds(500);
        // Time for a few frames to be drawn and presented without the interface before the capture starts.
        constexpr auto SETTLE_TIME = std::chrono::milliseconds(120);
        // How often the narrowed field of view is queued again while a zoomed capture runs: several times a frame.
        constexpr auto REAPPLY_INTERVAL = std::chrono::milliseconds(4);

        // Signals the worker once the hide task has run.
        struct HideSignal {
            std::mutex mutex;
            std::condition_variable_any changed;
            bool done = false;
        };
    }

    std::optional<std::string> InterfaceHide::capture(const SKSE::TaskInterface* argTasks, std::uintptr_t argWindow, std::uint64_t argEpoch,
                                                      std::stop_token argStop, float argFov, PortraitPixels* argPortrait) {
        if (!argTasks) {
            return captureSkyrimWindow(argWindow, argEpoch, argStop, argPortrait);
        }
        // The restore is queued after the hide on the same queue, so it always runs after it, whether or not
        // the worker saw the hide happen. It is queued on every exit, also when the capture throws.
        struct Restore {
            const SKSE::TaskInterface* tasks;
            ~Restore() {
                try {
                    GameTask::add(tasks, [] { InterfaceHide::restore(); });
                } catch (...) {
                    spdlog::warn("soulgaze_interface_restore_failed");
                }
            }
        };
        auto signal = std::make_shared<HideSignal>();
        GameTask::add(argTasks, [signal, argFov] {
            InterfaceHide::hide(argFov);
            {
                std::lock_guard lock(signal->mutex);
                signal->done = true;
            }
            signal->changed.notify_all();
        });
        const Restore restore{argTasks};
        // The engine rebuilds the camera's frustum every frame, so a narrowed field of view lasts one frame. While a
        // zoomed capture runs, a keeper queues the narrowing again every few milliseconds, so every frame drawn gets
        // it. It is declared after the restore, so it stops before the restore is queued.
        std::jthread keeper;
        if (argFov > 0.0f) {
            try {
                keeper = std::jthread([argTasks](std::stop_token argKeeperStop) {
                    while (!argKeeperStop.stop_requested()) {
                        GameTask::add(argTasks, [] { InterfaceHide::reapply(); });
                        std::this_thread::sleep_for(REAPPLY_INTERVAL);
                    }
                });
            } catch (const std::system_error&) {
                spdlog::warn("soulgaze_fov_keeper_unavailable");
            }
        }
        {
            std::unique_lock lock(signal->mutex);
            if (!signal->changed.wait_for(lock, argStop, HIDE_WAIT, [&signal] { return signal->done; }) && !argStop.stop_requested()) {
                spdlog::info("soulgaze_interface_hide_late");
            }
        }
        // Frames already in flight may still show the interface or the old field of view; wait a few frames,
        // stopping early when cancelled.
        const auto settled = std::chrono::steady_clock::now() + SETTLE_TIME;
        while (!argStop.stop_requested() && std::chrono::steady_clock::now() < settled) {
            std::this_thread::sleep_for(std::chrono::milliseconds(10));
        }
        return captureSkyrimWindow(argWindow, argEpoch, argStop, argPortrait);
    }

    void InterfaceHide::hide(float argFov) {
        // Only the first of overlapping captures decides; the interface the player hid with "tm" stays theirs.
        std::lock_guard lock(mutex);
        if (holds++ > 0) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        hiddenHere = ui && ui->IsShowingMenus();
        if (hiddenHere) {
            ui->ShowMenus(false);
        }
        // The field of view is only narrowed: a player who already plays at or below it keeps theirs.
        // Running the console's "fov" from here crashed the game (CompileAndRun on 1.6.1170 from an SKSE task), and
        // writing PlayerCamera::worldFOV alone does not change the picture. So the rendering camera's frustum is
        // narrowed by the ratio of the two fields of view, and reapply() keeps it narrowed while the capture runs.
        const auto* camera = RE::PlayerCamera::GetSingleton();
        fovChanged = false;
        if (argFov > 0.0f && camera && camera->GetRuntimeData2().worldFOV > argFov && camera->GetRuntimeData2().worldFOV < 180.0f) {
            constexpr float DEGREES_TO_HALF_RADIANS = 3.14159265f / 360.0f;
            zoomRatio = std::tan(argFov * DEGREES_TO_HALF_RADIANS) / std::tan(camera->GetRuntimeData2().worldFOV * DEGREES_TO_HALF_RADIANS);
            fovChanged = true;
            narrow();
            spdlog::info("soulgaze_fov_narrowed from={:.1f} to={:.1f} ratio={:.3f}", camera->GetRuntimeData2().worldFOV, argFov, zoomRatio);
        }
    }

    void InterfaceHide::reapply() {
        // Queued many times a frame by the keeper; only does work while a zoom is held.
        std::lock_guard lock(mutex);
        if (fovChanged) {
            narrow();
        }
    }

    void InterfaceHide::narrow() {
        // Caller holds the mutex. A frustum the engine rebuilt since the last narrowing becomes the one to put back.
        auto* worldCamera = RE::Main::WorldRootCamera();
        if (!worldCamera) {
            return;
        }
        auto& frustum = worldCamera->GetRuntimeData2().viewFrustum;
        if (frustum.bOrtho || sameSides(frustum, appliedFrustum)) {
            return;
        }
        previousFrustum = frustum;
        frustum.fLeft *= zoomRatio;
        frustum.fRight *= zoomRatio;
        frustum.fTop *= zoomRatio;
        frustum.fBottom *= zoomRatio;
        appliedFrustum = frustum;
    }

    bool InterfaceHide::sameSides(const RE::NiFrustum& argLeft, const RE::NiFrustum& argRight) {
        // Only the four sides are compared: they are all the narrowing changes.
        return argLeft.fLeft == argRight.fLeft && argLeft.fRight == argRight.fRight && argLeft.fTop == argRight.fTop &&
               argLeft.fBottom == argRight.fBottom;
    }

    void InterfaceHide::restore() {
        // The interface comes back only if this class hid it and the player has not shown it again meanwhile.
        std::lock_guard lock(mutex);
        if (holds == 0 || --holds > 0) {
            return;
        }
        if (fovChanged) {
            // Stop narrowing and put the engine's own frustum back if the narrowed one is still in place; the engine
            // would rebuild it on the next frame anyway.
            fovChanged = false;
            if (auto* worldCamera = RE::Main::WorldRootCamera()) {
                auto& frustum = worldCamera->GetRuntimeData2().viewFrustum;
                if (sameSides(frustum, appliedFrustum)) {
                    frustum = previousFrustum;
                }
            }
            appliedFrustum = RE::NiFrustum{};
        }
        if (!hiddenHere) {
            return;
        }
        hiddenHere = false;
        auto* ui = RE::UI::GetSingleton();
        if (ui && !ui->IsShowingMenus()) {
            ui->ShowMenus(true);
        }
    }
}
