// Holds quest objective changes the narrator may comment on, from the game event to the game-thread task that
// prepares them, and remembers which objectives this load already prepared. It keeps plain numbers and strings
// only, never a quest, objective or actor, so any thread may use it and it can be checked without the game.

#pragma once

#include <cstddef>
#include <cstdint>
#include <deque>
#include <mutex>
#include <optional>
#include <string>
#include <utility>

namespace chim {
    // One shared instance per caller; every method takes the one lock for a short copy.
    class QuestCommentQueue {
    public:
        // Changes waiting for the task at most; a change past the limit is refused, never an older one dropped.
        static constexpr std::size_t MAX_PENDING = 4;
        // Prepared objectives remembered per load; past the limit the oldest is forgotten first.
        static constexpr std::size_t MAX_SEEN = 64;

        // The comment-worthy outcome, as the server names it: "displayed", "completed" or "failed".
        enum class State { DISPLAYED, COMPLETED, FAILED };

        // One change as the game event reported it, copied while the event ran: the runtime quest FormID, the
        // objective index, the outcome, the load it happened in and the narrator's manual work count then.
        struct Observation {
            std::uint64_t epoch = 0;
            std::uint32_t questFormId = 0;
            std::uint16_t objectiveIndex = 0;
            State state = State::DISPLAYED;
            std::uint64_t manualSeen = 0;
        };

        // The canonical identity of one objective instance in one state, as the server stores it.
        struct Key {
            std::string plugin;
            std::string baseid;
            std::uint16_t objectiveIndex = 0;
            std::uint32_t instanceId = 0;
            State state = State::DISPLAYED;

            bool operator==(const Key&) const = default;
        };

        // Why push() refused a change.
        enum class Refusal { NONE, NOT_READY, FULL };

        // The server's name of argState.
        static constexpr const char* stateName(State argState) noexcept {
            switch (argState) {
                case State::DISPLAYED:
                    return "displayed";
                case State::COMPLETED:
                    return "completed";
                case State::FAILED:
                    return "failed";
            }
            return "displayed";
        }

        // Queues argObservation when it belongs to a ready load and the queue has room. A change of an older
        // load than the newest seen is refused as not ready, so a late event never joins a newer load.
        Refusal push(const Observation& argObservation) {
            std::lock_guard lock(mutex);
            if (argObservation.epoch == 0 || argObservation.epoch < epoch) {
                return Refusal::NOT_READY;
            }
            adopt(argObservation.epoch);
            if (pending.size() >= MAX_PENDING) {
                return Refusal::FULL;
            }
            pending.push_back(argObservation);
            return Refusal::NONE;
        }

        // Takes the oldest change that still belongs to argReadyEpoch with argManual the narrator's manual work
        // count now; every change of another load, or one that manual narrator work followed, is dropped on
        // the way and counted in argStale. Nothing when no current change is left.
        std::optional<Observation> take(std::uint64_t argReadyEpoch, std::uint64_t argManual, std::size_t& argStale) {
            std::lock_guard lock(mutex);
            while (!pending.empty()) {
                const auto next = pending.front();
                pending.pop_front();
                if (argReadyEpoch != 0 && next.epoch == argReadyEpoch && next.manualSeen == argManual) {
                    return next;
                }
                ++argStale;
            }
            return std::nullopt;
        }

        // Records argKey as prepared in argEpoch. True the first time this load; false for a repeat, or when
        // argEpoch is not the newest load seen.
        bool remember(std::uint64_t argEpoch, const Key& argKey) {
            std::lock_guard lock(mutex);
            if (argEpoch == 0 || argEpoch < epoch) {
                return false;
            }
            adopt(argEpoch);
            for (const auto& known : seen) {
                if (known == argKey) {
                    return false;
                }
            }
            if (seen.size() >= MAX_SEEN) {
                seen.pop_front();
            }
            seen.push_back(argKey);
            return true;
        }

        // Drops every waiting change and forgets every prepared objective. Returns how many changes were dropped.
        std::size_t cancel() {
            std::lock_guard lock(mutex);
            const auto dropped = pending.size();
            pending.clear();
            seen.clear();
            return dropped;
        }

        // How many changes wait now.
        std::size_t size() const {
            std::lock_guard lock(mutex);
            return pending.size();
        }

    private:
        // Caller holds mutex. A newer load forgets everything the older one queued or prepared.
        void adopt(std::uint64_t argEpoch) {
            if (argEpoch > epoch) {
                epoch = argEpoch;
                pending.clear();
                seen.clear();
            }
        }

        mutable std::mutex mutex;
        std::uint64_t epoch = 0;
        std::deque<Observation> pending;
        std::deque<Key> seen;
    };
}
