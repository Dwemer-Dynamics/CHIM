// Live actor activity. See ActorActivity.h.

#include "skyrim/ActorActivity.h"

#include "core/Text.h"
#include "skyrim/ActorCondition.h"

namespace chim {
    namespace {
        // A game display name as cleaned UTF-8 within the name limit; empty when there is none.
        std::string shownName(const char* argName) {
            return argName && *argName ? Text::limit(Text::from(argName), ActorActivity::MAX_NAME_BYTES) : std::string();
        }
    }

    std::optional<ActorActivityReading> ActorActivity::read(RE::Actor* argActor) {
        if (!ActorCondition::onMainThread() || !argActor || argActor->IsDeleted() || argActor->IsDisabled() || argActor->IsDead() ||
            !argActor->Is3DLoaded() || !argActor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto* state = argActor->AsActorState();
        if (!state) {
            return std::nullopt;
        }
        ActorActivityReading reading;
        // Only the settled postures count; the animations in between read as standing.
        reading.sitting = state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSitting;
        reading.sleeping = state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSleeping;
        reading.sneaking = argActor->IsSneaking();
        reading.weaponDrawn = state->IsWeaponDrawn();
        reading.restrained = state->GetLifeState() == RE::ACTOR_LIFE_STATE::kRestrained;
        reading.unconscious = state->GetLifeState() == RE::ACTOR_LIFE_STATE::kUnconcious;
        reading.bleedingOut = state->IsBleedingOut();
        reading.inScene = argActor->GetCurrentScene() != nullptr;
        reading.inCombat = argActor->IsInCombat();
        if (reading.inCombat) {
            if (const auto target = argActor->GetActorRuntimeData().currentCombatTarget.get()) {
                reading.combatTarget = shownName(target->GetDisplayFullName());
            }
        }
        if (const auto furniture = argActor->GetOccupiedFurniture().get()) {
            reading.furniture = shownName(furniture->GetDisplayFullName());
        }
        return reading;
    }
}
