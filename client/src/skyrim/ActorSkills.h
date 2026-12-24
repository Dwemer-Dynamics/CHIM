// A read-only snapshot of the selected Skyrim NPC's live skills.
#pragma once

#include <array>
#include <cstdint>
#include <optional>
#include <string_view>

namespace RE {
    class Actor;
}

namespace chim {
    struct SkillValue {
        std::string_view name;
        std::optional<float> base;
        std::optional<float> current;
    };

    struct ActorSkillsReading {
        std::uint16_t level;
        std::array<SkillValue, 18> skills;
    };

    class ActorSkills {
    public:
        // Refuse unavailable actors and callers outside Skyrim's main thread.
        static std::optional<ActorSkillsReading> read(RE::Actor* actor, std::uint32_t expectedRef, bool allowPlayer = false);
    };
}
