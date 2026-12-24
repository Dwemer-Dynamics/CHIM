// Reads each skill once per measurement without retaining engine objects.
#include "skyrim/ActorSkills.h"

#include "skyrim/ActorCondition.h"

#include <cmath>
#include <utility>

namespace chim {
    std::optional<ActorSkillsReading> ActorSkills::read(RE::Actor* actor, std::uint32_t expectedRef, bool allowPlayer) {
        // Qualify the thread before touching the exact loaded actor and its values.
        if (!ActorCondition::onMainThread() || !actor || expectedRef == 0 || actor->GetFormID() != expectedRef
            || (!allowPlayer && actor->IsPlayerRef()) || actor->IsDead() || actor->IsDisabled() || actor->IsDeleted()
            || !actor->Is3DLoaded() || !actor->GetParentCell() || !actor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }

        using AV = RE::ActorValue;
        constexpr std::pair<std::string_view, AV> SKILLS[] = {
            {"one_handed", AV::kOneHanded}, {"two_handed", AV::kTwoHanded},
            {"archery", AV::kArchery}, {"block", AV::kBlock}, {"smithing", AV::kSmithing},
            {"heavy_armor", AV::kHeavyArmor}, {"light_armor", AV::kLightArmor},
            {"pickpocket", AV::kPickpocket}, {"lockpicking", AV::kLockpicking},
            {"sneak", AV::kSneak}, {"alchemy", AV::kAlchemy}, {"speech", AV::kSpeech},
            {"alteration", AV::kAlteration}, {"conjuration", AV::kConjuration},
            {"destruction", AV::kDestruction}, {"illusion", AV::kIllusion},
            {"restoration", AV::kRestoration}, {"enchanting", AV::kEnchanting}
        };
        ActorSkillsReading reading{actor->GetLevel(), {}};
        static_assert(std::size(SKILLS) == std::tuple_size_v<decltype(reading.skills)>);
        auto* owner = actor->AsActorValueOwner();
        for (std::size_t i = 0; i < reading.skills.size(); ++i) {
            const auto [name, value] = SKILLS[i];
            const auto base = owner->GetBaseActorValue(value);
            const auto current = owner->GetActorValue(value);
            reading.skills[i] = {name, std::isfinite(base) ? std::optional{base} : std::nullopt,
                std::isfinite(current) ? std::optional{current} : std::nullopt};
        }
        return reading;
    }
}
