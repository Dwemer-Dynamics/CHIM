// Faction export. See FactionExport.h. Like the location export, one batch is built on the game
// thread at a time and the next one only after the server answered, so the game never stalls, the
// ApiClient queue never fills up, and every batch is acknowledged before the export moves on.

#include "features/factions/FactionExport.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/references/PluginEditorIds.h"
#include "features/references/ReferenceResolver.h"
#include "net/ApiClient.h"

#include <filesystem>
#include <format>
#include <fstream>
#include <functional>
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

        // An editor ID the server accepts: 1 to 255 printable characters without spaces; else empty.
        std::string usableEditorId(const char* argEditorId) {
            const auto editorId = Text::from(argEditorId);
            if (editorId.empty() || editorId.size() > FactionExport::MAX_EDITOR_ID_BYTES) {
                return {};
            }
            for (const unsigned char character : editorId) {
                if (character < 0x21 || character > 0x7E) {
                    return {};
                }
            }
            return editorId;
        }

        // EXPORT_STATE_FILE in the SKSE log folder, or an empty path when SKSE has no log folder.
        std::filesystem::path exportStateFile() {
            const auto logDirectory = SKSE::log::log_directory();
            return logDirectory ? *logDirectory / FactionExport::EXPORT_STATE_FILE : std::filesystem::path();
        }

        // The saved formats by ApiUrl; an object, empty when the file is missing or malformed.
        nlohmann::json loadExportState() {
            std::ifstream file(exportStateFile(), std::ios::binary);
            if (!file) {
                return nlohmann::json::object();
            }
            auto saved = nlohmann::json::parse(file, nullptr, false);
            if (saved.is_discarded() || !saved.is_object()) {
                spdlog::warn("faction_export_state_ignored path={} reason=malformed", FactionExport::EXPORT_STATE_FILE);
                return nlohmann::json::object();
            }
            return saved;
        }
    }

    FactionExport& FactionExport::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new FactionExport();
        return *instance;
    }

    void FactionExport::setProgressHandler(ProgressHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before any export can start.
        onProgress = std::move(argHandler);
    }

    void FactionExport::start() {
        // The MCM's Send All Factions option.
        begin(false);
    }

    void FactionExport::begin(bool argAutomatic) {
        // Every loaded faction with a stable FormID is listed once; the records are built batch by batch.
        if (progress.running) {
            // Pressing the option during an automatic export makes it the player's own: a load no longer stops it quietly.
            if (!argAutomatic) {
                automatic = false;
            }
            return;
        }
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        std::deque<RE::FormID> factions;
        if (dataHandler) {
            for (const auto* faction : dataHandler->GetFormArray<RE::TESFaction>()) {
                // A run-time faction has no stable ID, so the server could not store it.
                if (faction && !faction->IsDynamicForm()) {
                    factions.push_back(faction->GetFormID());
                }
            }
        }
        automatic = argAutomatic;
        quietFinish = false;
        batchFailed = false;
        finalSent = false;
        unreachable = false;
        if (factions.empty()) {
            progress = {};
            finish("No factions are loaded.");
            return;
        }

        ++runId;
        stopRequested = false;
        exportServer = Config::get().apiUrl;
        editorIdsKnown = PluginEditorIds::get().isFinished();
        queue = std::move(factions);
        inFlight.clear();
        attempt = 0;
        exportId = Uuid::random();
        sequence = 0;
        progress = {};
        progress.running = true;
        progress.total = queue.size();
        spdlog::info("faction_export_started factions={} export_id={} automatic={}", progress.total, exportId, automatic);
        sendNextBatch();
    }

    void FactionExport::stop() {
        // The batch on its way still arrives; its answer then ends the export.
        if (!progress.running) {
            return;
        }
        stopRequested = true;
        queue.clear();
        progress.message = "Stopping after the current batch...";
    }

    void FactionExport::onManifestAccepted(std::uint64_t argEpoch) {
        // Called from the ApiClient worker; the check itself runs on the game thread.
        if (!onGameThread([argEpoch]() { FactionExport::get().requestSyncStatus(argEpoch); })) {
            spdlog::warn("faction_sync_status_skipped reason=no_task_interface");
        }
    }

    void FactionExport::requestSyncStatus(std::uint64_t argEpoch) {
        // At most once per load, never for a load that was already replaced.
        if (!Config::get().utilitiesAutoSyncFactions || !LoadEpoch::isReady(argEpoch) || syncCheckedEpoch == argEpoch) {
            return;
        }
        syncCheckedEpoch = argEpoch;
        const auto queued = ApiClient::get().get(
            SYNC_STATUS_PATH,
            [argEpoch](const ApiResponse& argResponse) {
                // Worker thread: anything but a well-formed 200 means unknown, logged once, never retried.
                if (argResponse.withdrawn) {
                    return;
                }
                const auto& answer = argResponse.body;
                const auto  needsSync = answer.is_object() ? answer.find("needs_sync") : answer.end();
                if (argResponse.status != 200 || !answer.is_object() || needsSync == answer.end() || !needsSync->is_boolean()) {
                    spdlog::warn("faction_sync_status_unknown status={} error={}", argResponse.status, argResponse.error);
                    return;
                }
                const auto reasonField = answer.find("reason");
                auto       reason = reasonField != answer.end() && reasonField->is_string() ? reasonField->get<std::string>() : std::string();
                spdlog::info("faction_sync_status needs_sync={} reason={} game_factions={}", needsSync->get<bool>(), reason.empty() ? "none" : reason,
                    answer.contains("game_factions") && answer["game_factions"].is_number_unsigned() ? answer["game_factions"].get<std::uint64_t>() : 0);
                if (!needsSync->get<bool>()) {
                    // A catalog the server calls current may still hold records of an older export format.
                    const auto queued = onGameThread([argEpoch]() {
                        if (exportedFormatOf(Config::get().apiUrl) < EXPORT_FORMAT) {
                            FactionExport::get().onSyncNeeded(argEpoch, "export_format");
                        }
                    });
                    if (!queued) {
                        spdlog::warn("faction_auto_sync_skipped reason=no_task_interface");
                    }
                    return;
                }
                if (!onGameThread([argEpoch, reason = std::move(reason)]() { FactionExport::get().onSyncNeeded(argEpoch, reason); })) {
                    spdlog::warn("faction_auto_sync_skipped reason=no_task_interface");
                }
            },
            argEpoch);
        if (!queued) {
            spdlog::warn("faction_sync_status_unknown reason=not_queued");
        }
    }

    void FactionExport::onSyncNeeded(std::uint64_t argEpoch, const std::string& argReason) {
        // The same export as the MCM option; a running export, manual or automatic, is left alone.
        if (!LoadEpoch::isReady(argEpoch)) {
            spdlog::info("faction_auto_sync_skipped reason=load_changed");
            return;
        }
        if (progress.running) {
            spdlog::info("faction_auto_sync_skipped reason=export_running");
            return;
        }
        if (!PluginEditorIds::get().isFinished()) {
            // Comes back here, on the game thread, once the plugin files are read; the load is checked again then.
            spdlog::info("faction_auto_sync_waiting reason=editor_ids");
            PluginEditorIds::get().whenFinished([argEpoch, argReason]() { FactionExport::get().onSyncNeeded(argEpoch, argReason); });
            return;
        }
        spdlog::info("faction_auto_sync_started reason={}", argReason.empty() ? "unknown" : argReason);
        begin(true);
    }

    void FactionExport::onGameEnding() {
        // stop() sends nothing more, so the server never gets final for a stopped export.
        if (!progress.running || !automatic) {
            return;
        }
        spdlog::info("faction_auto_sync_stopping reason=load_changed");
        quietFinish = true;
        stop();
    }

    nlohmann::json FactionExport::recordOf(const RE::TESFaction* argFaction) {
        // The values npc.add sends for a membership, so both write the same row on the server.
        auto plugin = ReferenceResolver::owningPlugin(argFaction->GetFormID());
        if (plugin.empty()) {
            return nullptr;
        }
        nlohmann::json record{{"rid", ReferenceResolver::toRid(argFaction->GetFormID())}, {"plugin", std::move(plugin)},
            {"name", Text::limit(Text::from(argFaction->GetFullName()), MAX_NAME_BYTES)}};
        if (argFaction->IsVendor()) {
            record["vendor"] = true;
        }
        // Editor IDs are kept by the game only with a mod that keeps them; without one the plugin file's is used, and
        // without either this is left out.
        auto editorId = usableEditorId(argFaction->GetFormEditorID());
        if (editorId.empty()) {
            editorId = usableEditorId(PluginEditorIds::get().factionEditorId(argFaction->GetFormID()));
        }
        if (!editorId.empty()) {
            record["editor_id"] = std::move(editorId);
        }
        return record;
    }

    void FactionExport::sendNextBatch() {
        // Factions that no longer resolve or have no owning plugin are counted as refused; an empty queue ends the export.
        nlohmann::json records = nlohmann::json::array();
        inFlight.clear();
        while (!queue.empty() && records.size() < BATCH_SIZE) {
            const auto  formId = queue.front();
            const auto* faction = RE::TESForm::LookupByID<RE::TESFaction>(formId);
            queue.pop_front();
            auto record = faction ? recordOf(faction) : nlohmann::json();
            if (record.is_null()) {
                ++progress.sent;
                ++progress.refused;
                continue;
            }
            records.push_back(std::move(record));
            inFlight.push_back(formId);
        }
        // When the last factions stopped resolving after a batch already went out without final, an empty batch
        // still closes the export, so the server records it as complete.
        const bool closeOnly = records.empty() && !stopRequested && !batchFailed && !finalSent && sequence > 0;
        if (records.empty() && !closeOnly) {
            finish(stopRequested ? "Stopped." : "Done.");
            return;
        }

        const auto count = records.size();
        ++sequence;
        ++attempt;
        progress.message = std::format("Sending factions ({} of {})...", progress.sent + count, progress.total);
        if (onProgress) {
            onProgress(progress);
        }
        finalSent = queue.empty() && !batchFailed;
        nlohmann::json body{{"type", "factions.batch"}, {"export_id", exportId}, {"sequence", sequence}, {"final", finalSent},
            {"factions", std::move(records)}};
        const auto queued = ApiClient::get().post(BATCH_PATH, std::move(body), [id = runId, count](const ApiResponse& argResponse) {
            // Worker thread: only plain values go back to the game thread.
            const auto&       answer = argResponse.body;
            const std::size_t stored = answer.is_object()
                ? answer.value("inserted", std::size_t{0}) + answer.value("updated", std::size_t{0}) + answer.value("unchanged", std::size_t{0})
                : 0;
            const auto  refusedList = answer.is_object() ? answer.find("refused") : answer.end();
            std::size_t refused = answer.is_object() && refusedList != answer.end() && refusedList->is_array() ? refusedList->size() : 0;
            auto        error = answer.is_object() ? answer.value("error", std::string()) : std::string();
            if (error.empty()) {
                error = argResponse.error;
            }
            onGameThread([id, count, status = argResponse.status, connected = argResponse.connected, stored, refused, error = std::move(error)]() {
                FactionExport::get().onBatchAnswered(id, count, status, connected, stored, refused, error);
            });
        });
        if (!queued) {
            unreachable = true;
            finish("The server connection is not available; check ApiUrl in chim.ini.");
        }
    }

    void FactionExport::onBatchAnswered(std::uint64_t argRunId, std::size_t argCount, int argStatus, bool argConnected, std::size_t argStored,
        std::size_t argRefused, const std::string& argError) {
        // A 503 or a dropped connection sends the same batch once more; after that, it counts as refused.
        if (argRunId != runId || !progress.running) {
            return;
        }
        if (argStatus != 200 && argStatus != 400 && attempt < MAX_BATCH_ATTEMPTS && !stopRequested) {
            spdlog::warn("faction_export_batch_retry status={} attempt={} error={}", argStatus, attempt, argError);
            queue.insert(queue.begin(), inFlight.begin(), inFlight.end());
            finalSent = false;
            sendNextBatch();
            return;
        }
        attempt = 0;
        progress.sent += argCount;
        if (argStatus == 200) {
            // Only one batch is on its way at a time, so this is the final batch's answer: the export is complete. One
            // that began before the editor IDs were known does not count, so the next load sends them.
            if (finalSent && editorIdsKnown) {
                saveExportedFormat(exportServer);
            }
            progress.stored += argStored;
            progress.refused += argRefused;
            if (argRefused > 0) {
                spdlog::warn("faction_export_refused count={} sequence={}", argRefused, sequence);
            }
        } else {
            progress.refused += argCount;
            // The server did not store this batch, so the export is not complete: the last batch must not claim final.
            batchFailed = true;
            spdlog::warn("faction_export_batch_failed status={} error={}", argStatus, argError);
        }
        if (!argConnected) {
            unreachable = true;
            finish("The server could not be reached.");
            return;
        }
        if (stopRequested) {
            finish("Stopped.");
            return;
        }
        sendNextBatch();
    }

    void FactionExport::finish(const std::string& argMessage) {
        // The summary goes to the MCM page, the log and, since the MCM may be closed, a notification.
        progress.running = false;
        progress.succeeded = !batchFailed && !unreachable && !stopRequested && progress.total > 0;
        queue.clear();
        inFlight.clear();
        attempt = 0;
        progress.message = std::format("{} {} of {} factions stored, {} refused.", argMessage, progress.stored, progress.total, progress.refused);
        if (batchFailed && !unreachable) {
            progress.message += " Some batches failed; run Send All Factions again.";
        }
        spdlog::info("faction_export_finished stored={} refused={} total={} automatic={} succeeded={} message={}", progress.stored, progress.refused,
            progress.total, automatic, progress.succeeded, argMessage);
        // An automatic export that a load stopped ends without a notification: the player did not start it.
        if (!quietFinish) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM factions: " + progress.message).c_str(), nullptr, false);
        }
        automatic = false;
        quietFinish = false;
        if (onProgress) {
            onProgress(progress);
        }
    }

    int FactionExport::exportedFormatOf(const std::string& argServer) {
        // A missing file or server means no complete export was recorded yet.
        const auto saved = loadExportState();
        const auto entry = saved.find(argServer);
        return entry != saved.end() && entry->is_number_integer() ? entry->get<int>() : 0;
    }

    void FactionExport::saveExportedFormat(const std::string& argServer) {
        // A small file rewritten whole; a failed write only means one more full export next load.
        auto saved = loadExportState();
        saved[argServer] = EXPORT_FORMAT;
        std::ofstream file(exportStateFile(), std::ios::binary | std::ios::trunc);
        if (!file || !(file << saved.dump())) {
            spdlog::warn("faction_export_state_not_written path={}", EXPORT_STATE_FILE);
        }
    }
}
