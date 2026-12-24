// Reads current faction membership for a live NPC without traversing or mutating faction lists.
// read() is the listener snapshot: ranks for its own guild manifest. readNearbyMemberships() is
// separate and returns only allowlisted Skyrim.esm local form IDs, never ranks. readAll() lists every
// membership of an actor for NPC registration; the server decides which of them may be shown.
#pragma once

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct ActorFactionRank {
        RE::FormID localId;
        std::int32_t rank;
    };

    struct ActorFactionReading {
        // All IDs in this initial manifest belong to Skyrim.esm.
        std::vector<ActorFactionRank> guilds;
        bool complete = true;
    };

    // One current membership with the values read from its faction record.
    struct ActorMembership {
        RE::FormID   formId = 0;
        std::int32_t rank = 0;
        std::string  name;
        bool         vendor = false;
        bool         crime = false;
    };

    class ActorFactions {
    public:
        // Most memberships and name bytes readAll() returns for one actor.
        static constexpr std::size_t MAX_MEMBERSHIPS = 128;
        static constexpr std::size_t MAX_NAME_LENGTH = 128;

        // Game thread. Every faction argActor belongs to now (base record plus the changes of the
        // save; a negative rank means not a member). Run-time factions are left out, as they have no
        // stable ID. Above MAX_MEMBERSHIPS, nameless factions that neither trade nor take crime
        // reports are dropped first.
        static std::vector<ActorMembership> readAll(RE::Actor& argActor);

        // Reads a live NPC on the game thread and returns values with no engine pointers.
        static std::optional<ActorFactionReading> read(RE::Actor* actor, RE::FormID expectedRef);

        // Game thread. Confirmed memberships of one live NPC in the nearby allowlist, as Skyrim.esm
        // local form IDs and nothing else. Nothing when argActor fails the same checks as read().
        // An empty vector means no membership was confirmed. Ranks are not returned.
        static std::optional<std::vector<RE::FormID>> readNearbyMemberships(RE::Actor* argActor, RE::FormID argExpectedRef);
    };
}
