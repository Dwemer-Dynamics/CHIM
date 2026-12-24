// The reference the player is aiming at. On SE/AE that is the crosshair target. Skyrim VR keeps one
// target per device (left controller, right controller, headset) in the same engine object, so its
// first field is only the left controller's. See docs/design/vr.md.

#pragma once

namespace chim {
    // Reads the player's aimed-at reference the same way on every runtime.
    class Crosshair {
    public:
        // Game thread. The aimed-at reference from argPick, or an empty ref when argPick is null or aims at
        // nothing. On VR the right controller wins, then the headset, then the left controller.
        static RE::NiPointer<RE::TESObjectREFR> target(const RE::CrosshairPickData* argPick);

        // Game thread. The handle of that same reference, for callers that keep a handle rather than a pointer.
        static RE::ObjectRefHandle targetHandle(const RE::CrosshairPickData* argPick);
    };
}
