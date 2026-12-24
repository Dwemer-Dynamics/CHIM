// NPCs the server says are drunk. A reply from a drunk NPC carries result.drunk_game_hours, the game hours it
// stays drunk; until then the NPC stumbles now and then, unless it is busy. Nothing is saved: a load forgets
// every drunk NPC, and the NPC's next reply tells the plugin again.

#pragma once

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <vector>

namespace chim {
    // Remembers the drunk NPCs of the game being played and makes them stumble.
    class DrunkActors {
    public:
        // The one instance, shared by the dialogue results and the player update.
        static DrunkActors& get();

        // Any thread. argActor stays drunk for argHours more game hours, as told by a reply of the load argEpoch.
        void note(RE::FormID argActor, double argHours, std::uint64_t argEpoch);

        // Any thread. A reply showed argActor is sober now, so it stops stumbling at once.
        void forget(RE::FormID argActor);

        // Game thread, on every player update: forgets the NPCs that sobered up and makes a drunk one stumble now and then.
        void poll();

    private:
        // One drunk NPC.
        struct Drunk {
            RE::FormID    actor = 0;
            std::uint64_t epoch = 0;
            // Game hours left as the reply said, until the game thread turns them into an end time.
            double                                hoursLeft = 0.0;
            std::optional<double>                 untilHour;
            std::chrono::steady_clock::time_point nextStumble{};
        };

        static constexpr auto        POLL_INTERVAL = std::chrono::seconds(1);
        static constexpr std::size_t MAX_DRUNK = 16;
        static constexpr double      MAX_HOURS = 24.0;
        // Seconds between two stumbles of the same NPC, picked at random in this range.
        static constexpr int   MIN_STUMBLE_SECONDS = 20;
        static constexpr int   MAX_STUMBLE_SECONDS = 50;
        static constexpr float STUMBLE_MAGNITUDE = 0.15f;
        // A drunk NPC farther from the player than this does not stumble; nobody would see it.
        static constexpr float MAX_STUMBLE_DISTANCE = 3000.0f;

        // True when argActor may stumble now: alive, loaded, near the player and not fighting, sitting, riding or in a scene.
        static bool canStumble(RE::Actor& argActor, const RE::PlayerCharacter& argPlayer);

        // The time of argActor's next stumble, a random interval from now.
        static std::chrono::steady_clock::time_point nextStumbleTime();

        // note() runs on the dialogue threads and poll() on the game thread, so the list is locked.
        std::mutex                            mutex;
        std::vector<Drunk>                    drunk;
        std::chrono::steady_clock::time_point nextPoll{};
    };
}
