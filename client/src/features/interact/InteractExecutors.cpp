// Native Interact plan executors. See InteractExecutors.h.

#include "features/interact/InteractExecutors.h"
#include "skyrim/EffectList.h"
#include "skyrim/PluginForms.h"

#include "features/context/ActionEvents.h"
#include "features/interact/InteractCompositions.h"
#include "features/plugins/ActorLocks.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <format>
#include <map>
#include <mutex>

namespace chim {
    namespace {
        constexpr auto PLUGIN = "CHIM.esp";
        constexpr RE::FormID POWER_LOCAL_ID = 0x87E;
        constexpr RE::FormID POWER_EFFECT_LOCAL_ID = 0x87F;
        constexpr RE::FormID FAMILY_FIRST_LOCAL_ID = 0x880;
        constexpr RE::FormID FROST_SLOW_LOCAL_ID = 0x8B0;
        constexpr int FROST_FAMILY = 6;
        constexpr float FALLBACK_ACTIVATE_REACH = 180.0f;
        constexpr float DEGREES_PER_RADIAN = 57.2957795f;
        constexpr float TWO_PI = 6.28318531f;
        constexpr std::size_t MAX_REPORTS = 16;
        constexpr std::uint32_t HAVOK_SYSTEM_GROUP_MASK = 0xFFFF0000u;

        using Outcome = InteractRun::Outcome;
        using Result = InteractExecutors::Result;
        using Started = InteractExecutors::Started;
        using Pending = InteractExecutors::Pending;

        // Pending kinds. Each names the reading finish() takes.
        enum PendingKind : int {
            PENDING_BOOL = 1,
            PENDING_TIMED = 2,
            PENDING_POSITION = 3,
            PENDING_VISUAL = 4,
            PENDING_ACTIVATE = 5,
            PENDING_PICKUP = 6,
            PENDING_CONSUME_WORLD = 7,
            PENDING_CAST = 8,
            PENDING_SCALE = 9,
            PENDING_DESTROY = 10,
            PENDING_LOCK = 11,
            PENDING_ROTATION = 12,
        };

        // Papyrus readings by token, kept until finish() takes them. Bounded; the oldest is dropped.
        std::mutex reportMutex;
        std::map<std::string, std::pair<double, double>> reports;

        Result refused(const char* argReason) {
            Result result;
            result.outcome = Outcome::Refused;
            result.reason = argReason;
            return result;
        }

        Result failed(const char* argReason) {
            Result result;
            result.outcome = Outcome::Failed;
            result.reason = argReason;
            return result;
        }

        // Ran once, but nothing confirms the change. Never tried again.
        Result unwitnessed(const char* argReason = InteractRun::REASON_UNWITNESSED) {
            Result result;
            result.outcome = Outcome::Unknown;
            result.reason = argReason;
            return result;
        }

        Result applied(InteractRun::Witness argWitness, bool argHostile = false) {
            Result result;
            result.outcome = Outcome::Applied;
            result.reason = nullptr;
            result.observed = std::move(argWitness);
            result.hostile = argHostile;
            return result;
        }

        Started finished(Result argResult) {
            Started started;
            started.done = std::move(argResult);
            return started;
        }

        Started later(Pending argPending, int argMilliseconds) {
            Started started;
            started.pending = std::move(argPending);
            started.wait = std::chrono::milliseconds(argMilliseconds);
            return started;
        }

        InteractRun::Witness stateWitness(std::string argField, bool argBefore, bool argAfter) {
            InteractRun::Witness witness;
            witness.kind = "state";
            witness.field = std::move(argField);
            witness.boolean = true;
            witness.before = argBefore ? 1.0 : 0.0;
            witness.after = argAfter ? 1.0 : 0.0;
            return witness;
        }

        InteractRun::Witness numberWitness(std::string argField, double argBefore, double argAfter) {
            InteractRun::Witness witness;
            witness.kind = "state";
            witness.field = std::move(argField);
            witness.before = argBefore;
            witness.after = argAfter;
            return witness;
        }

        InteractRun::Witness inventoryWitness(RE::FormID argBase, const char* argOwner, int argBefore, int argAfter) {
            InteractRun::Witness witness;
            witness.kind = "inventory";
            witness.field = ReferenceResolver::toRid(argBase);
            witness.owner = argOwner;
            witness.before = argBefore;
            witness.after = argAfter;
            return witness;
        }

        // A queued CHIM_Interact helper. The VM owns the arguments; nothing is awaited.
        template <class... Args>
        bool dispatch(const char* argFunction, Args&&... argArguments) {
            auto* vm = RE::BSScript::Internal::VirtualMachine::GetSingleton();
            if (!vm) {
                return false;
            }
            RE::BSTSmartPointer<RE::BSScript::IStackCallbackFunctor> noResult;
            auto* args = RE::MakeFunctionArguments(static_cast<std::decay_t<Args>>(argArguments)...);
            if (!vm->DispatchStaticCall(InteractExecutors::SCRIPT_NAME, argFunction, args, noResult)) {
                spdlog::warn("interact_helper_not_queued function={}", argFunction);
                return false;
            }
            return true;
        }

        // A living actor other than the player, or nothing.
        RE::Actor* livingNpc(RE::TESObjectREFR* argReference) {
            auto* actor = argReference ? argReference->As<RE::Actor>() : nullptr;
            if (!actor || actor->IsPlayerRef() || actor->IsDead()) {
                return nullptr;
            }
            return actor;
        }

        // A living actor, the player included, or nothing.
        RE::Actor* livingActor(RE::TESObjectREFR* argReference) {
            auto* actor = argReference ? argReference->As<RE::Actor>() : nullptr;
            if (!actor || actor->IsDead()) {
                return nullptr;
            }
            return actor;
        }

        bool hasKeyword(RE::Actor* argActor, const char* argEditorId) {
            auto* keyword = RE::TESForm::LookupByEditorID<RE::BGSKeyword>(argEditorId);
            return argActor && keyword && argActor->HasKeyword(keyword);
        }

        // The count of argObject in argOwner's inventory.
        int countOf(RE::TESObjectREFR* argOwner, RE::TESBoundObject* argObject) {
            if (!argOwner || !argObject) {
                return 0;
            }
            const auto counts = argOwner->GetInventoryCounts();
            const auto found = counts.find(argObject);
            return found == counts.end() ? 0 : found->second;
        }

        // The extra-data list of the captured stack in argOwner, or the plain stack when the fingerprint is empty.
        // False when the stack no longer holds argNeeded of that exact copy. Another copy is never chosen.
        bool findStack(RE::TESObjectREFR* argOwner, const InteractPlanContext::Item& argItem, int argNeeded, RE::TESBoundObject*& argObject,
            RE::ExtraDataList*& argExtra, bool& argQuest) {
            argObject = RE::TESForm::LookupByID<RE::TESBoundObject>(argItem.base);
            argExtra = nullptr;
            argQuest = false;
            if (!argOwner || !argObject || argNeeded < 1) {
                return false;
            }
            auto inventory = argOwner->GetInventory();
            const auto found = inventory.find(argObject);
            if (found == inventory.end() || found->second.first < argNeeded || !found->second.second) {
                return false;
            }
            argQuest = found->second.second->IsQuestObject();
            int special = 0;
            if (auto* lists = found->second.second->extraLists) {
                for (auto* list : *lists) {
                    if (!list) {
                        continue;
                    }
                    special += list->GetCount();
                    if (!argItem.fingerprint.empty() && list->GetCount() >= argNeeded &&
                        InteractExecutors::fingerprint(argObject, list) == argItem.fingerprint) {
                        argExtra = list;
                        return true;
                    }
                }
            }
            return argItem.fingerprint.empty() && found->second.first - special >= argNeeded;
        }

        // The active effects on argActor that came from argSpell and are still running.
        std::vector<RE::ActiveEffect*> effectsOf(RE::Actor* argActor, const RE::MagicItem* argSpell) {
            std::vector<RE::ActiveEffect*> found;
            auto* target = argActor ? argActor->AsMagicTarget() : nullptr;
            const auto list = EffectList::read(target);
            if (!list || !argSpell) {
                return found;
            }
            for (auto* active : *list) {
                if (active && active->spell == argSpell && !active->flags.any(RE::ActiveEffect::Flag::kDispelled)) {
                    found.push_back(active);
                }
            }
            return found;
        }

        // Shader effects of argShader on argTarget that are still playing.
        std::vector<std::uintptr_t> shadersOn(RE::TESObjectREFR* argTarget, RE::TESEffectShader* argShader) {
            std::vector<std::uintptr_t> found;
            auto* lists = RE::ProcessLists::GetSingleton();
            if (!lists || !argTarget || !argShader) {
                return found;
            }
            const auto handle = argTarget->GetHandle();
            lists->ForEachShaderEffect([&](RE::ShaderReferenceEffect* argEffect) {
                if (argEffect && argEffect->effectData == argShader && argEffect->target == handle && !argEffect->finished) {
                    found.push_back(reinterpret_cast<std::uintptr_t>(argEffect));
                }
                return found.size() >= 32 ? RE::BSContainer::ForEachResult::kStop : RE::BSContainer::ForEachResult::kContinue;
            });
            return found;
        }

        // The shader of the family argVisual borrows: burning, frost, or shock for shock and impact.
        RE::TESEffectShader* visualShader(std::string_view argVisual) {
            int family = 1;
            if (argVisual == "frost_visual") {
                family = FROST_FAMILY;
            } else if (argVisual == "shock_visual" || argVisual == "impact_burst") {
                family = 7;
            }
            auto* spell = InteractExecutors::familySpell(family);
            if (!spell || spell->effects.empty() || !spell->effects[0] || !spell->effects[0]->baseEffect) {
                return nullptr;
            }
            return spell->effects[0]->baseEffect->data.effectShader;
        }

        // A loose inventory item that one pickup takes whole. Actors, doors and statics are not.
        bool looseItem(RE::TESObjectREFR* argTarget) {
            if (!argTarget || argTarget->As<RE::Actor>() || argTarget->HasQuestObject() || argTarget->extraList.GetCount() != 1) {
                return false;
            }
            auto* base = argTarget->GetBaseObject();
            if (!base || !base->GetPlayable()) {
                return false;
            }
            switch (base->GetFormType()) {
                case RE::FormType::Weapon:
                case RE::FormType::Armor:
                case RE::FormType::AlchemyItem:
                case RE::FormType::Ingredient:
                case RE::FormType::Misc:
                case RE::FormType::Book:
                case RE::FormType::Scroll:
                case RE::FormType::KeyMaster:
                case RE::FormType::SoulGem:
                case RE::FormType::Ammo:
                    return true;
                default:
                    return false;
            }
        }

        // The player's collision group, so a ray does not stop on the player's own capsule.
        std::uint32_t rayFilter(RE::COL_LAYER argLayer) {
            std::uint32_t filter = static_cast<std::uint32_t>(argLayer);
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto* controller = player ? player->GetCharController() : nullptr;
            if (controller) {
                RE::CFilter playerFilter{};
                controller->GetCollisionFilterInfo(playerFilter);
                filter |= playerFilter.filter & HAVOK_SYSTEM_GROUP_MASK;
            }
            return filter;
        }

        // Point rays from the object to the destination, then down to a floor. A blocked path or no floor refuses
        // the move. This is not a swept-volume test.
        bool pathClear(RE::TESObjectREFR& argTarget, const RE::NiPoint3& argDestination) {
            auto* cell = argTarget.GetParentCell();
            auto* world = cell ? cell->GetbhkWorld() : nullptr;
            const float scale = RE::bhkWorld::GetWorldScale();
            if (!world || !std::isfinite(scale) || scale <= 0.0f) {
                return false;
            }
            const auto filter = rayFilter(RE::COL_LAYER::kLOS);
            const auto cast = [&](const RE::NiPoint3& argFrom, const RE::NiPoint3& argTo, RE::TESObjectREFR*& argHit, float& argFraction) {
                RE::bhkPickData pick{};
                pick.rayInput.from = RE::hkVector4(argFrom * scale);
                pick.rayInput.to = RE::hkVector4(argTo * scale);
                pick.rayInput.filterInfo.filter = filter;
                argHit = nullptr;
                argFraction = 1.0f;
                if (!world->PickObject(pick) || !pick.rayOutput.HasHit()) {
                    return false;
                }
                argFraction = pick.rayOutput.hitFraction;
                if (pick.rayOutput.rootCollidable) {
                    argHit = RE::TESHavokUtilities::FindCollidableRef(*pick.rayOutput.rootCollidable);
                }
                return true;
            };
            const auto start = argTarget.GetPosition();
            const std::array<RE::NiPoint3, 5> offsets = {RE::NiPoint3(0, 0, 16), RE::NiPoint3(16, 0, 16), RE::NiPoint3(-16, 0, 16),
                RE::NiPoint3(0, 16, 16), RE::NiPoint3(0, -16, 16)};
            for (const auto& offset : offsets) {
                RE::TESObjectREFR* hit = nullptr;
                float fraction = 1.0f;
                if (cast(start + offset, argDestination + offset, hit, fraction) && hit != &argTarget) {
                    return false;
                }
            }
            RE::TESObjectREFR* floor = nullptr;
            float fraction = 1.0f;
            const auto from = argDestination + RE::NiPoint3(0, 0, 16);
            const auto to = argDestination - RE::NiPoint3(0, 0, 256);
            if (!cast(from, to, floor, fraction) || !std::isfinite(fraction)) {
                return false;
            }
            const float floorZ = from.z + (to.z - from.z) * fraction;
            return floorZ <= argDestination.z + 2.0f && floor != &argTarget && (!floor || !floor->As<RE::Actor>());
        }

        // A horizontal unit vector relative to the player's heading, or up and down. False for an unknown word.
        bool directionVector(std::string_view argDirection, RE::NiPoint3& argOut) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            const float heading = player ? player->GetAngleZ() : 0.0f;
            if (argDirection == "forward" || argDirection == "away") {
                argOut = RE::NiPoint3(std::sin(heading), std::cos(heading), 0.0f);
            } else if (argDirection == "back" || argDirection == "toward") {
                argOut = RE::NiPoint3(-std::sin(heading), -std::cos(heading), 0.0f);
            } else if (argDirection == "right") {
                argOut = RE::NiPoint3(std::cos(heading), -std::sin(heading), 0.0f);
            } else if (argDirection == "left") {
                argOut = RE::NiPoint3(-std::cos(heading), std::sin(heading), 0.0f);
            } else if (argDirection == "up") {
                argOut = RE::NiPoint3(0.0f, 0.0f, 1.0f);
            } else if (argDirection == "down") {
                argOut = RE::NiPoint3(0.0f, 0.0f, -1.0f);
            } else {
                return false;
            }
            return true;
        }

        // The worn copy of the captured equipment in argSlot: hand 0 or 1, or armor slot 30 to 61.
        bool wornCopy(RE::Actor* argActor, int argSlot, const InteractPlanContext& argContext, RE::TESBoundObject*& argObject,
            RE::ExtraDataList*& argExtra) {
            argObject = nullptr;
            argExtra = nullptr;
            RE::FormID captured = 0;
            for (const auto& [slot, form] : argContext.equipment) {
                if (slot == argSlot) {
                    captured = form;
                }
            }
            if (!argActor || captured == 0) {
                return false;
            }
            RE::TESForm* current = nullptr;
            if (argSlot == 0 || argSlot == 1) {
                current = argActor->GetEquippedObject(argSlot == 1);
            } else if (argSlot >= 30 && argSlot <= 61) {
                current = argActor->GetWornArmor(static_cast<RE::BGSBipedObjectForm::BipedObjectSlot>(1u << (argSlot - 30)));
            }
            if (!current || current->GetFormID() != captured) {
                return false;
            }
            argObject = current->As<RE::TESBoundObject>();
            auto inventory = argActor->GetInventory();
            const auto found = argObject ? inventory.find(argObject) : inventory.end();
            if (found == inventory.end() || !found->second.second || found->second.second->IsQuestObject()) {
                return false;
            }
            const auto wornType = argSlot == 1 ? RE::ExtraDataType::kWornLeft : RE::ExtraDataType::kWorn;
            if (auto* lists = found->second.second->extraLists) {
                for (auto* list : *lists) {
                    if (list && (list->HasType(wornType) || (argSlot >= 30 && list->HasType(RE::ExtraDataType::kWorn)))) {
                        argExtra = list;
                        return true;
                    }
                }
            }
            return false;
        }

        // True while argObject's copy in argActor is still worn.
        bool stillWorn(RE::Actor* argActor, RE::TESBoundObject* argObject) {
            auto inventory = argActor ? argActor->GetInventory() : RE::TESObjectREFR::InventoryItemMap{};
            const auto found = argObject ? inventory.find(argObject) : inventory.end();
            if (found == inventory.end() || !found->second.second || !found->second.second->extraLists) {
                return false;
            }
            for (auto* list : *found->second.second->extraLists) {
                if (list && (list->HasType(RE::ExtraDataType::kWorn) || list->HasType(RE::ExtraDataType::kWornLeft))) {
                    return true;
                }
            }
            return false;
        }

        // The boolean the effect changes, read now. Nothing when the reference cannot show it.
        std::optional<bool> readFlag(std::string_view argEffect, RE::TESObjectREFR* argTarget) {
            auto* actor = argTarget ? argTarget->As<RE::Actor>() : nullptr;
            if (argEffect == "kill") {
                return actor ? std::optional<bool>(actor->IsDead()) : std::nullopt;
            }
            if (argEffect == "disable") {
                return argTarget ? std::optional<bool>(argTarget->IsDisabled()) : std::nullopt;
            }
            if (argEffect == "lock" || argEffect == "unlock") {
                return argTarget ? std::optional<bool>(argTarget->IsLocked()) : std::nullopt;
            }
            if (argEffect == "open" || argEffect == "close") {
                if (!argTarget) {
                    return std::nullopt;
                }
                const auto state = RE::BGSOpenCloseForm::GetOpenState(argTarget);
                if (state == RE::BGSOpenCloseForm::OPEN_STATE::kNone) {
                    return std::nullopt;
                }
                return state == RE::BGSOpenCloseForm::OPEN_STATE::kOpen || state == RE::BGSOpenCloseForm::OPEN_STATE::kOpening;
            }
            if (argEffect == "combat") {
                return actor ? std::optional<bool>(actor->IsInCombat()) : std::nullopt;
            }
            if (argEffect == "stagger") {
                bool staggering = false;
                if (!actor || !actor->GetGraphVariableBool("IsStaggering", staggering)) {
                    return std::nullopt;
                }
                return staggering;
            }
            if (argEffect == "reanimate") {
                return actor ? std::optional<bool>(actor->IsCommandedActor()) : std::nullopt;
            }
            return std::nullopt;
        }

        // The state field name for a boolean effect.
        const char* flagField(std::string_view argEffect) {
            if (argEffect == "kill") {
                return "dead";
            }
            if (argEffect == "disable") {
                return "disabled";
            }
            if (argEffect == "lock" || argEffect == "unlock") {
                return "locked";
            }
            if (argEffect == "open" || argEffect == "close") {
                return "open";
            }
            if (argEffect == "combat") {
                return "in_combat";
            }
            if (argEffect == "stagger") {
                return "staggered";
            }
            if (argEffect == "reanimate") {
                return "commanded";
            }
            return "";
        }

        // The family effects that extinguish, neutralize_poison and release_paralysis remove.
        int clearedFamily(std::string_view argEffect) {
            if (argEffect == "extinguish") {
                return 1;
            }
            if (argEffect == "neutralize_poison") {
                return 0;
            }
            if (argEffect == "release_paralysis") {
                return 2;
            }
            return -1;
        }

        // Sets every running effect of argSpell on argActor to argSeconds remaining. False when none took it.
        bool setDuration(RE::Actor* argActor, RE::SpellItem* argSpell, int argSeconds) {
            const auto effects = effectsOf(argActor, argSpell);
            if (effects.empty() || argSeconds <= 0) {
                return false;
            }
            for (auto* active : effects) {
                active->duration = active->elapsedSeconds + static_cast<float>(argSeconds);
            }
            return std::all_of(effects.begin(), effects.end(), [argSeconds](RE::ActiveEffect* argActive) {
                return std::abs(argActive->duration - argActive->elapsedSeconds - static_cast<float>(argSeconds)) <= 0.5f;
            });
        }

        // The seconds still left on argSpell's first running effect on argActor, or nothing.
        std::optional<double> remainingOf(RE::Actor* argActor, const RE::MagicItem* argSpell) {
            for (auto* active : effectsOf(argActor, argSpell)) {
                if (active->conditionStatus == RE::ActiveEffect::ConditionStatus::kFalse || active->flags.any(RE::ActiveEffect::Flag::kInactive)) {
                    continue;
                }
                if (active->duration <= 0.0f) {
                    return 0.0;
                }
                return std::max(0.0, static_cast<double>(active->duration - active->elapsedSeconds));
            }
            return std::nullopt;
        }

        // ---- executors ----

        Started restore(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep) {
            auto* actor = livingActor(argTarget);
            if (!actor) {
                return finished(refused(InteractRun::REASON_TARGET_DEAD));
            }
            RE::ActorValue value = RE::ActorValue::kHealth;
            const char* name = "health";
            if (argStep.effect == "restore_stamina") {
                value = RE::ActorValue::kStamina;
                name = "stamina";
            } else if (argStep.effect == "restore_magicka") {
                value = RE::ActorValue::kMagicka;
                name = "magicka";
            }
            const auto readValue = [&]() -> std::optional<ConditionValue> {
                const auto reading = ActorCondition::read(actor, true);
                if (value == RE::ActorValue::kStamina) {
                    return reading.stamina;
                }
                if (value == RE::ActorValue::kMagicka) {
                    return reading.magicka;
                }
                return reading.health;
            };
            const auto before = readValue();
            auto* owner = actor->AsActorValueOwner();
            if (!before || !owner) {
                return finished(refused(InteractRun::REASON_TARGET_UNAVAILABLE));
            }
            if (before->current >= before->maximum) {
                return finished(refused(InteractRun::REASON_ALREADY_FULL));
            }
            owner->ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, value, static_cast<float>(argStep.value));
            const auto after = readValue();
            if (!after) {
                return finished(unwitnessed());
            }
            if (after->current <= before->current) {
                return finished(failed(InteractRun::REASON_NO_CHANGE));
            }
            InteractRun::Witness witness;
            witness.kind = "actor_value";
            witness.av = name;
            witness.before = before->current;
            witness.after = after->current;
            if (witness.after - witness.before > argStep.value + InteractRun::WITNESS_SLACK) {
                return finished(unwitnessed(InteractRun::REASON_UNBOUNDED));
            }
            return finished(applied(std::move(witness)));
        }

        Started injure(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep) {
            auto* actor = livingNpc(argTarget);
            auto* owner = actor ? actor->AsActorValueOwner() : nullptr;
            if (!actor || !owner) {
                return finished(refused(InteractRun::REASON_TARGET_DEAD));
            }
            const auto before = ActorCondition::read(actor, false).health;
            if (!before) {
                return finished(refused(InteractRun::REASON_TARGET_UNAVAILABLE));
            }
            owner->ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, RE::ActorValue::kHealth, -static_cast<float>(argStep.value));
            // The stagger is a request to the animation graph; the health change is the evidence.
            if (!ActorLocks::isLocked(ActorLocks::Kind::Animation, actor->GetFormID())) {
                actor->SetGraphVariableFloat("staggerMagnitude", 0.25f);
                actor->NotifyAnimationGraph("staggerStart");
            }
            const float after = owner->GetActorValue(RE::ActorValue::kHealth);
            if (!std::isfinite(after)) {
                return finished(unwitnessed());
            }
            if (after >= before->current) {
                return finished(failed(InteractRun::REASON_NO_CHANGE));
            }
            InteractRun::Witness witness;
            witness.kind = "actor_value";
            witness.av = "health";
            witness.before = before->current;
            witness.after = after;
            return finished(applied(std::move(witness), true));
        }

        // Effects whose change is one boolean, read a moment after the call.
        Started flagEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            const auto& effect = argStep.effect;
            const auto before = readFlag(effect, argTarget);
            if (!before) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            auto* actor = argTarget->As<RE::Actor>();
            Pending pending;
            pending.kind = PENDING_BOOL;
            pending.flag = *before;
            int wait = 400;
            if (effect == "kill") {
                if (*before) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                if (actor->IsEssential() || actor->IsProtected()) {
                    return finished(refused(InteractRun::REASON_PROTECTED));
                }
                auto* player = RE::PlayerCharacter::GetSingleton();
                const float health = actor->AsActorValueOwner()->GetActorValue(RE::ActorValue::kHealth);
                actor->KillImpl(player, std::max(health, 1.0f) + 1.0f, true, false);
                wait = 300;
            } else if (effect == "disable") {
                if (*before) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                argTarget->Disable();
                if (argTarget->IsDisabled()) {
                    return finished(applied(stateWitness("disabled", false, true)));
                }
                wait = 200;
            } else if (effect == "unlock") {
                auto* lock = argTarget->GetLock();
                if (!*before || !lock) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                lock->SetLocked(false);
                if (!argTarget->IsLocked()) {
                    return finished(applied(stateWitness("locked", true, false)));
                }
                wait = 200;
            } else if (effect == "open" || effect == "close") {
                const bool open = effect == "open";
                if (*before == open) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                if (open && argTarget->IsLocked()) {
                    return finished(failed(InteractRun::REASON_BLOCKED));
                }
                RE::BGSOpenCloseForm::SetOpenState(argTarget, open, false);
                wait = 2000;
            } else if (effect == "combat") {
                if (*before) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                if (!dispatch("StartCombatWithPlayer", RE::BSFixedString(argToken), std::move(actor))) {
                    return finished(failed(InteractRun::REASON_NOT_STARTED));
                }
                pending.hostile = true;
                wait = 1500;
            } else if (effect == "stagger") {
                const float magnitude = std::clamp(static_cast<float>(argStep.value), 0.0f, 1.0f);
                const bool accepted = !ActorLocks::isLocked(ActorLocks::Kind::Animation, actor->GetFormID()) &&
                    actor->SetGraphVariableFloat("staggerMagnitude", magnitude) &&
                    actor->SetGraphVariableFloat("staggerDirection", 0.0f) && actor->NotifyAnimationGraph("staggerStart");
                if (!accepted) {
                    return finished(failed(InteractRun::REASON_BLOCKED));
                }
                pending.hostile = true;
                wait = 300;
            }
            return later(std::move(pending), wait);
        }

        Started lockEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            auto* base = argTarget->GetBaseObject();
            const bool lockable = base && (base->GetFormType() == RE::FormType::Door || base->GetFormType() == RE::FormType::Container);
            if (!lockable) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            if (argTarget->IsLocked()) {
                return finished(refused(InteractRun::REASON_ALREADY_DONE));
            }
            const int level = static_cast<int>(std::clamp(argStep.value, 0.0, 100.0));
            if (auto* lock = argTarget->GetLock()) {
                lock->baseLevel = static_cast<std::int8_t>(level);
                lock->SetLocked(true);
                if (argTarget->IsLocked()) {
                    return finished(applied(stateWitness("locked", false, true)));
                }
            } else if (!dispatch("LockReference", RE::BSFixedString(argToken), std::move(argTarget), std::int32_t{level})) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            Pending pending;
            pending.kind = PENDING_LOCK;
            pending.flag = false;
            return later(std::move(pending), 600);
        }

        Started activateEffect(RE::TESObjectREFR* argTarget) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            Pending pending;
            pending.kind = PENDING_ACTIVATE;
            const auto open = readFlag("open", argTarget);
            pending.fields = {"open", "locked", "disabled"};
            pending.values = {open ? (*open ? 1.0 : 0.0) : -1.0, argTarget->IsLocked() ? 1.0 : 0.0, argTarget->IsDisabled() ? 1.0 : 0.0};
            if (!player || !argTarget->ActivateRef(player, 0, nullptr, 0, false)) {
                return finished(failed(InteractRun::REASON_BLOCKED));
            }
            return later(std::move(pending), 1200);
        }

        Started destroyEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            auto* base = argTarget->GetBaseObject();
            auto* destructible = base ? base->As<RE::BGSDestructibleObjectForm>() : nullptr;
            if (destructible && destructible->data) {
                if (!dispatch("DamageReference", RE::BSFixedString(argToken), std::move(argTarget), static_cast<float>(argStep.value))) {
                    return finished(failed(InteractRun::REASON_NOT_STARTED));
                }
                Pending pending;
                pending.kind = PENDING_DESTROY;
                return later(std::move(pending), 1000);
            }
            // No authored destruction data: as old CHIM did, this exact non-actor reference is removed by a native disable,
            // with no debris or destruction animation. The enable parent and linked references are not touched.
            if (argTarget->As<RE::Actor>()) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            if (argTarget->IsDisabled()) {
                return finished(refused(InteractRun::REASON_ALREADY_DONE));
            }
            argTarget->Disable();
            if (argTarget->IsDisabled()) {
                return finished(applied(stateWitness("disabled", false, true)));
            }
            return finished(unwitnessed());
        }

        Started resizeEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            const float before = argTarget->GetScale();
            const float scale = static_cast<float>(argStep.value);
            if (!std::isfinite(before) || !std::isfinite(scale) || scale <= 0.0f) {
                return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
            }
            if (std::abs(before - scale) <= 0.02f) {
                return finished(refused(InteractRun::REASON_ALREADY_DONE));
            }
            if (!dispatch("ResizeReference", RE::BSFixedString(argToken), std::move(argTarget), scale)) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            Pending pending;
            pending.kind = PENDING_SCALE;
            pending.before = before;
            return later(std::move(pending), 500);
        }

        Started clearEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const InteractPlanContext& argContext) {
            // Only CHIM-owned family effects, or the one captured spell for dispel, are removed. Other mods' effects stay.
            auto* actor = argTarget->As<RE::Actor>();
            const int family = clearedFamily(argStep.effect);
            if (!actor) {
                // extinguish on an object stops the burning visual CHIM started on it.
                auto* shader = argStep.effect == "extinguish" ? visualShader("burning_visual") : nullptr;
                if (!shader) {
                    return finished(refused(InteractRun::REASON_WRONG_TARGET));
                }
                auto* lists = RE::ProcessLists::GetSingleton();
                const auto handle = argTarget->GetHandle();
                bool any = false;
                if (lists) {
                    lists->ForEachShaderEffect([&](RE::ShaderReferenceEffect* argEffect) {
                        if (argEffect && argEffect->effectData == shader && argEffect->target == handle && !argEffect->finished) {
                            argEffect->finished = true;
                            any = true;
                        }
                        return RE::BSContainer::ForEachResult::kContinue;
                    });
                }
                if (!any) {
                    return finished(refused(InteractRun::REASON_ALREADY_DONE));
                }
                return finished(applied(stateWitness("has_effect", true, shadersOn(argTarget, shader).size() > 0)));
            }
            RE::MagicItem* spell = nullptr;
            if (argStep.effect == "dispel") {
                const auto index = static_cast<std::size_t>(argStep.value);
                if (argStep.value < 0.0 || index >= argContext.dispellable.size()) {
                    return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
                }
                spell = RE::TESForm::LookupByID<RE::SpellItem>(argContext.dispellable[index]);
            } else {
                spell = InteractExecutors::familySpell(family);
            }
            if (!spell) {
                return finished(refused(InteractRun::REASON_RECORDS_MISSING));
            }
            auto matches = effectsOf(actor, spell);
            if (matches.empty()) {
                return finished(refused(InteractRun::REASON_ALREADY_DONE));
            }
            for (auto* active : matches) {
                active->Dispel(true);
            }
            const bool remaining = !effectsOf(actor, spell).empty();
            if (remaining) {
                return finished(unwitnessed());
            }
            return finished(applied(stateWitness("has_effect", true, false)));
        }

        Started equipmentEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const InteractPlanContext& argContext) {
            auto* actor = argTarget->As<RE::Actor>();
            const int slot = static_cast<int>(argStep.value);
            const bool disarm = argStep.effect == "disarm";
            if (!actor || actor->IsPlayerRef() || (disarm && actor->IsDead()) || (disarm && slot > 1) || (!disarm && slot < 30)) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            RE::TESBoundObject* object = nullptr;
            RE::ExtraDataList* extra = nullptr;
            if (!wornCopy(actor, slot, argContext, object, extra)) {
                return finished(refused(InteractRun::REASON_TARGET_CHANGED));
            }
            auto* manager = RE::ActorEquipManager::GetSingleton();
            if (!manager) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            const RE::BGSEquipSlot* equipSlot = nullptr;
            if (disarm) {
                // The hand slots are read by their Skyrim.esm forms (LeftHand 0x13F43, RightHand 0x13F42). The
                // pinned CommonLib reads the default object table's ready flags at 0xB80 on every flat runtime,
                // but they sit at 0xB90 on 1.6.629+ and 0xBC0 on 1.7.99+, so there it reads the wrong bytes.
                constexpr RE::FormID LEFT_HAND_SLOT = 0x13F43;
                constexpr RE::FormID RIGHT_HAND_SLOT = 0x13F42;
                equipSlot = RE::TESForm::LookupByID<RE::BGSEquipSlot>(slot == 1 ? LEFT_HAND_SLOT : RIGHT_HAND_SLOT);
            }
            manager->UnequipObject(actor, object, extra, 1, equipSlot, false, false, true, true);
            if (stillWorn(actor, object)) {
                return finished(unwitnessed());
            }
            if (disarm) {
                // The weapon lands in the world, as a disarm does. The unequip is the evidence.
                actor->RemoveItem(object, 1, RE::ITEM_REMOVE_REASON::kDropping, extra, nullptr);
            }
            return finished(applied(stateWitness("equipped", true, false), disarm));
        }

        Started inventoryEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const InteractPlanContext& argContext) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || !argContext.item) {
                return finished(refused(InteractRun::REASON_NO_ITEM));
            }
            const auto& effect = argStep.effect;
            int count = 1;
            if (effect == "give" || effect == "store" || effect == "drop" || effect == "place") {
                count = static_cast<int>(argStep.value);
            }
            if (count < 1 || count > argContext.item->count) {
                return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
            }
            RE::TESBoundObject* object = nullptr;
            RE::ExtraDataList* extra = nullptr;
            bool quest = false;
            if (!findStack(player, *argContext.item, count, object, extra, quest)) {
                return finished(refused(InteractRun::REASON_NO_ITEM));
            }
            if (quest) {
                return finished(refused(InteractRun::REASON_PROTECTED));
            }
            const auto base = object->GetFormID();
            if (effect == "drop" || effect == "place") {
                RE::NiPoint3 position = argTarget->GetPosition();
                position.z += 20.0f;
                if (effect == "place" && player->GetParentCell() != argTarget->GetParentCell()) {
                    return finished(refused(InteractRun::REASON_OUT_OF_REACH));
                }
                const int before = countOf(player, object);
                const auto dropped = player->RemoveItem(object, count, RE::ITEM_REMOVE_REASON::kDropping, extra, nullptr,
                    effect == "place" ? &position : nullptr);
                const auto reference = dropped.get();
                const int removed = before - countOf(player, object);
                if (removed != count || !reference || reference->GetBaseObject() != object) {
                    return finished(unwitnessed());
                }
                return finished(applied(inventoryWitness(base, "world", 0, reference->extraList.GetCount())));
            }
            if (argTarget == player && (effect == "consume" || effect == "equip")) {
                // The player uses the chosen copy from their own inventory.
                const int before = countOf(player, object);
                if (effect == "consume") {
                    auto* own = object->As<RE::AlchemyItem>();
                    if (!own || own->IsPoison() || !player->DrinkPotion(own, extra)) {
                        return finished(refused(InteractRun::REASON_WRONG_TARGET));
                    }
                    const int after = countOf(player, object);
                    if (after != before - 1) {
                        return finished(unwitnessed());
                    }
                    return finished(applied(inventoryWitness(base, "player", before, after)));
                }
                auto* manager = RE::ActorEquipManager::GetSingleton();
                if (!manager) {
                    return finished(failed(InteractRun::REASON_NOT_STARTED));
                }
                manager->EquipObject(player, object, extra, 1, nullptr, false, false, true, true);
                if (!stillWorn(player, object)) {
                    return finished(unwitnessed());
                }
                return finished(applied(inventoryWitness(base, "player", before, countOf(player, object))));
            }
            const bool store = effect == "store";
            auto* targetBase = argTarget->GetBaseObject();
            auto* actor = argTarget->As<RE::Actor>();
            if ((store && (!targetBase || targetBase->GetFormType() != RE::FormType::Container)) || (!store && !actor) ||
                ((effect == "consume" || effect == "equip") && !livingNpc(argTarget))) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            auto* potion = object->As<RE::AlchemyItem>();
            if (effect == "consume" && (!potion || potion->IsPoison())) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            const int playerBefore = countOf(player, object);
            const int targetBefore = countOf(argTarget, object);
            player->RemoveItem(object, count, RE::ITEM_REMOVE_REASON::kStoreInContainer, extra, argTarget);
            const int playerAfter = countOf(player, object);
            const int targetAfter = countOf(argTarget, object);
            if (playerBefore - playerAfter != count || targetAfter - targetBefore != count) {
                return finished(unwitnessed());
            }
            if (effect == "give" || store) {
                return finished(applied(inventoryWitness(base, "target", targetBefore, targetAfter)));
            }
            if (effect == "consume") {
                const bool accepted = actor->DrinkPotion(potion, nullptr);
                const int afterDrink = countOf(argTarget, object);
                if (!accepted || afterDrink != targetAfter - 1) {
                    return finished(unwitnessed());
                }
                // The NPC's own consume_item, which the server reads for its drunk state.
                ActionEvents::onNpcConsumed(actor, potion);
                return finished(applied(inventoryWitness(base, "target", targetAfter, afterDrink)));
            }
            auto* manager = RE::ActorEquipManager::GetSingleton();
            if (!manager) {
                return finished(unwitnessed());
            }
            manager->EquipObject(actor, object, nullptr, 1, nullptr, false, false, true, true);
            if (!stillWorn(actor, object)) {
                return finished(unwitnessed());
            }
            return finished(applied(inventoryWitness(base, "target", targetBefore, targetAfter)));
        }

        // magic: one carried scroll, chosen in the Magic picker, is used up and cast at the target.
        Started scrollEffect(RE::TESObjectREFR* argTarget, const InteractPlanContext& argContext) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || !argContext.magic || argContext.magic->kind != "scroll") {
                return finished(refused(InteractRun::REASON_NO_MAGIC));
            }
            auto* scroll = RE::TESForm::LookupByID<RE::ScrollItem>(argContext.magic->spell);
            auto* caster = player->GetMagicCaster(RE::MagicSystem::CastingSource::kInstant);
            InteractPlanContext::Item item;
            item.base = argContext.magic->spell;
            RE::TESBoundObject* object = nullptr;
            RE::ExtraDataList* extra = nullptr;
            bool quest = false;
            if (!scroll || !caster || !findStack(player, item, 1, object, extra, quest)) {
                return finished(refused(InteractRun::REASON_NO_MAGIC));
            }
            if (quest) {
                return finished(refused(InteractRun::REASON_PROTECTED));
            }
            RE::TESObjectREFR* recipient = argTarget;
            if (scroll->GetDelivery() == RE::MagicSystem::Delivery::kSelf) {
                recipient = player;
            }
            const int before = countOf(player, object);
            player->RemoveItem(object, 1, RE::ITEM_REMOVE_REASON::kRemove, extra, nullptr);
            const int after = countOf(player, object);
            if (after != before - 1) {
                return finished(unwitnessed());
            }
            caster->CastSpellImmediate(scroll, false, recipient, 1.0f, false, 0.0f, player);
            const bool hostile = scroll->IsHostile() && livingNpc(recipient);
            return finished(applied(inventoryWitness(object->GetFormID(), "player", before, after), hostile));
        }

        Started worldItemEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* base = argTarget->GetBaseObject() ? argTarget->GetBaseObject()->As<RE::TESBoundObject>() : nullptr;
            const bool consume = argStep.effect == "consume_world";
            if (!player || !base || !looseItem(argTarget)) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            if (consume) {
                auto* food = base->As<RE::AlchemyItem>();
                if (!food || food->IsPoison() || argTarget->extraList.HasType(RE::ExtraDataType::kEnchantment) ||
                    argTarget->extraList.HasType(RE::ExtraDataType::kPoison)) {
                    return finished(refused(InteractRun::REASON_WRONG_TARGET));
                }
            }
            Pending pending;
            pending.kind = consume ? PENDING_CONSUME_WORLD : PENDING_PICKUP;
            pending.form = base->GetFormID();
            pending.before = countOf(player, base);
            if (!dispatch("TakeReference", RE::BSFixedString(argToken), std::move(argTarget), consume)) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            return later(std::move(pending), consume ? 1500 : 1000);
        }

        Started motionEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, const std::string& argToken) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            const auto& effect = argStep.effect;
            auto* actor = argTarget->As<RE::Actor>();
            if (!player) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            if (effect == "push") {
                Pending pending;
                pending.kind = PENDING_POSITION;
                pending.position = argTarget->GetPosition();
                if (actor) {
                    if (actor->IsPlayerRef()) {
                        return finished(refused(InteractRun::REASON_WRONG_TARGET));
                    }
                    pending.hostile = !actor->IsDead();
                    if (!dispatch("PushActor", RE::BSFixedString(argToken), std::move(actor), static_cast<float>(argStep.value))) {
                        return finished(failed(InteractRun::REASON_NOT_STARTED));
                    }
                } else {
                    auto away = argTarget->GetPosition() - player->GetPosition();
                    away.z = 0.0f;
                    const float length = away.Length();
                    if (!std::isfinite(length) || length < 0.01f) {
                        away = RE::NiPoint3(0.0f, 0.0f, 1.0f);
                    } else {
                        away = away * (1.0f / length);
                        away.z = 0.3f;
                    }
                    if (!dispatch("Impulse", RE::BSFixedString(argToken), std::move(argTarget), away.x, away.y, away.z,
                            static_cast<float>(argStep.value) * 25.0f)) {
                        return finished(failed(InteractRun::REASON_NOT_STARTED));
                    }
                }
                return later(std::move(pending), 900);
            }
            const bool deadBody = actor && actor->IsDead() && !actor->IsPlayerRef() && effect == "directional_throw";
            if (!deadBody && !looseItem(argTarget)) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            if (effect == "rotate") {
                auto angle = argTarget->GetAngle();
                const float radians = static_cast<float>(argStep.value) / DEGREES_PER_RADIAN;
                if (argStep.axis == "x") {
                    angle.x += radians;
                } else if (argStep.axis == "y") {
                    angle.y += radians;
                } else if (argStep.axis == "z") {
                    angle.z += radians;
                } else {
                    return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
                }
                Pending pending;
                pending.kind = PENDING_ROTATION;
                pending.direction = argTarget->GetAngle();
                pending.before = radians;
                // Papyrus SetAngle takes degrees. The engine owns the 3D update.
                if (!dispatch("RotateReference", RE::BSFixedString(argToken), std::move(argTarget), angle.x * DEGREES_PER_RADIAN,
                        angle.y * DEGREES_PER_RADIAN, angle.z * DEGREES_PER_RADIAN)) {
                    return finished(failed(InteractRun::REASON_NOT_STARTED));
                }
                return later(std::move(pending), 400);
            }
            RE::NiPoint3 direction;
            if (effect == "directional_throw") {
                auto away = argTarget->GetPosition() - player->GetPosition();
                const float length = away.Length();
                if (argStep.direction == "up") {
                    direction = RE::NiPoint3(0.0f, 0.0f, 1.0f);
                } else if ((argStep.direction == "toward" || argStep.direction == "away") && std::isfinite(length) && length > 0.01f) {
                    const float sign = argStep.direction == "toward" ? -1.0f : 1.0f;
                    direction = away * (sign / length);
                } else if (!directionVector(argStep.direction, direction)) {
                    return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
                }
                Pending pending;
                pending.kind = PENDING_POSITION;
                pending.position = argTarget->GetPosition();
                pending.direction = direction;
                if (!dispatch("Impulse", RE::BSFixedString(argToken), std::move(argTarget), direction.x, direction.y, direction.z,
                        static_cast<float>(argStep.value))) {
                    return finished(failed(InteractRun::REASON_NOT_STARTED));
                }
                return later(std::move(pending), 700);
            }
            // move: a checked, bounded step along one direction relative to the player.
            if (!directionVector(argStep.direction, direction) || player->GetParentCell() != argTarget->GetParentCell()) {
                return finished(refused(InteractRun::REASON_OUT_OF_BOUNDS));
            }
            const auto start = argTarget->GetPosition();
            const auto destination = start + direction * static_cast<float>(argStep.value);
            if (!pathClear(*argTarget, destination)) {
                return finished(failed(InteractRun::REASON_BLOCKED));
            }
            argTarget->SetPosition(destination);
            const auto now = argTarget->GetPosition();
            if (now.GetDistance(destination) >= 2.0f) {
                return finished(unwitnessed());
            }
            InteractRun::Witness witness;
            witness.kind = "position";
            witness.distance = now.GetDistance(start);
            witness.angle = 0.0;
            return finished(applied(std::move(witness)));
        }

        Started visualEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep) {
            auto* shader = visualShader(argStep.effect);
            if (!shader) {
                return finished(refused(InteractRun::REASON_RECORDS_MISSING));
            }
            Pending pending;
            pending.kind = PENDING_VISUAL;
            pending.prior = shadersOn(argTarget, shader);
            if (pending.prior.size() >= 32) {
                return finished(refused(InteractRun::REASON_BLOCKED));
            }
            float seconds = 10.0f;
            if (argStep.effect == "impact_burst") {
                seconds = 1.0f;
            } else if (argStep.duration > 0) {
                seconds = static_cast<float>(argStep.duration);
            }
            // The returned pointer is not kept: only ProcessLists names an engine-owned instance.
            argTarget->ApplyEffectShader(shader, seconds);
            pending.form = shader->GetFormID();
            return later(std::move(pending), 300);
        }

        Started timedEffect(RE::TESObjectREFR* argTarget, const InteractRun::Step& argStep, int argFamily) {
            auto* spell = InteractExecutors::familySpell(argFamily);
            auto* player = RE::PlayerCharacter::GetSingleton();
            auto* caster = player ? player->GetMagicCaster(RE::MagicSystem::CastingSource::kInstant) : nullptr;
            auto* actor = argTarget->As<RE::Actor>();
            if (!spell) {
                return finished(refused(InteractRun::REASON_RECORDS_MISSING));
            }
            if (!actor || !caster || !actor->AsMagicTarget()) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            const std::string_view family = InteractRun::familyName(argFamily);
            const bool reanimate = family == "reanimate";
            if (reanimate != actor->IsDead()) {
                return finished(refused(reanimate ? InteractRun::REASON_WRONG_TARGET : InteractRun::REASON_TARGET_DEAD));
            }
            if ((family == "turn_undead" && !hasKeyword(actor, "ActorTypeUndead")) || (reanimate && hasKeyword(actor, "MagicNoReanimate")) ||
                (family == "banish" && (!actor->IsSummoned() || !hasKeyword(actor, "ActorTypeDaedra")))) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            if (reanimate && actor->IsCommandedActor()) {
                return finished(refused(InteractRun::REASON_ALREADY_DONE));
            }
            // Old CHIM withheld soul trap from essential, commanded or no-soul-trap actors, and absorbs from Dwarven automatons.
            if (family == "soul_trap" && (actor->IsEssential() || actor->IsCommandedActor() || hasKeyword(actor, "MagicNoSoulTrap"))) {
                return finished(refused(InteractRun::REASON_PROTECTED));
            }
            if (family.starts_with("absorb_") && hasKeyword(actor, "ActorTypeDwarven")) {
                return finished(refused(InteractRun::REASON_WRONG_TARGET));
            }
            // A running copy of this family is refreshed, never stacked. Vanilla and other mods' effects stay.
            for (auto* active : effectsOf(actor, spell)) {
                active->Dispel(true);
            }
            auto* values = actor->AsActorValueOwner();
            float magnitude = static_cast<float>(argStep.value);
            if (values && (family == "weaken_weapon" || family == "fortify_weapon")) {
                magnitude *= std::max(0.0f, values->GetActorValue(RE::ActorValue::kAttackDamageMult)) / 100.0f;
            }
            if (values && (family == "slow" || family == "haste")) {
                magnitude *= std::max(0.0f, values->GetActorValue(RE::ActorValue::kSpeedMult)) / 100.0f;
            }
            if (values && family == "weaken_weapon") {
                magnitude = std::min(magnitude, std::max(0.0f, values->GetActorValue(RE::ActorValue::kAttackDamageMult)));
            }
            if (!std::isfinite(magnitude) || magnitude <= 0.0f) {
                return finished(failed(InteractRun::REASON_NO_CHANGE));
            }
            Pending pending;
            pending.kind = PENDING_TIMED;
            pending.form = spell->GetFormID();
            pending.flag = reanimate ? actor->IsCommandedActor() : false;
            pending.before = static_cast<double>(argFamily);
            // Only the harmful families raise the alarm (calm, haste, fortify_*, ethereal and reanimate do not).
            const auto* row = InteractRun::planEffect(argStep.effect);
            pending.hostile = row && row->hostile && !actor->IsPlayerRef() && !actor->IsDead();
            caster->CastSpellImmediate(spell, false, actor, 1.0f, false, magnitude, player);
            // The duration is set now when the effect is already on the actor, and again checked in finish().
            if (argStep.duration > 0 && family != "banish") {
                setDuration(actor, spell, argStep.duration);
            }
            int wait = 700;
            if (reanimate) {
                wait = 2500;
            } else if (family == "banish") {
                wait = 1500;
            }
            return later(std::move(pending), wait);
        }

        Started castMagic(RE::TESObjectREFR* argTarget, const InteractPlanContext& argContext) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || !argContext.magic) {
                return finished(refused(InteractRun::REASON_NO_MAGIC));
            }
            const auto& magic = *argContext.magic;
            RE::MagicItem* spell = nullptr;
            if (magic.kind == "scroll") {
                auto* scroll = RE::TESForm::LookupByID<RE::ScrollItem>(magic.spell);
                InteractPlanContext::Item item;
                item.base = magic.spell;
                RE::TESBoundObject* object = nullptr;
                RE::ExtraDataList* extra = nullptr;
                bool quest = false;
                if (!scroll || !findStack(player, item, 1, object, extra, quest) || quest) {
                    return finished(refused(InteractRun::REASON_NO_MAGIC));
                }
                const int before = countOf(player, object);
                player->RemoveItem(object, 1, RE::ITEM_REMOVE_REASON::kRemove, extra, nullptr);
                if (countOf(player, object) != before - 1) {
                    return finished(unwitnessed());
                }
                spell = scroll;
            } else if (magic.kind == "shout") {
                auto* shout = RE::TESForm::LookupByID<RE::TESShout>(magic.shout);
                auto* selected = RE::TESForm::LookupByID<RE::SpellItem>(magic.spell);
                if (!shout || !selected || !player->HasShout(shout) || magic.rank < 1 || magic.rank > 3 ||
                    shout->variations[magic.rank - 1].spell != selected) {
                    return finished(refused(InteractRun::REASON_NO_MAGIC));
                }
                for (int rank = 0; rank < magic.rank; ++rank) {
                    auto* word = shout->variations[rank].word;
                    if (!word || (word->GetFormFlags() & RE::TESForm::RecordFlags::kUnlocked) == 0) {
                        return finished(refused(InteractRun::REASON_NO_MAGIC));
                    }
                }
                spell = selected;
            } else {
                auto* selected = RE::TESForm::LookupByID<RE::SpellItem>(magic.spell);
                if (!selected || !player->HasSpell(selected) || selected == InteractExecutors::powerSpell()) {
                    return finished(refused(InteractRun::REASON_NO_MAGIC));
                }
                spell = selected;
            }
            auto* caster = player->GetMagicCaster(RE::MagicSystem::CastingSource::kInstant);
            if (!caster) {
                return finished(failed(InteractRun::REASON_NOT_STARTED));
            }
            RE::TESObjectREFR* recipient = argTarget;
            if (spell->GetDelivery() == RE::MagicSystem::Delivery::kSelf) {
                recipient = player;
            }
            Pending pending;
            pending.kind = PENDING_CAST;
            pending.form = spell->GetFormID();
            auto* victim = recipient->As<RE::Actor>();
            for (auto* active : effectsOf(victim, spell)) {
                pending.prior.push_back(reinterpret_cast<std::uintptr_t>(active));
            }
            pending.hostile = spell->IsHostile() && livingNpc(recipient);
            pending.flag = recipient == player;
            // One authored application. No equipment, magicka or cooldown is changed.
            caster->CastSpellImmediate(spell, false, recipient, 1.0f, false, 0.0f, player);
            return later(std::move(pending), 1200);
        }

        // Takes the Papyrus reading reported for argToken, once.
        std::optional<std::pair<double, double>> takeReport(const std::string& argToken) {
            std::lock_guard lock(reportMutex);
            const auto found = reports.find(argToken);
            if (found == reports.end()) {
                return std::nullopt;
            }
            auto value = found->second;
            reports.erase(found);
            return value;
        }
    }

    // ---- public ----

    float InteractExecutors::reach(int argMaxRange) {
        if (argMaxRange > 0) {
            return static_cast<float>(argMaxRange);
        }
        auto* collection = RE::GameSettingCollection::GetSingleton();
        auto* setting = collection ? collection->GetSetting("fActivatePickLength") : nullptr;
        const float value = setting ? setting->GetFloat() : 0.0f;
        if (std::isfinite(value) && value > 0.0f) {
            return value;
        }
        return FALLBACK_ACTIVATE_REACH;
    }

    std::string InteractExecutors::fingerprint(RE::TESBoundObject* argObject, RE::ExtraDataList* argExtra) {
        // FNV-1a over the fields that make one copy distinct. The plain stack has no extra data and an empty print.
        if (!argObject || !argExtra) {
            return {};
        }
        std::string state = std::format("{:08X}", argObject->GetFormID());
        if (const char* name = argExtra->GetDisplayName(argObject)) {
            state += "|n:";
            state += name;
        }
        if (auto* enchantment = argExtra->GetByType<RE::ExtraEnchantment>()) {
            state += std::format("|e:{:08X}", enchantment->enchantment ? enchantment->enchantment->GetFormID() : 0);
        }
        if (auto* health = argExtra->GetByType<RE::ExtraHealth>()) {
            state += std::format("|h:{:.3f}", health->health);
        }
        if (auto* charge = argExtra->GetByType<RE::ExtraCharge>()) {
            state += std::format("|c:{:.1f}", charge->charge);
        }
        if (auto* unique = argExtra->GetByType<RE::ExtraUniqueID>()) {
            state += std::format("|u:{:08X}:{}", unique->baseID, unique->uniqueID);
        }
        if (auto* soul = argExtra->GetByType<RE::ExtraSoul>()) {
            state += std::format("|s:{}", static_cast<int>(soul->GetContainedSoul()));
        }
        if (auto* poison = argExtra->GetByType<RE::ExtraPoison>()) {
            state += std::format("|p:{:08X}:{}", poison->poison ? poison->poison->GetFormID() : 0, poison->count);
        }
        std::uint64_t hash = 14695981039346656037ull;
        for (const unsigned char character : state) {
            hash ^= character;
            hash *= 1099511628211ull;
        }
        return std::format("{:016x}", hash);
    }

    RE::SpellItem* InteractExecutors::familySpell(int argFamily) {
        // The SPEL names the expected MGEF (and the frost slow MGEF), with target-actor fire-and-forget delivery.
        if (argFamily < 0 || argFamily >= InteractRun::FAMILY_COUNT) {
            return nullptr;
        }
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return nullptr;
        }
        const auto effectId = FAMILY_FIRST_LOCAL_ID + static_cast<RE::FormID>(argFamily) * 2;
        auto* spell = PluginForms::lookup<RE::SpellItem>(*data, effectId + 1, PLUGIN);
        auto* expected = PluginForms::lookup<RE::EffectSetting>(*data, effectId, PLUGIN);
        const std::size_t parts = argFamily == FROST_FAMILY ? 2 : 1;
        if (!spell || !expected || spell->effects.size() != parts || spell->GetCastingType() != RE::MagicSystem::CastingType::kFireAndForget ||
            spell->GetDelivery() != RE::MagicSystem::Delivery::kTargetActor) {
            return nullptr;
        }
        if (!spell->effects[0] || spell->effects[0]->baseEffect != expected) {
            return nullptr;
        }
        if (parts == 2) {
            auto* slow = PluginForms::lookup<RE::EffectSetting>(*data, FROST_SLOW_LOCAL_ID, PLUGIN);
            if (!slow || !spell->effects[1] || spell->effects[1]->baseEffect != slow) {
                return nullptr;
            }
        }
        return spell;
    }

    RE::SpellItem* InteractExecutors::powerSpell() {
        // A lesser power whose only effect is the CHIM power effect. Anything else is not this record.
        auto* data = RE::TESDataHandler::GetSingleton();
        auto* spell = data ? PluginForms::lookup<RE::SpellItem>(*data, POWER_LOCAL_ID, PLUGIN) : nullptr;
        auto* effect = data ? PluginForms::lookup<RE::EffectSetting>(*data, POWER_EFFECT_LOCAL_ID, PLUGIN) : nullptr;
        if (!spell || !effect || spell->GetSpellType() != RE::MagicSystem::SpellType::kLesserPower || spell->effects.size() != 1 ||
            !spell->effects[0] || spell->effects[0]->baseEffect != effect) {
            return nullptr;
        }
        return spell;
    }

    nlohmann::json InteractExecutors::supportedEffects() {
        // A timed family, or a visual that borrows a family shader, needs its records in this load.
        nlohmann::json effects = nlohmann::json::array();
        for (const auto& row : InteractRun::planEffects()) {
            if (row.family >= 0 && !familySpell(row.family)) {
                continue;
            }
            if (std::string_view(row.name).ends_with("_visual") || std::string_view(row.name) == "impact_burst") {
                if (!visualShader(row.name)) {
                    continue;
                }
            }
            if ((std::string_view(row.name) == "extinguish" || std::string_view(row.name) == "neutralize_poison" ||
                    std::string_view(row.name) == "release_paralysis") &&
                !familySpell(clearedFamily(row.name))) {
                continue;
            }
            effects.push_back({{"name", row.name}, {"v", 1}});
        }
        return effects;
    }

    RE::TESObjectREFR* InteractExecutors::resolve(const RE::ObjectRefHandle& argTarget, RE::FormID argFormId, std::uint8_t argTargetBit) {
        // The handle has to name the same nonzero form in this load. A reused handle is a different reference.
        if (argTargetBit == InteractRun::TARGET_SELF) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return player && player->GetFormID() == argFormId ? player : nullptr;
        }
        const auto pointer = argTarget.get();
        auto* reference = pointer.get();
        if (!reference || argFormId == 0 || reference->GetFormID() != argFormId || RE::TESForm::LookupByID<RE::TESObjectREFR>(argFormId) != reference) {
            return nullptr;
        }
        return reference;
    }

    InteractExecutors::Started InteractExecutors::start(const Request& argRequest) {
        // Guards first: the captured reference, its state and the reach. Nothing below runs twice for one step.
        if (!ActorCondition::onMainThread() || !argRequest.context) {
            return finished(unwitnessed());
        }
        const auto& step = argRequest.step;
        const auto* effect = InteractRun::planEffect(step.effect);
        if (!effect || step.rejected) {
            return finished(refused(step.rejected ? step.rejected : InteractRun::REASON_UNSUPPORTED));
        }
        auto* target = resolve(argRequest.target, argRequest.formId, argRequest.targetBit);
        if (!target || target->IsDeleted()) {
            return finished(refused(InteractRun::REASON_TARGET_CHANGED));
        }
        const bool self = argRequest.targetBit == InteractRun::TARGET_SELF;
        if (!self) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (target->IsDisabled() || !target->Is3DLoaded()) {
                return finished(refused(InteractRun::REASON_TARGET_UNAVAILABLE));
            }
            const float distance = player ? player->GetPosition().GetDistance(target->GetPosition()) : -1.0f;
            if (!std::isfinite(distance) || distance < 0.0f || distance > reach(argRequest.context->maxRange)) {
                return finished(refused(InteractRun::REASON_OUT_OF_REACH));
            }
        }
        auto* actor = target->As<RE::Actor>();
        if (step.alive && (!actor || actor->IsDead())) {
            return finished(refused(InteractRun::REASON_TARGET_DEAD));
        }
        const auto& name = step.effect;
        if (effect->family >= 0) {
            return timedEffect(target, step, effect->family);
        }
        if (name == "heal" || name == "restore_stamina" || name == "restore_magicka") {
            return restore(target, step);
        }
        if (name == "injure") {
            return injure(target, step);
        }
        if (name == "observe") {
            InteractRun::Witness witness;
            witness.kind = "none";
            return finished(applied(std::move(witness)));
        }
        const bool selfAllowed = name == "drop" || name == "neutralize_poison" || name == "release_paralysis" || name == "dispel" || name == "magic" ||
            name == "cast_selected_magic" || name == "resize" || name == "consume" || name == "equip" || effect->evidence == InteractRun::Evidence::Visual;
        if (self && !selfAllowed) {
            return finished(refused(InteractRun::REASON_WRONG_TARGET));
        }
        if (name == "kill" || name == "disable" || name == "unlock" || name == "open" || name == "close" || name == "combat" || name == "stagger") {
            if (name != "disable" && name != "unlock" && name != "open" && name != "close" && !livingNpc(target)) {
                return finished(refused(InteractRun::REASON_TARGET_DEAD));
            }
            return flagEffect(target, step, argRequest.token);
        }
        if (name == "lock") {
            return lockEffect(target, step, argRequest.token);
        }
        if (name == "activate") {
            return activateEffect(target);
        }
        if (name == "destroy") {
            return destroyEffect(target, step, argRequest.token);
        }
        if (name == "resize") {
            return resizeEffect(target, step, argRequest.token);
        }
        if (name == "extinguish" || name == "neutralize_poison" || name == "release_paralysis" || name == "dispel") {
            return clearEffect(target, step, *argRequest.context);
        }
        if (name == "disarm" || name == "unequip") {
            return equipmentEffect(target, step, *argRequest.context);
        }
        if (name == "magic") {
            return scrollEffect(target, *argRequest.context);
        }
        if (effect->needs == InteractRun::Needs::Item) {
            return inventoryEffect(target, step, *argRequest.context);
        }
        if (name == "pickup" || name == "consume_world") {
            return worldItemEffect(target, step, argRequest.token);
        }
        if (name == "push" || name == "directional_throw" || name == "move" || name == "rotate") {
            return motionEffect(target, step, argRequest.token);
        }
        if (effect->evidence == InteractRun::Evidence::Visual) {
            return visualEffect(target, step);
        }
        if (name == "cast_selected_magic") {
            return castMagic(target, *argRequest.context);
        }
        return finished(refused(InteractRun::REASON_UNSUPPORTED));
    }

    InteractExecutors::Result InteractExecutors::finish(const Request& argRequest, const Pending& argPending) {
        // Readings only. A reference that changed since the start is not read; the step stays uncertain.
        if (!ActorCondition::onMainThread()) {
            return unwitnessed();
        }
        const auto& step = argRequest.step;
        auto* target = resolve(argRequest.target, argRequest.formId, argRequest.targetBit);
        auto* player = RE::PlayerCharacter::GetSingleton();
        switch (argPending.kind) {
            case PENDING_BOOL: {
                const auto after = target ? readFlag(step.effect, target) : std::nullopt;
                if (!after) {
                    return unwitnessed();
                }
                if (*after == argPending.flag) {
                    return unwitnessed();
                }
                return applied(stateWitness(flagField(step.effect), argPending.flag, *after), argPending.hostile);
            }
            case PENDING_LOCK: {
                if (!target || !target->IsLocked()) {
                    return unwitnessed();
                }
                return applied(stateWitness("locked", false, true));
            }
            case PENDING_ACTIVATE: {
                if (!target) {
                    // A handle that no longer resolves is not a reading.
                    return unwitnessed();
                }
                const auto open = readFlag("open", target);
                const std::array<double, 3> now = {open ? (*open ? 1.0 : 0.0) : -1.0, target->IsLocked() ? 1.0 : 0.0, target->IsDisabled() ? 1.0 : 0.0};
                for (std::size_t index = 0; index < now.size() && index < argPending.values.size(); ++index) {
                    if (argPending.values[index] >= 0.0 && now[index] >= 0.0 && now[index] != argPending.values[index]) {
                        return applied(stateWitness(argPending.fields[index], argPending.values[index] != 0.0, now[index] != 0.0));
                    }
                }
                // The engine accepted the activation and nothing readable changed, as a lever or a plant may leave it.
                // The contract allows that reading for activate; the first readable field is reported unchanged.
                if (now[0] >= 0.0) {
                    return applied(stateWitness("open", now[0] != 0.0, now[0] != 0.0));
                }
                return applied(stateWitness("locked", now[1] != 0.0, now[1] != 0.0));
            }
            case PENDING_DESTROY: {
                const auto reading = takeReport(argRequest.token);
                if (!reading || !(reading->second > reading->first)) {
                    return unwitnessed();
                }
                return applied(numberWitness("destruction_stage", reading->first, reading->second));
            }
            case PENDING_SCALE: {
                if (!target) {
                    return unwitnessed();
                }
                const double after = target->GetScale();
                if (!std::isfinite(after) || std::abs(after - step.value) > 0.02) {
                    return unwitnessed();
                }
                return applied(numberWitness("scale", argPending.before, after));
            }
            case PENDING_PICKUP:
            case PENDING_CONSUME_WORLD: {
                auto* base = RE::TESForm::LookupByID<RE::TESBoundObject>(argPending.form);
                if (!player || !base) {
                    return unwitnessed();
                }
                const int now = countOf(player, base);
                // The reference is gone from the world once it is in the inventory.
                auto* left = target;
                const bool stillInWorld = left && !left->IsDeleted() && !left->IsDisabled() && left->Is3DLoaded() && left->GetParentCell();
                if (argPending.kind == PENDING_PICKUP) {
                    if (stillInWorld || now != static_cast<int>(argPending.before) + 1) {
                        return unwitnessed();
                    }
                    return applied(inventoryWitness(argPending.form, "player", static_cast<int>(argPending.before), now));
                }
                if (stillInWorld || now != static_cast<int>(argPending.before)) {
                    return unwitnessed();
                }
                return applied(inventoryWitness(argPending.form, "world", 1, 0));
            }
            case PENDING_POSITION: {
                if (!target) {
                    return unwitnessed();
                }
                const auto moved = target->GetPosition() - argPending.position;
                const float distance = moved.Length();
                if (!std::isfinite(distance)) {
                    return unwitnessed();
                }
                // A throw has to move along its direction. A push only has to move.
                const bool directed = argPending.direction.Length() > 0.0f;
                const float along = moved.x * argPending.direction.x + moved.y * argPending.direction.y + moved.z * argPending.direction.z;
                if ((directed && along <= 1.0f) || (!directed && distance <= 5.0f)) {
                    return unwitnessed();
                }
                InteractRun::Witness witness;
                witness.kind = "position";
                witness.distance = distance;
                witness.angle = 0.0;
                return applied(std::move(witness), argPending.hostile);
            }
            case PENDING_ROTATION: {
                if (!target) {
                    return unwitnessed();
                }
                const auto actual = target->GetAngle();
                const auto& before = argPending.direction;
                const float turned = std::remainder((actual.x - before.x) + (actual.y - before.y) + (actual.z - before.z), TWO_PI);
                const float asked = static_cast<float>(argPending.before);
                if (!std::isfinite(turned) || std::abs(std::remainder(turned - asked, TWO_PI)) > 0.02f) {
                    return unwitnessed();
                }
                InteractRun::Witness witness;
                witness.kind = "position";
                witness.distance = 0.0;
                witness.angle = turned * DEGREES_PER_RADIAN;
                return applied(std::move(witness));
            }
            case PENDING_VISUAL: {
                auto* shader = RE::TESForm::LookupByID<RE::TESEffectShader>(argPending.form);
                if (!target || !shader) {
                    return unwitnessed();
                }
                const auto now = shadersOn(target, shader);
                const bool fresh = std::any_of(now.begin(), now.end(), [&](std::uintptr_t argEffect) {
                    return std::find(argPending.prior.begin(), argPending.prior.end(), argEffect) == argPending.prior.end();
                });
                if (!fresh) {
                    return unwitnessed();
                }
                InteractRun::Witness witness;
                witness.kind = "visual";
                return applied(std::move(witness));
            }
            case PENDING_TIMED: {
                auto* actor = target ? target->As<RE::Actor>() : nullptr;
                auto* spell = RE::TESForm::LookupByID<RE::SpellItem>(argPending.form);
                const int family = static_cast<int>(argPending.before);
                const std::string_view name = InteractRun::familyName(family) ? InteractRun::familyName(family) : "";
                if (name == "banish") {
                    if (!target || (!target->IsDeleted() && !target->IsDisabled())) {
                        return unwitnessed();
                    }
                    if (target->IsDisabled() && !target->IsDeleted()) {
                        return applied(stateWitness("disabled", false, true), argPending.hostile);
                    }
                    return applied(stateWitness("deleted", false, true), argPending.hostile);
                }
                if (!actor || !spell) {
                    return unwitnessed();
                }
                if (name == "reanimate") {
                    if (!actor->IsCommandedActor()) {
                        return unwitnessed();
                    }
                    if (step.duration > 0) {
                        setDuration(actor, spell, step.duration);
                    }
                    return applied(stateWitness("commanded", argPending.flag, true));
                }
                if (effectsOf(actor, spell).empty()) {
                    // Resisted, absorbed or already over. The cast ran once; nothing confirms it.
                    return unwitnessed();
                }
                double duration = 0.0;
                if (step.duration > 0) {
                    const auto left = remainingOf(actor, spell);
                    const bool set = left && std::abs(*left - static_cast<double>(step.duration)) <= 1.5;
                    if (!set && !setDuration(actor, spell, step.duration)) {
                        // The authored duration would run instead of the asked one. That is not reported as applied.
                        return unwitnessed(InteractRun::REASON_DURATION_UNSET);
                    }
                    duration = static_cast<double>(step.duration);
                } else {
                    duration = remainingOf(actor, spell).value_or(0.0);
                }
                InteractRun::Witness witness;
                witness.kind = "active_effect";
                witness.field = std::string(name);
                witness.duration = duration;
                return applied(std::move(witness), argPending.hostile);
            }
            case PENDING_CAST: {
                auto* spell = RE::TESForm::LookupByID<RE::MagicItem>(argPending.form);
                RE::TESObjectREFR* recipient = target;
                if (argPending.flag) {
                    recipient = player;
                }
                auto* actor = recipient ? recipient->As<RE::Actor>() : nullptr;
                if (!actor || !spell) {
                    return unwitnessed();
                }
                for (auto* active : effectsOf(actor, spell)) {
                    const auto identity = reinterpret_cast<std::uintptr_t>(active);
                    if (std::find(argPending.prior.begin(), argPending.prior.end(), identity) != argPending.prior.end()) {
                        continue;
                    }
                    InteractRun::Witness witness;
                    witness.kind = "active_effect";
                    witness.field = "cast_selected_magic";
                    witness.duration = active->duration > 0.0f ? std::max(0.0, static_cast<double>(active->duration - active->elapsedSeconds)) : 0.0;
                    return applied(std::move(witness), argPending.hostile);
                }
                return unwitnessed();
            }
            default:
                return unwitnessed();
        }
    }

    bool InteractExecutors::raiseAlarm(RE::Actor* argVictim, const std::string& argToken) {
        // Skyrim's own assault response. The bounty and witnesses are the engine's.
        if (!argVictim || argVictim->IsPlayerRef() || argVictim->IsDead()) {
            return false;
        }
        return dispatch("AssaultAlarm", RE::BSFixedString(argToken), std::move(argVictim));
    }

    bool InteractExecutors::isCurrent(RE::StaticFunctionTag*, std::string argToken) {
        // Papyrus runs later than the dispatch. A helper acts only while its step or run is still the live one.
        return InteractCompositions::get().effectTokenLive(argToken);
    }

    void InteractExecutors::report(RE::StaticFunctionTag*, std::string argToken, float argBefore, float argAfter) {
        // Kept only for a live token. The map stays small; an unread report is dropped first.
        if (!InteractCompositions::get().effectTokenLive(argToken) || !std::isfinite(argBefore) || !std::isfinite(argAfter)) {
            return;
        }
        std::lock_guard lock(reportMutex);
        if (reports.size() >= MAX_REPORTS) {
            reports.erase(reports.begin());
        }
        reports[argToken] = {argBefore, argAfter};
    }

    void InteractExecutors::bind(RE::BSScript::IVirtualMachine* argVm) {
        if (!argVm) {
            return;
        }
        argVm->RegisterFunction("IsCurrent", SCRIPT_NAME, isCurrent, true);
        argVm->RegisterFunction("Report", SCRIPT_NAME, report, true);
        spdlog::info("papyrus_functions_registered script={}", SCRIPT_NAME);
    }
}
