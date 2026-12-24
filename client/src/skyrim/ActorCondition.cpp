// Actor condition reading. See ActorCondition.h.

#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include <Windows.h>

#include <cmath>

namespace chim {
    ActorConditionReading ActorCondition::read(RE::Actor* argActor, bool argWithMagicka) {
        // Actor values are engine data, so they are read only on the main thread, and only from an actor
        // the game still keeps in the world; anything else is left unknown rather than guessed.
        ActorConditionReading reading;
        if (!onMainThread() || !argActor || argActor->IsDeleted() || argActor->IsDisabled() || argActor->IsDead() || !argActor->Is3DLoaded()) {
            return reading;
        }
        // An actor without an AI process is not set up to report its values; GetActorRuntimeData keeps
        // the field's offset right on SE, AE and VR.
        if (!argActor->GetActorRuntimeData().currentProcess) {
            return reading;
        }
        reading.health = readValue(argActor, RE::ActorValue::kHealth);
        reading.stamina = readValue(argActor, RE::ActorValue::kStamina);
        if (argWithMagicka) {
            reading.magicka = readValue(argActor, RE::ActorValue::kMagicka);
        }
        return reading;
    }

    std::optional<ActorVoiceState> ActorCondition::readVoiceState(RE::Actor* argActor) {
        // Same gates as read(), except that a dead actor is kept: being dead is one of the resting states.
        if (!onMainThread() || !argActor || argActor->IsDeleted() || argActor->IsDisabled() || !argActor->Is3DLoaded() ||
            !argActor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto* state = argActor->AsActorState();
        if (!state) {
            return std::nullopt;
        }
        ActorVoiceState reading;
        if (const auto* race = argActor->GetRace()) {
            reading.form = formOf(*race);
        }
        // Combat, or an attack in progress (any melee, bow or bash phase); idle is the only other value.
        reading.inCombat = argActor->IsInCombat() || state->GetAttackState() != RE::ATTACK_STATE_ENUM::kNone;
        reading.sneaking = argActor->IsSneaking();
        // Resting means dead, unconscious or asleep. Going to bed and waking up do not count; Rechat's own
        // resting test in DialogueResults is broader and kept as it is.
        reading.resting = argActor->IsDead() || state->IsUnconscious() || state->GetSitSleepState() == RE::SIT_SLEEP_STATE::kIsSleeping;
        return reading;
    }

    std::optional<std::uint16_t> ActorCondition::readLevel(RE::Actor* argActor) {
        // Use the actor's scaled level from the game and leave unreadable actors out of the comparison.
        if (!onMainThread() || !argActor || argActor->IsDeleted() || argActor->IsDisabled() ||
            argActor->IsDead() || !argActor->Is3DLoaded() || !argActor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto level = argActor->GetLevel();
        if (level == 0) {
            return std::nullopt;
        }
        return level;
    }

    ActorForm ActorCondition::formOf(const RE::TESRace& argRace) {
        // The stock beast races are looked up by their plugin and local FormID, read from the installed
        // stock plugins: WerewolfBeastRace is 0x0CDD84 in Skyrim.esm and DLC1VampireBeastRace is 0x00283A
        // in Dawnguard.esm. The lookup resolves the load-order index, so a missing plugin or a form of
        // another type gives nullptr and the race reads as Normal. Names and editor IDs are never used.
        constexpr RE::FormID WEREWOLF_RACE_LOCAL_ID = 0x0CDD84;
        constexpr RE::FormID VAMPIRE_LORD_RACE_LOCAL_ID = 0x00283A;
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return ActorForm::Normal;
        }
        if (data->LookupForm<RE::TESRace>(WEREWOLF_RACE_LOCAL_ID, "Skyrim.esm") == &argRace) {
            return ActorForm::Werewolf;
        }
        if (data->LookupForm<RE::TESRace>(VAMPIRE_LORD_RACE_LOCAL_ID, "Dawnguard.esm") == &argRace) {
            return ActorForm::VampireLord;
        }
        return ActorForm::Normal;
    }

    // Qualifies engine access. Papyrus registration does not establish thread affinity because
    // the VM can run the native directly. Queue engine work once and keep state-only checks separate.
    bool ActorCondition::onMainThread() {
        // Callers are meant to run on the game thread, but that is not proven for every path (only a
        // typed dialogue line has been seen to). This check makes sure of it before any value is read,
        // so a call from another thread reads nothing instead of racing the engine. A task queued through
        // GameTask also counts: SKSE runs it in its game-safe dispatch, which on some setups is an engine
        // job thread other than Main::threadID (see GameTask.h).
        //
        //
        // Known pitfalls of this check (2026-11-29/30):
        // - Papyrus Tweaks with bSpeedUpNativeCalls = true runs CHIM's Papyrus natives on a VM thread,
        //   where this is false. The Papyrus action natives now queue their engine work once through
        //   GameTask and report not_game_thread instead of stopping silently (8335181); a caller that
        //   still treats false as "do nothing" fails silently on such setups and should do the same.
        // - SKSE task dispatch on some setups runs on an engine job thread, hence the GameTask exception.
        // - A caller that re-queues itself whenever this is false never lets the SKSE queue empty and
        //   froze the game on load twice (InteractView, CarriageDestinations). Never re-queue on false.
        if (GameTask::isRunning()) {
            return true;
        }
        const auto* main = RE::Main::GetSingleton();
        return main && main->GetMainRuntimeData().threadID != 0 && main->GetMainRuntimeData().threadID == ::GetCurrentThreadId();
    }

    std::optional<ConditionValue> ActorCondition::readValue(RE::Actor* argActor, RE::ActorValue argValue) {
        // The maximum is the permanent value plus the temporary modifier (such as a Fortify effect).
        // This is the best estimate CommonLibSSE-NG offers; it has not yet been compared with the HUD
        // bars in game. The current amount is kept as the game reports it, even when it is negative or
        // above the maximum; only numbers that are not finite, and a maximum not above zero, are refused.
        auto*       owner = argActor->AsActorValueOwner();
        const float current = owner->GetActorValue(argValue);
        const float maximum = owner->GetPermanentActorValue(argValue) + argActor->GetActorValueModifier(RE::ACTOR_VALUE_MODIFIER::kTemporary, argValue);
        if (!std::isfinite(current) || !std::isfinite(maximum) || maximum <= 0.0f) {
            return std::nullopt;
        }
        return ConditionValue{current, maximum};
    }
}
