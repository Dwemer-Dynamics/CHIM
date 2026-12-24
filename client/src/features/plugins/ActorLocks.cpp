// Animation and speech locks set by other mods through Papyrus or the C++ API.

#include "features/plugins/ActorLocks.h"

#include "core/LoadEpoch.h"

namespace chim {
    void ActorLocks::set(Kind argKind, std::uint32_t argActorId, bool argLocked) {
        if (argActorId == 0) {
            return;
        }
        const auto  epoch = LoadEpoch::ready();
        const char* name = argKind == Kind::Animation ? "animation" : "speech";
        std::lock_guard lock(mutex);
        if (!argLocked) {
            marksOf(argKind).erase(argActorId);
            spdlog::info("actor_lock_released kind={} actor={:08X}", name, argActorId);
            return;
        }
        if (!LoadEpoch::isReady(epoch)) {
            spdlog::info("actor_lock_ignored kind={} actor={:08X} reason=load_not_ready", name, argActorId);
            return;
        }
        marksOf(argKind)[argActorId] = epoch;
        spdlog::info("actor_lock_set kind={} actor={:08X}", name, argActorId);
    }

    bool ActorLocks::isLocked(Kind argKind, std::uint32_t argActorId) {
        std::lock_guard lock(mutex);
        auto&      marks = marksOf(argKind);
        const auto found = marks.find(argActorId);
        if (found == marks.end()) {
            return false;
        }
        // A lock from an earlier load is stale: forget it.
        if (!LoadEpoch::isReady(found->second)) {
            marks.erase(found);
            return false;
        }
        return true;
    }

    std::vector<std::uint32_t> ActorLocks::speechLocked() {
        std::vector<std::uint32_t> actors;
        std::lock_guard lock(mutex);
        for (const auto& [actorId, epoch] : speech) {
            if (LoadEpoch::isReady(epoch)) {
                actors.push_back(actorId);
            }
        }
        return actors;
    }
}
