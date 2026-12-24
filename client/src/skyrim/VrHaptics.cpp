// Use the active game's controller roles without starting or stopping a VR session.
#include "skyrim/VrHaptics.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include <Windows.h>
#include <openvr.h>
#include <mutex>

namespace chim {
    namespace {
        using Clock = std::chrono::steady_clock;
        using Hand = VrHaptics::Hand;
        struct Pattern {
            std::array<unsigned short, 3> pulses{};
            Hand hand = Hand::AUTO_HAND;
            std::uint64_t epoch = 0;
            Clock::time_point next{};
        };
        std::mutex patternMutex;
        Pattern pattern;
        Clock::time_point retryError{};

        vr::IVRSystem* runtime() {
            // Resolve only the versioned interface supplied by the already loaded runtime.
            const auto module = GetModuleHandleW(L"openvr_api.dll");
            const auto getInterface = module ? reinterpret_cast<decltype(&vr::VR_GetGenericInterface)>(
                GetProcAddress(module, "VR_GetGenericInterface")) : nullptr;
            vr::EVRInitError error = vr::VRInitError_None;
            auto* system = getInterface ? static_cast<vr::IVRSystem*>(getInterface(vr::IVRSystem_Version, &error)) : nullptr;
            return error == vr::VRInitError_None ? system : nullptr;
        }
    }

    void VrHaptics::play(Cue argCue, Hand argHand) {
        // Never queue a history of feedback while the game is paused.
        const auto& config = Config::get();
        if (!config.vr || !config.vrHaptics || config.vrStrength <= 0) {
            return;
        }
        const auto now = Clock::now();
        std::lock_guard lock(patternMutex);
        if (argCue == Cue::ERROR_TAKE && now < retryError) {
            return;
        }
        pattern = {{}, argHand, LoadEpoch::ready(), now};
        switch (argCue) {
            case Cue::START: pattern.pulses = {1300}; break;
            case Cue::SEND: pattern.pulses = {1000, 1000}; break;
            case Cue::CANCEL: pattern.pulses = {2600}; break;
            case Cue::ERROR_TAKE:
                pattern.pulses = {1600, 1600, 1600};
                retryError = now + 2s;
                break;
            case Cue::MUTE: pattern.pulses = {3100, 900}; break;
            case Cue::UNMUTE: pattern.pulses = {900, 3100}; break;
            case Cue::QUESTION: pattern.pulses = {3500, 3500}; break;
            case Cue::RELEASE: pattern.pulses = {2200}; break;
        }
    }

    bool VrHaptics::headsetRemoved() {
        // Only a proximity reading can resume capture. Motion alone cannot prove the headset is worn.
        static bool removed = false;
        static int wornSamples = 0;
        static Clock::time_point nextRead{};
        const auto now = Clock::now();
        if (now < nextRead) {
            return removed;
        }
        nextRead = now + std::chrono::milliseconds(100);
        auto* system = runtime();
        constexpr auto HMD = vr::k_unTrackedDeviceIndex_Hmd;
        vr::VRControllerState_t state{};
        if (!system || !system->GetBoolTrackedDeviceProperty(HMD, vr::Prop_ContainsProximitySensor_Bool) ||
            !system->GetControllerState(HMD, &state, sizeof(state))) {
            wornSamples = 0;
            return removed;
        }
        if (!(state.ulButtonPressed & vr::ButtonMaskFromId(vr::k_EButton_ProximitySensor))) {
            removed = true;
            wornSamples = 0;
        } else if (removed && ++wornSamples >= 3) {
            removed = false;
        }
        return removed;
    }

    std::string VrHaptics::controllers() {
        // A connected device still requires a physical pulse test.
        auto* system = runtime();
        if (!system) {
            return "Unavailable";
        }
        const auto connected = [system](vr::ETrackedControllerRole role) {
            const auto index = system->GetTrackedDeviceIndexForControllerRole(role);
            return index != vr::k_unTrackedDeviceIndexInvalid && system->IsTrackedDeviceConnected(index);
        };
        const bool left = connected(vr::TrackedControllerRole_LeftHand);
        const bool right = connected(vr::TrackedControllerRole_RightHand);
        return left && right ? "Both connected" : left ? "Left only" : right ? "Right only" : "Disconnected";
    }

    void VrHaptics::clear() {
        std::lock_guard lock(patternMutex);
        pattern = {};
        retryError = {};
    }

    void VrHaptics::poll() {
        // Discard stale feedback instead of playing several pulses after a stall.
        const auto& config = Config::get();
        if (!config.vr || !config.vrHaptics) {
            return;
        }
        std::lock_guard lock(patternMutex);
        const auto now = Clock::now();
        if (!pattern.pulses[0] || now < pattern.next) {
            return;
        }
        if (now > pattern.next + 400ms || !LoadEpoch::isReady(pattern.epoch)) {
            pattern = {};
            return;
        }
        auto* system = runtime();
        if (!system) {
            pattern = {};
            return;
        }
        auto hand = pattern.hand;
        if (hand == Hand::AUTO_HAND) {
            hand = static_cast<Hand>(static_cast<int>(config.vrHapticHand));
        }
        const bool left = hand == Hand::LEFT || (hand == Hand::AUTO_HAND && config.vrLeftHanded);
        const auto index = system->GetTrackedDeviceIndexForControllerRole(left ? vr::TrackedControllerRole_LeftHand : vr::TrackedControllerRole_RightHand);
        if (index != vr::k_unTrackedDeviceIndexInvalid && system->IsTrackedDeviceConnected(index)) {
            system->TriggerHapticPulse(index, 0, static_cast<unsigned short>(pattern.pulses[0] * config.vrStrength / 100));
        }
        pattern.pulses = {pattern.pulses[1], pattern.pulses[2], 0};
        pattern.next = now + 105ms;
    }
}
