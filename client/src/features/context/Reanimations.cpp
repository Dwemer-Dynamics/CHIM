// Corpses raised by reanimation magic. See Reanimations.h.

#include "features/context/Reanimations.h"

#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/context/ActionEvents.h"
#include "skyrim/EffectList.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameEvents.h"
#include "skyrim/GameTask.h"

#include <algorithm>

namespace chim {
    Reanimations& Reanimations::get() {
        // Lives for the whole process, like the event sinks that call it.
        static Reanimations instance;
        return instance;
    }

    void Reanimations::onEffectApplied(const RE::TESMagicEffectApplyEvent& argEvent) {
        // Effects land constantly, so only the effect's kind is looked at here; actors are read on the game thread.
        const auto epoch = LoadEpoch::ready();
        auto*      target = argEvent.target ? argEvent.target->As<RE::Actor>() : nullptr;
        if (epoch == 0 || !target || !isReanimation(RE::TESForm::LookupByID<RE::EffectSetting>(argEvent.magicEffect))) {
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::warn("reanimation_dropped reason=no_task_interface target={:08X}", target->GetFormID());
            return;
        }
        auto*      caster = argEvent.caster ? argEvent.caster->As<RE::Actor>() : nullptr;
        const auto casterHandle = caster ? caster->GetHandle() : RE::ActorHandle();
        GameTask::add(tasks, [this, targetHandle = target->GetHandle(), casterHandle, epoch]() {
            const auto actor = targetHandle.get();
            if (!LoadEpoch::isReady(epoch) || !actor || actor->IsPlayerRef()) {
                return;
            }
            const auto by = casterHandle.get();
            if (GameEvents::playerUpdateHooked()) {
                watch(*actor, by.get(), epoch, false);
            } else if (actor->IsDead()) {
                // Without the player update nothing can watch the corpse rise or fall, so only the raising is told.
                ActionEvents::onReanimated(actor.get(), by.get(), {}, std::nullopt);
            }
        });
    }

    void Reanimations::onLoadReady() {
        // Watches of the previous game are meaningless now; the effects are read once the update runs.
        raised.clear();
        nextPoll = {};
        adoptPending = true;
    }

    void Reanimations::poll() {
        const auto now = std::chrono::steady_clock::now();
        const auto epoch = LoadEpoch::ready();
        if (epoch == 0 || now < nextPoll || !ActorCondition::onMainThread()) {
            return;
        }
        nextPoll = now + POLL_INTERVAL;
        if (adoptPending) {
            adoptPending = false;
            if (auto* process = RE::ProcessLists::GetSingleton()) {
                for (const auto& handle : process->highActorHandles) {
                    const auto actor = handle.get();
                    if (actor && !actor->IsPlayerRef() && !actor->IsDead() && effectOn(*actor)) {
                        watch(*actor, nullptr, epoch, true);
                    }
                }
            }
        }
        std::erase_if(raised, [&](Raised& argRaised) {
            if (argRaised.epoch != epoch) {
                return true;
            }
            const auto actor = argRaised.actor.get();
            if (!actor) {
                // An actor that cannot be resolved is gone; the server ends the state with its time or next death.
                return true;
            }
            if (!actor->Is3DLoaded()) {
                // Effects cannot be judged while the actor is away; a corpse never seen to rise is forgotten.
                return !argRaised.reported && now - argRaised.since > RISE_TIMEOUT;
            }
            const auto effect = effectOn(*actor);
            const bool up = !actor->IsDead() && effect.has_value();
            if (!argRaised.reported) {
                if (up) {
                    argRaised.reported = true;
                    const auto caster = argRaised.caster.get();
                    ActionEvents::onReanimated(actor.get(), caster.get(), effect->spell, effect->hoursLeft);
                    return false;
                }
                return now - argRaised.since > RISE_TIMEOUT;
            }
            argRaised.misses = up ? 0 : argRaised.misses + 1;
            // A body that is dead again has certainly ended; a missing effect is confirmed by a second look.
            if (actor->IsDead() || argRaised.misses >= END_MISSES) {
                ActionEvents::onReanimationEnded(actor.get());
                return true;
            }
            return false;
        });
    }

    void Reanimations::watch(RE::Actor& argActor, RE::Actor* argCaster, std::uint64_t argEpoch, bool argReported) {
        // The apply event repeats for each effect and pulse of a spell; one watch per actor is enough.
        const auto handle = argActor.GetHandle();
        if (std::ranges::any_of(raised, [&handle](const Raised& argRaised) { return argRaised.actor == handle; })) {
            return;
        }
        if (raised.size() >= MAX_RAISED) {
            spdlog::warn("reanimation_watch_dropped reason=list_full");
            raised.erase(raised.begin());
        }
        raised.push_back({handle, argCaster ? argCaster->GetHandle() : RE::ActorHandle(), argEpoch, std::chrono::steady_clock::now(), argReported, 0});
    }

    bool Reanimations::isRaised(RE::Actor& argActor) {
        return effectOn(argActor).has_value();
    }

    std::optional<Reanimations::Effect> Reanimations::effectOn(RE::Actor& argActor) {
        // A dispelled, inactive or expired entry stays in the list for a while, so each is checked.
        auto* target = argActor.AsMagicTarget();
        const auto list = EffectList::read(target);
        if (!list) {
            return std::nullopt;
        }
        for (const auto* active : *list) {
            if (!active || active->flags.any(RE::ActiveEffect::Flag::kInactive, RE::ActiveEffect::Flag::kDispelled) ||
                !active->effect || !isReanimation(active->effect->baseEffect) ||
                (active->duration > 0.0f && active->elapsedSeconds >= active->duration)) {
                continue;
            }
            Effect effect;
            if (active->spell) {
                effect.spell = Text::from(active->spell->GetName());
            }
            const double left = static_cast<double>(active->duration) - static_cast<double>(active->elapsedSeconds);
            const auto*  calendar = RE::Calendar::GetSingleton();
            if (active->duration > 0.0f && left <= MAX_TIMED_SECONDS && calendar && calendar->GetTimescale() > 0.0f) {
                // Effect durations are real seconds; the game clock runs timescale times faster.
                effect.hoursLeft = left * static_cast<double>(calendar->GetTimescale()) / 3600.0;
            }
            return effect;
        }
        return std::nullopt;
    }

    bool Reanimations::isReanimation(const RE::EffectSetting* argEffect) {
        // The archetype is the same in every game language and for spells added by mods.
        return argEffect && argEffect->data.archetype == RE::EffectArchetypes::ArchetypeID::kReanimate;
    }
}
