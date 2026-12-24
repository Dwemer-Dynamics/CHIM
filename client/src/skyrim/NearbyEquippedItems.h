// Reads the weapons, armor, ammunition and carried lights one loaded NPC has equipped right now, as plain
// values that can leave the game thread. It reports equipped state only: it never infers what the actor
// looks like, what is covered or uncovered, or which skin or body model the actor uses.
#pragma once

#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <cstddef>
#include <cstdint>
#include <cstring>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // One distinct base form the actor has equipped. No engine pointer is kept.
    struct NearbyEquippedItem {
        RE::FormID baseId = 0;
        std::string plugin;
        std::string name;
    };

    // Samples current hand equipment and the current third-person biped slots of one actor.
    class NearbyEquippedItems {
    public:
        static constexpr std::size_t MAX_ITEMS = 8;
        static constexpr std::size_t MAX_NAME_BYTES = 160;
        // Armor is left out unless its slot addon is found within this many of its own addons.
        static constexpr std::uint32_t MAX_ADDON_CHECKS = 16;
        // The base game's "Unarmed" placeholder weapon, which the engine places in an empty hand.
        static constexpr RE::FormID UNARMED_WEAPON_ID = 0x000001F4;
        // Vanilla clothing and armor slots: head (30), body (32), hands (33), forearms (34), amulet (35),
        // ring (36), feet (37), calves (38), shield (39) and circlet (42). Hair (31) alone is a wig or a
        // hair mesh, not clothing. A non-playable armor is reported only when it covers one of these.
        static constexpr std::uint32_t CLOTHING_SLOTS =
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kHead) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kBody) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kHands) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kForearms) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kAmulet) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kRing) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kFeet) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kCalves) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kShield) |
            static_cast<std::uint32_t>(RE::BGSBipedObjectForm::BipedObjectSlot::kCirclet);

        // Returns at most MAX_ITEMS items, or nothing when argActor is not the expected loaded NPC.
        // argActor is borrowed: the engine owns it, the caller must keep it valid for this call, and no
        // pointer is retained. Call on the engine main thread; the reading is valid only for that moment.
        // Anything that cannot be confirmed is left out, so a missing item never means the actor lacks it.
        static std::optional<std::vector<NearbyEquippedItem>> read(RE::Actor* argActor, RE::FormID argExpectedRef) {
            // The biped layout and slot ABI are only trusted on the runtime the sibling readers pin.
            if (REL::Module::IsVR() || REL::Module::get().version() != REL::Version{1, 6, 1170, 0} ||
                !ActorCondition::onMainThread() || !argActor || argExpectedRef == 0 ||
                argActor->GetFormID() != argExpectedRef || argActor->IsPlayerRef() || argActor->IsDeleted() ||
                argActor->IsDisabled() || argActor->IsDead() || !argActor->Is3DLoaded() ||
                !argActor->GetParentCell() || !argActor->GetActorRuntimeData().currentProcess) {
                return std::nullopt;
            }
            std::vector<NearbyEquippedItem> items;
            items.reserve(MAX_ITEMS);

            // Hands come from the AI process, which holds what is equipped whether drawn or sheathed.
            addCandidate(items, argActor->GetEquippedObject(false), *argActor);
            addCandidate(items, argActor->GetEquippedObject(true), *argActor);

            // Copying the smart pointer keeps the biped alive while its slots are read. Only the current
            // objects array is used; bufferedObjects holds pending changes that may never apply.
            const RE::BSTSmartPointer<RE::BipedAnim> biped = argActor->GetBiped(false);
            if (biped && biped->root && biped->actorRef.get().get() == argActor) {
                for (std::uint32_t slot = 0; slot < RE::BIPED_OBJECTS::kEditorTotal && items.size() < MAX_ITEMS;
                    ++slot) {
                    const auto& object = biped->objects[slot];
                    auto* armor = object.item ? object.item->As<RE::TESObjectARMO>() : nullptr;
                    const auto slotBit = static_cast<RE::BGSBipedObjectForm::BipedObjectSlot>(1u << slot);
                    // A slot entry counts only when it agrees with the armor record: the armor claims the
                    // slot and the slot's addon is one of the armor's own. Anything else may be stale.
                    if (armor && object.addon && armor->HasPartOf(slotBit) && ownsAddon(*armor, *object.addon)) {
                        addCandidate(items, armor, *argActor);
                    }
                }
                // The quiver slot holds the ammunition shown for the equipped bow or crossbow.
                const auto& quiver = biped->objects[RE::BIPED_OBJECTS::kQuiver];
                if (quiver.item && quiver.item->Is(RE::FormType::Ammo)) {
                    addCandidate(items, quiver.item, *argActor);
                }
            }

            // The actor must still be the same loaded NPC after the reads.
            if (argActor->GetFormID() != argExpectedRef || argActor->IsDeleted() || argActor->IsDisabled() ||
                !argActor->Is3DLoaded() || !argActor->GetActorRuntimeData().currentProcess) {
                return std::nullopt;
            }
            return items;
        }

    private:
        // True when argAddon is among the first MAX_ADDON_CHECKS addons of argArmor.
        // A match beyond that bound counts as unconfirmed, so the armor is left out.
        static bool ownsAddon(const RE::TESObjectARMO& argArmor, const RE::TESObjectARMA& argAddon) {
            const std::uint32_t count = argArmor.armorAddons.size();
            for (std::uint32_t index = 0; index < count && index < MAX_ADDON_CHECKS; ++index) {
                if (argArmor.armorAddons[index] == &argAddon) {
                    return true;
                }
            }
            return false;
        }

        // True only for base forms positively known to be wearable or wieldable gear. Playability is read
        // from the record header and data flags the pinned SDK declares; either flag excludes a weapon or
        // ammunition. Non-playable armor counts only on a vanilla clothing slot (see CLOTHING_SLOTS).
        // Skins, the unarmed placeholder, spells and every other type are never reported.
        static bool isEquipment(const RE::TESForm& argForm, const RE::Actor& argActor) {
            switch (argForm.GetFormType()) {
                case RE::FormType::Armor: {
                    const auto* base = argActor.GetActorBase();
                    const auto* race = argActor.GetRace();
                    const auto* armor = argForm.As<RE::TESObjectARMO>();
                    const bool skin = armor == argActor.GetSkin() || (base && (armor == base->skin || armor == base->farSkin)) ||
                        (race && armor == race->skin);
                    if (!armor || skin) {
                        return false;
                    }
                    if ((argForm.GetFormFlags() & RE::TESObjectARMO::RecordFlags::kNonPlayable) == 0) {
                        return true;
                    }
                    // Many NPCs wear their default outfit as non-playable copies of clothes or armor, which the
                    // player can never take, so the inventory and trade menus hide them. They are still what the
                    // NPC visibly wears, so a non-playable piece counts when it covers a vanilla clothing slot.
                    // Body add-ons and effect meshes that mods attach as non-playable armor use the free slots
                    // (44 and up) and stay out.
                    return (armor->GetSlotMask().underlying() & CLOTHING_SLOTS) != 0;
                }
                case RE::FormType::Weapon: {
                    const auto* weapon = argForm.As<RE::TESObjectWEAP>();
                    return weapon && argForm.GetFormID() != UNARMED_WEAPON_ID &&
                        (argForm.GetFormFlags() & RE::TESObjectWEAP::RecordFlags::kNonPlayable) == 0 &&
                        !weapon->weaponData.flags.any(RE::TESObjectWEAP::Data::Flag::kNonPlayable);
                }
                case RE::FormType::Ammo: {
                    const auto* ammo = argForm.As<RE::TESAmmo>();
                    return ammo && (argForm.GetFormFlags() & RE::TESAmmo::RecordFlags::kNonPlayable) == 0 &&
                        !ammo->GetRuntimeData().data.flags.any(RE::AMMO_DATA::Flag::kNonPlayable);
                }
                case RE::FormType::Light: {
                    const auto* light = argForm.As<RE::TESObjectLIGH>();
                    return light && light->CanBeCarried();
                }
                default:
                    return false;
            }
        }

        // Adds argForm once per base FormID when it is plugin-owned equipment with a usable name and the
        // list has room. Equipment that cannot be confirmed is left out instead of being guessed.
        static void addCandidate(std::vector<NearbyEquippedItem>& argItems, RE::TESForm* argForm,
            const RE::Actor& argActor) {
            if (!argForm || argItems.size() >= MAX_ITEMS || !isEquipment(*argForm, argActor)) {
                return;
            }
            const auto id = argForm->GetFormID();
            for (const auto& item : argItems) {
                if (item.baseId == id) {
                    return;
                }
            }
            // Run-time (FF) forms are reused by the game and have no owning plugin, so they cannot be named stably.
            auto plugin = ReferenceResolver::owningPlugin(id);
            const char* text = argForm->GetName();
            const auto length = text ? strnlen(text, MAX_NAME_BYTES + 1) : 0;
            const std::string_view name(text ? text : "", length);
            bool printable = length > 0 && length <= MAX_NAME_BYTES;
            for (const unsigned char letter : name) {
                printable = printable && letter >= 0x20 && letter != 0x7F;
            }
            if (id == 0 || argForm->IsDynamicForm() || argForm->IsDeleted() || plugin.empty() || !printable ||
                name == "<Missing Name>") {
                return;
            }
            argItems.push_back({id, std::move(plugin), std::string(name)});
        }
    };
}
