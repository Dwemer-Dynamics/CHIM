// Interact targeting, pickers and snapshot. See InteractSnapshot.h.

#include "features/interact/InteractSnapshot.h"
#include "skyrim/EffectList.h"
#include "skyrim/Crosshair.h"

#include "core/Text.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/ActorSkills.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <format>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NAME_BYTES = 96;
        constexpr std::size_t MAX_DETAIL_BYTES = 160;
        constexpr std::uint32_t HAVOK_SYSTEM_GROUP_MASK = 0xFFFF0000u;

        // The kind bit of a reference: living or dead actor, or object.
        std::uint8_t kindOf(RE::TESObjectREFR& argReference) {
            auto* actor = argReference.As<RE::Actor>();
            if (!actor) {
                return InteractRun::TARGET_OBJECT;
            }
            return actor->IsDead() ? InteractRun::TARGET_DEAD : InteractRun::TARGET_LIVING;
        }

        // A reference the view may own: loaded, enabled, not deleted, with a base, and not the player.
        bool usable(RE::TESObjectREFR* argReference) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return argReference && argReference != player && argReference->GetFormID() != 0 && argReference->GetBaseObject() &&
                !argReference->IsDisabled() && !argReference->IsDeleted() && argReference->Is3DLoaded();
        }

        // The name a reference shows, or its base's name, or a readable category.
        std::string labelOf(RE::TESObjectREFR& argReference) {
            auto name = InteractSnapshot::plainText(Text::from(argReference.GetDisplayFullName()), MAX_NAME_BYTES);
            if (!name.empty()) {
                return name;
            }
            auto* base = argReference.GetBaseObject();
            name = base ? InteractSnapshot::plainText(Text::from(base->GetName()), MAX_NAME_BYTES) : std::string();
            if (!name.empty()) {
                return name;
            }
            return "Scenery";
        }

        // A category word for a base form, not a guess from its name.
        const char* typeOf(RE::TESForm* argBase) {
            if (!argBase) {
                return "unknown";
            }
            switch (argBase->GetFormType()) {
                case RE::FormType::Weapon:
                    return "weapon";
                case RE::FormType::Armor:
                    return "armor";
                case RE::FormType::AlchemyItem: {
                    auto* potion = argBase->As<RE::AlchemyItem>();
                    if (potion && potion->IsPoison()) {
                        return "poison";
                    }
                    return potion && potion->IsFood() ? "food" : "potion";
                }
                case RE::FormType::Scroll:
                    return "scroll";
                case RE::FormType::Ingredient:
                    return "ingredient";
                case RE::FormType::Container:
                    return "container";
                case RE::FormType::Door:
                    return "door";
                case RE::FormType::Flora:
                    return "plant";
                case RE::FormType::Tree:
                    return "tree";
                case RE::FormType::Activator:
                    return "activator";
                case RE::FormType::Static:
                case RE::FormType::MovableStatic:
                    return "scenery";
                case RE::FormType::Book:
                    return "book";
                case RE::FormType::Misc:
                    return "misc";
                case RE::FormType::Light:
                    return "light";
                case RE::FormType::Furniture:
                    return "furniture";
                case RE::FormType::KeyMaster:
                    return "key";
                case RE::FormType::SoulGem:
                    return "soul_gem";
                case RE::FormType::Ammo:
                    return "ammo";
                case RE::FormType::NPC:
                    return "actor";
                default:
                    return "object";
            }
        }

        // A rounded finite number, or null.
        nlohmann::json rounded(float argValue) {
            if (!std::isfinite(argValue)) {
                return nullptr;
            }
            return std::round(argValue * 10.0f) / 10.0f;
        }

        // current and maximum of one condition value, or null when unreadable.
        nlohmann::json conditionJson(const std::optional<ConditionValue>& argValue) {
            if (!argValue) {
                return nullptr;
            }
            return {{"current", rounded(argValue->current)}, {"max", rounded(argValue->maximum)}};
        }

        // Up to MAX_LISTED_EFFECTS running effects: name, magnitude and seconds left (null when it has no end).
        nlohmann::json activeEffects(RE::Actor* argActor) {
            nlohmann::json rows = nlohmann::json::array();
            auto* target = argActor ? argActor->AsMagicTarget() : nullptr;
            const auto list = EffectList::read(target);
            if (!list) {
                return rows;
            }
            for (auto* active : *list) {
                if (!active || !active->GetBaseObject() || active->conditionStatus == RE::ActiveEffect::ConditionStatus::kFalse ||
                    active->flags.any(RE::ActiveEffect::Flag::kInactive, RE::ActiveEffect::Flag::kDispelled)) {
                    continue;
                }
                const auto name = InteractSnapshot::plainText(Text::from(active->GetBaseObject()->GetName()), MAX_NAME_BYTES);
                if (name.empty()) {
                    continue;
                }
                nlohmann::json remaining = nullptr;
                if (active->duration > 0.0f) {
                    remaining = rounded(std::max(0.0f, active->duration - active->elapsedSeconds));
                }
                rows.push_back({{"name", name}, {"magnitude", rounded(active->magnitude)}, {"remaining_seconds", remaining}});
                if (rows.size() >= InteractSnapshot::MAX_LISTED_EFFECTS) {
                    break;
                }
            }
            return rows;
        }

        // Spells on argActor a dispel step may name: ordinary spells with a running, timed effect. Listed once each.
        nlohmann::json dispellable(RE::Actor* argActor, std::vector<RE::FormID>& argOut) {
            nlohmann::json rows = nlohmann::json::array();
            auto* target = argActor ? argActor->AsMagicTarget() : nullptr;
            const auto list = EffectList::read(target);
            if (!list) {
                return rows;
            }
            for (auto* active : *list) {
                auto* spell = active && active->spell ? active->spell->As<RE::SpellItem>() : nullptr;
                if (!spell || spell->GetSpellType() != RE::MagicSystem::SpellType::kSpell || active->duration <= 0.0f ||
                    active->flags.any(RE::ActiveEffect::Flag::kInactive, RE::ActiveEffect::Flag::kDispelled) ||
                    std::find(argOut.begin(), argOut.end(), spell->GetFormID()) != argOut.end()) {
                    continue;
                }
                const auto name = InteractSnapshot::plainText(Text::from(spell->GetName()), MAX_NAME_BYTES);
                if (name.empty()) {
                    continue;
                }
                rows.push_back({{"index", argOut.size()}, {"name", name}});
                argOut.push_back(spell->GetFormID());
                if (argOut.size() >= InteractSnapshot::MAX_LISTED_EFFECTS) {
                    break;
                }
            }
            return rows;
        }

        // Equipped hands and worn armor slots, as disarm and unequip name them.
        nlohmann::json equipment(RE::Actor* argActor, std::vector<std::pair<int, RE::FormID>>& argOut) {
            nlohmann::json rows = nlohmann::json::array();
            if (!argActor) {
                return rows;
            }
            for (int hand = 0; hand < 2; ++hand) {
                auto* form = argActor->GetEquippedObject(hand == 1);
                if (!form || !form->As<RE::TESObjectWEAP>()) {
                    continue;
                }
                rows.push_back({{"slot", hand}, {"name", InteractSnapshot::plainText(Text::from(form->GetName()), MAX_NAME_BYTES)}, {"kind", "weapon"}});
                argOut.emplace_back(hand, form->GetFormID());
            }
            for (int slot = 30; slot <= 61 && rows.size() < 16; ++slot) {
                auto* armor = argActor->GetWornArmor(static_cast<RE::BGSBipedObjectForm::BipedObjectSlot>(1u << (slot - 30)));
                if (!armor) {
                    continue;
                }
                // A piece covering several slots is listed once, at its first slot.
                const bool listed = std::any_of(argOut.begin(), argOut.end(), [armor](const auto& argEntry) { return argEntry.second == armor->GetFormID(); });
                if (listed) {
                    continue;
                }
                rows.push_back({{"slot", slot}, {"name", InteractSnapshot::plainText(Text::from(armor->GetName()), MAX_NAME_BYTES)}, {"kind", "armor"}});
                argOut.emplace_back(slot, armor->GetFormID());
            }
            return rows;
        }

        bool hasKeyword(RE::Actor* argActor, const char* argEditorId) {
            auto* keyword = RE::TESForm::LookupByEditorID<RE::BGSKeyword>(argEditorId);
            return argActor && keyword && argActor->HasKeyword(keyword);
        }

        // The target part of the snapshot.
        nlohmann::json targetJson(RE::TESObjectREFR& argTarget, std::uint8_t argBit, InteractPlanContext& argContext) {
            auto* base = argTarget.GetBaseObject();
            nlohmann::json target = {{"rid", ReferenceResolver::toRid(argTarget.GetFormID())}, {"name", labelOf(argTarget)},
                {"kind", InteractRun::targetKindWire(argBit)}, {"type", typeOf(base)}};
            if (base) {
                target["base_rid"] = ReferenceResolver::toRid(base->GetFormID());
                target["base_plugin"] = ReferenceResolver::owningPlugin(base->GetFormID());
            }
            auto* actor = argTarget.As<RE::Actor>();
            if (actor) {
                const auto condition = ActorCondition::read(actor, true);
                target["dead"] = actor->IsDead();
                target["health"] = conditionJson(condition.health);
                target["stamina"] = conditionJson(condition.stamina);
                target["magicka"] = conditionJson(condition.magicka);
                if (const auto level = ActorCondition::readLevel(actor)) {
                    target["level"] = *level;
                }
                if (auto* values = actor->AsActorValueOwner()) {
                    target["resistances"] = {{"fire", rounded(values->GetActorValue(RE::ActorValue::kResistFire))},
                        {"frost", rounded(values->GetActorValue(RE::ActorValue::kResistFrost))},
                        {"shock", rounded(values->GetActorValue(RE::ActorValue::kResistShock))},
                        {"magic", rounded(values->GetActorValue(RE::ActorValue::kResistMagic))},
                        {"poison", rounded(values->GetActorValue(RE::ActorValue::kPoisonResist))},
                        {"disease", rounded(values->GetActorValue(RE::ActorValue::kResistDisease))},
                        {"armor", rounded(values->GetActorValue(RE::ActorValue::kDamageResist))}};
                }
                target["active_effects"] = activeEffects(actor);
                target["dispellable"] = dispellable(actor, argContext.dispellable);
                target["equipment"] = equipment(actor, argContext.equipment);
                target["flags"] = {{"essential", actor->IsEssential()}, {"protected", actor->IsProtected()}, {"summoned", actor->IsSummoned()},
                    {"undead", hasKeyword(actor, "ActorTypeUndead")}, {"daedra", hasKeyword(actor, "ActorTypeDaedra")},
                    {"in_combat", actor->IsInCombat()}, {"commanded", actor->IsCommandedActor()}, {"player", actor->IsPlayerRef()}};
            } else {
                const auto openState = RE::BGSOpenCloseForm::GetOpenState(&argTarget);
                const char* open = "none";
                if (openState == RE::BGSOpenCloseForm::OPEN_STATE::kOpen || openState == RE::BGSOpenCloseForm::OPEN_STATE::kOpening) {
                    open = "open";
                } else if (openState == RE::BGSOpenCloseForm::OPEN_STATE::kClosed || openState == RE::BGSOpenCloseForm::OPEN_STATE::kClosing) {
                    open = "closed";
                }
                auto* destructible = base ? base->As<RE::BGSDestructibleObjectForm>() : nullptr;
                target["flags"] = {{"locked", argTarget.IsLocked()}, {"open_state", open}, {"quest_object", argTarget.HasQuestObject()},
                    {"destructible", destructible && destructible->data}, {"count", argTarget.extraList.GetCount()}};
                if (argTarget.IsLocked()) {
                    target["lock_level"] = static_cast<int>(argTarget.GetLockLevel());
                }
                target["scale"] = rounded(argTarget.GetScale());
            }
            if (auto* owner = argTarget.GetOwner()) {
                target["owner"] = InteractSnapshot::plainText(Text::from(owner->GetName()), MAX_NAME_BYTES);
            }
            target["off_limits"] = argTarget.IsOffLimits();
            if (auto* player = RE::PlayerCharacter::GetSingleton(); player && argBit != InteractRun::TARGET_SELF) {
                target["distance"] = rounded(player->GetPosition().GetDistance(argTarget.GetPosition()));
            }
            return target;
        }

        // The player part of the snapshot: level, 18 skills, resources, effects and stance.
        nlohmann::json playerJson(RE::PlayerCharacter& argPlayer) {
            const auto condition = ActorCondition::read(&argPlayer, true);
            nlohmann::json player = {{"health", conditionJson(condition.health)}, {"stamina", conditionJson(condition.stamina)},
                {"magicka", conditionJson(condition.magicka)}, {"in_combat", argPlayer.IsInCombat()}, {"sneaking", argPlayer.IsSneaking()},
                {"active_effects", activeEffects(&argPlayer)}};
            if (const auto skills = ActorSkills::read(&argPlayer, argPlayer.GetFormID(), true)) {
                player["level"] = skills->level;
                nlohmann::json values = nlohmann::json::object();
                for (const auto& skill : skills->skills) {
                    if (skill.current) {
                        values[std::string(skill.name)] = rounded(*skill.current);
                    }
                }
                player["skills"] = std::move(values);
            }
            return player;
        }

        // Facts about the selected item that the planner may use: category, weight, value and any enchantment.
        nlohmann::json itemDetail(const InteractSnapshot::ItemRow& argItem) {
            auto* object = RE::TESForm::LookupByID<RE::TESBoundObject>(argItem.base);
            if (!object) {
                return nullptr;
            }
            nlohmann::json detail = {{"name", argItem.name}, {"type", typeOf(object)}, {"count", argItem.count}, {"quest", argItem.quest},
                {"value", object->GetGoldValue()}, {"weight", rounded(object->GetWeight())}};
            if (!argItem.detail.empty()) {
                detail["detail"] = argItem.detail;
            }
            if (auto* magic = object->As<RE::MagicItem>()) {
                nlohmann::json effects = nlohmann::json::array();
                for (auto* effect : magic->effects) {
                    if (!effect || !effect->baseEffect) {
                        continue;
                    }
                    effects.push_back({{"name", InteractSnapshot::plainText(Text::from(effect->baseEffect->GetName()), MAX_NAME_BYTES)},
                        {"magnitude", rounded(effect->effectItem.magnitude)}, {"duration", effect->effectItem.duration}});
                    if (effects.size() >= InteractSnapshot::MAX_LISTED_EFFECTS) {
                        break;
                    }
                }
                detail["effects"] = std::move(effects);
            }
            return detail;
        }

        nlohmann::json locationJson(RE::PlayerCharacter& argPlayer) {
            auto* cell = argPlayer.GetParentCell();
            nlohmann::json location = {{"interior", cell && cell->IsInteriorCell()}};
            if (cell) {
                location["cell"] = InteractSnapshot::plainText(Text::from(cell->GetName()), MAX_NAME_BYTES);
            }
            if (auto* current = argPlayer.GetCurrentLocation()) {
                location["name"] = InteractSnapshot::plainText(Text::from(current->GetName()), MAX_NAME_BYTES);
            }
            return location;
        }

        // The first loaded non-actor reference the camera looks at within argRange.
        RE::TESObjectREFR* sceneryHit(float argRange) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* camera = RE::PlayerCamera::GetSingleton();
            auto* root = camera ? camera->cameraRoot.get() : nullptr;
            auto* cell = player ? player->GetParentCell() : nullptr;
            auto* world = cell ? cell->GetbhkWorld() : nullptr;
            const float scale = RE::bhkWorld::GetWorldScale();
            if (!root || !world || !std::isfinite(scale) || scale <= 0.0f || !(argRange > 0.0f)) {
                return nullptr;
            }
            const auto origin = root->world.translate;
            const auto& rotate = root->world.rotate;
            RE::NiPoint3 forward(rotate.entry[0][1], rotate.entry[1][1], rotate.entry[2][1]);
            const float length = forward.Length();
            if (!std::isfinite(length) || length < 0.5f) {
                return nullptr;
            }
            forward = forward * (1.0f / length);
            // The camera may sit behind the player; the range is measured from the player, so the ray is a little longer.
            const float extra = origin.GetDistance(player->GetPosition());
            RE::bhkPickData pick{};
            pick.rayInput.from = RE::hkVector4(origin * scale);
            pick.rayInput.to = RE::hkVector4((origin + forward * (argRange + (std::isfinite(extra) ? extra : 0.0f))) * scale);
            std::uint32_t filter = static_cast<std::uint32_t>(RE::COL_LAYER::kItemPick);
            if (const auto* controller = player->GetCharController()) {
                RE::CFilter playerFilter{};
                controller->GetCollisionFilterInfo(playerFilter);
                filter |= playerFilter.filter & HAVOK_SYSTEM_GROUP_MASK;
            }
            pick.rayInput.filterInfo.filter = filter;
            if (!world->PickObject(pick) || !pick.rayOutput.HasHit() || !pick.rayOutput.rootCollidable) {
                return nullptr;
            }
            auto* hit = RE::TESHavokUtilities::FindCollidableRef(*pick.rayOutput.rootCollidable);
            if (!usable(hit) || hit->As<RE::Actor>()) {
                return nullptr;
            }
            const float distance = player->GetPosition().GetDistance(hit->GetPosition());
            if (!std::isfinite(distance) || distance > argRange) {
                return nullptr;
            }
            return hit;
        }

        // " (Enchanted: Fire Damage)" style detail for one copy.
        std::string copyDetail(RE::TESBoundObject* argObject, RE::ExtraDataList* argExtra) {
            std::string detail;
            if (!argExtra) {
                return detail;
            }
            if (auto* enchantment = argExtra->GetByType<RE::ExtraEnchantment>(); enchantment && enchantment->enchantment) {
                detail += "Enchanted: " + Text::from(enchantment->enchantment->GetName()) + ". ";
            }
            if (auto* health = argExtra->GetByType<RE::ExtraHealth>(); health && health->health > 1.0f) {
                detail += std::format("Tempered {:.1f}. ", health->health);
            }
            if (auto* soul = argExtra->GetByType<RE::ExtraSoul>(); soul && static_cast<int>(soul->GetContainedSoul()) > 0) {
                detail += std::format("Soul level {}. ", static_cast<int>(soul->GetContainedSoul()));
            }
            if (argExtra->HasType(RE::ExtraDataType::kWorn) || argExtra->HasType(RE::ExtraDataType::kWornLeft)) {
                detail += "Equipped. ";
            }
            (void)argObject;
            return InteractSnapshot::plainText(detail, MAX_DETAIL_BYTES);
        }
    }

    std::string InteractSnapshot::plainText(std::string_view argText, std::size_t argLimit) {
        // Control bytes and broken UTF-8 are dropped; the cut is on a character boundary.
        std::string result;
        for (std::size_t index = 0; index < argText.size();) {
            const auto lead = static_cast<unsigned char>(argText[index]);
            if (lead < 0x20 || lead == 0x7F) {
                ++index;
                continue;
            }
            std::size_t length = 0;
            if (lead < 0x80) {
                length = 1;
            } else if (lead >= 0xC2 && lead <= 0xDF) {
                length = 2;
            } else if (lead >= 0xE0 && lead <= 0xEF) {
                length = 3;
            } else if (lead >= 0xF0 && lead <= 0xF4) {
                length = 4;
            }
            bool valid = length > 0 && index + length <= argText.size();
            for (std::size_t extra = 1; valid && extra < length; ++extra) {
                valid = (static_cast<unsigned char>(argText[index + extra]) & 0xC0) == 0x80;
            }
            if (!valid) {
                ++index;
                continue;
            }
            if (result.size() + length > argLimit) {
                break;
            }
            result.append(argText.substr(index, length));
            index += length;
        }
        const auto first = result.find_first_not_of(" \t");
        if (first == std::string::npos) {
            return {};
        }
        const auto last = result.find_last_not_of(" \t");
        return result.substr(first, last - first + 1);
    }

    std::optional<InteractSnapshot::Target> InteractSnapshot::choose(int argMaxRange) {
        // Copies the handle now; later frames may aim elsewhere.
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !ActorCondition::onMainThread()) {
            return std::nullopt;
        }
        Target target;
        const auto* pick = RE::CrosshairPickData::GetSingleton();
        const auto lookedAt = Crosshair::target(pick);
        RE::TESObjectREFR* reference = usable(lookedAt.get()) ? lookedAt.get() : nullptr;
        target.source = "crosshair";
        if (!reference && argMaxRange > 0) {
            reference = sceneryHit(static_cast<float>(argMaxRange));
            target.source = "scenery";
        }
        if (!reference) {
            target.handle = player->GetHandle();
            target.formId = player->GetFormID();
            target.bit = InteractRun::TARGET_SELF;
            target.label = "Yourself";
            target.source = "self";
            return target;
        }
        target.handle = reference->GetHandle();
        target.formId = reference->GetFormID();
        target.bit = kindOf(*reference);
        target.label = labelOf(*reference);
        return target;
    }

    std::vector<InteractSnapshot::ItemRow> InteractSnapshot::inventory() {
        // One row per copy with extra data, then one for the plain remainder. A broken name skips the row.
        std::vector<ItemRow> rows;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !ActorCondition::onMainThread()) {
            return rows;
        }
        for (auto& [object, data] : player->GetInventory()) {
            if (rows.size() >= MAX_ITEM_ROWS) {
                break;
            }
            if (!object || data.first <= 0 || !data.second) {
                continue;
            }
            const auto baseName = plainText(Text::from(object->GetName()), MAX_NAME_BYTES);
            if (baseName.empty()) {
                continue;
            }
            const bool quest = data.second->IsQuestObject();
            int special = 0;
            if (auto* lists = data.second->extraLists) {
                for (auto* list : *lists) {
                    if (!list || rows.size() >= MAX_ITEM_ROWS) {
                        continue;
                    }
                    const int count = list->GetCount();
                    special += count;
                    if (count <= 0) {
                        continue;
                    }
                    ItemRow row;
                    row.base = object->GetFormID();
                    row.count = count;
                    row.quest = quest;
                    row.fingerprint = InteractExecutors::fingerprint(object, list);
                    const char* display = list->GetDisplayName(object);
                    row.name = display ? plainText(Text::from(display), MAX_NAME_BYTES) : baseName;
                    if (row.name.empty()) {
                        row.name = baseName;
                    }
                    row.detail = copyDetail(object, list);
                    row.key = "item." + std::to_string(rows.size());
                    rows.push_back(std::move(row));
                }
            }
            if (data.first > special && rows.size() < MAX_ITEM_ROWS) {
                ItemRow row;
                row.base = object->GetFormID();
                row.count = data.first - special;
                row.quest = quest;
                row.name = baseName;
                row.key = "item." + std::to_string(rows.size());
                rows.push_back(std::move(row));
            }
        }
        std::sort(rows.begin(), rows.end(), [](const ItemRow& argLeft, const ItemRow& argRight) { return argLeft.name < argRight.name; });
        for (std::size_t index = 0; index < rows.size(); ++index) {
            rows[index].key = "item." + std::to_string(index);
        }
        return rows;
    }

    std::vector<InteractSnapshot::MagicRow> InteractSnapshot::magic() {
        // Spells and powers the player knows, highest unlocked shout ranks, and scrolls carried.
        std::vector<MagicRow> rows;
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player || !ActorCondition::onMainThread()) {
            return rows;
        }
        auto* power = InteractExecutors::powerSpell();
        const auto addSpell = [&](RE::SpellItem* argSpell) {
            if (!argSpell || argSpell == power || rows.size() >= MAX_MAGIC_ROWS) {
                return;
            }
            const auto type = argSpell->GetSpellType();
            const char* kind = nullptr;
            if (type == RE::MagicSystem::SpellType::kSpell) {
                kind = "spell";
            } else if (type == RE::MagicSystem::SpellType::kPower || type == RE::MagicSystem::SpellType::kLesserPower) {
                kind = "power";
            }
            const auto name = plainText(Text::from(argSpell->GetName()), MAX_NAME_BYTES);
            const bool known = std::any_of(rows.begin(), rows.end(), [argSpell](const MagicRow& argRow) { return argRow.spell == argSpell->GetFormID(); });
            // As old CHIM: only playable spells, powers and lesser powers the player really has.
            if (!kind || name.empty() || known || !argSpell->GetPlayable() || !player->HasSpell(argSpell)) {
                return;
            }
            MagicRow row;
            row.kind = kind;
            row.name = name;
            row.spell = argSpell->GetFormID();
            rows.push_back(std::move(row));
        };
        if (auto* base = player->GetActorBase()) {
            if (auto* list = base->GetSpellList()) {
                for (std::uint32_t index = 0; index < list->numSpells; ++index) {
                    addSpell(list->spells[index]);
                }
            }
        }
        if (auto* race = player->GetRace(); race && race->actorEffects) {
            for (std::uint32_t index = 0; index < race->actorEffects->numSpells; ++index) {
                addSpell(race->actorEffects->spells[index]);
            }
        }
        for (auto* spell : player->GetActorRuntimeData().addedSpells) {
            addSpell(spell);
        }
        if (auto* data = RE::TESDataHandler::GetSingleton()) {
            for (auto* shout : data->GetFormArray<RE::TESShout>()) {
                if (!shout || !player->HasShout(shout) || rows.size() >= MAX_MAGIC_ROWS) {
                    continue;
                }
                int rank = 0;
                while (rank < 3 && shout->variations[rank].word && shout->variations[rank].spell &&
                       (shout->variations[rank].word->GetFormFlags() & RE::TESForm::RecordFlags::kUnlocked) != 0) {
                    ++rank;
                }
                const auto name = plainText(Text::from(shout->GetName()), MAX_NAME_BYTES);
                if (rank == 0 || name.empty()) {
                    continue;
                }
                MagicRow row;
                row.kind = "shout";
                row.name = name;
                row.rank = rank;
                row.shout = shout->GetFormID();
                row.spell = shout->variations[rank - 1].spell->GetFormID();
                row.detail = "Unlocked rank " + std::to_string(rank);
                rows.push_back(std::move(row));
            }
        }
        for (auto& [object, data] : player->GetInventory([](RE::TESBoundObject& argObject) { return argObject.Is(RE::FormType::Scroll); })) {
            if (!object || data.first <= 0 || rows.size() >= MAX_MAGIC_ROWS) {
                continue;
            }
            const auto name = plainText(Text::from(object->GetName()), MAX_NAME_BYTES);
            if (name.empty() || (data.second && data.second->IsQuestObject())) {
                continue;
            }
            MagicRow row;
            row.kind = "scroll";
            row.name = name;
            row.spell = object->GetFormID();
            row.detail = "Scroll, " + std::to_string(data.first) + " carried";
            rows.push_back(std::move(row));
        }
        std::stable_sort(rows.begin(), rows.end(), [](const MagicRow& argLeft, const MagicRow& argRight) {
            if (argLeft.kind != argRight.kind) {
                return argLeft.kind < argRight.kind;
            }
            return argLeft.name < argRight.name;
        });
        for (std::size_t index = 0; index < rows.size(); ++index) {
            rows[index].key = "magic." + std::to_string(index);
            if (rows[index].detail.empty()) {
                rows[index].detail = rows[index].kind == "spell" ? "Spell" : "Power";
            }
        }
        return rows;
    }

    nlohmann::json InteractSnapshot::itemJson(const ItemRow& argItem, int argCount) {
        return {{"base_rid", ReferenceResolver::toRid(argItem.base)}, {"base_plugin", ReferenceResolver::owningPlugin(argItem.base)},
            {"name", argItem.name}, {"count", argCount}, {"stack_count", argItem.count}, {"quest", argItem.quest}, {"fingerprint", argItem.fingerprint}};
    }

    nlohmann::json InteractSnapshot::magicJson(const MagicRow& argMagic) {
        const RE::FormID form = argMagic.kind == "shout" ? argMagic.shout : argMagic.spell;
        return {{"rid", ReferenceResolver::toRid(form)}, {"plugin", ReferenceResolver::owningPlugin(form)}, {"name", argMagic.name},
            {"kind", argMagic.kind}};
    }

    nlohmann::json InteractSnapshot::build(RE::TESObjectREFR& argTarget, std::uint8_t argBit, const ItemRow* argItem, const MagicRow* argMagic,
        InteractPlanContext& argContext) {
        // Built on the game thread from live reads. When the dump is over the cap, the longest lists go first.
        auto* player = RE::PlayerCharacter::GetSingleton();
        nlohmann::json snapshot = {{"target", targetJson(argTarget, argBit, argContext)}};
        if (player) {
            snapshot["player"] = playerJson(*player);
            snapshot["location"] = locationJson(*player);
        }
        if (argItem) {
            snapshot["item_detail"] = itemDetail(*argItem);
        }
        if (argMagic) {
            nlohmann::json magic = {{"name", argMagic->name}, {"kind", argMagic->kind}};
            if (argMagic->rank > 0) {
                magic["rank"] = argMagic->rank;
            }
            if (auto* spell = RE::TESForm::LookupByID<RE::MagicItem>(argMagic->spell)) {
                static constexpr std::array<const char*, 5> DELIVERIES = {"self", "touch", "aimed", "target_actor", "target_location"};
                const auto delivery = static_cast<std::size_t>(spell->GetDelivery());
                magic["delivery"] = delivery < DELIVERIES.size() ? DELIVERIES[delivery] : "unknown";
                magic["hostile"] = spell->IsHostile();
            }
            snapshot["magic_detail"] = std::move(magic);
        }
        const auto trim = [&snapshot](const char* argSection, const char* argField) {
            if (snapshot.dump().size() <= MAX_SNAPSHOT_BYTES) {
                return;
            }
            if (snapshot.contains(argSection) && snapshot[argSection].is_object()) {
                snapshot[argSection].erase(argField);
            }
        };
        trim("player", "active_effects");
        trim("target", "equipment");
        trim("target", "active_effects");
        trim("player", "skills");
        if (snapshot.dump().size() > MAX_SNAPSHOT_BYTES) {
            snapshot.erase("item_detail");
            snapshot.erase("magic_detail");
        }
        // A dispel or unequip can only name what the snapshot still lists.
        if (!snapshot["target"].contains("equipment")) {
            argContext.equipment.clear();
        }
        return snapshot;
    }
}
