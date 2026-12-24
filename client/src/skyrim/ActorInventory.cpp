// Actor inventory reading. See ActorInventory.h.

#include "skyrim/ActorInventory.h"

#include "core/NamedStackOrder.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"

#include <limits>
#include <utility>

namespace chim {
    InventorySnapshot ActorInventory::read(RE::TESObjectREFR* argActor, std::size_t argLimit) {
        // GetInventory merges the base container with the changes made in game, so the counts are the
        // ones the player would see. Gold is reported apart, and non-playable weapons and armor (such
        // as creature skins) are left out because no one can take or use them, as are unresolved
        // leveled lists.
        // Gold is counted from the inventory itself (form 0xF) and not with Actor::GetGoldAmount: that
        // call looks up the gold default object, which resolves to an invalid pointer on game 1.6.1170
        // with this CommonLibSSE-NG build and crashes the game.
        InventorySnapshot snapshot;
        if (!argActor) {
            return snapshot;
        }

        auto inventory = argActor->GetInventory();
        for (const auto& [object, data] : inventory) {
            const auto& [count, entry] = data;
            if (!object || count <= 0) {
                continue;
            }
            if (object->IsGold()) {
                snapshot.gold += count;
                continue;
            }
            if (object->IsDeleted()) {
                continue;
            }
            // Leveled lists (LVLI) show up when the base container lists one that the game has not yet
            // turned into real items, which happens for NPCs whose inventory was never generated in
            // this save. They have no name, value or weight, so they are left out.
            // Possible future enhancement: report them as unresolved entries, or ask the game to roll
            // the list (e.g. through TESLeveledList::CalculateCurrentFormList at the actor's level) so
            // the server sees the items the NPC is likely to carry.
            if (object->Is(RE::FormType::LeveledItem)) {
                continue;
            }
            if ((object->IsArmor() || object->IsWeapon() || object->IsAmmo()) && !object->GetPlayable()) {
                continue;
            }
            if (snapshot.items.size() >= argLimit) {
                snapshot.truncated = true;
                break;
            }

            InventoryItem item;
            item.formId = object->GetFormID();
            item.plugin = ReferenceResolver::owningPlugin(item.formId);
            // The entry's name includes a custom name, such as a renamed enchanted item.
            item.name = entry ? Text::from(entry->GetDisplayName()) : std::string();
            if (item.name.empty()) {
                item.name = Text::from(object->GetName());
            }
            item.type = std::string(RE::FormTypeToString(object->GetFormType()));
            item.count = count;
            item.equipped = entry && entry->IsWorn();
            item.value = entry ? entry->GetValue() : object->GetGoldValue();
            item.weight = object->GetWeight();
            snapshot.items.push_back(std::move(item));
        }
        return snapshot;
    }

    InventoryObservationRead ActorInventory::readNamedStacks(RE::Actor* argActor, std::size_t argLimit) {
        // The filters match read(): gold stays out of the item list, and deleted forms, unresolved
        // leveled lists and non-playable weapons, armor and ammo are not stacks anyone can use.
        // The walk does not stop at argLimit, so gold behind that cap is still counted and worn
        // stacks are not dropped just because the container listed them late.
        InventoryObservationRead reading;
        if (!argActor) {
            return reading;
        }

        std::int64_t gold = 0;
        bool         goldOverflow = false;
        bool         omitted = false;
        auto         inventory = argActor->GetInventory();
        for (const auto& [object, data] : inventory) {
            const auto& [count, entry] = data;
            const std::int64_t stackCount = count;
            if (!object || stackCount <= 0) {
                continue;
            }
            if (object->IsGold()) {
                if (!goldOverflow) {
                    gold += stackCount;
                    if (gold > std::numeric_limits<std::int32_t>::max()) {
                        goldOverflow = true;
                    }
                }
                continue;
            }
            if (object->IsDeleted()) {
                continue;
            }
            if (object->Is(RE::FormType::LeveledItem)) {
                continue;
            }
            if ((object->IsArmor() || object->IsWeapon() || object->IsAmmo()) && !object->GetPlayable()) {
                continue;
            }
            if (stackCount > std::numeric_limits<std::int32_t>::max()) {
                omitted = true;
                continue;
            }

            InventoryItem item;
            item.formId = object->GetFormID();
            item.plugin = ReferenceResolver::owningPlugin(item.formId);
            item.name = entry ? Text::from(entry->GetDisplayName()) : std::string();
            if (item.name.empty()) {
                item.name = Text::from(object->GetName());
            }
            if (item.name.empty()) {
                continue;
            }
            item.type = std::string(RE::FormTypeToString(object->GetFormType()));
            item.count = static_cast<std::int32_t>(stackCount);
            item.equipped = entry && entry->IsWorn();
            item.value = entry ? entry->GetValue() : object->GetGoldValue();
            item.weight = object->GetWeight();
            reading.snapshot.items.push_back(std::move(item));
        }

        NamedStackOrder::retain(reading.snapshot.items, argLimit, reading.snapshot.truncated);
        if (omitted) {
            reading.snapshot.truncated = true;
        }
        if (!goldOverflow && gold >= 0 && gold <= std::numeric_limits<std::int32_t>::max()) {
            reading.snapshot.gold = static_cast<std::int32_t>(gold);
            reading.goldKnown = true;
        } else {
            reading.snapshot.gold = 0;
            reading.goldKnown = false;
            reading.snapshot.truncated = true;
        }
        return reading;
    }

    nlohmann::json ActorInventory::toJson(const InventorySnapshot& argSnapshot) {
        // FormIDs use the server's rid text, like every other reference the plugin sends.
        auto items = nlohmann::json::array();
        for (const auto& item : argSnapshot.items) {
            items.push_back({
                {"rid", ReferenceResolver::toRid(item.formId)},
                {"plugin", item.plugin},
                {"name", item.name},
                {"type", item.type},
                {"count", item.count},
                {"equipped", item.equipped},
                {"value", item.value},
                {"weight", item.weight},
            });
        }
        return {{"items", std::move(items)}, {"gold", argSnapshot.gold}, {"truncated", argSnapshot.truncated}};
    }
}
