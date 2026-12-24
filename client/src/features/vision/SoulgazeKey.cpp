// Tap, double-tap and hold of the Soulgaze key. See SoulgazeKey.h.
#include "features/vision/SoulgazeKey.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/PushToTalk.h"
#include "features/vision/BackgroundVision.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"

#include <chrono>
#include <string>
#include <system_error>
#include <thread>

namespace chim {
    SoulgazeKey& SoulgazeKey::get() {
        static SoulgazeKey instance;
        return instance;
    }

    namespace {
        // Every key action comes first: a push-to-talk take and a background frame in flight are dropped.
        void stopOthers() {
            PushToTalk::get().cancel("soulgaze");
            BackgroundVision::get().cancel();
        }
    }

    void SoulgazeKey::describe() {
        stopOthers();
        Soulgaze::get().onKeyDown(DialogueRequests::sendScene);
    }

    void SoulgazeKey::capturePlace() {
        stopOthers();
        ManualCapture::get().start(ManualCapture::Subject::Place, nullptr);
    }

    void SoulgazeKey::captureTargetedNpc() {
        // Only the NPC under the crosshair, as the original double tap: the nearest NPC is not guessed.
        std::string problem;
        const auto  target = DialogueRequests::prepareTarget(problem, true);
        if (!target || std::string(target->reason) != "crosshair") {
            spdlog::info("soulgaze_key_refused gesture=double_tap reason={}", target ? "not_crosshair" : "no_listener");
            RE::SendHUDMessage::ShowHUDMessage("CHIM: look at an NPC, then double-tap Soulgaze to update their look.", nullptr, false);
            return;
        }
        stopOthers();
        ManualCapture::get().start(ManualCapture::Subject::Portrait, &*target);
    }

    void SoulgazeKey::onButton(bool argDown, bool argUp, float argHeldSeconds) {
        if (Config::get().vr) {
            const auto epoch = LoadEpoch::ready();
            if (!epoch || inputEpoch != epoch || !PushToTalk::gameInForeground()) {
                inputEpoch = epoch;
                tapPending = pressed = holdFired = swallowRelease = false;
                ++generation;
                if (!epoch || !argDown || !PushToTalk::gameInForeground()) {
                    return;
                }
            }
        }
        if (!Config::get().soulgazeGestures) {
            if (argDown) {
                describe();
            }
            return;
        }
        // A blocked game takes no gesture and forgets a tap waiting for its second press.
        if (Soulgaze::inputBlocked()) {
            tapPending = false;
            pressed = false;
            return;
        }

        if (argDown) {
            if (tapPending) {
                // The second press of a double tap acts at once; its release is ignored.
                tapPending = false;
                ++generation;
                swallowRelease = true;
                pressed = false;
                spdlog::info("soulgaze_key gesture=double_tap");
                captureTargetedNpc();
                return;
            }
            pressed = true;
            holdFired = false;
            swallowRelease = false;
            return;
        }

        if (!argUp) {
            // Still held: a long enough hold describes the scene once, without waiting for release.
            if (pressed && !holdFired && argHeldSeconds >= HOLD_SECONDS) {
                holdFired = true;
                spdlog::info("soulgaze_key gesture=hold");
                describe();
            }
            return;
        }

        const bool wasHold = holdFired || argHeldSeconds >= HOLD_SECONDS;
        const bool swallow = swallowRelease || !pressed;
        pressed = false;
        swallowRelease = false;
        if (swallow) {
            return;
        }
        if (wasHold) {
            if (!holdFired) {
                // A release that came with no held event in between: the hold still counts once.
                holdFired = true;
                spdlog::info("soulgaze_key gesture=hold");
                describe();
            }
            return;
        }

        // A tap: wait for a second press before storing the place's look.
        tapPending = true;
        const auto mine = ++generation;
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            tapPending = false;
            return;
        }
        try {
            std::thread([mine, tasks]() {
                std::this_thread::sleep_for(std::chrono::milliseconds(static_cast<int>(DOUBLE_TAP_SECONDS * 1000.0f)));
                GameTask::add(tasks, [mine]() { SoulgazeKey::get().onTapTimeout(mine); });
            }).detach();
        } catch (const std::system_error& argError) {
            spdlog::error("soulgaze_key_timer_failed code={}", argError.code().value());
            tapPending = false;
        }
    }

    void SoulgazeKey::onTapTimeout(std::uint64_t argGeneration) {
        // A second press or a newer tap took over; a blocked game drops the tap.
        if (!tapPending || argGeneration != generation) {
            return;
        }
        tapPending = false;
        if (Config::get().vr && (!LoadEpoch::isReady(inputEpoch) || !PushToTalk::gameInForeground() ||
            !Config::key(Hotkey::Soulgaze))) {
            return;
        }
        if (pressed || Soulgaze::inputBlocked()) {
            return;
        }
        spdlog::info("soulgaze_key gesture=tap");
        capturePlace();
    }
}
