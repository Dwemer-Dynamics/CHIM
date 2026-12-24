// HeadTracking implementation. See HeadTracking.h.

#include "features/speech/HeadTracking.h"

#include "features/speech/SpeakerManager.h"
#include "skyrim/GameTask.h"
#include "skyrim/Papyrus.h"

#include <algorithm>
#include <limits>
#include <vector>

namespace chim {
    void HeadTracking::lookAt(RE::Actor* argNpc, RE::Actor* argTarget) {
        // 1. Only a loaded, living NPC is turned, and never toward itself.
        // 2. A pending release is called off. The head is turned only when the target changed, so the
        //    lines of one exchange leave it where it is; each turn gets a new token for the Papyrus check.
        if (!argNpc || !argTarget || argNpc == argTarget || argNpc->IsPlayerRef() || !argNpc->Is3DLoaded() || argNpc->IsDead()) {
            return;
        }
        const auto   npcId = argNpc->GetFormID();
        const auto   targetId = argTarget->GetFormID();
        std::int32_t token = 0;
        {
            std::lock_guard lock(mutex);
            // Never turn an NPC without a running fallback timer, even for immediate release settings.
            if (!timer) {
                try {
                    timer = new std::thread(&HeadTracking::runTimer);
                } catch (const std::system_error& argError) {
                    spdlog::error("head_tracking_timer_failed code={}", argError.code().value());
                    return;
                }
            }
            auto entry = tracked.find(npcId);
            if (entry == tracked.end()) {
                if (tracked.size() >= MAX_TRACKED) {
                    // Unloaded NPCs waiting for a return must not crowd out live conversations.
                    const auto dormant = std::find_if(tracked.begin(), tracked.end(), [](const auto& item) {
                        return !item.second.releaseAt;
                    });
                    if (dormant == tracked.end()) {
                        spdlog::warn("head_tracking_refused reason=too_many_tracked actor={:08X} count={}", npcId, tracked.size());
                        return;
                    }
                    tracked.erase(dormant);
                }
                entry = tracked.emplace(npcId, Tracked{}).first;
            }
            auto& turn = entry->second;
            turn.forceAt = Clock::now() + MAX_TURN;
            turn.releaseAt = turn.forceAt;
            turn.retries = 0;
            timerWake.notify_all();
            if (turn.token && turn.targetId == targetId) {
                return;
            }
            nextToken = nextToken == std::numeric_limits<std::int32_t>::max() ? 1 : nextToken + 1;
            token = nextToken;
            turn.targetId = targetId;
            turn.token = token;
        }
        Papyrus::lookAtTracked(argNpc, argTarget, token);
        spdlog::debug("head_tracking_set actor={:08X} target={:08X} token={}", npcId, targetId, token);
    }

    void HeadTracking::releaseLater(RE::FormID argActorId, float argSeconds) {
        // A queued line may bridge a short pause, but cannot extend the idle delay forever.
        if (argSeconds <= 0.0f) {
            release(argActorId);
            return;
        }
        std::lock_guard lock(mutex);
        const auto entry = tracked.find(argActorId);
        if (entry == tracked.end() || !entry->second.token) {
            return;
        }
        auto& turn = entry->second;
        turn.releaseAt = Clock::now() + std::chrono::duration_cast<Clock::duration>(std::chrono::duration<float>(argSeconds));
        turn.forceAt = *turn.releaseAt + QUEUE_GRACE;
        timerWake.notify_all();
    }

    void HeadTracking::release(RE::FormID argActorId) {
        // Invalidate late turns before dispatch. Keep failed clears separate from live turns
        // so a retry never waits for speech or suppresses a new turn to the same target.
        {
            std::lock_guard lock(mutex);
            const auto entry = tracked.find(argActorId);
            if (entry == tracked.end()) {
                return;
            }
            entry->second.token = 0;
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        const bool loaded = actor && actor->Is3DLoaded();
        const bool sent = loaded && Papyrus::clearLookAt(actor);
        std::lock_guard lock(mutex);
        const auto entry = tracked.find(argActorId);
        if (entry == tracked.end() || entry->second.token) {
            return;
        }
        auto& turn = entry->second;
        if (sent) {
            tracked.erase(entry);
            spdlog::debug("head_tracking_released actor={:08X}", argActorId);
        } else if (turn.retries < MAX_RETRIES) {
            ++turn.retries;
            turn.releaseAt = Clock::now() + RELEASE_RETRY;
        } else {
            // Stop polling. A later load can retry even if the actor spent hours away.
            turn.releaseAt.reset();
            if (loaded) {
                spdlog::warn("head_tracking_clear_deferred actor={:08X}", argActorId);
            }
        }
        timerWake.notify_all();
    }

    void HeadTracking::onActorLoaded(RE::FormID argActorId) {
        // The load event can arrive before the actor has 3D. Allow the normal retry window again.
        std::lock_guard lock(mutex);
        const auto entry = tracked.find(argActorId);
        if (entry != tracked.end() && !entry->second.token) {
            entry->second.retries = 0;
            entry->second.releaseAt = Clock::now();
            timerWake.notify_all();
        }
    }

    void HeadTracking::forgetAll(const char* argReason) {
        // The old game's actors are not touched: the load replaces them and their head tracking.
        std::size_t count = 0;
        {
            std::lock_guard lock(mutex);
            count = tracked.size();
            tracked.clear();
        }
        timerWake.notify_all();
        if (count != 0) {
            spdlog::info("head_tracking_forgotten count={} reason={}", count, argReason);
        }
    }

    bool HeadTracking::isCurrent(RE::FormID argActorId, std::int32_t argToken) {
        // A released, retargeted or forgotten NPC no longer matches its old token.
        std::lock_guard lock(mutex);
        const auto entry = tracked.find(argActorId);
        return argToken > 0 && entry != tracked.end() && entry->second.token == argToken;
    }

    void HeadTracking::runTimer() {
        // Sleep until the next deadline. Only one release task may be outstanding.
        std::unique_lock lock(mutex);
        while (true) {
            auto earliest = Clock::time_point::max();
            for (const auto& [actorId, entry] : tracked) {
                if (entry.releaseAt) {
                    earliest = std::min(earliest, *entry.releaseAt);
                }
            }
            if (earliest == Clock::time_point::max()) {
                timerWake.wait(lock);
                continue;
            }
            if (Clock::now() < earliest) {
                timerWake.wait_until(lock, earliest);
                continue;
            }
            if (releaseQueued) {
                timerWake.wait_for(lock, RELEASE_RETRY);
                continue;
            }
            // Check the speech queue off the game thread and outside the tracking lock.
            // Forced releases and retries never depend on the speech queue.
            std::vector<RE::FormID> due;
            std::vector<RE::FormID> checkQueue;
            const auto now = Clock::now();
            for (const auto& [actorId, turn] : tracked) {
                if (turn.releaseAt && *turn.releaseAt <= now) {
                    if (turn.token && now < turn.forceAt) {
                        checkQueue.push_back(actorId);
                    } else {
                        due.push_back(actorId);
                    }
                }
            }
            for (const auto actorId : checkQueue) {
                lock.unlock();
                const bool waiting = SpeakerManager::get().hasLineFor(actorId);
                lock.lock();
                const auto entry = tracked.find(actorId);
                if (entry == tracked.end() || !entry->second.releaseAt || *entry->second.releaseAt > now) {
                    continue;
                }
                auto& turn = entry->second;
                if (waiting && turn.token) {
                    turn.releaseAt = std::min(now + RELEASE_RETRY, turn.forceAt);
                } else {
                    due.push_back(actorId);
                }
            }
            if (due.empty()) {
                continue;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                timerWake.wait_for(lock, RELEASE_RETRY);
                continue;
            }
            releaseQueued = true;
            GameTask::add(tasks, [due = std::move(due), now]() {
                // A new turn or a load may have superseded this batch before the task ran.
                for (const auto actorId : due) {
                    {
                        std::lock_guard guard(mutex);
                        const auto entry = tracked.find(actorId);
                        if (entry == tracked.end() || !entry->second.releaseAt || *entry->second.releaseAt > now) {
                            continue;
                        }
                    }
                    release(actorId);
                }
                std::lock_guard guard(mutex);
                releaseQueued = false;
                timerWake.notify_all();
            });
        }
    }
}
