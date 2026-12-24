// Reads a listener's eligible live effects without holding game pointers after capture.
#include "skyrim/EffectList.h"
#include "skyrim/ActorEffects.h"

#include "core/Text.h"

#include "skyrim/ActorCondition.h"

#include <algorithm>
#include <cmath>
#include <tuple>

namespace chim {
    std::optional<ActorEffectsReading> ActorEffects::read(RE::Actor* actor, std::uint32_t expectedRef) {
        // Read effects only from the engine main thread or a qualified CHIM task.
        if (!ActorCondition::onMainThread() || !actor || expectedRef == 0
            || actor->GetFormID() != expectedRef || actor->IsPlayerRef() || actor->IsDead() || actor->IsDisabled()
            || actor->IsDeleted() || !actor->Is3DLoaded() || !actor->GetParentCell()
            || !actor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }

        auto* target = actor->AsMagicTarget();
        constexpr std::size_t SCAN_LIMIT = 256;
        // One extra entry tells us whether the bounded scan covered the entire list.
        const auto list = EffectList::read(target, SCAN_LIMIT + 1);
        // An empty native list has not been qualified as an available reading.
        if (!list || list->empty()) {
            return std::nullopt;
        }

        using Flag = RE::ActiveEffect::Flag;
        using Condition = RE::ActiveEffect::ConditionStatus;
        constexpr std::size_t ENTRY_LIMIT = 8;
        constexpr std::size_t NAME_BYTES = 160;
        ActorEffectsReading result;
        std::size_t examined = 0;
        auto it = list->begin();
        for (; it != list->end() && examined < SCAN_LIMIT; ++it, ++examined) {
            const auto* active = *it;
            if (!active || active->target != target) {
                result.complete = false;
                continue;
            }
            if (active->flags.any(Flag::kInactive, Flag::kDispelled) || active->conditionStatus == Condition::kFalse) {
                continue;
            }
            const auto* base = active->effect ? active->effect->baseEffect : nullptr;
            if (base && base->data.flags.any(RE::EffectSetting::EffectSettingData::Flag::kHideInUI)) {
                continue;
            }
            const auto* source = active->spell;
            // A pending or unknown condition cannot establish that this effect is applied.
            if (!base || !source || base->GetFormID() == 0 || source->GetFormID() == 0
                || (active->conditionStatus != Condition::kTrue
                    && (active->conditionStatus != Condition::kNA || active->flags.any(Flag::kHasConditions)))
                || !std::isfinite(active->duration) || !std::isfinite(active->elapsedSeconds)
                || active->elapsedSeconds < 0.0f) {
                result.complete = false;
                continue;
            }
            if (active->duration > 0.0f && active->elapsedSeconds >= active->duration) {
                continue;
            }
            if (active->duration <= 0.0f && source->GetCastingType() != RE::MagicSystem::CastingType::kConstantEffect) {
                result.complete = false;
                continue;
            }

            auto kind = ActorEffectKind::Effect;
            if (source->GetSpellType() == RE::MagicSystem::SpellType::kDisease) {
                kind = ActorEffectKind::Disease;
            } else if (source->IsPoison()) {
                kind = ActorEffectKind::Poison;
            }
            auto name = kind == ActorEffectKind::Effect ? std::string{} : Text::from(source->GetName());
            if (name.empty() || name == "<Missing Name>") {
                name = Text::from(base->GetName());
            }
            if (name.empty() || name == "<Missing Name>") {
                continue;
            }
            result.effects.push_back({source->GetFormID(), base->GetFormID(), kind, Text::limit(std::move(name), NAME_BYTES)});
        }

        // Sort before deduplication and truncation so scan order does not decide which facts survive.
        auto& effects = result.effects;
        std::sort(effects.begin(), effects.end(), [](const auto& left, const auto& right) {
            return std::tie(left.kind, left.sourceId, left.effectId) < std::tie(right.kind, right.sourceId, right.effectId);
        });
        effects.erase(std::unique(effects.begin(), effects.end(), [](const auto& left, const auto& right) {
            return left.sourceId == right.sourceId && left.effectId == right.effectId;
        }), effects.end());
        result.complete = result.complete && it == list->end() && effects.size() <= ENTRY_LIMIT;
        if (effects.size() > ENTRY_LIMIT) {
            effects.resize(ENTRY_LIMIT);
        }
        return result;
    }
}
