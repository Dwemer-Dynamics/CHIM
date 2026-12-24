// The Interact power and interact.config. See InteractPower.h.

#include "features/interact/InteractPower.h"

#include "core/LoadEpoch.h"
#include "features/connection/ServerHandshake.h"
#include "features/interact/InteractExecutors.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"
#include "ui/InteractView.h"

#include <spdlog/spdlog.h>

namespace chim {
    namespace {
        // Queues argWork on the game thread. A missing task interface drops it with a log line.
        void onGameThread(const char* argWhat, std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                spdlog::warn("interact_power_task_dropped what={}", argWhat);
                return;
            }
            GameTask::add(tasks, std::move(argWork));
        }
    }

    InteractPower& InteractPower::get() {
        static InteractPower instance;
        return instance;
    }

    bool InteractPower::isPower(RE::FormID argSpellId) {
        auto* power = InteractExecutors::powerSpell();
        return power && argSpellId != 0 && power->GetFormID() == argSpellId;
    }

    std::optional<InteractRun::PlanConfig> InteractPower::config() const {
        // Only the config of the connection that offers interact_plan now. A reconnect hides the old one.
        const auto live = ServerHandshake::get().interactPlanGeneration();
        std::lock_guard lock(mutex);
        if (!live || cachedGeneration != *live) {
            return std::nullopt;
        }
        return cached;
    }

    void InteractPower::onHandshake(std::optional<std::uint64_t> argPlanGeneration, bool argCompatible) {
        // A compatible server without interact_plan cannot run the power, so it is removed. Pending says nothing.
        if (argPlanGeneration) {
            fetch(*argPlanGeneration);
            return;
        }
        {
            std::lock_guard lock(mutex);
            cached.reset();
            cachedGeneration = 0;
        }
        serial.fetch_add(1);
        if (argCompatible) {
            onGameThread("remove", []() { apply(false); });
        }
    }

    void InteractPower::onLoadReady() {
        // The save may hold a power the server has since turned off, or lack one it turned on.
        if (const auto live = ServerHandshake::get().interactPlanGeneration()) {
            fetch(*live);
            return;
        }
        if (ServerHandshake::get().interactPlanAbsent()) {
            apply(false);
        }
    }

    void InteractPower::fetch(std::uint64_t argGeneration) {
        // One GET per handshake or load. A newer request makes an older answer leave the cache alone.
        const auto mine = serial.fetch_add(1) + 1;
        ApiClient::LinkHandler quiet = [](const ApiResponse&, const std::string&) {};
        const bool queued = ApiClient::get().get(
            CONFIG_PATH, [argGeneration, mine](const ApiResponse& argResponse) { InteractPower::get().onConfig(argGeneration, mine, argResponse); }, 0,
            std::move(quiet));
        if (!queued) {
            spdlog::warn("interact_config_not_queued generation={}", argGeneration);
        }
    }

    void InteractPower::onConfig(std::uint64_t argGeneration, std::uint64_t argSerial, const ApiResponse& argResponse) {
        // A withdrawn, failed or malformed answer leaves the power as it is; the next handshake asks again.
        if (argResponse.withdrawn || serial.load() != argSerial) {
            return;
        }
        if (ServerHandshake::get().interactPlanGeneration() != argGeneration) {
            return;
        }
        const auto parsed = argResponse.status == 200 ? InteractRun::parseConfig(argResponse.body) : std::nullopt;
        if (!parsed) {
            spdlog::info("interact_config_refused generation={} status={}", argGeneration, argResponse.status);
            return;
        }
        {
            std::lock_guard lock(mutex);
            cached = *parsed;
            cachedGeneration = argGeneration;
        }
        spdlog::info("interact_config_ready generation={} enabled={} freetext={} max_range={} max_steps={} npc_reaction={}", argGeneration,
            parsed->enabled, parsed->freetext, parsed->maxRange, parsed->maxSteps, parsed->npcReaction);
        const bool granted = parsed->enabled;
        onGameThread("apply", [granted]() { apply(granted); });
    }

    void InteractPower::apply(bool argGranted) {
        // Only on a ready load: before that the player belongs to no session yet.
        if (!ActorCondition::onMainThread() || !LoadEpoch::isReady(LoadEpoch::ready())) {
            return;
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto* power = InteractExecutors::powerSpell();
        if (!player) {
            return;
        }
        if (!power) {
            if (argGranted) {
                spdlog::warn("interact_power_unavailable reason=records_missing");
            }
            return;
        }
        const bool has = player->HasSpell(power);
        if (argGranted && !has) {
            player->AddSpell(power);
            spdlog::info("interact_power_granted spell={:08X}", power->GetFormID());
        } else if (!argGranted && has) {
            player->RemoveSpell(power);
            spdlog::info("interact_power_removed spell={:08X}", power->GetFormID());
        }
    }

    void InteractPower::onPowerCast() {
        onGameThread("cast", []() { open("power"); });
    }

    void InteractPower::onKey() {
        onGameThread("key", []() { open("key"); });
    }

    void InteractPower::open(const char* argSource) {
        // The same entry as the Master Menu. Its own checks refuse a blocking menu, a paused game or a busy view.
        if (InteractView::isVisible()) {
            return;
        }
        spdlog::info("interact_open_requested source={}", argSource);
        // A key press while typing elsewhere is not a request, so it gets no notice.
        InteractView::openFromCurrentCrosshair(std::string_view(argSource) == "key");
    }
}
