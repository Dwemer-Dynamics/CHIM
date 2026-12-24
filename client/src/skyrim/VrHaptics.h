// Short controller feedback for manual voice input and native prompts.
#pragma once

namespace chim {
    class VrHaptics {
    public:
        enum class Cue { START, SEND, CANCEL, ERROR_TAKE, MUTE, UNMUTE, QUESTION, RELEASE };
        enum class Hand { AUTO_HAND, RIGHT, LEFT };

        // Thread safe. A newer event replaces any remaining pulses.
        static void play(Cue argCue, Hand argHand = Hand::AUTO_HAND);
        // Only the game thread touches the VR runtime.
        static void poll();
        // Probe both roles without starting a runtime or vibrating a controller.
        static std::string controllers();
        // Game thread only. An unsupported headset leaves open mic unchanged.
        static bool headsetRemoved();
        // A load or disconnect invalidates the current pattern.
        static void clear();
    };
}
