// Busy-mouth marks set by other mods through Papyrus.

#include "features/speech/MouthBusy.h"

#include "core/LoadEpoch.h"

namespace chim {
    void MouthBusy::set(std::uint32_t argActorId, bool argBusy) {
        if (argActorId == 0) {
            return;
        }
        const auto epoch = LoadEpoch::ready();
        std::lock_guard lock(mutex);
        if (!argBusy) {
            marks.erase(argActorId);
            spdlog::info("mouth_busy_cleared actor={:08X}", argActorId);
            return;
        }
        if (!LoadEpoch::isReady(epoch)) {
            spdlog::info("mouth_busy_ignored actor={:08X} reason=load_not_ready", argActorId);
            return;
        }
        marks[argActorId] = epoch;
        spdlog::info("mouth_busy_set actor={:08X}", argActorId);
    }

    std::vector<std::uint32_t> MouthBusy::marked() {
        std::vector<std::uint32_t> actors;
        std::lock_guard lock(mutex);
        for (const auto& [actorId, epoch] : marks) {
            if (LoadEpoch::isReady(epoch)) {
                actors.push_back(actorId);
            }
        }
        return actors;
    }

    bool MouthBusy::isBusy(std::uint32_t argActorId) {
        std::lock_guard lock(mutex);
        const auto found = marks.find(argActorId);
        if (found == marks.end()) {
            return false;
        }
        // A mark from an earlier load is stale: forget it.
        if (!LoadEpoch::isReady(found->second)) {
            marks.erase(found);
            return false;
        }
        return true;
    }
}
