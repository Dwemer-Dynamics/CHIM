// Decides when an automatic narrator line may be tried: once after a quiet idle interval (bored) or on a
// confirmed rechat turn (random). It only answers yes or no and remembers the one line it allowed; the
// caller still begins the line through the narrator's pending reply, which keeps manual turns first.
//
// One instance belongs to the game thread and is never shared, so it holds no lock. It reads no clock,
// settings, game object or file: the caller passes a steady (monotonic) time, the approved settings, its
// own judgement that the game is quiet, and a roll function that is called only when a chance is checked.
#pragma once

#include <algorithm>
#include <chrono>
#include <cstdint>
#include <optional>
#include <utility>

namespace chim {
    class NarratorTriggerEligibility {
    public:
        using Clock = std::chrono::steady_clock;

        static constexpr std::int32_t CHANCE_MIN = 1;
        static constexpr std::int32_t CHANCE_MAX = 100;
        static constexpr std::int32_t COOLDOWN_MIN = 0;
        static constexpr std::int32_t COOLDOWN_MAX = 10;
        static constexpr auto DEFAULT_IDLE_INTERVAL = std::chrono::seconds(60);
        // A longer gap between two idle polls is a pause (a menu or a hitch) and is not counted as quiet time.
        static constexpr auto MAX_POLL_GAP = std::chrono::seconds(1);

        // The five narrator trigger settings, read by the caller from the approved definition. A setting
        // out of range refuses that trigger rather than guessing a value.
        struct Settings {
            bool boredEnabled = false;
            std::int32_t boredChance = 25;
            bool randomEnabled = false;
            std::int32_t randomChance = 15;
            std::int32_t randomCooldown = 2;
        };

        enum class Kind { Idle, Random };

        // One automatic chance, named by the load it belongs to and a serial unique within that load. An
        // idle occurrence is shared by every candidate of that idle moment; a random one names its turn.
        struct Occurrence {
            Kind kind = Kind::Idle;
            std::uint64_t epoch = 0;
            std::uint64_t serial = 0;
            std::uint64_t sequence = 0;

            bool operator==(const Occurrence&) const = default;
        };

        // A confirmed turn of conversation within the bound load, numbered from 1 in the caller's order.
        // Only a rechat may start a random line, and the caller must say so explicitly; any other turn is
        // counted towards the cooldown and nothing more.
        struct Boundary {
            std::uint64_t sequence = 0;
            bool rechat = false;
        };

        enum class Outcome {
            NotReady,        // no load is bound
            StaleEpoch,      // the epoch is not the bound load
            Stale,           // the occurrence was replaced, invalidated or never taken
            Duplicate,       // this occurrence or turn was already decided
            OutOfOrder,      // the turn is older than one already seen
            Counted,         // a player turn was counted; no chance is checked
            Disabled,
            InvalidSettings,
            Cooldown,        // too few confirmed turns since the last delivered random line
            Busy,            // an allowed narrator line is still outstanding
            InvalidRoll,     // the roll was outside 1 to 100; the chance is spent
            Miss,
            Hit,             // occurrence is the line to try; report its delivery or release it
        };

        struct Decision {
            Outcome outcome = Outcome::NotReady;
            std::optional<Occurrence> occurrence = std::nullopt;
        };

        enum class Delivery { Delivered, Stale };

        // argIdleInterval is how long the game must stay quiet before an idle occurrence exists.
        explicit NarratorTriggerEligibility(Clock::duration argIdleInterval = DEFAULT_IDLE_INTERVAL)
            : idleInterval(argIdleInterval) {
        }

        // The caller has confirmed argEpoch is the ready load, as Welcome does on its load-ready restore.
        // Only an epoch newer than any bound before, even one since unbound, is accepted: everything from
        // an earlier load is forgotten and the first idle interval starts now. Epoch 0, or the same or an
        // older epoch, changes nothing, so a repeated ready signal cannot reset dedupe or reuse a serial
        // that a stale receipt could match. True when argEpoch was bound.
        bool bind(std::uint64_t argEpoch, Clock::time_point argNow) {
            if (argEpoch == 0 || argEpoch <= highestEpoch) {
                return false;
            }
            *this = NarratorTriggerEligibility(idleInterval);
            highestEpoch = argEpoch;
            epoch = argEpoch;
            idleSince = argNow;
            lastPoll = argNow;
            return true;
        }

        // The load ended or is no longer ready. Nothing is allowed until a newer epoch is bound.
        void unbind() {
            const std::uint64_t highest = highestEpoch;
            *this = NarratorTriggerEligibility(idleInterval);
            highestEpoch = highest;
        }

        // A manual narrator turn or a narrator cancel. Manual work always wins: the outstanding automatic
        // line becomes stale, so its later delivery is never counted, and the idle interval starts again.
        void invalidate(std::uint64_t argEpoch, Clock::time_point argNow) {
            if (epoch == 0 || argEpoch != epoch) {
                return;
            }
            idleSince = argNow;
            openIdle.reset();
            issued.reset();
        }

        // Polled by the caller with its own judgement that the game is quiet (no speech, combat, scene,
        // dialogue, menu or pending reply). A busy poll restarts the interval. The game does not poll while it is
        // paused, so a gap longer than MAX_POLL_GAP between polls is not counted. After a full quiet interval
        // this returns one new occurrence and starts the next interval, so each interval yields at most one
        // and a miss is never rolled again. The same occurrence is meant for every idle candidate: the NPC
        // arbiter owns that occurrence and offers it to its candidates, while decideIdle is the narrator's
        // one roll on it.
        std::optional<Occurrence> takeIdle(std::uint64_t argEpoch, Clock::time_point argNow, bool argQuiet) {
            if (epoch == 0 || argEpoch != epoch) {
                return std::nullopt;
            }
            if (const auto gap = argNow - lastPoll; gap > MAX_POLL_GAP) {
                idleSince = std::min(idleSince + gap, argNow);
            }
            lastPoll = argNow;
            if (!argQuiet) {
                idleSince = argNow;
                openIdle.reset();
                return std::nullopt;
            }
            if (argNow - idleSince < idleInterval) {
                return std::nullopt;
            }
            idleSince = argNow;
            openIdle = Occurrence{Kind::Idle, epoch, ++serial, 0};
            return openIdle;
        }

        // Checks the narrator's bored chance for an idle occurrence, at most once; this is the narrator's
        // only roll on an occurrence the NPC arbiter owns. Refusals spend the
        // occurrence too; only a hit is remembered as the outstanding line. argRoll returns 1 to 100.
        template <class Roll>
        Decision decideIdle(const Occurrence& argOccurrence, const Settings& argSettings, Roll&& argRoll) {
            if (epoch == 0) {
                return {Outcome::NotReady};
            }
            if (argOccurrence.epoch != epoch) {
                return {Outcome::StaleEpoch};
            }
            if (argOccurrence.kind != Kind::Idle || !openIdle || *openIdle != argOccurrence) {
                const bool decided = argOccurrence.kind == Kind::Idle && argOccurrence.serial == lastIdleDecided;
                return {decided ? Outcome::Duplicate : Outcome::Stale};
            }
            openIdle.reset();
            lastIdleDecided = argOccurrence.serial;
            if (!argSettings.boredEnabled) {
                return {Outcome::Disabled};
            }
            if (!isChance(argSettings.boredChance)) {
                return {Outcome::InvalidSettings};
            }
            if (issued) {
                return {Outcome::Busy};
            }
            return roll(argOccurrence, argSettings.boredChance, std::forward<Roll>(argRoll));
        }

        // Decides one confirmed turn, which the caller has already found eligible for an ordinary rechat.
        // Each new turn is counted exactly once, whatever the result; a retry or older turn changes nothing.
        // A random line needs at least cooldown turns, this one included, since the last random line was
        // confirmed delivered, and nothing outstanding; turns while it was still outstanding do not count. Even at zero a line needs a new turn that is not outstanding, so two
        // narrator lines never follow each other without confirmed conversation between them.
        // Any result other than Hit leaves the ordinary rechat to continue. argRoll returns 1 to 100.
        template <class Roll>
        Decision decideRandom(std::uint64_t argEpoch, const Boundary& argBoundary, const Settings& argSettings, Roll&& argRoll) {
            if (epoch == 0) {
                return {Outcome::NotReady};
            }
            if (argEpoch != epoch) {
                return {Outcome::StaleEpoch};
            }
            if (argBoundary.sequence <= lastSequence) {
                const bool retried = argBoundary.sequence != 0 && argBoundary.sequence == lastSequence;
                return {retried ? Outcome::Duplicate : Outcome::OutOfOrder};
            }
            lastSequence = argBoundary.sequence;
            ++confirmedTurns;
            if (!argBoundary.rechat) {
                return {Outcome::Counted};
            }
            if (!argSettings.randomEnabled) {
                return {Outcome::Disabled};
            }
            if (!isChance(argSettings.randomChance) || argSettings.randomCooldown < COOLDOWN_MIN ||
                argSettings.randomCooldown > COOLDOWN_MAX) {
                return {Outcome::InvalidSettings};
            }
            if (issued) {
                return {Outcome::Busy};
            }
            if (confirmedTurns - turnsAtLastRandom < static_cast<std::uint64_t>(argSettings.randomCooldown)) {
                return {Outcome::Cooldown};
            }
            return roll(Occurrence{Kind::Random, epoch, ++serial, argBoundary.sequence}, argSettings.randomChance,
                std::forward<Roll>(argRoll));
        }

        // The caller saw the allowed line actually delivered. Only the exact outstanding occurrence of this
        // load counts; anything replaced, cancelled or from another load is stale and changes nothing. A
        // delivered random line restarts the cooldown from the turns confirmed at delivery.
        Delivery confirmDelivery(const Occurrence& argOccurrence) {
            if (epoch == 0 || !issued || *issued != argOccurrence) {
                return Delivery::Stale;
            }
            if (argOccurrence.kind == Kind::Random) {
                turnsAtLastRandom = confirmedTurns;
            }
            issued.reset();
            return Delivery::Delivered;
        }

        // The allowed line will not be delivered (refused, skipped, failed or timed out). It stops being
        // outstanding and is never counted for the cooldown. True when it was the outstanding line.
        bool release(const Occurrence& argOccurrence) {
            if (epoch == 0 || !issued || *issued != argOccurrence) {
                return false;
            }
            issued.reset();
            return true;
        }

        // The outstanding allowed line, if any, so the caller can match a late result against it.
        std::optional<Occurrence> outstanding() const {
            return issued;
        }

    private:
        // The donor editor's chance range, both ends included.
        static bool isChance(std::int32_t argChance) {
            return argChance >= CHANCE_MIN && argChance <= CHANCE_MAX;
        }

        // Spends the occurrence on one roll: a hit when the roll is at most the chance. An impossible roll
        // is refused, never rolled again, so a faulty roll source cannot retry its way to a hit.
        template <class Roll>
        Decision roll(const Occurrence& argOccurrence, std::int32_t argChance, Roll&& argRoll) {
            const std::int32_t rolled = argRoll();
            if (rolled < CHANCE_MIN || rolled > CHANCE_MAX) {
                return {Outcome::InvalidRoll};
            }
            if (rolled > argChance) {
                return {Outcome::Miss};
            }
            issued = argOccurrence;
            return {Outcome::Hit, argOccurrence};
        }

        Clock::duration idleInterval;
        std::uint64_t highestEpoch = 0;
        std::uint64_t epoch = 0;
        std::uint64_t serial = 0;
        Clock::time_point idleSince{};
        Clock::time_point lastPoll{};
        std::optional<Occurrence> openIdle;
        std::uint64_t lastIdleDecided = 0;
        std::uint64_t lastSequence = 0;
        std::uint64_t confirmedTurns = 0;
        std::uint64_t turnsAtLastRandom = 0;
        std::optional<Occurrence> issued;
    };
}
