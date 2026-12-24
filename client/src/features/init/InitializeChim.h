// Initialize CHIM: sends what the server needs from the game, one step after another, in the background: the
// location catalog, the faction catalog, the voice samples the server has none for (VoiceExport::startMissing)
// and, from the button only, the map tiles of the world the player stands in (outdoors). The Utilities window's
// Initialize CHIM button and the MCM run every step. After each load whose load order the server accepted,
// init-status is asked once; when it says this load order still needs locations, factions or voices, the run
// starts by itself: it waits for the location and faction exports their own sync-status started
// ([Utilities] AutoSyncLocations/AutoSyncFactions) and then sends the missing voice samples.
// The steps are the existing exports; this only starts them in turn, waits for each to end and times the run.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Single shared run. Every public method but onManifestAccepted runs on the game thread, as do the
    // exports' progress handlers that call onStepProgress, so the run's state is only touched there.
    class InitializeChim {
    public:
        // What the game still has to send for the current load order (see server/api/v1/init-status.php).
        static constexpr auto STATUS_PATH = "/api/v1/init-status";

        enum class Step { Locations, Factions, Voices, MapTiles };

        // What the Utilities window shows: the step running (1 to steps) and its line.
        struct Progress {
            bool        running = false;
            std::size_t step = 0;
            std::size_t steps = 0;
            std::string message;
        };

        // Called on the game thread each time the progress changes.
        using ProgressHandler = std::function<void(const Progress&)>;

        // Returns the shared run.
        static InitializeChim& get();

        // Sets who hears about progress (the Utilities window). Call once, before start().
        void setProgressHandler(ProgressHandler argHandler);

        // The Initialize CHIM button and the MCM option: runs every step unless a run is going.
        void start();

        // Stops the step that is running and starts no other.
        void stop();

        // Any thread: the load order of argEpoch was accepted. Once per epoch, while [Utilities] AutoInitialize
        // is on, asks init-status and starts the automatic run when it says the load order needs it.
        void onManifestAccepted(std::uint64_t argEpoch);

        // Game thread, kPreLoadGame and kNewGame: an automatic run stops without a notification. A run the
        // player started goes on, as the exports' own do.
        void onGameEnding();

        // Game thread: an export reported progress. Its line is shown while it is the running step; when it
        // ended (argRunning false) the next step starts.
        void onStepProgress(Step argStep, bool argRunning, const std::string& argMessage);

        // Returns the latest progress, such as for a window that just opened.
        const Progress& getProgress() const { return progress; }

    private:
        InitializeChim() = default;

        // Game thread: queues GET init-status for argEpoch, once per epoch.
        void requestStatus(std::uint64_t argEpoch);

        // Game thread: starts a run of argSteps unless one is going. argAutomatic marks a start from init-status.
        void begin(std::vector<Step> argSteps, bool argAutomatic);

        // Game thread: starts the next step, skipping those that end at once, or ends the run when none is left.
        void runNext();

        // Game thread: starts argStep's export and returns whether it is running.
        bool startStep(Step argStep);

        // Game thread: ends the run, logs how long it took and, unless quiet, shows a notification.
        void finish(const std::string& argMessage);

        // Game thread: passes the progress to the handler.
        void report();

        ProgressHandler   onProgress;
        Progress          progress;
        std::vector<Step> steps;
        // The step running now, and the index of the next one in steps.
        std::optional<Step> current;
        std::size_t         next = 0;
        // Set while startStep() runs, so an export that ends at once does not start the next step twice.
        bool                starting = false;
        bool                automatic = false;
        bool                stopRequested = false;
        // Set when a load stopped an automatic run, so its end shows no notification.
        bool                quiet = false;
        // Set once a step's export ran; an automatic run in which none did ends without a notification.
        bool                ranStep = false;
        std::chrono::steady_clock::time_point startedAt;
        std::chrono::steady_clock::time_point stepStartedAt;
        // The last epoch whose init-status was asked, so each load asks at most once.
        std::uint64_t       checkedEpoch = 0;
    };
}
