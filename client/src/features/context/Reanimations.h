// Corpses raised by reanimation magic. The raising is reported once the corpse is up, and its end once the magic
// leaves it or it falls again, so the server can hold the state only for as long as it lasts.

#pragma once

#include <chrono>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Watches the reanimated actors of the game being played. Every method but onEffectApplied runs on the game thread.
    class Reanimations {
    public:
        // The one instance, shared by the event sinks and the player update.
        static Reanimations& get();

        // Any thread. A magic effect landed (TESMagicEffectApplyEvent); reanimation effects are taken to the game thread.
        void onEffectApplied(const RE::TESMagicEffectApplyEvent& argEvent);

        // Game thread, once per ready load. The next update adopts the actors that are already reanimated, so that
        // their end is still reported; their raising is in the server's history from before the save.
        void onLoadReady();

        // Game thread, on every player update: reports the corpses that rose and the reanimations that ended.
        void poll();

        // True while reanimation magic holds argActor up.
        static bool isRaised(RE::Actor& argActor);

    private:
        // One corpse a reanimation landed on.
        struct Raised {
            RE::ActorHandle                       actor;
            RE::ActorHandle                       caster;
            std::uint64_t                         epoch = 0;
            std::chrono::steady_clock::time_point since{};
            // True once the server was told, or was told before this load.
            bool reported = false;
            // Polls in a row that found the reanimation gone.
            int misses = 0;
        };

        // What the actor's effect list says about a reanimation now in force.
        struct Effect {
            std::string spell;
            // Game hours the magic still lasts; nothing when it has no end worth telling.
            std::optional<double> hoursLeft;
        };

        static constexpr auto        POLL_INTERVAL = std::chrono::seconds(1);
        // A corpse that is not up this long after the effect landed was never raised.
        static constexpr auto        RISE_TIMEOUT = std::chrono::seconds(20);
        static constexpr int         END_MISSES = 2;
        static constexpr std::size_t MAX_RAISED = 32;
        // A longer remaining time, such as a permanent thrall's, is left without an end.
        static constexpr double      MAX_TIMED_SECONDS = 86400.0;

        // Starts watching argActor unless it is already watched.
        void watch(RE::Actor& argActor, RE::Actor* argCaster, std::uint64_t argEpoch, bool argReported);

        // The reanimation in force on argActor, or nothing.
        static std::optional<Effect> effectOn(RE::Actor& argActor);

        // True for a magic effect of the reanimate kind.
        static bool isReanimation(const RE::EffectSetting* argEffect);

        // Only the game thread uses these.
        std::vector<Raised>                   raised;
        std::chrono::steady_clock::time_point nextPoll{};
        bool                                  adoptPending = false;
    };
}
