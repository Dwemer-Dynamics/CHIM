// Visible worn and wielded gear. See VisibleGear.h.

#include "skyrim/VisibleGear.h"

#include "core/Text.h"
#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <array>
#include <utility>

namespace chim {
    namespace {
        // The base game's "Unarmed" placeholder weapon, which the engine places in an empty hand.
        constexpr RE::FormID UNARMED_WEAPON_ID = 0x000001F4;

        // Adds argForm once, when it has a name and the list has room.
        void add(std::vector<VisibleItem>& argItems, std::vector<RE::FormID>& argSeen, const RE::TESForm& argForm, const char* argSlot) {
            if (argItems.size() >= VisibleGear::MAX_ITEMS || std::ranges::find(argSeen, argForm.GetFormID()) != argSeen.end()) {
                return;
            }
            const char* text = argForm.GetName();
            if (!text || !*text) {
                return;
            }
            auto name = Text::limit(Text::from(text), VisibleGear::MAX_NAME_BYTES);
            if (name.empty() || name == "<Missing Name>") {
                return;
            }
            argSeen.push_back(argForm.GetFormID());
            argItems.push_back({std::move(name), argSlot});
        }
    }

    std::vector<VisibleItem> VisibleGear::read(RE::Actor* argActor) {
        std::vector<VisibleItem> items;
        if (!ActorCondition::onMainThread() || !argActor || argActor->IsDeleted() || argActor->IsDisabled() || !argActor->Is3DLoaded() ||
            !argActor->GetActorRuntimeData().currentProcess) {
            return items;
        }
        std::vector<RE::FormID> seen;
        // Hands first: what is drawn or readied matters most. Weapons and torches only; a shield is listed as worn.
        for (const bool left : {false, true}) {
            auto* form = argActor->GetEquippedObject(left);
            if (!form || form->GetFormID() == UNARMED_WEAPON_ID || !(form->Is(RE::FormType::Weapon) || form->Is(RE::FormType::Light))) {
                continue;
            }
            add(items, seen, *form, left ? "left_hand" : "right_hand");
        }
        using Slot = RE::BGSBipedObjectForm::BipedObjectSlot;
        constexpr std::array<std::pair<Slot, const char*>, 9> SLOTS{{{Slot::kBody, "body"}, {Slot::kHead, "head"},
            {Slot::kCirclet, "circlet"}, {Slot::kHands, "hands"}, {Slot::kFeet, "feet"}, {Slot::kShield, "shield"},
            {Slot::kAmulet, "amulet"}, {Slot::kRing, "ring"}, {Slot::kForearms, "hands"}}};
        for (const auto& [slot, label] : SLOTS) {
            // A piece covering several slots is listed once, at the first of them.
            if (const auto* armor = argActor->GetWornArmor(slot)) {
                add(items, seen, *armor, label);
            }
        }
        return items;
    }
}
