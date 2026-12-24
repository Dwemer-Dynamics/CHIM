// Locks another mod holds on an NPC while its own scene runs. CHIM_API.SetAnimationBusy stops CHIM
// from sending the NPC any animation; CHIM_API.SetLocked stops the NPC from talking. A lock stays
// until the mod releases it or a save is loaded; a change of cell keeps it.

#pragma once

#include <cstdint>
#include <mutex>
#include <unordered_map>
#include <vector>

namespace chim {
    // Thread-safe sets of locked actors. A lock belongs to the load it was made in.
    class ActorLocks {
    public:
        enum class Kind { Animation, Speech };

        // Locks or releases argActorId (any thread). A lock made while no load is ready is ignored.
        static void set(Kind argKind, std::uint32_t argActorId, bool argLocked);

        // True when argActorId holds that lock in the current load (any thread).
        static bool isLocked(Kind argKind, std::uint32_t argActorId);

        // The actors locked from talking in the current load (any thread).
        static std::vector<std::uint32_t> speechLocked();

    private:
        // Actor form ID => LoadEpoch the lock was made in.
        using Marks = std::unordered_map<std::uint32_t, std::uint64_t>;

        static Marks& marksOf(Kind argKind) { return argKind == Kind::Animation ? animation : speech; }

        static inline Marks      animation;
        static inline Marks      speech;
        static inline std::mutex mutex;
    };
}
