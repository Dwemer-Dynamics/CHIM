// Queues CHIM work as an SKSE task and marks the thread while that work runs. SKSE runs its tasks in
// its own game-safe dispatch, but on some setups (seen on 1.6.1170) that dispatch runs on an engine job
// thread that is not Main::threadID, and the thread changes from frame to frame. A thread-id test alone
// then refuses every queued task, and a task that queued itself again on that refusal froze the game.
// ActorCondition::onMainThread() accepts a thread that is running one of these tasks.

#pragma once

#include <atomic>
#include <deque>
#include <functional>
#include <mutex>
#include <utility>

namespace chim {
    // Queues work through the SKSE task interface and marks it while it runs.
    class GameTask {
    public:
        // Returns whether the task was accepted so callers can settle rejected work.
        static bool add(const SKSE::TaskInterface* argTasks, std::function<void()> argWork) {
            if (!argTasks || !argWork) {
                return false;
            }
            // Skyrim VR: SKSEVR holds its task-queue lock while it runs tasks. A CHIM task that makes a blocking
            // PrismaUI call then waits for PrismaUI's thread, which is itself waiting for that lock to queue a
            // task: the game freezes at the main menu. Once the pump below is installed, CHIM work on VR runs
            // from CHIM's own queue instead, outside that lock.
            if (vrPumpInstalled.load()) {
                // A stalled input loop must not retain an unlimited number of captured tasks.
                {
                    const std::lock_guard lock(vrMutex);
                    if (vrQueue.size() < MAX_VR_TASKS) {
                        vrQueue.push_back(std::move(argWork));
                        return true;
                    }
                }
                spdlog::error("vr_game_task_rejected reason=queue_full");
                return false;
            }
            argTasks->AddTask([work = std::move(argWork)]() {
                const Scope scope;
                work();
            });
            return true;
        }

        // Runs argWork now, marked like a queued task. For work another host already delivered as a game task.
        static void run(const std::function<void()>& argWork) {
            const Scope scope;
            argWork();
        }

        // Skyrim VR only: drains CHIM's own queue once per input batch. Call once, after data is loaded.
        static void installVrPump() {
            auto* input = REL::Module::IsVR() ? RE::BSInputDeviceManager::GetSingleton() : nullptr;
            if (!input || vrPumpInstalled.load()) {
                return;
            }
            // The game keeps a pointer to the sink and the plugin is never unloaded.
            class Pump : public RE::BSTEventSink<RE::InputEvent*> {
            public:
                RE::BSEventNotifyControl ProcessEvent(RE::InputEvent* const*, RE::BSTEventSource<RE::InputEvent*>*) override {
                    // Release the queue lock before executing work. Nested submissions run next batch.
                    std::deque<std::function<void()>> batch;
                    {
                        const std::lock_guard lock(vrMutex);
                        batch.swap(vrQueue);
                    }
                    for (auto& work : batch) {
                        const Scope scope;
                        work();
                    }
                    // Poll once after queued input, outside the queue lock. A nested batch must not poll again.
                    if (const auto update = vrUpdate.load(); update && !running) {
                        const Scope scope;
                        update();
                    }
                    return RE::BSEventNotifyControl::kContinue;
                }
            };
            input->AddEventSink<RE::InputEvent*>(new Pump());
            vrPumpInstalled = true;
            spdlog::info("vr_game_task_pump_installed");
        }

        // The VR pump owns one optional update callback for the lifetime of the plugin.
        static bool setVrUpdate(void (*argUpdate)()) {
            if (!vrPumpInstalled.load() || !argUpdate) {
                return false;
            }
            void (*expected)() = nullptr;
            return vrUpdate.compare_exchange_strong(expected, argUpdate) || expected == argUpdate;
        }

        // True while this thread runs a task queued through add() or run().
        static bool isRunning() {
            return running;
        }

    private:
        // Sets the mark for one task and restores the outer value, also when the work throws.
        class Scope {
        public:
            Scope() : outer(running) {
                running = true;
            }
            ~Scope() {
                running = outer;
            }
            Scope(const Scope&) = delete;
            Scope& operator=(const Scope&) = delete;

        private:
            bool outer;
        };

        static inline thread_local bool running = false;
        static constexpr std::size_t MAX_VR_TASKS = 4096;
        static inline std::atomic<bool> vrPumpInstalled = false;
        static inline std::atomic<void (*)()> vrUpdate{nullptr};
        static inline std::mutex vrMutex;
        static inline std::deque<std::function<void()>> vrQueue;
    };
}
