// Initialize CHIM. See InitializeChim.h.

#include "features/init/InitializeChim.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "features/bgl/BglMapTiles.h"
#include "features/factions/FactionExport.h"
#include "features/locations/LocationExport.h"
#include "features/references/PluginEditorIds.h"
#include "features/voices/VoiceExport.h"
#include "net/ApiClient.h"

#include <format>
#include <utility>

namespace chim {
    namespace {
        // Runs argWork on the game thread. Returns false when SKSE has no task interface.
        bool onGameThread(std::function<void()> argWork) {
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                return false;
            }
            GameTask::add(tasks, std::move(argWork));
            return true;
        }

        // The step's name in the window and the log.
        const char* nameOf(InitializeChim::Step argStep) {
            switch (argStep) {
                case InitializeChim::Step::Locations:
                    return "Locations";
                case InitializeChim::Step::Factions:
                    return "Factions";
                case InitializeChim::Step::Voices:
                    return "Voices";
                case InitializeChim::Step::MapTiles:
                    return "Map tiles";
            }
            return "";
        }

        // Whole seconds since argSince, for the log and the notification.
        long long secondsSince(std::chrono::steady_clock::time_point argSince) {
            return std::chrono::duration_cast<std::chrono::seconds>(std::chrono::steady_clock::now() - argSince).count();
        }

        // True when argAnswer[argStep] is an object whose needs_sync is true.
        bool needsSync(const nlohmann::json& argAnswer, const char* argStep) {
            const auto step = argAnswer.find(argStep);
            return step != argAnswer.end() && step->is_object() && step->value("needs_sync", false) == true;
        }
    }

    InitializeChim& InitializeChim::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new InitializeChim();
        return *instance;
    }

    void InitializeChim::setProgressHandler(ProgressHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before any run can start.
        onProgress = std::move(argHandler);
    }

    void InitializeChim::start() {
        // The button runs every step, whatever init-status says, so a player can send everything again.
        if (progress.running && automatic) {
            // Pressing it during an automatic run makes the run the player's own: a load no longer stops it.
            automatic = false;
            report();
            return;
        }
        begin({Step::Locations, Step::Factions, Step::Voices, Step::MapTiles}, false);
    }

    void InitializeChim::stop() {
        // The step's export stops after the request on its way; its end then ends the run.
        if (!progress.running) {
            return;
        }
        stopRequested = true;
        progress.message = "Stopping after the current step...";
        report();
        if (!current) {
            return;
        }
        switch (*current) {
            case Step::Locations:
                LocationExport::get().stop();
                break;
            case Step::Factions:
                FactionExport::get().stop();
                break;
            case Step::Voices:
                VoiceExport::get().stop();
                break;
            case Step::MapTiles:
                BglMapTiles::get().stop();
                break;
        }
    }

    void InitializeChim::onManifestAccepted(std::uint64_t argEpoch) {
        // Called from the ApiClient worker; the check itself runs on the game thread.
        if (!onGameThread([argEpoch]() { InitializeChim::get().requestStatus(argEpoch); })) {
            spdlog::warn("initialize_status_skipped reason=no_task_interface");
        }
    }

    void InitializeChim::requestStatus(std::uint64_t argEpoch) {
        // At most once per load, never for a load that was already replaced. It is queued after the location and
        // faction sync-status checks, so their exports have started (or chosen not to) before this run waits on them.
        if (!Config::get().utilitiesAutoInitialize || !LoadEpoch::isReady(argEpoch) || checkedEpoch == argEpoch) {
            return;
        }
        checkedEpoch = argEpoch;
        const auto queued = ApiClient::get().get(
            STATUS_PATH,
            [argEpoch](const ApiResponse& argResponse) {
                // Worker thread: anything but a well-formed 200 means unknown, logged once, never retried.
                if (argResponse.withdrawn) {
                    return;
                }
                const auto& answer = argResponse.body;
                if (argResponse.status != 200 || !answer.is_object() || !answer.contains("needs_init") || !answer["needs_init"].is_boolean()) {
                    spdlog::warn("initialize_status_unknown status={} error={}", argResponse.status, argResponse.error);
                    return;
                }
                const auto locations = needsSync(answer, "locations");
                const auto factions = needsSync(answer, "factions");
                const auto voices = needsSync(answer, "voices");
                spdlog::info("initialize_status needs_init={} locations={} factions={} voices={}", answer["needs_init"].get<bool>(), locations, factions, voices);
                if (!answer["needs_init"].get<bool>()) {
                    return;
                }
                const auto queued = onGameThread([argEpoch, voices]() {
                    // Like the exports' own automatic start, the run waits for the plugin files' editor IDs; the exports
                    // asked first, so by then they run if they are needed.
                    PluginEditorIds::get().whenFinished([argEpoch, voices]() {
                        if (!LoadEpoch::isReady(argEpoch)) {
                            spdlog::info("initialize_auto_skipped reason=load_changed");
                            return;
                        }
                        std::vector<Step> automaticSteps{Step::Locations, Step::Factions};
                        if (voices) {
                            automaticSteps.push_back(Step::Voices);
                        }
                        InitializeChim::get().begin(std::move(automaticSteps), true);
                    });
                });
                if (!queued) {
                    spdlog::warn("initialize_auto_skipped reason=no_task_interface");
                }
            },
            argEpoch);
        if (!queued) {
            spdlog::warn("initialize_status_unknown reason=not_queued");
        }
    }

    void InitializeChim::begin(std::vector<Step> argSteps, bool argAutomatic) {
        if (progress.running) {
            spdlog::info("initialize_skipped reason=running automatic={}", argAutomatic);
            report();
            return;
        }
        steps = std::move(argSteps);
        next = 0;
        current.reset();
        automatic = argAutomatic;
        stopRequested = false;
        quiet = false;
        ranStep = false;
        startedAt = std::chrono::steady_clock::now();
        progress = {};
        progress.running = true;
        progress.steps = steps.size();
        spdlog::info("initialize_started steps={} automatic={}", steps.size(), automatic);
        runNext();
    }

    bool InitializeChim::startStep(Step argStep) {
        // An automatic run starts no location or faction export itself: their own sync-status did, when needed and
        // allowed by [Utilities] AutoSyncLocations/AutoSyncFactions, so it only waits for one that runs.
        switch (argStep) {
            case Step::Locations:
                if (!automatic) {
                    LocationExport::get().start();
                }
                return LocationExport::get().getProgress().running;
            case Step::Factions:
                if (!automatic) {
                    FactionExport::get().start();
                }
                return FactionExport::get().getProgress().running;
            case Step::Voices:
                VoiceExport::get().startMissing();
                return VoiceExport::get().getProgress().running;
            case Step::MapTiles:
                BglMapTiles::get().start();
                return BglMapTiles::get().getProgress().running;
        }
        return false;
    }

    void InitializeChim::runNext() {
        // A step whose export ends at once (nothing to send, indoors for map tiles) is passed over in this loop.
        if (current) {
            spdlog::info("initialize_step_finished step={} seconds={}", nameOf(*current), secondsSince(stepStartedAt));
            current.reset();
        }
        while (!stopRequested && next < steps.size()) {
            const auto step = steps[next++];
            current = step;
            stepStartedAt = std::chrono::steady_clock::now();
            progress.step = next;
            progress.message = std::format("{}...", nameOf(step));
            report();
            starting = true;
            const auto running = startStep(step);
            starting = false;
            if (running) {
                ranStep = true;
                return;
            }
            spdlog::info("initialize_step_finished step={} seconds=0 ran=false", nameOf(step));
            current.reset();
        }
        finish(stopRequested ? "Stopped." : "Done.");
    }

    void InitializeChim::onStepProgress(Step argStep, bool argRunning, const std::string& argMessage) {
        if (!progress.running || !current || *current != argStep) {
            return;
        }
        if (argRunning || starting) {
            progress.message = std::format("{}: {}", nameOf(argStep), argMessage);
            report();
            return;
        }
        runNext();
    }

    void InitializeChim::onGameEnding() {
        // The location and faction exports stop their own automatic runs; the voice step is stopped here.
        if (!progress.running || !automatic) {
            return;
        }
        spdlog::info("initialize_auto_stopping reason=load_changed");
        quiet = true;
        stop();
    }

    void InitializeChim::finish(const std::string& argMessage) {
        const auto seconds = secondsSince(startedAt);
        progress.running = false;
        progress.step = progress.steps;
        progress.message = std::format("{} Took {} min {} s.", argMessage, seconds / 60, seconds % 60);
        report();
        spdlog::info("initialize_finished automatic={} stopped={} seconds={} message={}", automatic, stopRequested, seconds, argMessage);
        if (!quiet && (ranStep || !automatic)) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM initialize: " + progress.message).c_str(), nullptr, false);
        }
        automatic = false;
        quiet = false;
        current.reset();
    }

    void InitializeChim::report() {
        // Game thread, so the handler may call into the Utilities window directly.
        if (onProgress) {
            onProgress(progress);
        }
    }
}
