// Lists the actors the player's camera is showing right now, from game data alone: loaded, alive,
// inside the camera's view and with a clear line of sight from the player. It knows nothing about the
// server or about which actors CHIM manages; callers filter the result.

#pragma once

#include <cstddef>
#include <vector>

namespace chim {
    // One actor in view, as plain values that may leave the game thread.
    struct ActorInView {
        RE::FormID formId = 0;
        // Distance from the player, in game units (about 70 per metre).
        float      distance = 0.0f;
    };

    // Reads the actors in view. Game thread only: it walks engine lists and asks the engine for sight.
    class ActorsInView {
    public:
        // The engine's sight test is costly, so only the nearest candidates are tested.
        static constexpr std::size_t MAX_SIGHT_CHECKS = 16;
        // A crowded cell is not scanned at all rather than slowing a frame.
        static constexpr std::size_t MAX_ACTORS_SCANNED = 256;

        // Returns up to argLimit actors within argMaxDistance of the player, nearest first. Empty when
        // the player, the camera or the actor list is not available, or the cell is too crowded.
        static std::vector<ActorInView> read(float argMaxDistance, std::size_t argLimit);
    };
}
