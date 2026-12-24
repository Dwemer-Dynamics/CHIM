// Open mic. See OpenMic.h. Threads: the listener thread owns the microphone stream and the segmenter;
// the game thread decides whether listening is paused and turns an onset into a push-to-talk take; the
// push-to-talk worker waits for the utterance and uploads it. They share only the state under mutex and
// a few atomics, and the audio never leaves this process except in the take's upload.

#include "skyrim/VrHaptics.h"
#include "skyrim/VrWrist.h"
#include "features/dialogue/OpenMic.h"

#include "audio/AudioManager.h"
#include "audio/Microphone.h"
#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "features/assistant/AssistantDialogue.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/PushToTalk.h"
#include "features/narrator/NarratorDialogue.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cmath>
#include <cctype>
#include <cstring>
#include <format>
#include <memory>
#include <utility>

namespace chim {
    namespace {
        bool boolean(const nlohmann::json& argBody, const char* argKey, bool argDefault) {
            const auto found = argBody.find(argKey);
            return found != argBody.end() && found->is_boolean() ? found->get<bool>() : argDefault;
        }

        int integer(const nlohmann::json& argBody, const char* argKey, int argDefault, int argLow, int argHigh) {
            const auto found = argBody.find(argKey);
            if (found == argBody.end() || !found->is_number_integer()) {
                return argDefault;
            }
            const auto value = found->get<long long>();
            return value < argLow || value > argHigh ? argDefault : static_cast<int>(value);
        }

        std::optional<int> optionalInteger(const nlohmann::json& argBody, const char* argKey, int argLow, int argHigh) {
            const auto found = argBody.find(argKey);
            if (found == argBody.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            const auto value = found->get<long long>();
            return value < argLow || value > argHigh ? std::nullopt : std::optional<int>(static_cast<int>(value));
        }

        std::optional<float> optionalNumber(const nlohmann::json& argBody, const char* argKey, float argLow, float argHigh) {
            const auto found = argBody.find(argKey);
            if (found == argBody.end() || !found->is_number()) {
                return std::nullopt;
            }
            const auto value = found->get<float>();
            return value < argLow || value > argHigh ? std::nullopt : std::optional<float>(value);
        }

        // An endpoint ID is printable text of at most 512 bytes; anything else is ignored.
        std::string deviceIdOf(const nlohmann::json& argBody) {
            const auto found = argBody.find("device_id");
            if (found == argBody.end() || !found->is_string()) {
                return {};
            }
            auto id = found->get<std::string>();
            if (id.size() > 512 || std::any_of(id.begin(), id.end(), [](char argChar) { return static_cast<unsigned char>(argChar) < 0x20; })) {
                return {};
            }
            return id;
        }

        const char* nameOf(OpenMic::State argState) {
            switch (argState) {
                case OpenMic::State::MUTED: return "muted";
                case OpenMic::State::PAUSED: return "paused";
                case OpenMic::State::LISTENING: return "listening";
                case OpenMic::State::HEARING: return "hearing";
                case OpenMic::State::TRANSCRIBING: return "transcribing";
                default: return "off";
            }
        }
    }

    OpenMic& OpenMic::get() {
        // Heap allocated and never deleted, so no destructor joins the listener at process exit.
        static auto* instance = new OpenMic();
        return *instance;
    }

    bool OpenMic::start(bool argGesture, bool argSetupOnly) {
        if (!argGesture && Config::key(Hotkey::OpenMic) == 0) {
            spdlog::info("open_mic_disabled reason=no_key");
            return false;
        }
        if (running) {
            return true;
        }
        if (worker.joinable()) {
            if (!argSetupOnly) {
                running = true;
            }
            return true;
        }
        try {
            worker = std::thread(&OpenMic::run, this);
        } catch (const std::system_error& argError) {
            spdlog::error("open_mic_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        running = !argSetupOnly;
        spdlog::info("open_mic_ready key={}", Config::key(Hotkey::OpenMic));
        return true;
    }

    void OpenMic::refreshSettings(const char* argReason) {
        if (!running) {
            return;
        }
        if (!ServerHandshake::get().openMic()) {
            onServerLost();
            spdlog::info("open_mic_settings reason={} server_ready=false", argReason);
            return;
        }
        const bool queued = ApiClient::get().get(SETTINGS_PATH, [argReason](const ApiResponse& argResponse) {
            if (!argResponse.withdrawn) {
                get().storeSettings(argResponse, argReason);
            }
        });
        if (!queued) {
            spdlog::debug("open_mic_settings_not_read reason={}", argReason);
        }
    }

    void OpenMic::storeSettings(const ApiResponse& argResponse, const char* argReason) {
        // Every value is checked against the server's documented range; a missing or odd value takes the
        // default, and an answer that is not the open mic settings leaves open mic off.
        Settings next;
        const auto& body = argResponse.body;
        if (argResponse.status == 200 && body.is_object() && body.value("type", std::string()) == "speech.open_mic") {
            next.serverReady = true;
            next.enabled = boolean(body, "enabled", false);
            next.sttReady = boolean(body, "stt_ready", false);
            next.bargeIn = body.value("npc_voice_policy", std::string()) == "barge_in";
            next.pauseInCombat = boolean(body, "pause_in_combat", false);
            next.loudnessSpeechMode = boolean(body, "loudness_speech_mode", false);
            next.deviceId = deviceIdOf(body);
            next.maxPerMinute = integer(body, "max_per_minute", 12, 1, 60);
            next.segmenter.endDelayMs = integer(body, "end_delay_ms", 800, 300, 3000);
            next.segmenter.minSpeechMs = integer(body, "min_speech_ms", 400, 200, 2000);
            next.segmenter.marginDb = optionalInteger(body, "margin_db", 3, 30);
            next.segmenter.noiseFloorDbfs = optionalNumber(body, "noise_floor_dbfs", -120.0f, 0.0f);
            next.segmenter.speechLevelDbfs = optionalNumber(body, "speech_level_dbfs", -120.0f, 0.0f);
        }
        {
            std::lock_guard lock(mutex);
            settings = next;
            ++settingsGeneration;
        }
        wakeUp.notify_all();
        spdlog::info("open_mic_settings reason={} http_status={} server_ready={} enabled={} stt_ready={} barge_in={} end_delay_ms={} min_speech_ms={} "
                     "margin_db={} calibrated={} device={} pause_in_combat={}",
            argReason, argResponse.status, next.serverReady, next.enabled, next.sttReady, next.bargeIn, next.segmenter.endDelayMs,
            next.segmenter.minSpeechMs, next.segmenter.marginDb ? std::to_string(*next.segmenter.marginDb) : "auto",
            next.segmenter.noiseFloorDbfs.has_value() && next.segmenter.speechLevelDbfs.has_value(), next.deviceId.empty() ? "fallback" : "chosen",
            next.pauseInCombat);
    }

    void OpenMic::onServerLost() {
        {
            std::lock_guard lock(mutex);
            testing = false;
            if (!settings.serverReady) {
                return;
            }
            settings.serverReady = false;
            ++settingsGeneration;
        }
        wakeUp.notify_all();
        spdlog::info("open_mic_stopped reason=server_lost");
    }

    bool OpenMic::wantedLocked() const {
        return settings.serverReady && settings.enabled && settings.sttReady && !muted && !headsetOff;
    }

    bool OpenMic::listening() const {
        const auto current = static_cast<State>(state.load());
        return current == State::LISTENING || current == State::HEARING;
    }

    bool OpenMic::bargeIn() const {
        std::lock_guard lock(mutex);
        return settings.bargeIn;
    }

    const char* OpenMic::stateName() const {
        return nameOf(static_cast<State>(state.load()));
    }

    void OpenMic::toggleMute() {
        bool        nowMuted = false;
        bool        removed = false;
        std::string offReason;
        {
            std::lock_guard lock(mutex);
            if (!settings.serverReady) {
                offReason = "Open mic needs a CHIM server that supports it.";
            } else if (!settings.enabled) {
                offReason = "Open mic is off in the CHIM server settings (Settings > Models > Speech input).";
            } else if (!settings.sttReady) {
                offReason = "Open mic needs a speech-to-text connector in the CHIM server settings.";
            }
            if (offReason.empty()) {
                muted = !muted;
                nowMuted = muted;
                removed = headsetOff;
                ++settingsGeneration;
            }
        }
        wakeUp.notify_all();
        if (!offReason.empty()) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + offReason).c_str(), nullptr, false);
            return;
        }
        if (nowMuted) {
            // A take already listening for this utterance is dropped with it.
            PushToTalk::get().cancelOpenMic("muted");
        }
        VrHaptics::play(nowMuted ? VrHaptics::Cue::MUTE : VrHaptics::Cue::UNMUTE);
        spdlog::info("open_mic_muted value={}", nowMuted);
        RE::SendHUDMessage::ShowHUDMessage(nowMuted ? "CHIM: Open mic muted." :
            removed ? "CHIM: Open mic paused until headset returns." : "CHIM: Open mic listening.", nullptr, false);
    }

    void OpenMic::notice(const std::string& argText) {
        {
            std::lock_guard lock(mutex);
            const auto now = std::chrono::steady_clock::now();
            if (argText == lastNotice && now - lastNoticeAt < NOTICE_INTERVAL) {
                return;
            }
            lastNotice = argText;
            lastNoticeAt = now;
        }
        if (const auto* tasks = SKSE::GetTaskInterface()) {
            GameTask::add(tasks, [text = "CHIM: " + argText]() { RE::SendHUDMessage::ShowHUDMessage(text.c_str(), nullptr, false); });
        }
    }

    std::string OpenMic::recordingDevice() const {
        std::lock_guard lock(mutex);
        return selectedDevice.value_or(Config::get().voice.microphoneDeviceId);
    }

    std::vector<std::string> OpenMic::microphoneChoices(RE::StaticFunctionTag*) {
        // A background refresh must never change what a menu index means.
        auto& mic = get();
        std::lock_guard lock(mic.mutex);
        mic.picker = mic.deviceList;
        std::vector<std::string> labels{"Windows default"};
        for (const auto& device : mic.picker) {
            if (labels.size() >= 127) {
                break;
            }
            labels.push_back(device.name.empty() ? "Unnamed microphone" : device.name);
        }
        return labels;
    }

    std::string OpenMic::microphoneSetup(RE::StaticFunctionTag*, std::string argCommand, std::int32_t argIndex) {
        // Listing devices starts only the worker. It never enables listening or changes mute.
        auto& mic = get();
        if (!Config::get().vr || !mic.start(true, true)) {
            return "Unavailable";
        }
        // Papyrus interns strings without preserving their original case.
        std::ranges::transform(argCommand, argCommand.begin(), [](unsigned char c) { return static_cast<char>(std::tolower(c)); });
        if (argCommand == "calibrate") {
            mic.startCalibration();
            return mic.calibration.load() ? "Calibrating" : "Enable and unmute open mic first";
        }
        std::unique_lock lock(mic.mutex);
        if (argCommand == "select") {
            if (argIndex < 0 || argIndex > 126 || static_cast<std::size_t>(argIndex) > mic.picker.size()) {
                return "Refresh devices";
            }
            const auto id = argIndex ? mic.picker[argIndex - 1].id : std::string{};
            lock.unlock();
            if ((argIndex && id.empty()) || id.find_first_of("\r\n") != std::string::npos ||
                !Config::writeIniValue("Voice", "MicrophoneDeviceId", id)) {
                return "Could not save microphone";
            }
            lock.lock();
            mic.selectedDevice = id;
        }
        if (argCommand == "scan") {
            return mic.scanning || mic.deviceListWanted ? "Scanning" : "Ready";
        }
        if (argCommand == "test") {
            if (mic.calibration.load() || mic.testing || !PushToTalk::gameInForeground()) {
                return "Busy";
            }
            mic.testPeak = 0;
            mic.testFailed = false;
            mic.testing = true;
            mic.testUntil = std::chrono::steady_clock::now() + 5s;
            mic.wakeUp.notify_all();
            return "Testing";
        } else if (argCommand == "stop") {
            mic.testing = false;
        } else if (argCommand == "level") {
            const int level = std::exchange(mic.testPeak, 0);
            return mic.testFailed ? "Unavailable" : std::format("{}%", level * 100 / 32768);
        }
        if (argCommand == "refresh" || argCommand == "select" || argCommand == "reconnect") {
            mic.deviceListWanted = true;
            mic.reconnect = mic.reconnect || argCommand != "refresh";
        }
        if (mic.deviceListWanted || mic.reconnect) {
            mic.wakeUp.notify_all();
        }
        if (argCommand == "recognition") {
            return !mic.settings.serverReady ? "Not verified" : mic.settings.sttReady ? "Configured" : "Unavailable";
        }
        if (argCommand == "status") {
            if (mic.muted) {
                return "Muted";
            }
            if (mic.headsetOff && mic.settings.enabled && mic.settings.serverReady && mic.settings.sttReady) {
                return "Headset off";
            }
            return mic.wantedLocked() ? (mic.streaming ? "Ready" : "Reconnecting") : "Off";
        }
        if (argCommand == "open" && !mic.installed()) {
            return "Off";
        }
        const auto id = argCommand == "open" && !mic.settings.deviceId.empty() ? mic.settings.deviceId :
            mic.selectedDevice.value_or(Config::get().voice.microphoneDeviceId);
        for (const auto& device : mic.deviceList) {
            if (id.empty() ? device.isDefault : device.id == id) {
                return device.name.empty() ? "Unnamed microphone" : device.name;
            }
        }
        return "Unavailable";
    }

    void OpenMic::run() {
        // While wanted: open the microphone once and stream it until open mic is no longer wanted, the chosen
        // device changes, or the device fails (then wait RETRY_DELAY and try again).
        while (true) {
            std::string device;
            listDevicesIfWanted();
            {
                std::unique_lock lock(mutex);
                wakeUp.wait(lock, [this]() { return wantedLocked() || deviceListWanted || testing; });
                reconnect = false;
                if (testing) {
                    // This branch has no segmenter, request or upload. Only a peak value survives each poll.
                    const auto until = testUntil;
                    device = selectedDevice.value_or(Config::get().voice.microphoneDeviceId);
                    if (std::chrono::steady_clock::now() >= until) {
                        testing = false;
                        continue;
                    }
                    lock.unlock();
                    const auto error = Microphone::stream(device, [this](const std::int16_t* data, std::size_t count) {
                        int peak = 0;
                        for (std::size_t i = 0; i < count; ++i) {
                            peak = std::max(peak, std::abs(static_cast<int>(data[i])));
                        }
                        std::lock_guard guard(mutex);
                        testPeak = std::max(testPeak, peak);
                    }, [this, until]() {
                        std::lock_guard guard(mutex);
                        return testing && testUntil == until && PushToTalk::gameInForeground() && std::chrono::steady_clock::now() < until;
                    });
                    lock.lock();
                    if (testUntil == until) {
                        testing = false;
                        testFailed = !error.empty();
                    }
                    continue;
                }
                if (!wantedLocked()) {
                    continue;
                }
                device = settings.deviceId.empty() ? selectedDevice.value_or(Config::get().voice.microphoneDeviceId) : settings.deviceId;
                segmenter.configure(settings.segmenter);
                appliedGeneration = settingsGeneration;
            }
            segmenter.reset();
            npcAudioUntil = {};
            spdlog::info("open_mic_listening device={}", device.empty() ? "default" : "chosen");
            const auto error = Microphone::stream(
                device, [this](const std::int16_t* argSamples, std::size_t argCount) {
                    streaming = true;
                    onSamples(argSamples, argCount);
                },
                [this, &device]() {
                    listDevicesIfWanted();
                    std::lock_guard lock(mutex);
                    const auto& fallback = selectedDevice ? *selectedDevice : Config::get().voice.microphoneDeviceId;
                    const auto& wantedDevice = settings.deviceId.empty() ? fallback : settings.deviceId;
                    return !testing && !reconnect && wantedLocked() && wantedDevice == device;
                }, Config::get().vr);
            streaming = false;
            if (ducked) {
                ducked = false;
                AudioManager::get().setDuck(1.0f);
            }
            if (calibration.exchange(0) != 0) {
                notice("Microphone calibration stopped: open mic stopped listening.");
            }
            {
                std::lock_guard lock(mutex);
                // An utterance cut off by the stop is never sent.
                if (onsetId != 0) {
                    discardedId = onsetId;
                    onsetId = 0;
                }
            }
            wakeUp.notify_all();
            if (!error.empty()) {
                spdlog::warn("open_mic_microphone_failed");
                notice("Open mic: " + error);
                std::unique_lock lock(mutex);
                wakeUp.wait_for(lock, RETRY_DELAY, [this]() { return !wantedLocked() || reconnect || testing || deviceListWanted; });
            }
        }
    }

    void OpenMic::onSamples(const std::int16_t* argSamples, std::size_t argCount) {
        VrWrist::samples({reinterpret_cast<const char*>(argSamples), argCount * sizeof(*argSamples)});
        bool                 bargeInAllowed = false;
        bool                 loudness = false;
        std::optional<float> speechLevel;
        {
            std::lock_guard lock(mutex);
            if (testing || reconnect || headsetOff) {
                return;
            }
            if (appliedGeneration != settingsGeneration) {
                segmenter.configure(settings.segmenter);
                appliedGeneration = settingsGeneration;
            }
            bargeInAllowed = settings.bargeIn;
            loudness = settings.loudnessSpeechMode;
            speechLevel = settings.segmenter.speechLevelDbfs;
        }
        const auto now = std::chrono::steady_clock::now();
        if (AudioManager::anyPlaying()) {
            npcAudioUntil = now + NPC_TAIL;
        }
        const bool npcSpeaking = now < npcAudioUntil;
        const bool calibrating = calibration.load() != 0;
        if (calibrating) {
            calibrate(argSamples, argCount, now);
        }
        // Plain Win32, safe here: a game in the background never starts an utterance.
        // While an open mic take is still in progress (until its line is delivered) nothing new starts, so a
        // later utterance can never replace a line that was heard but not yet sent.
        const bool gated = calibrating || paused.load() || takeBusy.load() || transcribing.load() != 0 || !PushToTalk::gameInForeground() ||
                           (npcSpeaking && !bargeInAllowed);
        segmenter.push(argSamples, argCount, gated, npcSpeaking && bargeInAllowed);
        // Barge-in: NPC voices dip while speech over them is not yet confirmed, so a false start only dips them.
        // The dip stays through the confirmed onset until the take's hold has stopped the NPC, so it never
        // jumps back to full volume first.
        const bool duck = bargeInAllowed && npcSpeaking && (segmenter.candidate() || segmenter.active());
        if (duck != ducked) {
            ducked = duck;
            AudioManager::get().setDuck(duck ? DUCK_FACTOR : 1.0f);
        }

        for (auto event = segmenter.takeEvent(); event != SpeechSegmenter::Event::NONE; event = segmenter.takeEvent()) {
            if (event == SpeechSegmenter::Event::ONSET) {
                std::lock_guard lock(mutex);
                if (headsetOff || reconnect) {
                    return;
                }
                onsetId = ++nextUtterance;
                onsetAt = now;
                onsetClaimed = false;
                // Only speech over an NPC (barge-in) starts its take at the onset; any other utterance starts its
                // take when it has ended and passed every check, so a cough never cancels anything.
                onsetStrict = npcSpeaking && bargeInAllowed;
                spdlog::info("open_mic_onset utterance={} level_dbfs={:.1f} floor_dbfs={:.1f} margin_db={:.1f} npc_speaking={}", onsetId,
                    segmenter.levelDbfs(), segmenter.noiseFloorDbfs(), segmenter.marginDb(), npcSpeaking);
                continue;
            }
            if (event == SpeechSegmenter::Event::DISCARDED) {
                {
                    std::lock_guard lock(mutex);
                    spdlog::info("open_mic_discarded utterance={} reason=too_little_speech", onsetId);
                    discardedId = onsetId;
                    onsetId = 0;
                }
                wakeUp.notify_all();
                continue;
            }
            auto utterance = segmenter.takeUtterance();
            if (!utterance) {
                continue;
            }
            OpenMicUtterance finished;
            std::string      bytes(utterance->samples.size() * sizeof(std::int16_t), '\0');
            std::memcpy(bytes.data(), utterance->samples.data(), bytes.size());
            finished.wav = Microphone::wavFile(bytes);
            finished.seconds = static_cast<double>(utterance->samples.size()) / SpeechSegmenter::SAMPLE_RATE;
            finished.speechMs = utterance->speechMs;
            finished.speechDbfs = utterance->speechDbfs;
            finished.peak = utterance->peak;
            finished.reachedLimit = utterance->reachedLimit;
            // Loudness speech mode needs a calibrated speaking level to compare with.
            if (loudness && speechLevel) {
                if (finished.speechDbfs <= *speechLevel - LOUDNESS_STEP_DB) {
                    finished.speechMode = "whisper";
                } else if (finished.speechDbfs >= *speechLevel + LOUDNESS_STEP_DB) {
                    finished.speechMode = "shout";
                }
            }
            {
                std::lock_guard lock(mutex);
                if (headsetOff || reconnect) {
                    return;
                }
                spdlog::info("open_mic_utterance utterance={} seconds={:.2f} speech_ms={} speech_dbfs={:.1f} peak={} limit={}", onsetId, finished.seconds,
                    finished.speechMs, finished.speechDbfs, finished.peak, finished.reachedLimit);
                finishedId = onsetId;
                speechModeId = onsetId;
                speechModeText = finished.speechMode;
                finishedAt = now;
                // A barge-in take is already waiting for it (or was refused); anything else is offered to the game thread.
                finishedClaimed = onsetClaimed;
                finishedUtterance = std::move(finished);
                onsetId = 0;
            }
            wakeUp.notify_all();
        }
    }

    std::optional<OpenMicUtterance> OpenMic::awaitUtterance(std::uint64_t argId, const std::function<bool()>& argStill) {
        // Polls argStill every 50 ms so a cancelled take stops waiting quickly.
        const auto       deadline = std::chrono::steady_clock::now() + UTTERANCE_WAIT;
        std::unique_lock lock(mutex);
        while (std::chrono::steady_clock::now() < deadline) {
            if (finishedId == argId && finishedUtterance) {
                auto utterance = std::move(finishedUtterance);
                finishedUtterance.reset();
                return utterance;
            }
            if (discardedId == argId || (onsetId != argId && finishedId != argId)) {
                return std::nullopt;
            }
            lock.unlock();
            const bool still = argStill();
            lock.lock();
            if (!still) {
                return std::nullopt;
            }
            wakeUp.wait_for(lock, std::chrono::milliseconds(50));
        }
        spdlog::warn("open_mic_discarded utterance={} reason=wait_timeout", argId);
        return std::nullopt;
    }

    void OpenMic::setTranscribing(std::uint64_t argId, bool argTranscribing) {
        if (argTranscribing) {
            transcribing = argId;
        } else {
            auto expected = argId;
            transcribing.compare_exchange_strong(expected, 0);
        }
    }

    std::string OpenMic::speechModeFor(std::uint64_t argId) {
        std::lock_guard lock(mutex);
        if (argId == 0 || speechModeId != argId) {
            return {};
        }
        speechModeId = 0;
        return std::exchange(speechModeText, {});
    }

    void OpenMic::startCalibration() {
        bool        listeningNow = false;
        std::string offReason;
        {
            std::lock_guard lock(mutex);
            if (!settings.serverReady || !settings.enabled || !settings.sttReady) {
                offReason = "Turn open mic on in the CHIM server settings before calibrating.";
            } else if (muted) {
                offReason = "Unmute open mic before calibrating.";
            }
            listeningNow = streaming.load();
        }
        if (offReason.empty() && !listeningNow) {
            offReason = "Open mic is not listening; calibration needs the microphone.";
        }
        if (!offReason.empty()) {
            RE::SendHUDMessage::ShowHUDMessage(("CHIM: " + offReason).c_str(), nullptr, false);
            return;
        }
        // The listener resets its measurements when it sees the request (1).
        int expected = 0;
        if (!calibration.compare_exchange_strong(expected, 1)) {
            return;
        }
        PushToTalk::get().cancelOpenMic("calibration");
        spdlog::info("open_mic_calibration_started");
        RE::SendHUDMessage::ShowHUDMessage("CHIM: Calibrating the microphone. Stay quiet for 3 seconds.", nullptr, false);
    }

    void OpenMic::calibrate(const std::int16_t* argSamples, std::size_t argCount, std::chrono::steady_clock::time_point argNow) {
        // Phase 1 measures the room, phase 2 the player's voice. Levels are taken per 20 ms frame after the
        // first CALIBRATION_SETTLE of each phase. The noise is the median quiet frame; the voice is the mean
        // of the loudest 40% of the speaking frames, which skips the pauses between words.
        // 1 is the game thread's request: the listener starts measuring the quiet part (2), then the voice (3).
        if (calibration.load() == 1) {
            quietLevels.clear();
            speechLevels.clear();
            calibrationFrame.clear();
            calibrationPhaseStart = argNow;
            calibration = 2;
        }
        for (std::size_t index = 0; index < argCount; ++index) {
            calibrationFrame.push_back(argSamples[index]);
            if (calibrationFrame.size() < SpeechSegmenter::FRAME_SAMPLES) {
                continue;
            }
            const float level = SpeechSegmenter::dbfs(calibrationFrame.data(), calibrationFrame.size());
            calibrationFrame.clear();
            if (argNow - calibrationPhaseStart >= CALIBRATION_SETTLE) {
                (calibration.load() == 2 ? quietLevels : speechLevels).push_back(level);
            }
        }
        const auto phase = calibration.load();
        if (phase == 2 && argNow - calibrationPhaseStart >= CALIBRATION_QUIET) {
            calibration = 3;
            calibrationPhaseStart = argNow;
            notice("Now speak normally for 4 seconds.");
            return;
        }
        if (phase != 3 || argNow - calibrationPhaseStart < CALIBRATION_SPEECH) {
            return;
        }
        auto quiet = std::move(quietLevels);
        auto voice = std::move(speechLevels);
        quietLevels.clear();
        speechLevels.clear();
        calibrationFrame.clear();
        calibrationPhaseStart = {};
        calibration = 0;
        if (quiet.empty() || voice.size() < 10) {
            notice("Microphone calibration failed: the microphone gave no sound.");
            return;
        }
        std::nth_element(quiet.begin(), quiet.begin() + static_cast<std::ptrdiff_t>(quiet.size() / 2), quiet.end());
        const float noise = quiet[quiet.size() / 2];
        std::sort(voice.begin(), voice.end(), std::greater<>());
        const auto loudest = (std::max)(std::size_t{1}, voice.size() * 2 / 5);
        float      sum = 0;
        for (std::size_t index = 0; index < loudest; ++index) {
            sum += voice[index];
        }
        const float speech = sum / static_cast<float>(loudest);
        spdlog::info("open_mic_calibration_measured noise_dbfs={:.1f} speech_dbfs={:.1f}", noise, speech);
        if (speech - noise < CALIBRATION_MIN_GAP_DB) {
            notice("Microphone calibration failed: your voice was not clearly louder than the room. Nothing was saved.");
            return;
        }
        // Rounded to tenths of a dB; the server checks the range.
        const auto rounded = [](float argValue) { return std::round(std::clamp(argValue, -120.0f, 0.0f) * 10.0f) / 10.0f; };
        const float savedNoise = rounded(noise);
        const float savedSpeech = rounded(speech);
        auto saved = std::make_shared<std::atomic<int>>(0);
        for (const auto& [key, value] : {std::pair{NOISE_FLOOR_KEY, savedNoise}, std::pair{SPEECH_LEVEL_KEY, savedSpeech}}) {
            const bool queued = ApiClient::get().patch(std::string("/api/v1/edit/config/") + key, nlohmann::json{{"value", value}},
                [saved, savedNoise, savedSpeech](const ApiResponse& argResponse) {
                    const bool ok = argResponse.status == 200;
                    const int  count = ok ? ++*saved : -100;
                    if (!ok) {
                        spdlog::warn("open_mic_calibration_save_failed status={}", argResponse.status);
                        get().notice("Microphone calibration could not be saved on the CHIM server.");
                        return;
                    }
                    if (count == 2) {
                        get().refreshSettings("calibration");
                        get().notice(std::format("Microphone calibrated: room {:.0f} dB, voice {:.0f} dB.", savedNoise, savedSpeech));
                    }
                },
                0, {});
            if (!queued) {
                notice("Microphone calibration could not be saved on the CHIM server.");
                return;
            }
        }
    }

    std::vector<MicrophoneDevice> OpenMic::devices() const {
        std::lock_guard lock(mutex);
        return deviceList;
    }

    void OpenMic::requestDeviceList() {
        {
            std::lock_guard lock(mutex);
            deviceListWanted = true;
        }
        wakeUp.notify_all();
    }

    void OpenMic::listDevicesIfWanted() {
        {
            std::lock_guard lock(mutex);
            if (!deviceListWanted) {
                return;
            }
            deviceListWanted = false;
            scanning = true;
        }
        auto listed = Microphone::listCaptureDevices();
        spdlog::info("open_mic_devices count={}", listed.size());
        std::lock_guard lock(mutex);
        scanning = false;
        deviceList = std::move(listed);
    }

    void OpenMic::onGameMenuOpened() {
        // The player update stops behind a pausing menu, so the pause is raised here; the next update
        // works it out again.
        paused = true;
    }

    void OpenMic::onInputPoll() {
        if (!running || !ActorCondition::onMainThread()) {
            return;
        }
        const bool removed = Config::get().vr && VrHaptics::headsetRemoved();
        bool changed = false;
        bool on = false;
        bool isMuted = false;
        bool pauseInCombat = false;
        bool bargeInAllowed = false;
        {
            std::lock_guard lock(mutex);
            changed = headsetOff != removed;
            headsetOff = removed;
            if (changed && removed) {
                // Force a fresh stream even if the headset returns before the worker next polls.
                reconnect = true;
                paused = true;
                discardedId = onsetId;
                onsetId = 0;
                finishedUtterance.reset();
            }
            on = settings.serverReady && settings.enabled && settings.sttReady;
            isMuted = muted;
            pauseInCombat = settings.pauseInCombat;
            bargeInAllowed = settings.bargeIn;
        }
        if (changed) {
            wakeUp.notify_all();
            if (removed) {
                PushToTalk::get().cancelOpenMic("headset_removed");
            }
        }
        if (!on || isMuted || removed) {
            paused = true;
            state = static_cast<int>(!on ? State::OFF : isMuted ? State::MUTED : State::PAUSED);
            return;
        }

        auto*       player = RE::PlayerCharacter::GetSingleton();
        const auto* main = RE::Main::GetSingleton();
        const auto  epoch = LoadEpoch::ready();
        const auto  session = LoadEpoch::sessionOf(epoch);
        const bool  pausedNow = epoch == 0 || !player || PushToTalk::inputBlocked() || !PushToTalk::gameInForeground() || (main && !main->GetRuntimeData().gameActive) ||
                               (pauseInCombat && player->IsInCombat()) || (session && NarratorDialogue::isTarget(*session)) ||
                               (session && AssistantDialogue::isTarget(*session)) || PushToTalk::get().keyTakeActive();
        paused = pausedNow;

        takeBusy = PushToTalk::get().openMicTakeActive();
        std::uint64_t claim = 0;
        bool          stale = false;
        bool          atOnset = false;
        {
            std::lock_guard lock(mutex);
            const auto now = std::chrono::steady_clock::now();
            if (onsetId != 0 && !onsetClaimed && onsetStrict) {
                claim = onsetId;
                onsetClaimed = true;
                atOnset = true;
                stale = now - onsetAt > ONSET_TIMEOUT;
            } else if (finishedId != 0 && !finishedClaimed && finishedUtterance) {
                claim = finishedId;
                finishedClaimed = true;
                stale = now - finishedAt > ONSET_TIMEOUT;
            }
        }
        if (claim != 0) {
            const char* refused = nullptr;
            if (pausedNow) {
                refused = "paused";
            } else if (stale) {
                refused = "late";
            } else if (!PushToTalk::get().startOpenMicTake(claim)) {
                refused = "no_take";
            }
            if (refused) {
                spdlog::info("open_mic_onset_refused utterance={} reason={} at_onset={}", claim, refused, atOnset);
                std::lock_guard lock(mutex);
                discardedId = claim;
                if (finishedId == claim) {
                    finishedUtterance.reset();
                }
            }
        }

        State next = State::LISTENING;
        bool  hearing = false;
        {
            std::lock_guard lock(mutex);
            hearing = onsetId != 0 && discardedId != onsetId;
        }
        if (transcribing.load() != 0 || takeBusy.load()) {
            next = State::TRANSCRIBING;
        } else if (hearing) {
            next = State::HEARING;
        } else if (pausedNow || !streaming.load() || (AudioManager::anyPlaying() && !bargeInAllowed)) {
            next = State::PAUSED;
        }
        state = static_cast<int>(next);
    }
}
