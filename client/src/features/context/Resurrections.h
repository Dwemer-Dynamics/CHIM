// NPCs that come back to life after dying, by a script, a mod or the console (Actor.Resurrect). A body raised by
// reanimation magic is left to Reanimations and never counted here.

#pragma once

#include <chrono>
#include <cstdint>
#include <vector>

namespace chim {
    // Watches the recently dead NPCs of the game being played. Every method runs on the game thread.
    class Resurrections {
    public:
        // The one instance, shared by the death event and the player update.
        static Resurrections& get();

        // argActor, a tracked NPC, is dying; it is watched for coming back to life.
        void onDeath(RE::Actor& argActor);

        // Once per ready load. Watches of the previous game are dropped; the next update watches the dead NPCs
        // already near the player, so a revival is told only when it happens in this load.
        void onLoadReady();

        // On every player update: reports the watched NPCs that are alive again. Returns at once between its checks.
        void poll();

    private:
        // One dead NPC.
        struct Dead {
            RE::ActorHandle actor;
            std::uint64_t   epoch = 0;
            // True once a poll found the body dead, so a death that never completed is not taken for a revival.
            bool seenDead = false;
            // Polls in a row that found it alive and free of reanimation magic.
            int aliveSeen = 0;
            // Game hours passed when the body was first found outside the loaded area, below zero while it is loaded.
            float awaySince = -1.0f;
        };

        static constexpr auto        POLL_INTERVAL = std::chrono::seconds(2);
        // A second look confirms the revival, so reanimation magic that is still landing is never taken for one.
        static constexpr int         CONFIRM_POLLS = 2;
        static constexpr std::size_t MAX_DEAD = 32;
        // A body back alive after this many game hours away was respawned by a cell reset, which takes days.
        static constexpr float       RESPAWN_HOURS = 1.0f;

        // Starts watching argActor unless it is already watched.
        void watch(RE::Actor& argActor, std::uint64_t argEpoch, bool argSeenDead);

        // Only the game thread uses these.
        std::vector<Dead>                     dead;
        std::chrono::steady_clock::time_point nextPoll{};
        bool                                  adoptPending = false;
    };
}
