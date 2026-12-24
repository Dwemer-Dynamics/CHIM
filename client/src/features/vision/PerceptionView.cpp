// Pictures of what an NPC sees. See PerceptionView.h.
#include "features/vision/PerceptionView.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "features/references/ReferenceResolver.h"
#include "features/saves/SaveState.h"
#include "features/vision/ManualCapture.h"
#include "features/vision/Soulgaze.h"
#include "features/vision/WindowCapture.h"
#include "net/ApiClient.h"

#include <cmath>
#include <numbers>
#include <stop_token>
#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // How long the camera rests at the NPC's eyes before the frame is taken, so the moved view has been drawn.
        constexpr auto BLINK_SETTLE = std::chrono::milliseconds(160);
        // How far in front of the eyes the camera sits, so the NPC's own head is not in the picture.
        constexpr float EYE_FORWARD = 12.0f;

        // The horizontal angle between two directions, in degrees.
        float headingDifference(float argAX, float argAY, float argBX, float argBY) {
            const auto a = std::atan2(argAY, argAX);
            const auto b = std::atan2(argBY, argBX);
            auto difference = std::fabs(a - b) * 180.0f / std::numbers::pi_v<float>;
            return difference > 180.0f ? 360.0f - difference : difference;
        }
    }

    PerceptionView& PerceptionView::get() {
        static PerceptionView instance;
        return instance;
    }

    void PerceptionView::refreshPolicy() {
        {
            std::lock_guard lock(mutex);
            if (policyPending || (policyAt != std::chrono::steady_clock::time_point{} && std::chrono::steady_clock::now() - policyAt < POLICY_REFRESH)) {
                return;
            }
            policyPending = true;
        }
        const bool sent = ApiClient::get().get("/api/v1/vision/policy", [this](const ApiResponse& argResponse) {
            std::string answer = "off";
            if (argResponse.status == 200 && argResponse.body.is_object()) {
                const auto found = argResponse.body.find("perception_image");
                if (found != argResponse.body.end() && found->is_string() && (*found == "shared" || *found == "blink")) {
                    answer = found->get<std::string>();
                }
            }
            std::lock_guard lock(mutex);
            mode = answer;
            policyAt = std::chrono::steady_clock::now();
            policyPending = false;
        });
        if (!sent) {
            std::lock_guard lock(mutex);
            policyPending = false;
        }
    }

    bool PerceptionView::cooledDown(std::uint32_t argNpc, std::chrono::steady_clock::time_point argNow) {
        std::lock_guard lock(mutex);
        const auto found = lastTaken.find(argNpc);
        return found == lastTaken.end() || argNow - found->second >= COOLDOWN;
    }

    nlohmann::json PerceptionView::marksFor(const PerceptionReading& argReading) {
        auto marks = nlohmann::json::array();
        const auto camera = RE::Main::WorldRootCamera();
        if (!camera) {
            return marks;
        }
        for (const auto& tag : argReading.tags) {
            float x = 0.0f;
            float y = 0.0f;
            float depth = 0.0f;
            const RE::NiPoint3 point{tag.pointX, tag.pointY, tag.pointZ};
            if (RE::NiCamera::WorldPtToScreenPt3(camera->GetRuntimeData().worldToCam, camera->GetRuntimeData2().port, point, x, y, depth, 1e-5f)
                && depth > 0.0f && x >= 0.0f && x <= 1.0f && y >= 0.0f && y <= 1.0f) {
                // The engine counts y up from the bottom; the server reads marks from the top left.
                marks.push_back({{"name", tag.name}, {"x", std::round(x * 100.0f) / 100.0f}, {"y", std::round((1.0f - y) * 100.0f) / 100.0f}});
            }
        }
        return marks;
    }

    void PerceptionView::afterScan(RE::Actor* argNpc, const PerceptionReading& argReading) {
        if (!argNpc || REL::Module::IsVR() || argReading.tags.empty() || busy.load() || Soulgaze::get().isBusy() || ManualCapture::get().isBusy()
            || Soulgaze::inputBlocked()) {
            return;
        }
        refreshPolicy();
        std::string current;
        {
            std::lock_guard lock(mutex);
            current = mode;
        }
        const auto now = std::chrono::steady_clock::now();
        if (current == "off" || !cooledDown(argNpc->GetFormID(), now)) {
            return;
        }
        // Shared view: the player's own camera stands near the NPC's eyes and looks the same way.
        const auto camera = RE::Main::WorldRootCamera();
        RE::NiPoint3 eye, look;
        argNpc->GetEyeVector(eye, look, false);
        if (camera) {
            const auto& rotate = camera->world.rotate;
            const auto& cameraAt = camera->world.translate;
            const auto difference = headingDifference(rotate.entry[0][0], rotate.entry[1][0], look.x, look.y);
            if (std::isfinite(difference) && cameraAt.GetDistance(eye) <= SHARED_DISTANCE && difference <= SHARED_DEGREES) {
                captureAndSend(argNpc, argReading, {});
                return;
            }
        }
        if (current == "blink") {
            blink(argNpc, argReading);
        }
    }

    void PerceptionView::blink(RE::Actor* argNpc, const PerceptionReading& argReading) {
        auto* camera = RE::PlayerCamera::GetSingleton();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!camera || !tasks || camera->IsInFreeCameraMode() || argNpc->IsInCombat()) {
            return;
        }
        RE::NiPoint3 eye, look;
        argNpc->GetEyeVector(eye, look, false);
        if (!std::isfinite(eye.x) || !std::isfinite(look.x)) {
            return;
        }
        busy.store(true);
        camera->ToggleFreeCameraMode(false);
        auto* state = camera->currentState.get();
        if (!state || state->id != RE::CameraState::kFree) {
            camera->ToggleFreeCameraMode(false);
            busy.store(false);
            spdlog::info("npc_perception_view_skipped reason=free_camera_unavailable");
            return;
        }
        auto* free = static_cast<RE::FreeCameraState*>(state);
        free->translation = eye + look * EYE_FORWARD;
        free->rotation.x = argNpc->GetAngleX();
        free->rotation.y = argNpc->GetAngleZ();
        // The camera must come back whatever happens next; restore() is idempotent.
        const auto restore = [] {
            auto* again = RE::PlayerCamera::GetSingleton();
            if (again && again->IsInFreeCameraMode()) {
                again->ToggleFreeCameraMode(false);
            }
        };
        const auto npcHandle = RE::ActorHandle(argNpc);
        try {
            std::thread([this, tasks, npcHandle, reading = argReading, restore] {
                std::this_thread::sleep_for(BLINK_SETTLE);
                GameTask::add(tasks, [this, npcHandle, reading, restore] {
                    busy.store(false);
                    const auto npc = npcHandle.get();
                    if (!npc || Soulgaze::inputBlocked()) {
                        restore();
                        return;
                    }
                    captureAndSend(npc.get(), reading, restore);
                });
            }).detach();
        } catch (const std::system_error&) {
            restore();
            busy.store(false);
        }
    }

    void PerceptionView::captureAndSend(RE::Actor* argNpc, const PerceptionReading& argReading, std::function<void()> argRestore) {
        const auto readyEpoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(readyEpoch);
        const auto* window = RE::BSGraphics::Renderer::GetCurrentRenderWindow();
        const auto* tasks = SKSE::GetTaskInterface();
        if (!session || session->playthroughId.empty() || !window || !window->hWnd || !tasks || busy.exchange(true)) {
            if (argRestore) {
                argRestore();
            }
            return;
        }
        {
            std::lock_guard lock(mutex);
            lastTaken[argNpc->GetFormID()] = std::chrono::steady_clock::now();
        }
        const auto rid = ReferenceResolver::toRid(argNpc->GetFormID());
        const ApiClient::Headers headers{
            {"X-Chim-Vision-Mode", "perception"},
            {"X-Chim-Playthrough-Id", session->playthroughId},
            {"X-Chim-Session-Id", session->sessionId},
            {"X-Chim-Subject-Rid", rid},
            {"X-Chim-Gamets", std::to_string(SaveState::currentGamets())},
            {"X-Chim-Perception-Marks", marksFor(argReading).dump()},
        };
        const auto hwnd = reinterpret_cast<std::uintptr_t>(window->hWnd);
        try {
            std::thread([this, headers, hwnd, tasks, origin = *session, rid, argRestore] {
                std::stop_source stop;
                std::optional<std::string> image;
                try {
                    image = captureSkyrimWindow(hwnd, origin.localEpoch, stop.get_token());
                } catch (...) {
                    spdlog::warn("npc_perception_view_failed reason=capture");
                }
                // The camera goes back as soon as the frame is taken, before the upload.
                if (argRestore) {
                    GameTask::add(tasks, argRestore);
                }
                int status = 0;
                std::string outcome;
                if (image && LoadEpoch::matches(origin)) {
                    try {
                        const auto answer = ApiClient::get().postJpeg("/api/v1/vision/describe", *image, stop.get_token(), headers);
                        status = answer.status;
                        if (answer.body.is_object()) {
                            outcome = answer.body.value("outcome", answer.body.value("error", std::string{}));
                        }
                    } catch (...) {
                        spdlog::warn("npc_perception_view_failed reason=upload");
                    }
                }
                spdlog::info("npc_perception_view rid={} status={} outcome={}", rid, status, outcome);
                busy.store(false);
            }).detach();
        } catch (const std::system_error&) {
            busy.store(false);
            if (argRestore) {
                argRestore();
            }
        }
    }
}
