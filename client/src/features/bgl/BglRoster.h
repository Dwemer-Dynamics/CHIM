// Background Life on the game side: the roster of NPCs the server lets live their own day, kept in
// the co-save so the package watcher can filter from the first frame of a loaded game, and the
// package and wait events of those NPCs, reported to the server as position samples. The server's
// roster wins; the co-save copy only covers the time until it answers.

#pragma once

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <memory>
#include <mutex>
#include <string>
#include <unordered_map>
#include <unordered_set>
#include <vector>

namespace chim {
    // Static owner of the roster and of the package watcher. The roster set is replaced as a whole
    // (copy on write) and read without a lock, because package events may arrive on any thread.
    class BglRoster {
    public:
        static constexpr auto ROSTER_PATH = "/api/v1/bgl/roster";
        static constexpr auto POSITIONS_PATH = "/api/v1/bgl/positions";
        static constexpr std::uint32_t RECORD_TYPE = 'BGLR';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // Most NPCs a co-save record holds; the server roster is much smaller in practice.
        static constexpr std::uint32_t MAX_RECORD_ACTORS = 1024;
        // A roster NPC is reported at most once per this real time, so sandbox churn costs one request.
        static constexpr auto PACKAGE_DEBOUNCE = std::chrono::seconds(10);
        // The server answers 409 until it follows the loaded playthrough; the roster is asked again.
        static constexpr int  MAX_SYNC_ATTEMPTS = 5;
        static constexpr auto SYNC_RETRY_DELAY = std::chrono::seconds(3);
        // Samples per POST to bgl/positions, the server's limit.
        static constexpr std::size_t MAX_SAMPLES_PER_POST = 100;

        // Game thread, when a session became ready (load, new game) or the server socket came back:
        // sends the co-save copy and replaces it with the server's roster. Retries on 409 "restoring".
        static void synchronize();

        // Any thread: a package event. Returns at once for every actor that is not on the roster;
        // roster NPCs are debounced, then read and reported on the game thread.
        static void onPackageEvent(RE::FormID argActorId, RE::FormID argPackageId, std::uint32_t argType);

        // Any thread: the player started (true) or ended (false) a wait or a sleep. Package changes
        // during it are only logged; when it ends every roster NPC is read once and reported.
        static void onTimeSkip(bool argStarted, const char* argKind);

        // True when argActorId is on the roster. Lock-free, any thread.
        static bool contains(RE::FormID argActorId);
        // True while the roster of the loaded game has any NPC. Any thread.
        static bool active();

        // Co-save callbacks, called by SaveState on the game thread.
        static void write(SKSE::SerializationInterface& argInterface);
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);
        static void reset();

    private:
        using ActorSet = std::unordered_set<RE::FormID>;

        // Debounce state of one roster NPC.
        struct LastReport {
            RE::FormID                            packageId = 0;
            std::chrono::steady_clock::time_point at;
        };

        // Game thread. Posts the roster copy for argOriginEpoch; argAttempt counts from 1.
        static void sendRoster(std::uint64_t argOriginEpoch, int argAttempt);

        // Game thread. Turns the server's npcs list into actor FormIDs and publishes them.
        static void applyServerRoster(const nlohmann::json& argNpcs);

        // Game thread. Reads every actor of argActorIds that is found and posts the samples with
        // argSource ("package" or "request").
        static void reportPositions(const std::vector<RE::FormID>& argActorIds, const char* argSource, std::uint64_t argOriginEpoch);

        // Returns {"plugin", "refid"} as the server stores the actor: the plugin and the FormID local
        // to it, or an empty plugin and the full rid for a runtime (FF) actor. Game thread.
        static nlohmann::json actorKey(RE::FormID argActorId);

        // Replaces the published roster with argActors.
        static void publish(ActorSet argActors);

        // The roster, replaced as a whole and read without a lock.
        static inline std::atomic<std::shared_ptr<const ActorSet>> actors{std::make_shared<const ActorSet>()};
        // True while the player waits or sleeps.
        static inline std::atomic<bool> skippingTime{false};
        // Package events seen during the current time skip, for the log line at its end.
        static inline std::atomic<std::uint32_t> skippedEvents{0};
        // Package events since the plugin loaded: of every actor, and of roster NPCs. Diagnostics only.
        static inline std::atomic<std::uint64_t> packageEvents{0};
        static inline std::atomic<std::uint64_t> rosterPackageEvents{0};
        static inline std::mutex                                   reportsMutex;
        static inline std::unordered_map<RE::FormID, LastReport>   lastReports;
    };
}
