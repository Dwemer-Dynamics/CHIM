// One fresh look at the actors and creatures around an NPC, measured from that NPC. It is read
// only when a dialogue action asks, never on a timer. It knows nothing about the server.

#pragma once

#include <cstddef>
#include <string>
#include <vector>

namespace chim {
    // One actor the look kept, as plain values that may leave the game thread.
    struct SurroundingsActor {
        // Distance from the looking NPC, in game units (about 70 per metre).
        float distance = 0.0f;
        std::string name;
        // True when the actor does not have the ActorTypeNPC keyword, the same test a dialogue
        // request uses for is_creature.
        bool creature = false;
        bool dead = false;
        // Hostile to the looking NPC, not to the player.
        bool hostile = false;
        // In a scene. Only set when no earlier cue applies.
        bool busy = false;
        bool inCombat = false;
        bool restrained = false;
        bool unconscious = false;
        bool sleeping = false;
    };

    // The actors a look could read. ready is false when the NPC's cell or the process list could
    // not be used, so an empty actors list is never read as "nobody was there".
    struct SurroundingsScan {
        bool ready = false;
        // The process list was longer than the scan cap, so some handles were not visited.
        bool truncated = false;
        // Nearest first.
        std::vector<SurroundingsActor> actors;
    };

    // Reads the loaded actors around one NPC. Game thread only.
    class NpcSurroundings {
    public:
        // Donor LookAround (CHIM 3764eea9) passed HERIKA_MAX_VISION_RANGE, 5000 units, as both the
        // include range and the far cutoff. An actor at or beyond this distance is left out, so the
        // donor "(far away)" label cannot occur.
        static constexpr float RANGE = 5000.0f;
        // A longer high-actor list is not walked to the end. The handles that were not visited are
        // reported as truncated rather than described as absent.
        static constexpr std::size_t MAX_ACTORS_SCANNED = 256;

        // Looks around argNpc once. Empty and not ready when argNpc, its attached cell, or the
        // process list is missing. The player is included when the process list omits them and they
        // still stand in the same place, within RANGE.
        static SurroundingsScan read(RE::Actor* argNpc);
    };
}
