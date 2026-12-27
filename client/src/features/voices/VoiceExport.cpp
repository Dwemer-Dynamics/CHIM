// Voice export. See VoiceExport.h. The previous plugin read every sample at once from a Papyrus
// thread and gave up after 30 seconds; here one sample is read on the game thread at a time and
// the next one only after the server answered, so the game never stalls and the ApiClient queue
// never fills up, however many voice types the load order has.

#include "features/voices/VoiceExport.h"
#include "skyrim/GameTask.h"

#include "core/Text.h"
#include "features/speech/VanillaVoiceMute.h"
#include "features/voices/VoiceArchiveIndex.h"
#include "features/voices/VoiceSampleList.h"
#include "net/ApiClient.h"

#include <algorithm>
#include <array>
#include <cctype>
#include <cmath>
#include <filesystem>
#include <format>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <system_error>
#include <thread>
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

        // The key a voice type is stored under on the server: its lowercase editor ID, spaces as "_",
        // as the previous plugin sent it and as NPC registration sends voice_id.
        std::string voiceKey(std::string argName) {
            std::transform(argName.begin(), argName.end(), argName.begin(), [](unsigned char argChar) {
                return argChar == ' ' ? '_' : static_cast<char>(std::tolower(argChar));
            });
            return argName;
        }

        // The file's extension in lower case, without the dot: "fuz", "xwm" or "wav" for voice files.
        std::string extensionOf(const std::string& argPath) {
            const auto dot = argPath.find_last_of('.');
            return dot == std::string::npos ? std::string() : voiceKey(argPath.substr(dot + 1));
        }

        // Reads a file through the game's file system, which finds loose files and files inside
        // archives alike. Game thread only. Returns false and the reason when it cannot be read.
        bool readResource(const std::string& argPath, std::string& argBytes, std::string& argFailure) {
            argBytes.clear();
            RE::BSResourceNiBinaryStream resource(argPath);
            if (!resource.good() || !resource.stream) {
                argFailure = "not found";
                return false;
            }
            const auto size = static_cast<std::size_t>(resource.stream->totalSize);
            if (size == 0 || size > VoiceExport::MAX_SAMPLE_BYTES) {
                argFailure = std::format("unusable size ({} bytes)", size);
                return false;
            }
            argBytes.resize(size);
            std::uint64_t bytesRead = 0;
            const auto    error = resource.stream->DoRead(argBytes.data(), size, bytesRead);
            if (error != RE::BSResource::ErrorCode::kNone || bytesRead != size) {
                argFailure = std::format("read failed (error {}, {} of {} bytes)", static_cast<int>(error), bytesRead, size);
                argBytes.clear();
                return false;
            }
            return true;
        }
    }

    VoiceExport& VoiceExport::get() {
        // Heap allocated and never deleted: the folder scan thread may still hold it at process exit.
        static auto* instance = new VoiceExport();
        return *instance;
    }

    void VoiceExport::setProgressHandler(ProgressHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before any export can start.
        onProgress = std::move(argHandler);
    }

    void VoiceExport::start() {
        begin(false);
    }

    void VoiceExport::startMissing() {
        begin(true);
    }

    void VoiceExport::begin(bool argMissingOnly) {
        // The loaded voice types are listed here, on the game thread; the loose voice folders are
        // searched on a thread of its own, because big voice mods hold thousands of files.
        if (progress.running) {
            report();
            return;
        }
        std::vector<Candidate>       candidates;
        std::vector<VoiceTypeFolder> folders;
        collectVoiceTypes(candidates, folders);
        if (candidates.empty() && folders.empty()) {
            progress = {};
            finish("No voice types are loaded.");
            return;
        }

        ++runId;
        stopRequested = false;
        queue.clear();
        progress = {};
        progress.running = true;
        missingOnly = argMissingOnly;
        voiceIds.clear();
        for (const auto& candidate : candidates) {
            voiceIds.push_back(candidate.voiceId);
        }
        for (const auto& folder : folders) {
            voiceIds.push_back(folder.voiceId);
        }
        if (!missingOnly) {
            scan(std::move(candidates), std::move(folders));
            return;
        }
        progress.message = std::format("Asking which of {} voice types still need a sample...", voiceIds.size());
        report();
        spdlog::info("voice_export_missing_check voice_types={}", voiceIds.size());
        // ApiClient copies the callback, so the lists it hands back are shared rather than captured by value.
        auto pending = std::make_shared<std::pair<std::vector<Candidate>, std::vector<VoiceTypeFolder>>>(std::move(candidates), std::move(folders));
        const auto queued = ApiClient::get().post(VOICE_TYPES_PATH, voiceTypesBody(false), [id = runId, pending](const ApiResponse& argResponse) {
            // Worker thread: only plain values go back to the game thread.
            std::optional<std::set<std::string>> missing;
            const auto& answer = argResponse.body;
            if (argResponse.status == 200 && answer.is_object() && answer.contains("missing") && answer["missing"].is_array()) {
                missing.emplace();
                for (const auto& voiceId : answer["missing"]) {
                    if (voiceId.is_string()) {
                        missing->insert(voiceId.get<std::string>());
                    }
                }
            } else {
                spdlog::warn("voice_export_missing_check_failed status={} error={}", argResponse.status, argResponse.error);
            }
            onGameThread([id, pending, missing = std::move(missing)]() mutable {
                VoiceExport::get().onMissingListed(id, std::move(pending->first), std::move(pending->second), std::move(missing));
            });
        });
        if (!queued) {
            finish("The server connection is not available; check ApiUrl in chim.ini.");
        }
    }

    void VoiceExport::onMissingListed(std::uint64_t argRunId, std::vector<Candidate> argCandidates, std::vector<VoiceTypeFolder> argFolders,
        std::optional<std::set<std::string>> argMissing) {
        // Voice types the server already has a sample for are left out; the rest go through the normal export.
        if (argRunId != runId || !progress.running) {
            return;
        }
        if (!argMissing) {
            finish("The server did not take the voice type list.");
            return;
        }
        if (stopRequested) {
            finish("Stopped.");
            return;
        }
        std::erase_if(argCandidates, [&argMissing](const Candidate& argCandidate) { return !argMissing->contains(argCandidate.voiceId); });
        std::erase_if(argFolders, [&argMissing](const VoiceTypeFolder& argFolder) { return !argMissing->contains(argFolder.voiceId); });
        spdlog::info("voice_export_missing voice_types={} missing={}", voiceIds.size(), argCandidates.size() + argFolders.size());
        if (argCandidates.empty() && argFolders.empty()) {
            ApiClient::get().post(VOICE_TYPES_PATH, voiceTypesBody(true), [](const ApiResponse&) {});
            finish("Every voice type has a sample.");
            return;
        }
        scan(std::move(argCandidates), std::move(argFolders));
    }

    nlohmann::json VoiceExport::voiceTypesBody(bool argFinal) const {
        // "unavailable" counts the voice types no sample was found for, which a later run would not find either.
        return nlohmann::json{{"type", "tts.voice_types"}, {"voice_ids", voiceIds}, {"final", argFinal}, {"unavailable", progress.missing}};
    }

    void VoiceExport::scan(std::vector<Candidate> argCandidates, std::vector<VoiceTypeFolder> argFolders) {
        progress.message = std::format("Looking for samples of {} voice types...", argCandidates.size() + argFolders.size());
        report();
        spdlog::info("voice_export_started voice_types={} bundled={} missing_only={}", argCandidates.size() + argFolders.size(), argCandidates.size(),
            missingOnly);

        // The thread only uses its own copies and hands the result back to the game thread. It is
        // detached because nothing waits for it; a stopped export simply ignores its result.
        std::thread([this, id = runId, candidates = std::move(argCandidates), folders = std::move(argFolders)]() mutable {
            auto       loose = findLooseSamples(folders);
            const auto missing = folders.size() - loose.size();
            candidates.insert(candidates.end(), std::make_move_iterator(loose.begin()), std::make_move_iterator(loose.end()));
            if (!onGameThread([this, id, candidates = std::move(candidates), missing]() mutable { onCandidatesReady(id, std::move(candidates), missing); })) {
                spdlog::error("voice_export_failed reason=no_task_interface");
            }
        }).detach();
    }

    void VoiceExport::stop() {
        // The sample on its way still arrives; its answer then ends the export.
        if (!progress.running) {
            return;
        }
        stopRequested = true;
        queue.clear();
        progress.message = "Stopping after the current sample...";
        report();
    }

    void VoiceExport::collectVoiceTypes(std::vector<Candidate>& argCandidates, std::vector<VoiceTypeFolder>& argFolders) const {
        // Each voice type is listed once by its key. Voice types with a bundled sample use it, as the
        // previous plugin did; the others are searched for in Data/Sound/Voice/<plugin>/<editor ID>.
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler) {
            spdlog::warn("voice_export_no_voice_types reason=no_data_handler");
            return;
        }
        std::map<std::string_view, std::string_view> bundled;
        for (const auto& [key, path] : VoiceSampleList::SAMPLES) {
            bundled.emplace(key, path);
        }
        std::set<std::string> seen;
        for (auto* voiceType : dataHandler->GetFormArray<RE::BGSVoiceType>()) {
            // CHIM's own silent voice type has no audio to export.
            if (!voiceType || VanillaVoiceMute::isSilentVoice(voiceType)) {
                continue;
            }
            const std::string editorId = Text::from(voiceType->GetFormEditorID());
            const auto        key = voiceKey(editorId);
            if (key.empty() || !seen.insert(key).second) {
                continue;
            }
            if (const auto found = bundled.find(key); found != bundled.end()) {
                argCandidates.push_back({key, std::string("Sound\\Voice\\") + std::string(found->second)});
                continue;
            }
            const auto* file = voiceType->GetFile(0);
            if (file && !file->GetFilename().empty()) {
                argFolders.push_back({key, std::string(file->GetFilename()), editorId});
            }
        }
    }

    std::vector<VoiceExport::Candidate> VoiceExport::findLooseSamples(const std::vector<VoiceTypeFolder>& argFolders) {
        // The largest file is taken, as the previous plugin did: it is usually the longest line, and
        // the server keeps only its first seconds. Unreadable folders and files are skipped.
        std::vector<Candidate> found;
        for (const auto& folder : argFolders) {
            try {
                if (auto candidate = findLargestFile(folder)) {
                    found.push_back(std::move(*candidate));
                }
            } catch (const std::exception& argError) {
                // Names the game cannot convert to text (rare characters) end up here.
                spdlog::warn("voice_export_folder_skipped voice={} error={}", folder.voiceId, argError.what());
            }
        }
        return found;
    }

    std::optional<VoiceExport::Candidate> VoiceExport::findLargestFile(const VoiceTypeFolder& argFolder) {
        // Walks Data/Sound/Voice/<plugin>/<editor ID> and keeps the largest voice file within the size limit.
        const auto      root = std::filesystem::path("Data") / "Sound" / "Voice" / argFolder.pluginName / argFolder.editorId;
        std::error_code error;
        if (!std::filesystem::is_directory(root, error)) {
            return std::nullopt;
        }
        std::filesystem::path best;
        std::uintmax_t        bestSize = 0;
        for (auto entry = std::filesystem::recursive_directory_iterator(root, std::filesystem::directory_options::skip_permission_denied, error);
             !error && entry != std::filesystem::recursive_directory_iterator(); entry.increment(error)) {
            const auto extension = extensionOf(entry->path().string());
            if (extension != "fuz" && extension != "xwm" && extension != "wav") {
                continue;
            }
            std::error_code sizeError;
            const auto      size = entry->is_regular_file(sizeError) ? entry->file_size(sizeError) : 0;
            if (!sizeError && size > bestSize && size <= MAX_SAMPLE_BYTES) {
                best = entry->path();
                bestSize = size;
            }
        }
        if (bestSize == 0) {
            return std::nullopt;
        }
        // The game's file system names it from Data/ on, with backslashes.
        auto resourcePath = best.lexically_relative("Data").string();
        std::replace(resourcePath.begin(), resourcePath.end(), '/', '\\');
        return Candidate{argFolder.voiceId, resourcePath};
    }

    void VoiceExport::onCandidatesReady(std::uint64_t argRunId, std::vector<Candidate> argCandidates, std::size_t argMissing) {
        // A result that arrives after the export was stopped (or restarted) is dropped.
        if (argRunId != runId || !progress.running) {
            return;
        }
        progress.total = argCandidates.size();
        progress.missing = argMissing;
        spdlog::info("voice_export_samples_found samples={} missing={}", progress.total, progress.missing);
        if (stopRequested) {
            finish("Stopped.");
            return;
        }
        queue.assign(std::make_move_iterator(argCandidates.begin()), std::make_move_iterator(argCandidates.end()));
        sendNext();
    }

    void VoiceExport::sendNext() {
        // Samples that cannot be read are counted as failed and the next one is tried at once.
        while (!queue.empty()) {
            auto candidate = std::move(queue.front());
            queue.pop_front();

            std::string bytes;
            std::string failure;
            if (!readResource(candidate.resourcePath, bytes, failure)) {
                ++progress.failed;
                spdlog::warn("voice_export_read_failed voice={} path={} reason={}", candidate.voiceId, candidate.resourcePath, failure);
                continue;
            }

            progress.message = std::format("Sending {} ({} of {})...", candidate.voiceId, progress.stored + progress.failed + 1, progress.total);
            report();
            nlohmann::json body{{"type", "tts.voice_sample"},
                {"voice_id", candidate.voiceId},
                {"format", extensionOf(candidate.resourcePath)},
                {"source_path", candidate.resourcePath},
                {"audio", Text::base64(bytes)}};
            const auto queued = ApiClient::get().post(UPLOAD_PATH, std::move(body), [id = runId, voiceId = candidate.voiceId](const ApiResponse& argResponse) {
                // Worker thread: only plain values go back to the game thread.
                auto error = argResponse.body.is_object() ? argResponse.body.value("error", std::string()) : std::string();
                if (error.empty()) {
                    error = argResponse.error;
                }
                onGameThread([id, voiceId, status = argResponse.status, connected = argResponse.connected, error = std::move(error)]() {
                    VoiceExport::get().onUploaded(id, voiceId, status, connected, error);
                });
            });
            if (!queued) {
                finish("The server connection is not available; check ApiUrl in chim.ini.");
            }
            return;
        }
        // Initialize CHIM's voice step is complete once every sample it found was stored; a failed upload is tried on a later load.
        if (missingOnly && !stopRequested && progress.failed == 0) {
            ApiClient::get().post(VOICE_TYPES_PATH, voiceTypesBody(true), [](const ApiResponse&) {});
        }
        finish(stopRequested ? "Stopped." : "Done.");
    }

    void VoiceExport::onUploaded(std::uint64_t argRunId, const std::string& argVoiceId, int argStatus, bool argConnected, const std::string& argError) {
        // A server that cannot be reached ends the export: every other sample would fail the same way.
        if (argRunId != runId || !progress.running) {
            return;
        }
        if (argStatus == 200) {
            ++progress.stored;
        } else {
            ++progress.failed;
            spdlog::warn("voice_export_upload_failed voice={} status={} error={}", argVoiceId, argStatus, argError);
        }
        if (!argConnected) {
            finish("The server could not be reached.");
            return;
        }
        if (stopRequested) {
            finish("Stopped.");
            return;
        }
        sendNext();
    }

    void VoiceExport::finish(const std::string& argMessage) {
        // The summary goes to the window, the log and, since the window may be closed, a notification.
        progress.running = false;
        queue.clear();
        progress.message = std::format("{} {} stored, {} failed, {} without a sample.", argMessage, progress.stored, progress.failed, progress.missing);
        report();
        spdlog::info("voice_export_finished stored={} failed={} missing={} message={}", progress.stored, progress.failed, progress.missing, argMessage);
        RE::SendHUDMessage::ShowHUDMessage(("CHIM voices: " + progress.message).c_str(), nullptr, false);
    }

    void VoiceExport::report() {
        // Game thread, so the handler may call into the Utilities window directly.
        if (onProgress) {
            onProgress(progress);
        }
    }

    void VoiceExport::warmListener(const std::string& argVoiceId, std::int64_t argCharacterId) {
        // Try the server's existing sample now. Retry on upload if it was still missing.
        listenerVoice = voiceKey(argVoiceId);
        listenerCharacter = argCharacterId;
        if (warming) {
            retryWarm = true;
            return;
        }
        if (listenerVoice.empty()) {
            return;
        }
        const nlohmann::json body{{"type", "tts.warm_voice"}, {"voice_id", listenerVoice}, {"character_id", listenerCharacter}};
        retryWarm = false;
        warming = true;
        try {
            std::thread([this, request = body.dump()]() {
                try {
                    const auto result = ApiClient::get().postVoiceSample(request, {});
                    if (result.status != 200 && result.status != 400) {
                        spdlog::debug("npc_voice_warm_unavailable status={}", result.status);
                    }
                } catch (const std::exception&) {
                    spdlog::debug("npc_voice_warm_failed");
                }
                // Coalesce uploads and new targets into at most one pending request.
                if (!GameTask::add(SKSE::GetTaskInterface(), [this]() {
                    warming = false;
                    if (std::exchange(retryWarm, false)) {
                        warmListener(listenerVoice, listenerCharacter);
                    }
                })) {
                    // A full game queue must not disable future warm-ups for this session.
                    warming = false;
                }
            }).detach();
        } catch (const std::system_error&) {
            warming = false;
            spdlog::debug("npc_voice_warm_worker_unavailable");
        }
    }

    void VoiceExport::sendForNpc(const std::string& argVoiceId, RE::FormID argActorId) {
        // Registration may run outside the game thread, so the lookup runs in a game-thread task. A
        // bundled sample is sent as it is; any other voice type has its lines ranked, so the best
        // genuine line becomes its sample without the player having to hear one.
        if (argVoiceId.empty()) {
            return;
        }
        onGameThread([voiceId = voiceKey(argVoiceId), argActorId]() {
            auto& self = get();
            if (!self.npcVoicesHandled.insert(voiceId).second) {
                return;
            }
            NpcSample  sample;
            const auto bundled = std::ranges::find_if(VoiceSampleList::SAMPLES, [&voiceId](const auto& argEntry) { return argEntry.first == voiceId; });
            if (bundled != VoiceSampleList::SAMPLES.end()) {
                sample.candidate = {voiceId, std::string("Sound\\Voice\\") + std::string(bundled->second)};
                sample.score = BUNDLED_SCORE;
                self.npcQueue.push_back(std::move(sample));
                self.sendNextNpcSample();
                return;
            }
            if (auto* dataHandler = RE::TESDataHandler::GetSingleton()) {
                for (auto* voiceType : dataHandler->GetFormArray<RE::BGSVoiceType>()) {
                    const std::string editorId = voiceType ? Text::from(voiceType->GetFormEditorID()) : std::string();
                    if (!editorId.empty() && voiceKey(editorId) == voiceId) {
                        sample.folder = {voiceId, std::string(), editorId};
                        sample.actorId = argActorId;
                        self.npcQueue.push_back(std::move(sample));
                        self.sendNextNpcSample();
                        return;
                    }
                }
            }
            spdlog::info("npc_voice_sample_waiting voice={} reason=no_voice_type", voiceId);
            self.npcVoicesWaiting.insert(voiceId);
            self.anyVoiceWaiting = true;
        });
    }

    void VoiceExport::onTopicBegin(RE::FormID argSpeakerId, RE::FormID argInfoId) {
        // Called for every line said in game, so it ends at one atomic read while no voice type waits.
        if (!anyVoiceWaiting || argSpeakerId == 0 || argInfoId == 0) {
            return;
        }
        onGameThread([argSpeakerId, argInfoId]() { get().captureFromLine(argSpeakerId, argInfoId); });
    }

    float VoiceExport::scoreLine(float argSeconds, const LineFacts& argFacts) {
        // Combat barks, grunts, stage directions and short lines make poor samples; among the rest a
        // calm, full sentence that speaks for long (the server keeps 15 s) wins.
        if (argFacts.bark || (argSeconds > 0.0f && argSeconds < MIN_LINE_SECONDS)) {
            return -1.0f;
        }
        const auto first = argFacts.text.find_first_not_of(" \t\"'");
        if (first == std::string::npos || argFacts.text[first] == '(' || argFacts.text[first] == '[' || argFacts.text.find('*') != std::string::npos) {
            return -1.0f;
        }
        std::size_t words = 0;
        bool        inWord = false;
        for (const unsigned char character : argFacts.text) {
            const bool letter = std::isalnum(character) || character >= 0x80;
            words += letter && !inWord ? 1 : 0;
            inWord = letter;
        }
        if (words < MIN_LINE_WORDS) {
            return -1.0f;
        }
        const float seconds = argSeconds > 0.0f ? argSeconds : UNKNOWN_LINE_SECONDS;
        return std::min(seconds, 12.0f) + static_cast<float>(std::min<std::size_t>(words, 30)) * 0.1f + (argFacts.strongEmotion ? -4.0f : 2.0f);
    }

    VoiceExport::LineFacts VoiceExport::factsOf(const RE::DialogueResponse& argResponse, const RE::TESTopic* argTopic) {
        // Combat, detection, crime and breathing topics only hold barks; idle chatter and shared lines stay.
        using Subtype = RE::DIALOGUE_DATA::Subtype;
        const auto subtype = argTopic ? argTopic->data.subtype.get() : Subtype::kCustom;
        const bool bark = (subtype >= Subtype::kAttack && subtype <= Subtype::kDetectFriendDie) ||
                          (subtype >= Subtype::kSwingMeleeWeapon && subtype != Subtype::kSharedInfo && subtype != Subtype::kIdle);
        const bool emotional = argResponse.animFaceArchType.get() != RE::EmotionType::kNeutral && argResponse.percent > STRONG_EMOTION_PERCENT;
        return {Text::from(argResponse.text.c_str()), emotional, bark};
    }

    std::optional<VoiceExport::LineFacts> VoiceExport::readLine(RE::Actor* argActor, RE::TESTopicInfo* argInfo, std::size_t argResponse) {
        // The game's own line item gives each response's text and emotion; argResponse counts from 1,
        // as voice file names do.
        // A line whose topic has no owning quest is skipped: building it outside its scene is not known to be safe.
        if (!argActor || !argInfo || !argInfo->parentTopic || !argInfo->parentTopic->ownerQuest || argResponse == 0) {
            return std::nullopt;
        }
        std::optional<LineFacts> facts;
        auto*                    item = new RE::DialogueItem(argInfo->parentTopic->ownerQuest, argInfo->parentTopic, argInfo, argActor);
        item->IncRef();
        std::size_t index = 0;
        for (const auto* response : item->responses) {
            if (++index == argResponse && response) {
                facts = factsOf(*response, argInfo->parentTopic);
                break;
            }
        }
        if (item->DecRef() == 0) {
            delete item;
        }
        return facts;
    }

    void VoiceExport::sendNextNpcSample() {
        // One NPC sample at a time. A known file is uploaded at once; a voice type's lines are listed
        // first on a thread of its own (archive headers and file starts), then ranked here in batches.
        if (npcBusy || npcQueue.empty()) {
            return;
        }
        auto next = std::move(npcQueue.front());
        npcQueue.pop_front();
        if (!next.candidate.resourcePath.empty()) {
            uploadNpcSample(std::move(next));
            return;
        }
        npcBusy = true;
        std::thread([folder = std::move(next.folder), actorId = next.actorId]() {
            std::vector<VoiceLine> lines;
            try {
                lines = VoiceArchiveIndex::linesOf(folder.editorId);
            } catch (const std::exception& argError) {
                // Names the game cannot convert to text (rare characters) end up here.
                spdlog::warn("npc_voice_sample_listing_failed voice={} error={}", folder.voiceId, argError.what());
            }
            // The longest lines within the sample length are ranked, preferring those named as the game
            // names them (<...>_<line form ID>_<response>), whose text can be read, and at least
            // MIN_LINE_SECONDS long. A voice type with only short or oddly named lines still gets its
            // longest one, unranked.
            const auto total = lines.size();
            std::erase_if(lines, [](const VoiceLine& argLine) { return argLine.seconds <= 0.0f || argLine.seconds > MAX_LINE_SECONDS; });
            std::ranges::sort(lines, [](const VoiceLine& argLeft, const VoiceLine& argRight) { return argLeft.seconds > argRight.seconds; });
            std::vector<VoiceLine> shortlist;
            for (const bool needLength : {true, false}) {
                for (const auto& line : lines) {
                    if (shortlist.size() < MAX_RANKED_LINES && parseLineName(line.resourcePath) && (!needLength || line.seconds >= MIN_LINE_SECONDS)) {
                        shortlist.push_back(line);
                    }
                }
                if (!shortlist.empty()) {
                    break;
                }
            }
            if (shortlist.empty() && !lines.empty()) {
                shortlist.push_back(lines.front());
            }
            auto ranking = std::make_shared<Ranking>(Ranking{folder.voiceId, actorId, std::move(shortlist)});
            spdlog::info("npc_voice_lines_listed voice={} lines={} ranked={}", folder.voiceId, total, ranking->lines.size());
            if (!onGameThread([ranking]() { get().rankNextLines(ranking); })) {
                spdlog::error("npc_voice_sample_failed voice={} reason=no_task_interface", folder.voiceId);
            }
        }).detach();
    }

    std::optional<std::pair<RE::FormID, std::size_t>> VoiceExport::parseLineName(const std::string& argPath) {
        // "..._000C88ED_1.fuz": the line's form ID inside its plugin and the response number.
        const auto dot = argPath.find_last_of('.');
        const auto responseStart = argPath.find_last_of('_', dot);
        if (dot == std::string::npos || responseStart == std::string::npos || responseStart < 9 || argPath[responseStart - 9] != '_' ||
            responseStart + 1 == dot) {
            return std::nullopt;
        }
        const auto idText = argPath.substr(responseStart - 8, 8);
        const auto responseText = argPath.substr(responseStart + 1, dot - responseStart - 1);
        if (!std::ranges::all_of(idText, [](unsigned char argChar) { return std::isxdigit(argChar); }) ||
            !std::ranges::all_of(responseText, [](unsigned char argChar) { return std::isdigit(argChar); }) || responseText.size() > 2) {
            return std::nullopt;
        }
        return std::pair{static_cast<RE::FormID>(std::stoul(idText, nullptr, 16)), static_cast<std::size_t>(std::stoul(responseText))};
    }

    void VoiceExport::rankNextLines(std::shared_ptr<Ranking> argRanking) {
        // One line per game-thread task, as each one reads its responses from the plugin file. The
        // best genuine line is sent; without one (no actor to read with, only barks) the longest line
        // is sent with a low score and the voice type waits for a heard line to replace it.
        auto*       dataHandler = RE::TESDataHandler::GetSingleton();
        auto*       actor = RE::TESForm::LookupByID<RE::Actor>(argRanking->actorId);
        const auto  end = std::min(argRanking->next + RANK_BATCH, argRanking->lines.size());
        for (; actor && dataHandler && argRanking->next < end; ++argRanking->next) {
            const auto& line = argRanking->lines[argRanking->next];
            // Sound\Voice\<plugin>\...: the line belongs to the plugin its folder names.
            const auto  name = parseLineName(line.resourcePath);
            const auto  plugin = line.resourcePath.substr(12, line.resourcePath.find('\\', 12) - 12);
            auto*       info = name ? dataHandler->LookupForm<RE::TESTopicInfo>(name->first & 0x00FFFFFF, plugin) : nullptr;
            auto        facts = readLine(actor, info, name ? name->second : 0);
            const auto  score = facts ? scoreLine(line.seconds, *facts) : -1.0f;
            if (score > argRanking->bestScore) {
                argRanking->bestScore = score;
                argRanking->best = NpcSample{{argRanking->voiceId, line.resourcePath}, {}, 0, std::move(facts), score};
            }
        }
        if (actor && argRanking->next < argRanking->lines.size()) {
            onGameThread([argRanking]() { get().rankNextLines(argRanking); });
            return;
        }

        npcBusy = false;
        if (argRanking->best) {
            spdlog::info("npc_voice_line_chosen voice={} path={} score={:.1f} text={}", argRanking->voiceId, argRanking->best->candidate.resourcePath,
                argRanking->bestScore, argRanking->best->facts ? argRanking->best->facts->text : std::string());
            uploadNpcSample(std::move(*argRanking->best));
            return;
        }
        npcVoicesWaiting.insert(argRanking->voiceId);
        anyVoiceWaiting = true;
        if (argRanking->lines.empty()) {
            spdlog::info("npc_voice_sample_waiting voice={} reason=no_usable_line", argRanking->voiceId);
            sendNextNpcSample();
            return;
        }
        const auto& longest = argRanking->lines.front();
        spdlog::info("npc_voice_line_unranked voice={} path={} reason={}", argRanking->voiceId, longest.resourcePath, actor ? "no_genuine_line" : "actor_unloaded");
        uploadNpcSample(NpcSample{{argRanking->voiceId, longest.resourcePath}, {}, 0, std::nullopt, std::min(longest.seconds, 12.0f) * UNRANKED_SCORE_FACTOR});
    }

    void VoiceExport::uploadNpcSample(NpcSample argSample) {
        // The file is read here, on the game thread; the upload runs on its own thread outside the
        // ordered request queue, so dialogue never waits while the server converts the sample.
        auto&       candidate = argSample.candidate;
        std::string bytes;
        std::string failure;
        if (!readResource(candidate.resourcePath, bytes, failure)) {
            spdlog::warn("npc_voice_sample_read_failed voice={} path={} reason={}", candidate.voiceId, candidate.resourcePath, failure);
            npcVoicesWaiting.insert(candidate.voiceId);
            anyVoiceWaiting = true;
            sendNextNpcSample();
            return;
        }
        // A captured line's score needs its length, known only now; one too short keeps the voice type waiting.
        if (argSample.facts && argSample.score == 0.0f) {
            argSample.score = scoreLine(VoiceArchiveIndex::durationOf(bytes), *argSample.facts);
            if (argSample.score < 0.0f) {
                spdlog::info("npc_voice_sample_skipped voice={} path={} reason=too_short", candidate.voiceId, candidate.resourcePath);
                npcVoicesWaiting.insert(candidate.voiceId);
                anyVoiceWaiting = true;
                sendNextNpcSample();
                return;
            }
        }
        nlohmann::json body{{"type", "tts.voice_sample"},
            {"voice_id", candidate.voiceId},
            {"format", extensionOf(candidate.resourcePath)},
            {"source_path", candidate.resourcePath},
            {"keep_existing", true},
            {"auto_score", std::round(argSample.score * 10.0f) / 10.0f},
            {"audio", Text::base64(bytes)}};
        if (argSample.facts && !argSample.facts->text.empty()) {
            body["reference_text"] = Text::limit(argSample.facts->text, MAX_REFERENCE_TEXT_BYTES);
        }
        // Mod dialogue can contain invalid UTF-8. Replace malformed bytes before marking the upload busy.
        auto payload = body.dump(-1, ' ', false, decltype(body)::error_handler_t::replace);
        npcBusy = true;
        std::thread([voiceId = candidate.voiceId, body = std::move(payload)]() {
            const auto response = ApiClient::get().postVoiceSample(body, {});
            const auto type = response.body.is_object() ? response.body.value("type", std::string()) : std::string();
            auto       error = response.body.is_object() ? response.body.value("error", std::string()) : std::string();
            if (error.empty()) {
                error = response.error;
            }
            onGameThread([voiceId, status = response.status, type, error = std::move(error)]() { get().onNpcUploaded(voiceId, status, type, error); });
        }).detach();
    }

    void VoiceExport::onNpcUploaded(const std::string& argVoiceId, int argStatus, const std::string& argType, const std::string& argError) {
        // A failed upload (server away, conversion failed) is forgotten, so the next NPC of this voice type tries again.
        npcBusy = false;
        if (argStatus == 200) {
            spdlog::info("npc_voice_sample_sent voice={} result={}", argVoiceId, argType);
            if (argVoiceId == listenerVoice) {
                warmListener(argVoiceId, listenerCharacter);
            }
        } else {
            spdlog::warn("npc_voice_sample_upload_failed voice={} status={} error={}", argVoiceId, argStatus, argError);
            npcVoicesHandled.erase(argVoiceId);
        }
        sendNextNpcSample();
    }

    void VoiceExport::captureFromLine(RE::FormID argSpeakerId, RE::FormID argInfoId) {
        // The game builds each response's voice path for the speaker's voice type, as the previous
        // plugin read it. A speaker CHIM keeps silent has the silent voice's path, so it is skipped.
        // Only a genuine line is taken; a bark leaves the voice type waiting for a better one.
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
        auto* info = RE::TESForm::LookupByID<RE::TESTopicInfo>(argInfoId);
        auto* base = actor ? actor->GetActorBase() : nullptr;
        if (!info || !info->parentTopic || !base || actor->IsPlayerRef() || VanillaVoiceMute::isSilentVoice(base->voiceType)) {
            return;
        }
        const auto* voice = VanillaVoiceMute::originalVoice(base);
        const auto  voiceId = voice ? voiceKey(Text::from(voice->GetFormEditorID())) : std::string();
        if (!npcVoicesWaiting.contains(voiceId)) {
            return;
        }

        std::optional<NpcSample> sample;
        auto*                    item = new RE::DialogueItem(info->parentTopic->ownerQuest, info->parentTopic, info, actor);
        item->IncRef();
        for (const auto* response : item->responses) {
            std::string path = response && response->voice.c_str() ? response->voice.c_str() : "";
            std::replace(path.begin(), path.end(), '/', '\\');
            if (path.size() > 5 && _strnicmp(path.c_str(), "data\\", 5) == 0) {
                path.erase(0, 5);
            }
            // Sound\Voice\<plugin>\<voice type>\<line>: only a file in this voice type's own folder is its voice.
            const auto fileSlash = path.find_last_of('\\');
            const auto folderSlash = fileSlash == std::string::npos || fileSlash == 0 ? std::string::npos : path.find_last_of('\\', fileSlash - 1);
            if (folderSlash == std::string::npos || voiceKey(path.substr(folderSlash + 1, fileSlash - folderSlash - 1)) != voiceId) {
                continue;
            }
            auto facts = factsOf(*response, info->parentTopic);
            if (scoreLine(0.0f, facts) < 0.0f) {
                continue;
            }
            const auto dot = path.find_last_of('.');
            const auto stem = dot != std::string::npos && dot > fileSlash ? path.substr(0, dot) : path;
            for (const auto* extension : std::array{".fuz", ".xwm", ".wav"}) {
                RE::BSResourceNiBinaryStream resource(stem + extension);
                if (resource.good() && resource.stream) {
                    sample = NpcSample{{voiceId, stem + extension}, {}, 0, std::move(facts), 0.0f};
                    break;
                }
            }
            if (sample) {
                break;
            }
        }
        if (item->DecRef() == 0) {
            delete item;
        }
        if (!sample) {
            return;
        }
        spdlog::info("npc_voice_sample_captured voice={} path={}", voiceId, sample->candidate.resourcePath);
        npcVoicesWaiting.erase(voiceId);
        anyVoiceWaiting = !npcVoicesWaiting.empty();
        npcQueue.push_back(std::move(*sample));
        sendNextNpcSample();
    }
}
