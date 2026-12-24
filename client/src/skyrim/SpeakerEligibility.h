// The one test of whether an NPC is in a state to talk. Every feature that picks a speaker or plays a
// queued line asks here, so sleeping, knocked-out and busy NPCs are treated the same everywhere.

#pragma once

namespace chim {
    // Game thread only. Reads the actor's live state and keeps nothing. Each level includes the one before.
    // Who is registered, near enough or loaded is the caller's own test.
    class SpeakerEligibility {
    public:
        // Alive and not unconscious: able to say anything at all, including a line already queued.
        // An NPC in bleedout is wounded but awake and may still speak.
        static bool conscious(RE::Actor& argActor);

        // Conscious and not going to bed, asleep or waking up: may be picked to answer a player who did
        // not point at a particular NPC. Looking at a sleeper still addresses them.
        static bool awake(RE::Actor& argActor);

        // Awake and not taking part in a game scene: may start talking on its own (idle, event, quest
        // and companion comments).
        static bool mayVolunteer(RE::Actor& argActor);

        // True while the game owns argActor's voice and attention: it plays a part in a game scene, or the
        // player has vanilla dialogue open with it. Always false with [Dialogue] SceneSafety off. CHIM lines
        // and actions wait for such an actor and never silence its own voice.
        static bool busyInGame(RE::Actor& argActor);

        // Names why argActor is busy in the game ("scene" or "dialogue_menu"), or nullptr when it is not.
        static const char* busyReason(RE::Actor& argActor);
    };
}
