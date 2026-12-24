// Crimes the player commits in front of someone, reported to the server as player.action context
// events with action "crime": murder, assault, theft and pickpocketing. The game counts each crime in
// a tracked statistic ("Murders", "Assaults", "Items Stolen", "Pockets Picked"); the victim comes from
// what the player last hit, killed or activated, and the witnesses are the NPCs near the player who
// detected the player at that moment. A crime nobody saw is never sent.

#pragma once

#include <array>
#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <string>
#include <string_view>
#include <unordered_map>
#include <vector>

namespace chim {
    // Turns the game's crime statistics into witnessed crime events. Every method except the waiter
    // thread runs on the game's main thread, which owns all of its state.
    class CrimeEvents {
    public:
        // How long after the statistic the crime is sent, so the bounty the witnesses report is
        // already added and a victim seen just after the statistic still counts.
        static constexpr auto SETTLE_DELAY = std::chrono::milliseconds(1500);
        // How far back a victim sighting may be for each kind of crime. A container or a pocket may
        // stay open for a while before the item is taken.
        static constexpr auto MURDER_WINDOW = std::chrono::seconds(5);
        static constexpr auto ASSAULT_WINDOW = std::chrono::seconds(5);
        static constexpr auto THEFT_WINDOW = std::chrono::seconds(180);
        // A theft or pickpocket from the same victim within this window is one crime, not one per item.
        static constexpr auto REPEAT_WINDOW = std::chrono::seconds(30);
        // Most crimes waiting to be sent, and most witnesses one crime lists.
        static constexpr std::size_t MAX_PENDING = 8;
        static constexpr std::size_t WITNESS_LIMIT = 24;

        // The one shared instance.
        static CrimeEvents& get();

        // argAggressor hit argTarget (TESHitEvent). Only the player's hits on another actor are kept,
        // as the possible victim of an assault.
        void onHit(RE::Actor* argAggressor, RE::Actor* argTarget);

        // argKiller killed argVictim (TESDeathEvent). Only the player's kills are kept, as the
        // possible victim of a murder.
        void onKill(RE::Actor* argKiller, RE::Actor* argVictim);

        // Sample violent bounties and recheck deaths on the existing player update.
        void pollCrimeStats();

        // argActivator activated argActivated (TESActivateEvent). The player's activations are kept,
        // with the owner of the object, as the possible victim of a theft or a pickpocket.
        void onActivate(RE::TESObjectREFR* argActivator, RE::TESObjectREFR* argActivated);

        // Establish fresh counter baselines for the loaded save.
        void onLoad();

        // Check the bounty only for a real pickpocket menu.
        void onContainerMenu(bool argOpening);

        // Recheck after inventory gains, even if no tracked event arrives.
        void checkStolenItems();

        // The game's tracked statistic argStat went up (TESTrackedStatsEvent). The four crime
        // statistics capture witnesses on confirmation and are sent SETTLE_DELAY later.
        void onTrackedStat(std::string_view argStat);

    private:
        CrimeEvents() = default;

        enum class CrimeKind { MURDER, ASSAULT, THEFT, PICKPOCKET };

        // One outstanding read and one coalesced follow-up per cumulative statistic.
        struct Counter {
            std::int32_t value = -1;
            std::chrono::steady_clock::time_point started{};
            bool recheck = false;
        };
        class StatResult;
        std::array<Counter, 3> counters{};
        void checkStat(CrimeKind argKind);

        // Capture detection before waiting for the bounty to settle.
        void recordCrime(CrimeKind kind, bool argAttempt = false);

        // Something the player did to a possible victim, with when and in which load it happened.
        // ownerId is the owner (an NPC base or a faction) of an activated object, 0 for none.
        struct Sighting {
            RE::ObjectRefHandle                   reference;
            RE::FormID                            ownerId = 0;
            std::chrono::steady_clock::time_point seenAt;
            std::uint64_t                         epoch = 0;
            std::int32_t                          assaultDelta = 0;
        };

        // A crime counted by the game, waiting for SETTLE_DELAY. The witnesses are the FormIDs of the
        // actors who detected the player when the statistic went up, kept even if they unload later.
        struct PendingCrime {
            CrimeKind                             kind = CrimeKind::THEFT;
            std::chrono::steady_clock::time_point committedAt;
            std::chrono::steady_clock::time_point sendAt;
            std::uint64_t                         epoch = 0;
            std::int64_t                          gametm = 0;
            std::vector<RE::FormID>               witnesses;
            Sighting                              subject;
            bool                                  attempt = false;
        };

        // Who the crime was against: the actor when one is loaded, and a key that names the victim
        // even when no actor was found, so repeats of the same theft can be recognised.
        struct Victim {
            RE::Actor*  actor = nullptr;
            std::string key;
            std::string name;
        };

        // Sends every pending crime whose delay is over, or every pending crime when argSendAll, and
        // starts the waiter again for the rest.
        void sendDueCrimes(bool argSendAll);

        // Sends one crime when at least one actor witnessed it; otherwise only logs why it was dropped.
        void sendCrime(const PendingCrime& argCrime);

        // The victim of argCrime from the sightings, or an empty Victim when none fits its window.
        Victim findVictim(const PendingCrime& argCrime);

        // The loaded living actor nearest the player that owns argOwnerId: the NPC whose base it is,
        // or a member of the faction it is. Null when no such actor is loaded near the player.
        static RE::Actor* findOwnerActor(RE::FormID argOwnerId);

        // FormIDs of the living actors near the player, of a kind the plugin manages, who detect the
        // player now, at most WITNESS_LIMIT.
        static std::vector<RE::FormID> detectingActors();

        // The crime faction the bounty was added to: the victim's crime faction when it has one,
        // otherwise the crime-tracking faction whose bounty rose the most since the snapshot of
        // argEpoch. Null when neither is known.
        const RE::TESFaction* findCrimeFaction(RE::Actor* argVictim, std::uint64_t argEpoch) const;

        // Bounty added to argFaction since the snapshot of argEpoch, never below zero; zero when the
        // snapshot belongs to another load.
        std::int32_t bountyDelta(const RE::TESFaction* argFaction, std::uint64_t argEpoch) const;

        // The player's crime gold per faction, read at the runtime's own offset because the pinned
        // CommonLib predates Skyrim 1.7.99, where its GetCrimeValue reads 8 bytes too early.
        static const RE::PlayerCharacter::CrimeValue& crimeValue(RE::PlayerCharacter& argPlayer);

        // Remembers the player's current bounty with every faction, as the base of the next delta.
        void snapshotBounties();

        // Starts the one thread that waits for the next crime's send time and then queues
        // sendDueCrimes, unless it is already waiting. Returns false when no thread could be started.
        bool startWaiter();

        // The crime's identifier in the payload: murder, assault, theft or pickpocket.
        static const char* kindName(CrimeKind argKind);

        // Plain-words description of the crime for the payload, such as "The player was seen
        // stealing from Belethor." argVictimName may be empty when the victim is unknown.
        static std::string describe(CrimeKind argKind, const std::string& argVictimName);

        // The latest sightings of each kind. Game thread only.
        Sighting lastHit;
        // Last violent bounty per hold before the hit. A new save starts with its own totals.
        std::unordered_map<RE::FormID, std::int32_t> violentBounties;
        void sampleViolentBounties();
        Sighting lastKill;
        // Keep the original detection sample across delayed death processing and paused menus.
        std::vector<RE::FormID> killWitnesses;
        int murderChecksLeft = 0;
        std::chrono::steady_clock::time_point nextMurderCheck{};
        Sighting lastActivated;
        Sighting pocket;
        std::int32_t pocketBounty = -1;
        std::chrono::steady_clock::time_point pickedAt{};
        // Crimes waiting to be sent, oldest first, at most MAX_PENDING. Game thread only.
        std::vector<PendingCrime> pending;
        // Player bounty per crime faction FormID at the last snapshot, and the load it was taken in.
        // Game thread only.
        std::unordered_map<RE::FormID, std::int32_t> bountyBase;
        std::uint64_t                                bountyBaseEpoch = 0;
        // Last theft or pickpocket sent per kind + victim key, for REPEAT_WINDOW. Game thread only.
        std::unordered_map<std::string, std::chrono::steady_clock::time_point> lastSent;
        // When the earliest pending crime is due, in steady_clock nanoseconds. Written on the game
        // thread and read by the waiter thread.
        std::atomic<std::int64_t> nextSendAt = 0;
        // True while the waiter thread runs, so at most one exists.
        std::atomic<bool> waiterRunning = false;
    };
}
