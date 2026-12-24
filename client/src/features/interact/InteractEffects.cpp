// Native Interact restores. See InteractEffects.h.

#include "features/interact/InteractEffects.h"

#include "skyrim/ActorCondition.h"

#include <cmath>

namespace chim {
    namespace {
        constexpr float FALLBACK_ACTIVATE_REACH = 180.0f;

        // The activate distance the chooser uses, or the usual pick length when the setting is missing.
        float activateReach() {
            auto* collection = RE::GameSettingCollection::GetSingleton();
            auto* setting = collection ? collection->GetSetting("fActivatePickLength") : nullptr;
            const float value = setting ? setting->GetFloat() : 0.0f;
            return std::isfinite(value) && value > 0.0f ? value : FALLBACK_ACTIVATE_REACH;
        }

        // True when argActor is loaded, in the player's cell, and no farther than the activate distance.
        bool withinPlayerReach(RE::TESObjectREFR& argActor) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            if (!player || player == &argActor || player->IsDeleted() || argActor.IsDeleted() || argActor.IsDisabled() || !argActor.Is3DLoaded()) {
                return false;
            }
            const auto* playerCell = player->GetParentCell();
            const auto* targetCell = argActor.GetParentCell();
            if (!playerCell || playerCell != targetCell) {
                return false;
            }
            const float distance = player->GetPosition().GetDistance(argActor.GetPosition());
            return std::isfinite(distance) && distance >= 0.0f && distance <= activateReach();
        }

        RE::ActorValue actorValue(std::string_view argEffect) {
            if (argEffect == "heal") {
                return RE::ActorValue::kHealth;
            }
            if (argEffect == "restore_stamina") {
                return RE::ActorValue::kStamina;
            }
            if (argEffect == "restore_magicka") {
                return RE::ActorValue::kMagicka;
            }
            return RE::ActorValue::kNone;
        }

        std::optional<ConditionValue> readStat(RE::Actor* argActor, std::string_view argEffect) {
            // Health is always read. Magicka is read as well so a magicka step has a literal value.
            const auto reading = ActorCondition::read(argActor, true);
            if (argEffect == "heal") {
                return reading.health;
            }
            if (argEffect == "restore_stamina") {
                return reading.stamina;
            }
            if (argEffect == "restore_magicka") {
                return reading.magicka;
            }
            return std::nullopt;
        }

        InteractEffects::Result refused(const char* argReason) {
            InteractEffects::Result result;
            result.outcome = InteractRun::Outcome::Refused;
            result.reason = argReason;
            return result;
        }
    }

    const char* InteractEffects::rejection(RE::Actor* argActor) {
        // Health has to be a literal finite reading before any restore in this wave is started.
        if (!ActorCondition::onMainThread()) {
            return "not_game_thread";
        }
        if (!argActor || argActor->IsDeleted() || argActor->GetFormID() == 0 || argActor->GetHandle().native_handle() == 0) {
            return "target_changed";
        }
        if (argActor->IsPlayerRef()) {
            return "target_player";
        }
        if (argActor->IsDead()) {
            return "target_dead";
        }
        if (argActor->IsDisabled() || !argActor->Is3DLoaded()) {
            return "target_unavailable";
        }
        if (!withinPlayerReach(*argActor)) {
            return "out_of_reach";
        }
        const auto health = ActorCondition::read(argActor, false).health;
        if (!health || !std::isfinite(health->current) || !std::isfinite(health->maximum) || health->maximum <= 0.0f) {
            return "health_unreadable";
        }
        return nullptr;
    }

    InteractEffects::Result InteractEffects::restore(const Request& argRequest) {
        // Off the game thread nothing is read and nothing is restored. The step stays uncertain.
        if (!ActorCondition::onMainThread()) {
            return {};
        }
        const char* actorValueName = InteractRun::actorValueName(argRequest.step.effect);
        const auto valueId = actorValue(argRequest.step.effect);
        // NaN passes a range comparison, so a non-finite amount is left unchanged.
        const double amount = argRequest.step.value;
        if (!actorValueName || valueId == RE::ActorValue::kNone || !std::isfinite(amount) || amount < InteractRun::MIN_VALUE ||
            amount > InteractRun::MAX_VALUE || !argRequest.step.alive) {
            return {};
        }
        // Resolved on this thread. resolved keeps the handle's actor until the second reading returns.
        const auto resolved = argRequest.actor.get();
        auto* actor = resolved.get();
        if (!actor || actor->IsDeleted() || argRequest.formId == 0 || actor->GetFormID() != argRequest.formId ||
            RE::TESForm::LookupByID<RE::Actor>(argRequest.formId) != actor) {
            return refused(InteractRun::REASON_TARGET_CHANGED);
        }
        if (actor->IsDead()) {
            return refused(InteractRun::REASON_TARGET_DEAD);
        }
        if (actor->IsDisabled() || !actor->Is3DLoaded()) {
            return refused(InteractRun::REASON_TARGET_UNAVAILABLE);
        }
        if (!withinPlayerReach(*actor)) {
            return refused(InteractRun::REASON_OUT_OF_REACH);
        }
        const auto before = readStat(actor, argRequest.step.effect);
        if (!before) {
            // No literal reading, so the value is not changed.
            return {};
        }
        if (before->current >= before->maximum) {
            return refused(InteractRun::REASON_ALREADY_FULL);
        }
        auto* owner = actor->AsActorValueOwner();
        if (!owner) {
            return {};
        }
        // Adds the finite amount to the literal actor value. A percentage is not used.
        owner->ModActorValue(RE::ACTOR_VALUE_MODIFIER::kDamage, valueId, static_cast<float>(amount));
        const auto after = readStat(actor, argRequest.step.effect);
        if (!after) {
            // The restore already ran once. A missing second reading is not a reason to restore again.
            return {};
        }
        InteractEffects::Result result;
        if (after->current <= before->current) {
            result.outcome = InteractRun::Outcome::Failed;
            result.reason = InteractRun::REASON_NO_CHANGE;
            return result;
        }
        const double delta = static_cast<double>(after->current) - static_cast<double>(before->current);
        if (delta > amount + InteractRun::WITNESS_SLACK) {
            result.outcome = InteractRun::Outcome::Unknown;
            result.reason = InteractRun::REASON_UNBOUNDED;
            return result;
        }
        result.outcome = InteractRun::Outcome::Applied;
        result.reason = nullptr;
        result.observed = InteractRun::Witness{actorValueName, static_cast<double>(before->current), static_cast<double>(after->current)};
        return result;
    }
}
