// Copies spell-reading rows. See CastSpellOfferRows.h.
#include "features/actions/CastSpellOfferRows.h"

#include "features/references/ReferenceResolver.h"

#include <utility>

namespace chim {
    std::vector<CastSpellOffer::Spell> CastSpellOfferRows::fromReading(const ActorSpellReading& argReading) {
        // The reading already applied the scan cap and the ordinary-spell filter.
        std::vector<CastSpellOffer::Spell> spells;
        spells.reserve(argReading.spells.size());
        for (const auto& learned : argReading.spells) {
            CastSpellOffer::Spell row;
            row.rid = ReferenceResolver::toRid(learned.formId);
            row.name = learned.name;
            row.plugin = learned.plugin;
            row.casting = learned.casting;
            row.delivery = learned.delivery;
            row.effectDeliveries = learned.effectDeliveries;
            row.hostile = learned.hostile;
            row.supported = learned.supportKnown;
            spells.push_back(std::move(row));
        }
        return spells;
    }
}
