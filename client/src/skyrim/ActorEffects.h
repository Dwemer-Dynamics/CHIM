// Reads bounded NPC effect facts into plain values on Skyrim's main thread.
#pragma once

#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace RE {
    class Actor;
}

namespace chim {
    enum class ActorEffectKind { Disease, Poison, Effect };

    struct ActorEffectEntry {
        std::uint32_t sourceId;
        std::uint32_t effectId;
        ActorEffectKind kind;
        std::string name;
    };

    struct ActorEffectsReading {
        bool complete = true;
        std::vector<ActorEffectEntry> effects;
    };

    class ActorEffects {
    public:
        // Call with the revalidated listener for the current load. Null means unavailable.
        static std::optional<ActorEffectsReading> read(RE::Actor* actor, std::uint32_t expectedRef);
    };
}
