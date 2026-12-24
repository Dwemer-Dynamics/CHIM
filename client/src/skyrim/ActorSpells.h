// Reads the current ordinary spells of a loaded Skyrim NPC on the game thread.
// The dialogue prompt still sends only the form, the name, and the optional plugin.
// Casting, delivery, and hostility stay on the reading for a separate offer.
#pragma once

#include "core/SpellSupport.h"

#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    struct LearnedSpell {
        RE::FormID formId;
        std::string name;
        std::string plugin;
        SpellCastingSupport casting = SpellCastingSupport::Unknown;
        // The spell's own delivery. Empty when that value is not one of the five named kinds.
        std::optional<SpellDeliverySupport> delivery;
        // Effect deliveries, in SpellDeliverySupport order. Zero when one of them could not be named.
        // These bits describe the effects. They are not extra cast modes.
        std::uint8_t effectDeliveries = 0;
        bool hostile = false;
        // True when casting, the spell delivery, and every effect delivery were named, and every
        // effect uses that same delivery. Concentration is included. The prompt list does not use it.
        bool supportKnown = false;
    };

    struct ActorSpellReading {
        std::vector<LearnedSpell> spells;
        bool complete = true;
    };

    class ActorSpells {
    public:
        // An unavailable actor or unqualified runtime has no observation.
        static std::optional<ActorSpellReading> read(RE::Actor* argActor);
    };
}
