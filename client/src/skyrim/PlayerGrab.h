// The world object the player is holding. On SE/AE that is the grab-key hold the engine keeps for the
// player. Skyrim VR has no such hold: an object is held in a hand, and the hand that holds it is read
// through the public mod API of HIGGS, the VR hand-physics mod most VR players use. Without HIGGS a VR
// player holds nothing here. See docs/design/vr.md.

#pragma once

#include <nlohmann/json.hpp>

#include <array>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Reads what the player is holding, the same way on every runtime the plugin supports.
    class PlayerGrab {
    public:
        // Plain values only. Two instances of the same base item remain distinct.
        struct Item {
            RE::FormID id;
            RE::FormID base;
            std::string name;
            std::string hand;
        };

        // An absent reading means no hand interface. A present, empty reading means nothing held.
        static std::optional<std::vector<Item>> items();
        static void changed();
        static bool refreshDue();

        // Which hand holds the object. FLAT is the grab key of SE/AE, which has no hand.
        enum class Hand { FLAT, LEFT, RIGHT };

        // One held object and the hand that holds it.
        struct Held {
            RE::NiPointer<RE::TESObjectREFR> ref;
            Hand hand = Hand::FLAT;
        };

        // Main thread, at kPostPostLoad. On Skyrim VR asks HIGGS for its API once and logs whether it
        // answered. Does nothing on SE/AE.
        static void connect();
        // True only after the optional hand API answered.
        static bool connected();

        // Game thread. Return one distinct held object. Two different objects make a handover ambiguous.
        static Held held();

        // Game thread. The object held with the SE/AE grab key, or an empty ref. Read by the runtime's own offset
        // because the pinned CommonLib predates Skyrim 1.7.99. Polling it never changes the player. On VR this is
        // CommonLib's answer, which is always empty: VR hands are read through held().
        static RE::NiPointer<RE::TESObjectREFR> grabKeyRef();

        // Game thread. Every object the player holds: the grab-key object first on SE/AE (the second is empty),
        // the right then the left hand on VR. Empty refs where nothing is held.
        static std::array<RE::NiPointer<RE::TESObjectREFR>, 2> heldRefs();

        // Game thread. True while the player still holds argRef in a hand or with the grab key.
        static bool holds(const RE::TESObjectREFR* argRef);

        // Game thread, SE/AE only. Starts the engine's grab-key hold on argRef, as if the player had held the
        // grab key while aiming at it: the crosshair's grab pick is pointed at argRef, then the engine's own
        // start-grab function runs, so everything after that is vanilla. True when the engine then holds
        // argRef. Always false on VR, where hands belong to HIGGS.
        static bool startGrabKey(RE::TESObjectREFR& argRef);

        // Game thread. What the player holds as {name, owner}, for the prompt, or null when nothing named is held.
        // An actor (a dragged body) is not reported. owner is the NPC the object belongs to: its own owner, or the
        // cell's when taking it would be stealing. Left out when there is none, it is a faction or it is the player.
        static nlohmann::json describeHeld();

        // Game thread. True when a physics body is found on argRef's model, where startGrabKey looks for it.
        static bool hasBody(const RE::TESObjectREFR& argRef);

        // The hand label for actions, scenes and logs: "flat", "left" or "right".
        static const char* handName(Hand argHand);
    };
}
