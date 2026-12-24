// Decides whether a queued Director-scene sleep may still change an actor.
// The caller supplies the captured identity and the current compatibility state.

#pragma once

#include <cstdint>
#include <optional>

namespace chim {
    // One queued command and the live values an apply step has already read.
    // exactTicket is true only when the remembered scene ticket still matches this command.
    struct SceneSleepWitness {
        bool sceneCommand = false;
        bool exactTicket = false;
        std::uint64_t socketEpoch = 0;
        std::uint64_t liveSocketEpoch = 0;
        std::uint64_t capabilityGeneration = 0;
        std::optional<std::uint64_t> liveSleepGeneration;
        std::optional<std::uint64_t> liveReceiptGeneration;
        std::optional<std::uint64_t> liveSceneSleepGeneration;
    };

    // True when this gate does not stop the command. A command that is not scene sleep is allowed
    // here. Scene sleep continues only while its exact ticket remains, the socket epoch is the one
    // stored with that ticket, and ordinary sleep, receipts and scene sleep each still equal that
    // stored generation. A missing scene-sleep value stops only this command.
    inline bool sceneSleepAuthorized(const SceneSleepWitness& argWitness) {
        if (!argWitness.sceneCommand) {
            return true;
        }
        if (!argWitness.exactTicket || argWitness.socketEpoch == 0 || argWitness.socketEpoch != argWitness.liveSocketEpoch) {
            return false;
        }
        if (argWitness.capabilityGeneration == 0 || !argWitness.liveSleepGeneration || !argWitness.liveReceiptGeneration ||
            !argWitness.liveSceneSleepGeneration) {
            return false;
        }
        return *argWitness.liveSleepGeneration == argWitness.capabilityGeneration &&
            *argWitness.liveReceiptGeneration == argWitness.capabilityGeneration &&
            *argWitness.liveSceneSleepGeneration == argWitness.capabilityGeneration;
    }
}
