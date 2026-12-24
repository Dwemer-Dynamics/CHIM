// Casting and delivery kinds for an ordinary spell. Plain values only: no game objects.
#pragma once

#include <cstddef>
#include <cstdint>

namespace chim {
    // Fire-and-forget and concentration are the castable kinds ActorSpells keeps.
    // Unknown covers a scroll, a constant effect, or a value this plugin does not name.
    enum class SpellCastingSupport { Unknown, FireAndForget, Concentration };

    // One effect delivery. The order is the order of the bits.
    enum class SpellDeliverySupport { Self, Touch, Aimed, TargetActor, TargetLocation };

    // Bits for a spell's effect deliveries. A spell may record more than one.
    class SpellSupport {
    public:
        static constexpr std::size_t DELIVERY_COUNT = 5;

        // The bit for argDelivery, in the enum's order.
        static constexpr std::uint8_t bit(SpellDeliverySupport argDelivery) {
            return static_cast<std::uint8_t>(1u << static_cast<unsigned>(argDelivery));
        }

        // True when argBits includes argDelivery.
        static constexpr bool has(std::uint8_t argBits, SpellDeliverySupport argDelivery) {
            return (argBits & bit(argDelivery)) != 0;
        }

        // True when the recorded effects are exactly argDelivery. A mix is not that delivery.
        static constexpr bool effectsMatchSpell(std::uint8_t argEffects, SpellDeliverySupport argDelivery) {
            return argEffects == bit(argDelivery);
        }
    };
}
