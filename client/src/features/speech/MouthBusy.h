// Actors whose mouth another mod is using now, such as an animation framework during a kiss. Their AI
// lines wait (up to [Audio] MouthBusyWaitSeconds) before they start, so the voice and the lip sync do
// not play over the animation. Other mods mark and clear an actor through CHIM_API.SetMouthBusy.

#pragma once

#include <cstdint>
#include <mutex>
#include <unordered_map>
#include <vector>

namespace chim {
    // Thread-safe set of busy actors. A mark belongs to the load it was made in, so a save loaded
    // afterwards starts with no busy actors and a mark left by a mod that never cleared it is dropped.
    class MouthBusy {
    public:
        // Marks or clears argActorId (any thread). A mark made while no load is ready is ignored.
        static void set(std::uint32_t argActorId, bool argBusy);

        // True when argActorId is marked in the current load (any thread).
        static bool isBusy(std::uint32_t argActorId);

        // The actors marked in the current load (any thread).
        static std::vector<std::uint32_t> marked();

    private:
        // Actor form ID => LoadEpoch the mark was made in.
        static inline std::unordered_map<std::uint32_t, std::uint64_t> marks;
        static inline std::mutex                                       mutex;
    };
}
