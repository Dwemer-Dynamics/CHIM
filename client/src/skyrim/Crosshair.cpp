// The player's aimed-at reference. See Crosshair.h.

#include "skyrim/Crosshair.h"

namespace chim {
    RE::ObjectRefHandle Crosshair::targetHandle(const RE::CrosshairPickData* argPick) {
        // SE/AE: the one crosshair target at +0x04.
        if (!argPick) {
            return {};
        }
        if (!REL::Module::IsVR()) {
            return argPick->target[0];
        }
        // VR keeps one target per device; the right controller wins, then the headset, then the left controller.
        using Device = RE::VRControls::VR_DEVICE;
        for (const auto device : {Device::kRightController, Device::kHeadset, Device::kLeftController}) {
            if (argPick->target[device].get()) {
                return argPick->target[device];
            }
        }
        return {};
    }

    RE::NiPointer<RE::TESObjectREFR> Crosshair::target(const RE::CrosshairPickData* argPick) {
        // The handle above, resolved once; a stale handle reads as nothing.
        return targetHandle(argPick).get();
    }
}
