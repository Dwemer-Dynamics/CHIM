// PlayerAttention implementation. See PlayerAttention.h.

#include "features/dialogue/PlayerAttention.h"

#include "core/LoadEpoch.h"
#include "features/speech/HeadTracking.h"
#include "skyrim/GameTask.h"

namespace chim {
    namespace {
        // The actor argActorId as an NPC that can turn its head now, or nullptr.
        RE::Actor* lookingNpc(RE::FormID argActorId) {
            auto* actor = argActorId == 0 ? nullptr : RE::TESForm::LookupByID<RE::Actor>(argActorId);
            if (!actor || actor->IsPlayerRef() || !actor->Is3DLoaded() || actor->IsDead()) {
                return nullptr;
            }
            return actor;
        }
    }

    void PlayerAttention::request(RE::FormID argActorId, std::uint64_t argEpoch) {
        // The answer comes on the API worker thread; game objects are touched only in the task.
        if (argActorId == 0) {
            return;
        }
        GameTask::add(SKSE::GetTaskInterface(), [argActorId, argEpoch]() { begin(argActorId, argEpoch); });
    }

    void PlayerAttention::playerLineBegan(RE::FormID argListenerId, std::uint64_t argEpoch) {
        // A line without a load (0) belongs to the game being played.
        begin(argListenerId, argEpoch == 0 ? LoadEpoch::current() : argEpoch);
    }

    void PlayerAttention::lineBegan(RE::FormID argActorId) {
        std::lock_guard lock(mutex);
        if (argActorId != 0 && heldActor == argActorId) {
            heldActor = 0;
            spdlog::debug("player_attention_handed_to_line actor={:08X}", argActorId);
        }
    }

    void PlayerAttention::release(RE::FormID argActorId) {
        if (argActorId == 0) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            if (heldActor == argActorId) {
                heldActor = 0;
            }
        }
        HeadTracking::release(argActorId);
        spdlog::debug("player_attention_released actor={:08X} reason=end_conversation", argActorId);
    }

    void PlayerAttention::begin(RE::FormID argActorId, std::uint64_t argEpoch) {
        // 1. Only for the game still loaded. 2. An older held NPC that never spoke stops looking.
        // 3. The new NPC looks at the player and its hold starts; the timer is woken for it.
        if (argEpoch != LoadEpoch::current()) {
            return;
        }
        auto* actor = lookingNpc(argActorId);
        if (!actor) {
            return;
        }
        RE::FormID previous = 0;
        bool       timerStarted = true;
        {
            std::lock_guard lock(mutex);
            if (heldActor != 0 && heldActor != argActorId && heldEpoch == argEpoch) {
                previous = heldActor;
            }
            if (!timer) {
                try {
                    timer = new std::thread(&PlayerAttention::runTimer);
                } catch (const std::system_error& argError) {
                    spdlog::error("player_attention_timer_failed code={}", argError.code().value());
                    timerStarted = false;
                }
            }
            if (timerStarted) {
                heldActor = argActorId;
                heldEpoch = argEpoch;
                heldTicket = ++nextTicket;
                heldUntil = Clock::now() + HOLD;
            }
        }
        if (previous != 0) {
            HeadTracking::release(previous);
        }
        // Without the timer nothing would clear the look later, so the NPC is not turned.
        if (!timerStarted) {
            return;
        }
        timerWake.notify_all();
        HeadTracking::lookAt(actor, RE::PlayerCharacter::GetSingleton());
        spdlog::debug("player_attention_begin actor={:08X}", argActorId);
    }

    void PlayerAttention::expire(std::uint64_t argTicket) {
        // The hold is taken under the lock; the head tracking is cleared after it.
        RE::FormID actorId = 0;
        {
            std::lock_guard lock(mutex);
            if (heldActor == 0 || heldTicket != argTicket || Clock::now() < heldUntil) {
                return;
            }
            actorId = heldActor;
            heldActor = 0;
            if (heldEpoch != LoadEpoch::current()) {
                return;
            }
        }
        HeadTracking::release(actorId);
        spdlog::debug("player_attention_expired actor={:08X}", actorId);
    }

    void PlayerAttention::runTimer() {
        // Sleeps until the hold ends, queues one expire for that hold, then waits for the next one.
        std::unique_lock lock(mutex);
        std::uint64_t    queuedTicket = 0;
        while (true) {
            if (heldActor == 0 || heldTicket == queuedTicket) {
                timerWake.wait(lock);
                continue;
            }
            if (Clock::now() < heldUntil) {
                timerWake.wait_until(lock, heldUntil);
                continue;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                timerWake.wait_for(lock, std::chrono::seconds(1));
                continue;
            }
            queuedTicket = heldTicket;
            GameTask::add(tasks, [ticket = queuedTicket]() { expire(ticket); });
        }
    }
}
