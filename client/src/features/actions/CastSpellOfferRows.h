// Copies an ActorSpells reading into offer rows. The plugin compiles this. The offline checker does not.
// CastSpellCapture calls fromReading on the game thread after the prompt list has taken the same reading.

#pragma once

#include "features/actions/CastSpellOffer.h"
#include "skyrim/ActorSpells.h"

#include <vector>

namespace chim {
    // Turns the current reading into offer rows without visiting the actor again.
    class CastSpellOfferRows {
    public:
        // Game thread, like ActorSpells::read. Keeps every spell the reading kept, including ones
        // the offer will later omit because their casting or delivery is unknown.
        static std::vector<CastSpellOffer::Spell> fromReading(const ActorSpellReading& argReading);
    };
}
