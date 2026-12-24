// The [Soulgaze] Key read by gesture ([Soulgaze] Gestures=1):
//   tap         stores a look of the player's current location (ManualCapture Place);
//   double-tap  stores a look of the NPC under the crosshair (ManualCapture Portrait);
//   hold        the NPC who would answer now comments on the scene (Soulgaze key press).
// A tap waits DOUBLE_TAP_SECONDS for a second press before it acts; a hold acts once it has lasted
// HOLD_SECONDS, without waiting for release. With Gestures=0 every press describes the scene at once.

#pragma once

#include <cstdint>

namespace chim {
    class SoulgazeKey {
    public:
        static constexpr float HOLD_SECONDS = 0.7f;
        static constexpr float DOUBLE_TAP_SECONDS = 0.35f;

        static SoulgazeKey& get();
        // Game thread. A bound gesture uses the same scene command as a long press.
        static void describe();

        // Game thread, from the keyboard input sink: one button event of the Soulgaze key.
        // argDown is the first press, argUp the release, argHeldSeconds how long the key is down.
        void onButton(bool argDown, bool argUp, float argHeldSeconds);

    private:
        SoulgazeKey() = default;

        static void capturePlace();
        static void captureTargetedNpc();
        // Game thread: a tap with no second press in time captures the place.
        void onTapTimeout(std::uint64_t argGeneration);

        bool          pressed = false;
        bool          holdFired = false;
        // The second press of a double tap: its hold and release do nothing more.
        bool          swallowRelease = false;
        bool          tapPending = false;
        std::uint64_t generation = 0;
        std::uint64_t inputEpoch = 0;
    };
}
