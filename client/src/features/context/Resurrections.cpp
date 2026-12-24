// NPCs that come back to life after dying. See Resurrections.h.

#include "features/context/Resurrections.h"

#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "features/context/ActionEvents.h"
#include "features/context/Reanimations.h"
#include "features/npcs/NpcRegistration.h"
#include "skyrim/ActorCondition.h"

#include <algorithm>

namespace chim {
    Resurrections& Resurrections::get() {
        // Lives for the whole process, like the event sinks that call it.
        static Resurrections instance;
        return instance;
    }

    void Resurrections::onDeath(RE::Actor& argActor) {
        const auto epoch = LoadEpoch::ready();
        if (epoch != 0 && !argActor.IsPlayerRef()) {
            watch(argActor, epoch, false);
        }
    }

    void Resurrections::onLoadReady() {
        // Watches of the previous game are meaningless now; the dead are read once the update runs.
        dead.clear();
        nextPoll = {};
        adoptPending = true;
    }

    void Resurrections::poll() {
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
                    if (actor && !actor->IsPlayerRef() && actor->IsDead() && NpcRegistration::isAllowedKind(actor.get())) {
                        watch(*actor, epoch, true);
                    }
                }
            }
        }
        const auto* calendar = RE::Calendar::GetSingleton();
        const float hours = calendar ? calendar->GetHoursPassed() : 0.0f;
        std::erase_if(dead, [&](Dead& argDead) {
            if (argDead.epoch != epoch) {
                return true;
            }
            const auto actor = argDead.actor.get();
            if (!actor) {
                return true;
            }
            // Effects and life cannot be judged while the body is away. A revival can reload its 3D for a moment, so
            // only a long absence counts: a cell reset brings a respawning actor back alive, and that is no revival.
            if (!actor->Is3DLoaded()) {
                if (argDead.awaySince < 0.0f) {
                    argDead.awaySince = hours;
                }
                argDead.aliveSeen = 0;
                return false;
            }
            const bool longAway = argDead.awaySince >= 0.0f && hours - argDead.awaySince > RESPAWN_HOURS;
            argDead.awaySince = -1.0f;
            if (longAway && !actor->IsDead()) {
                return true;
            }
            if (actor->IsDead()) {
                argDead.seenDead = true;
                argDead.aliveSeen = 0;
                return false;
            }
            // A reanimated corpse is alive too; it stays watched, since it falls dead again when the magic ends.
            if (!argDead.seenDead || actor->IsCommandedActor() || Reanimations::isRaised(*actor)) {
                argDead.aliveSeen = 0;
                return false;
            }
            if (++argDead.aliveSeen < CONFIRM_POLLS) {
                return false;
            }
            ActionEvents::onResurrected(actor.get());
            return true;
        });
    }

    void Resurrections::watch(RE::Actor& argActor, std::uint64_t argEpoch, bool argSeenDead) {
        // The death event can repeat for one body; one watch per actor is enough.
        const auto handle = argActor.GetHandle();
        if (std::ranges::any_of(dead, [&handle](const Dead& argDead) { return argDead.actor == handle; })) {
            return;
        }
        if (dead.size() >= MAX_DEAD) {
            spdlog::warn("resurrection_watch_dropped reason=list_full");
            dead.erase(dead.begin());
        }
        dead.push_back({handle, argEpoch, argSeenDead, 0, -1.0f});
    }
}
