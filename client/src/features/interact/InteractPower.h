// The Interact power and the server's interact.config. After each health answer and each load, a server
// with interact_plan is asked for GET /api/v1/interact/config; the CHIM.esp lesser power is added to the
// player while it says enabled and removed otherwise, or when a compatible server has no interact_plan.
// Casting that power, or pressing [Interact] Key, opens InteractView through the same entry as the Master Menu.
// See docs/design/plugin-actions.md, "Free-text plans".

#pragma once

#include "features/interact/InteractRun.h"
#include "net/ApiClient.h"

#include <atomic>
#include <cstdint>
#include <mutex>
#include <optional>

namespace chim {
    // The process-wide owner of the Interact power and the cached interact.config.
    class InteractPower {
    public:
        static constexpr auto CONFIG_PATH = "/api/v1/interact/config";

        static InteractPower& get();

        // Any thread, after a health answer. argPlanGeneration is set when the answer is compatible and offers
        // interact_plan; the config is then fetched for it. argCompatible without a generation removes the power.
        // A pending or offline answer leaves the power as it is.
        void onHandshake(std::optional<std::uint64_t> argPlanGeneration, bool argCompatible);

        // Game thread, from the ready handler of each load: asks for the config again and reapplies the power.
        void onLoadReady();

        // The config read for the live interact_plan connection, or nothing.
        std::optional<InteractRun::PlanConfig> config() const;

        // True when argSpellId is the CHIM.esp Interact power.
        static bool isPower(RE::FormID argSpellId);

        // Event thread. The player cast the power: opens InteractView on the game thread. Never reported as a spell cast.
        void onPowerCast();

        // Input thread. [Interact] Key went down: opens InteractView on the game thread.
        void onKey();

    private:
        InteractPower() = default;

        // Queues GET interact/config for argGeneration. An older answer is ignored.
        void fetch(std::uint64_t argGeneration);

        // Worker. Stores a config for the live generation and applies the power.
        void onConfig(std::uint64_t argGeneration, std::uint64_t argSerial, const ApiResponse& argResponse);

        // Game thread. Adds or removes the power on the player of the ready load. Idempotent.
        static void apply(bool argGranted);

        // Game thread. Opens the view from the power or the key.
        static void open(const char* argSource);

        mutable std::mutex mutex;
        std::optional<InteractRun::PlanConfig> cached;
        std::uint64_t cachedGeneration = 0;
        std::atomic<std::uint64_t> serial{0};
    };
}
