// Controller-relative status and opt-in gesture input. Never start a second runtime or claim input.
#include "skyrim/VrWrist.h"
#include "skyrim/WristFace.h"
#include "skyrim/VrMotion.h"
#include "skyrim/PlayerGrab.h"
#include "core/Text.h"
#include "features/speech/SpeakerManager.h"
#include "features/dialogue/ConversationManners.h"
#include "audio/AudioManager.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/OpenMic.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "net/ServerSocket.h"
#include <openvr.h>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;
        std::atomic_int meter{0};
        vr::IVROverlay* overlay = nullptr;
        vr::IVRSystem* systemApi = nullptr;
        vr::VROverlayHandle_t panel = vr::k_ulOverlayHandleInvalid;
        ULONG_PTR drawing = 0;
        float opacity = 0;
        Clock::time_point nextFrame{}, nextText{};
        WristFace lastFace;

        // Only an ordinary player request can open a head response window.
        struct Turn {
            std::string chain;
            RE::ActorHandle actor;
            std::uint64_t epoch = 0;
            std::uint64_t connection = 0;
            Clock::time_point expires{};
            bool accepted = false;
            bool answered = false;
        };
        Turn turn;
        VrMotion motion;
        Clock::time_point cooldown{};
        RE::ActorHandle aimed;
        Clock::time_point lastGaze{};
        RE::NiPoint3 startPosition{};
        std::uint64_t motionEpoch = 0;

        // A change of recipient, tracking or gameplay state discards partial gestures.
        void resetMotion() {
            motion = {};
            aimed = {};
        }

        // Resolve names on the game thread only.
        std::string actorName(RE::Actor* actor) {
            return actor ? Text::limit(Text::from(actor->GetDisplayFullName()), 100) : std::string{};
        }

        // Bind only the interfaces already supplied by the running game.
        bool connect() {
            const auto module = GetModuleHandleW(L"openvr_api.dll");
            const auto get = module ? reinterpret_cast<decltype(&vr::VR_GetGenericInterface)>(
                GetProcAddress(module, "VR_GetGenericInterface")) : nullptr;
            if (!get) {
                return false;
            }
            vr::EVRInitError error{};
            systemApi = static_cast<vr::IVRSystem*>(get(vr::IVRSystem_Version, &error));
            if (!systemApi || error != vr::VRInitError_None) {
                return false;
            }
            if (Config::get().vrWristMode) {
                overlay = static_cast<vr::IVROverlay*>(get(vr::IVROverlay_Version, &error));
                if (error != vr::VRInitError_None) {
                    overlay = nullptr;
                }
            }
            return true;
        }

        // Controller local +Y is the outward normal. Require both gaze and wrist rotation.
        bool glancing(const vr::HmdMatrix34_t& head, const vr::HmdMatrix34_t& hand) {
            float distance = 0, gaze = 0, facing = 0;
            for (int i = 0; i < 3; ++i) {
                const auto d = head.m[i][3] - hand.m[i][3];
                distance += d * d;
                gaze += d * head.m[i][2];
                facing += d * hand.m[i][1];
            }
            const float length = std::sqrt(distance);
            return length > 0.12f && length < 0.95f && gaze > 0.87f * length && facing > 0.45f * length;
        }

        // A wave needs one raised, tracked controller. Measure lateral travel in headset space.
        void readHand(VrMotion::Pose& sample, const vr::TrackedDevicePose_t* poses,
            const vr::HmdMatrix34_t& head, vr::ETrackedControllerRole role) {
            const auto index = systemApi->GetTrackedDeviceIndexForControllerRole(role);
            if (index >= vr::k_unMaxTrackedDeviceCount || !poses[index].bPoseIsValid || !poses[index].bDeviceIsConnected) {
                return;
            }
            const auto& hand = poses[index].mDeviceToAbsoluteTracking;
            const float y = hand.m[1][3] - head.m[1][3];
            const float x = hand.m[0][3] - head.m[0][3];
            const float z = hand.m[2][3] - head.m[2][3];
            if (y < -0.10f || y > 0.45f || -(x * head.m[0][2] + z * head.m[2][2]) < 0.15f) {
                return;
            }
            sample.hand = sample.hand ? -1 : static_cast<int>(index) + 1;
            sample.handX = x * head.m[0][0] + z * head.m[2][0];
        }

        // Only completed local motions reach the existing non-spoken observation path.
        void pollMotion(const LoadSession& session, const vr::TrackedDevicePose_t* poses, Clock::time_point now) {
            const auto& config = Config::get();
            const auto& hmd = poses[vr::k_unTrackedDeviceIndex_Hmd];
            auto* player = RE::PlayerCharacter::GetSingleton();
            const bool headAllowed = config.vrHeadGestures && turn.answered;
            if (!player || now < cooldown || (!headAllowed && !config.vrWave) || !hmd.bPoseIsValid || !hmd.bDeviceIsConnected ||
                (!turn.chain.empty() && !turn.answered) || player->IsInCombat() || player->AsActorState()->IsWeaponDrawn() ||
                AudioManager::get().playingId() || PushToTalk::inputBlocked() || PushToTalk::get().keyTakeActive() ||
                PushToTalk::get().openMicTakeActive() || NarratorDialogue::isTarget(session) || AssistantDialogue::isTarget(session)) {
                resetMotion();
                return;
            }
            const auto* pick = RE::CrosshairPickData::GetSingleton();
            const auto gaze = pick ? pick->target[RE::VRControls::VR_DEVICE::kHeadset].get() : RE::TESObjectREFRPtr{};
            auto* actor = gaze ? gaze->As<RE::Actor>() : nullptr;
            if (!aimed) {
                if (!actor || actor == player) {
                    return;
                }
                aimed = actor->GetHandle();
                startPosition = player->GetPosition();
            }
            if (actor) {
                lastGaze = now;
            }
            const auto original = aimed.get();
            if (!original || (actor && actor != original.get()) || now - lastGaze > std::chrono::seconds(1) ||
                player->GetPosition().GetDistance(startPosition) > 12.0f) {
                resetMotion();
                return;
            }
            const auto& head = hmd.mDeviceToAbsoluteTracking;
            constexpr float DEGREES = 57.29578f;
            VrMotion::Pose sample{std::asin(std::clamp(-head.m[1][2], -1.0f, 1.0f)) * DEGREES,
                std::atan2(-head.m[0][2], head.m[2][2]) * DEGREES, head.m[0][3], head.m[1][3], head.m[2][3]};
            if (config.vrWave && PlayerGrab::connected()) {
                readHand(sample, poses, head, vr::TrackedControllerRole_LeftHand);
                readHand(sample, poses, head, vr::TrackedControllerRole_RightHand);
            }
            if (sample.hand) {
                const auto hands = PlayerGrab::heldRefs();
                if (sample.hand < 0 || !actor || hands[0] || hands[1]) {
                    resetMotion();
                    return;
                }
            }
            const auto signal = motion.sample(sample, std::chrono::duration<double>(now.time_since_epoch()).count(),
                headAllowed && turn.actor.get().get() == original.get());
            if (signal == VrMotion::Signal::NONE) {
                return;
            }
            resetMotion();
            bool unused = false;
            if (!actor || actor != original.get() || actor->IsInCombat() || DialogueRequests::unpromptedFloorBusy(session) ||
                !actor->HasLineOfSight(player, unused) || !DialogueRequests::explicitGroup(session).empty()) {
                return;
            }
            const auto candidate = DialogueRequests::idleSpeaker(actor, session);
            if (!candidate || candidate->distance > std::min(350.0f, DialogueRequests::hearingRange())) {
                return;
            }
            DialogueTarget target;
            target.session = session;
            target.listenerId = candidate->formId;
            target.listenerHandle = candidate->handle;
            target.reason = "crosshair";
            const bool wave = signal == VrMotion::Signal::WAVE;
            const auto description = wave ? "The player silently waves to you in greeting." :
                signal == VrMotion::Signal::NOD ? "The player silently nods in acknowledgement." :
                "The player silently shakes their head in disagreement.";
            if (DialogueRequests::sendScene(target, description)) {
                cooldown = now + std::chrono::seconds(wave ? 30 : 5);
                turn = {};
            }
        }

        // Read local state only. Resolve the intended conversation partner at most four times a second.
        WristFace snapshot(const LoadSession& session) {
            WristFace face;
            face.online = !ServerSocket::get().clientId().empty();
            face.level = meter.exchange(0);
            const std::string_view mic = OpenMic::get().stateName();
            auto& talk = PushToTalk::get();
            if (!face.online) {
                face.state = "Unavailable";
            } else if (talk.recordingHeld() || mic == "hearing") {
                face.state = "Recording";
            } else if (talk.keyTakeActive() || mic == "transcribing") {
                face.state = "Transcribing";
            } else if (const auto voice = AudioManager::get().playingId()) {
                face.state = "Speaking";
                face.caption = L"N O W   P L A Y I N G";
                const auto speaker = SpeakerManager::get().audibleSpeaker(voice);
                if (speaker) {
                    face.listener = actorName(RE::TESForm::LookupByID<RE::Actor>(speaker));
                }
                if (face.listener.empty()) {
                    face.listener = "Voice";
                }
                return face;
            } else if (turn.accepted && !turn.answered) {
                face.state = "Waiting";
                face.caption = L"R E P L Y   F R O M";
                face.listener = actorName(turn.actor.get().get());
                if (face.listener.empty()) {
                    face.listener = "NPC";
                }
                return face;
            } else if (NarratorDialogue::hasPendingReply()) {
                face.state = "Thinking";
            } else {
                face.state = mic == "listening" ? "Listening" : mic == "muted" ? "Muted" : mic == "paused" ? "Paused" : "Open mic off";
            }
            face.listener = talk.recordingListener();
            if (!face.listener.empty()) {
                return face;
            }
            if (NarratorDialogue::isTarget(session)) {
                face.listener = "Narrator";
            } else if (AssistantDialogue::isTarget(session)) {
                face.listener = "Assistant";
            } else {
                std::string problem;
                const auto target = DialogueRequests::prepareTarget(problem, false, true, true);
                face.listener = target ? target->listenerLabel() : "No listener";
            }
            return face;
        }
    }

    void VrWrist::queued(const std::string& argChain, RE::Actor& argActor) {
        const auto& config = Config::get();
        if (config.vr && (config.vrWristMode || config.vrHeadGestures || config.vrWave)) {
            resetMotion();
            motionEpoch = ServerSocket::get().connectionEpoch();
            turn = {argChain, argActor.GetHandle(), LoadEpoch::ready(), motionEpoch,
                Clock::now() + std::chrono::seconds(static_cast<int>(ConversationManners::REPLY_WAIT_SECONDS))};
        }
    }

    void VrWrist::accepted(std::string_view argChain, RE::FormID argResponder) {
        if (argChain.empty() || turn.chain != argChain || turn.answered) {
            return;
        }
        if (argResponder) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argResponder);
            if (!actor) {
                cancel();
                return;
            }
            turn.actor = actor->GetHandle();
        }
        turn.accepted = true;
    }

    void VrWrist::answered(std::string_view argChain, RE::Actor& argActor) {
        if (!argChain.empty() && turn.chain == argChain && !turn.answered) {
            turn.actor = argActor.GetHandle();
            turn.answered = true;
            turn.expires = Clock::now() + std::chrono::seconds(20);
        }
    }

    void VrWrist::cancel(std::string_view argChain) {
        if (argChain.empty() || turn.chain == argChain) {
            turn = {};
            resetMotion();
        }
    }

    void VrWrist::samples(std::string_view argPcm) {
        if (!Config::get().vr || !Config::get().vrWristMode) {
            return;
        }
        int peak = 0;
        for (size_t i = 0; i + 2 <= argPcm.size(); i += 2) {
            std::int16_t sample;
            std::memcpy(&sample, argPcm.data() + i, 2);
            peak = std::max(peak, std::abs(static_cast<int>(sample)));
        }
        meter.store(std::min(24, peak / 600));
    }

    static void hidePanel() {
        if (panel != vr::k_ulOverlayHandleInvalid) {
            overlay->HideOverlay(panel);
            overlay->DestroyOverlay(panel);
            panel = vr::k_ulOverlayHandleInvalid;
        }
        if (drawing) {
            Gdiplus::GdiplusShutdown(drawing);
            drawing = 0;
        }
        lastFace = {};
        nextText = {};
        opacity = 0;
        meter.store(0);
    }

    void VrWrist::hide() {
        resetMotion();
        hidePanel();
    }

    void VrWrist::poll() {
        const auto& config = Config::get();
        const auto now = Clock::now();
        const bool gestures = config.vrHeadGestures || config.vrWave;
        if (!config.vr || (!config.vrWristMode && !gestures) || now < nextFrame) {
            return;
        }
        nextFrame = now + std::chrono::milliseconds(30);
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        const auto connection = ServerSocket::get().connectionEpoch();
        if (motionEpoch != connection || (!turn.chain.empty() && (now >= turn.expires ||
            !LoadEpoch::isReady(turn.epoch) || turn.connection != connection || !turn.actor.get()))) {
            motionEpoch = connection;
            cancel();
        }
        auto* ui = RE::UI::GetSingleton();
        if (!session || !ui || ui->GameIsPaused() || ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME)
            || ui->IsMenuOpen(RE::MainMenu::MENU_NAME) || !PushToTalk::gameInForeground()) {
            hide();
            return;
        }
        if (!config.vrWristMode && !config.vrWave && !turn.answered) {
            return;
        }
        const auto failed = [&]() {
            hide();
            nextFrame = now + std::chrono::seconds(5);
        };
        if (!systemApi && !connect()) {
            failed();
            return;
        }
        const bool right = config.vrWristHand == 1 || (!config.vrWristHand && config.vrLeftHanded);
        const auto index = systemApi->GetTrackedDeviceIndexForControllerRole(
            right ? vr::TrackedControllerRole_RightHand : vr::TrackedControllerRole_LeftHand);
        vr::TrackedDevicePose_t poses[vr::k_unMaxTrackedDeviceCount]{};
        systemApi->GetDeviceToAbsoluteTrackingPose(vr::TrackingUniverseStanding, 0, poses, vr::k_unMaxTrackedDeviceCount);
        const auto& head = poses[vr::k_unTrackedDeviceIndex_Hmd];
        if (gestures) {
            pollMotion(*session, poses, now);
        }
        if (!config.vrWristMode || !overlay) {
            return;
        }
        if (index >= std::size(poses) || !poses[index].bDeviceIsConnected || !poses[index].bPoseIsValid || !head.bPoseIsValid) {
            hidePanel();
            return;
        }
        const bool visible = config.vrWristMode == 2 || glancing(head.mDeviceToAbsoluteTracking, poses[index].mDeviceToAbsoluteTracking);
        opacity = std::clamp(opacity + (visible ? 0.2f : -0.2f), 0.0f, 1.0f);
        if (!opacity) {
            hidePanel();
            return;
        }
        if (!drawing) {
            Gdiplus::GdiplusStartupInput init;
            if (Gdiplus::GdiplusStartup(&drawing, &init, nullptr) != Gdiplus::Ok
                || overlay->CreateOverlay("chim.wrist", "CHIM", &panel) != vr::VROverlayError_None
                || overlay->SetOverlayWidthInMeters(panel, 0.145f) != vr::VROverlayError_None) {
                failed();
                return;
            }
        }
        if (now >= nextText) {
            nextText = now + std::chrono::milliseconds(250);
            auto face = snapshot(*session);
            if (face != lastFace) {
                auto pixels = face.draw();
                if (pixels.empty() || overlay->SetOverlayRaw(panel, pixels.data(), WristFace::WIDTH, WristFace::HEIGHT, 4)
                    != vr::VROverlayError_None) {
                    failed();
                    return;
                }
                lastFace = std::move(face);
            }
        }
        // Offset towards the forearm and away from controller-mounted meters.
        const vr::HmdMatrix34_t transform = {{{1, 0, 0, 0}, {0, 0, 1, 0.062f}, {0, -1, 0, 0.13f}}};
        if (overlay->SetOverlayTransformTrackedDeviceRelative(panel, index, &transform) != vr::VROverlayError_None
            || overlay->SetOverlayAlpha(panel, opacity) != vr::VROverlayError_None
            || overlay->ShowOverlay(panel) != vr::VROverlayError_None) {
            failed();
        }
    }
}
