// What one NPC can see from its own eyes: a bounded scan of the people and objects in a cone in front of it that
// it has a clear line of sight to, tagged for the server's npc_perception field (chim NpcPerception).
#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct PerceptionTag {
        std::uint32_t refId = 0;
        std::string   name;
        std::string   category;  // actor, item, container, furniture, door, activator, light, flora
        std::uint32_t distance = 0;
        std::string   bearing;   // ahead, ahead_left, ahead_right, left, right
        std::string   height;    // level, above, below
        std::vector<std::string> flags;
        std::string   leadsTo;   // a door's destination, or empty
        // The base form's plugin and local FormID ("00012EB7"), for the server's note on what it is for; empty for people.
        std::string   basePlugin;
        std::string   baseLocal;
        // Where the scan aimed at it, in world space, so a picture can name it at its place on screen.
        float pointX = 0.0f;
        float pointY = 0.0f;
        float pointZ = 0.0f;
    };

    struct PerceptionReading {
        std::uint32_t ownerId = 0;
        std::string   cell;
        bool          partial = false;
        std::size_t   visited = 0;
        std::size_t   sightChecks = 0;
        std::vector<PerceptionTag> tags;

        // {"owner_rid", "cell", "tags": [...]} as chim's NpcPerception reads it.
        nlohmann::json toJson() const;
        // One short line per tag for a text report, such as the Inspect Surroundings result.
        std::string toText() const;
    };

    class PerceptionScan {
    public:
        static constexpr std::size_t MAX_TAGS = 24;

        // Skyrim main thread. Scans a cone of argFovDegrees in front of argNpc's eyes, out to argRange game units,
        // and keeps what the NPC can see, nearest and most notable first. Returns nothing for the player, a dead,
        // disabled or unloaded NPC, or off the main thread. The result is plain data and holds no game pointers.
        static std::optional<PerceptionReading> read(RE::Actor* argNpc, float argFovDegrees, float argRange);
    };
}
