// NPCs the server says are drunk. See DrunkActors.h.

#include "features/context/DrunkActors.h"

#include "core/LoadEpoch.h"
#include "features/plugins/ActorLocks.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <random>

namespace chim {
    DrunkActors& DrunkActors::get() {
        // One list for the whole plugin; it holds only the game being played.
        static DrunkActors instance;
        return instance;
    }

    void DrunkActors::note(RE::FormID argActor, double argHours, std::uint64_t argEpoch) {
        // A value out of range is not a drunk state. A newer reply of the same NPC replaces its hours;
        // the oldest entry makes room when the list is full.
        if (argActor == 0 || argEpoch == 0 || !std::isfinite(argHours) || argHours <= 0.0) {
            return;
        }
        const double hours = std::min(argHours, MAX_HOURS);
        std::lock_guard lock(mutex);
        const auto found = std::ranges::find(drunk, argActor, &Drunk::actor);
        if (found != drunk.end()) {
            found->epoch = argEpoch;
            found->hoursLeft = hours;
            found->untilHour.reset();
            return;
        }
        if (drunk.size() >= MAX_DRUNK) {
            drunk.erase(drunk.begin());
        }
        drunk.push_back({argActor, argEpoch, hours, std::nullopt, nextStumbleTime()});
        spdlog::info("npc_drunk actor={:08X} hours={:.2f}", argActor, hours);
    }

    void DrunkActors::forget(RE::FormID argActor) {
        // Only an NPC on the list is logged, so ordinary sober replies stay quiet.
        std::lock_guard lock(mutex);
        if (std::erase_if(drunk, [argActor](const Drunk& argDrunk) { return argDrunk.actor == argActor; }) > 0) {
            spdlog::info("npc_sober actor={:08X} reason=reply", argActor);
        }
    }

    void DrunkActors::poll() {
        // Checked once a second. Entries of an earlier load and NPCs whose time is up are dropped first.
        const auto now = std::chrono::steady_clock::now();
        if (now < nextPoll) {
            return;
        }
        nextPoll = now + POLL_INTERVAL;
        const auto* calendar = RE::Calendar::GetSingleton();
        auto*       player = RE::PlayerCharacter::GetSingleton();
        if (!calendar || !player) {
            return;
        }
        const double hour = static_cast<double>(calendar->GetCurrentGameTime()) * 24.0;
        std::vector<RE::FormID> stumbling;
        {
            std::lock_guard lock(mutex);
            std::erase_if(drunk, [hour](Drunk& argDrunk) {
                if (!LoadEpoch::isReady(argDrunk.epoch)) {
                    return true;
                }
                if (!argDrunk.untilHour) {
                    argDrunk.untilHour = hour + argDrunk.hoursLeft;
                }
                const bool sober = hour > *argDrunk.untilHour;
                if (sober) {
                    spdlog::info("npc_sober actor={:08X}", argDrunk.actor);
                }
                return sober;
            });
            for (auto& entry : drunk) {
                if (now >= entry.nextStumble) {
                    entry.nextStumble = nextStumbleTime();
                    stumbling.push_back(entry.actor);
                }
            }
        }
        // The animation graph is asked outside the lock; a busy NPC just skips this stumble.
        for (const auto formId : stumbling) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(formId);
            if (!actor || !canStumble(*actor, *player)) {
                continue;
            }
            const bool started = actor->SetGraphVariableFloat("staggerMagnitude", STUMBLE_MAGNITUDE) &&
                actor->SetGraphVariableFloat("staggerDirection", 0.0f) && actor->NotifyAnimationGraph("staggerStart");
            spdlog::debug("npc_drunk_stumble actor={:08X} started={}", formId, started);
        }
    }

    bool DrunkActors::canStumble(RE::Actor& argActor, const RE::PlayerCharacter& argPlayer) {
        // A stumble must never break a fight, a seat, a ride or a scripted scene, and is pointless out of sight.
        const auto* state = argActor.AsActorState();
        if (!state || argActor.IsDead() || argActor.IsDisabled() || !argActor.Is3DLoaded() || argActor.IsInCombat() ||
            argActor.IsOnMount() || argActor.GetCurrentScene() || state->IsBleedingOut() ||
            ActorLocks::isLocked(ActorLocks::Kind::Animation, argActor.GetFormID()) ||
            state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal) {
            return false;
        }
        return argActor.GetPosition().GetDistance(argPlayer.GetPosition()) <= MAX_STUMBLE_DISTANCE;
    }

    std::chrono::steady_clock::time_point DrunkActors::nextStumbleTime() {
        // Random gaps keep several drunk NPCs from stumbling together.
        static std::mt19937 generator{std::random_device{}()};
        std::uniform_int_distribution<int> seconds(MIN_STUMBLE_SECONDS, MAX_STUMBLE_SECONDS);
        return std::chrono::steady_clock::now() + std::chrono::seconds(seconds(generator));
    }
}
