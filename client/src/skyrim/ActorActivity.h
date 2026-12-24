// Reads what one actor is doing right now (posture, furniture, sneaking, weapon drawn, fighting, restrained,
// unconscious, in a scene) into plain values that can leave the game thread. It reads on demand and keeps nothing,
// so a reading is never older than the call. It knows nothing about how the result is sent.

#pragma once

#include <optional>
#include <string>

namespace chim {
    // One reading. A false flag or an empty text means "not seen", never a confirmed opposite.
    struct ActorActivityReading {
        bool sitting = false;
        bool sleeping = false;
        bool sneaking = false;
        bool weaponDrawn = false;
        bool inCombat = false;
        bool restrained = false;
        bool unconscious = false;
        bool bleedingOut = false;
        // In a staged scene, such as a quest conversation or a performance.
        bool inScene = false;
        // The display name of the furniture the actor occupies.
        std::string furniture;
        // The display name of the actor being fought.
        std::string combatTarget;
    };

    // Reads actor activity.
    class ActorActivity {
    public:
        // Longest furniture or target name kept, in bytes.
        static constexpr std::size_t MAX_NAME_BYTES = 80;

        // Returns nothing unless this runs on the engine's main thread and the actor is present, enabled, not
        // deleted, alive, loaded and has an AI process.
        static std::optional<ActorActivityReading> read(RE::Actor* argActor);
    };
}
