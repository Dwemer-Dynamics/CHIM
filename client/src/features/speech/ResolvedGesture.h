// One named gesture the server may attach to an ordinary NPC reply. The fields are plain data:
// the animation event is remembered only so the game can confirm the idle record. Nothing here
// plays an animation or talks to the game.

#pragma once

#include <nlohmann/json.hpp>

#include <cstdint>
#include <string>

namespace chim {
    // The idle a reply may play, already checked for shape. localFormId is the plugin-local value
    // with its load-order byte zero, never a full runtime FormID.
    struct ResolvedGesture {
        std::string   cue;
        std::string   variant;
        std::string   eventName;
        std::string   plugin;
        std::uint32_t localFormId = 0;
        std::string   customToken;

        // How accept() classified one JSON value.
        enum class DecisionState { ACCEPTED, REFUSED };

        struct Decision;

        // Accepts one resolved_gesture object, or refuses it. A refusal leaves the reply able to speak.
        // The event name is kept as text and is never a request to fire that event.
        static Decision accept(const nlohmann::json& argGesture);
    };

    // Carries either one checked gesture or the reason it was refused.
    struct ResolvedGesture::Decision {
        DecisionState   state = DecisionState::REFUSED;
        const char*     reason = nullptr;
        ResolvedGesture gesture;
    };
}
