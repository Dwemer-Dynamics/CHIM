// Open mic: hands-free speech input. While open mic is on, a listener thread streams the microphone
// through a SpeechSegmenter; when the player starts speaking, the game thread starts a push-to-talk take
// for that utterance (same listener choice, NPC hold, upload, cancellation and delivery as a held key),
// and the finished utterance is handed to that take instead of a key-held recording. NPC voices are not
// listened to: with the "gate" policy nothing new starts while an NPC line plays; with "barge_in" only
// clear, sustained speech starts one, which then interrupts the NPC. Settings come from the server
// (GET /api/v1/speech/open-mic); [Voice] OpenMicKey mutes and unmutes. See docs/design/open-mic.md.

#pragma once

#include "audio/Microphone.h"
#include "audio/SpeechSegmenter.h"
#include "net/ApiClient.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <functional>
#include <mutex>
#include <optional>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    // The utterance a take receives: a complete WAV and what the segmenter measured.
    struct OpenMicUtterance {
        std::string wav;
        double      seconds = 0;
        int         speechMs = 0;
        float       speechDbfs = SpeechSegmenter::SILENCE_DBFS;
        int         peak = 0;
        bool        reachedLimit = false;
        // "whisper" or "shout" when the loudness speech mode chose one for this utterance; empty otherwise.
        std::string speechMode;
    };

    class OpenMic {
    public:
        static constexpr auto SETTINGS_PATH = "/api/v1/speech/open-mic";
        // Sent with an open mic upload so the server counts it against its per-minute cap.
        static constexpr auto INPUT_SOURCE_HEADER = "X-Chim-Input-Source";
        static constexpr auto INPUT_SOURCE = "open_mic";
        // NPC audio counts as playing for this long after its line stops (room echo, speaker latency).
        static constexpr auto NPC_TAIL = std::chrono::milliseconds(300);
        // A take waits at most this long for its utterance to end; the segmenter ends one at 30 s.
        static constexpr auto UTTERANCE_WAIT = std::chrono::seconds(35);
        // An onset or finished utterance the game thread has not taken by then is dropped.
        static constexpr auto ONSET_TIMEOUT = std::chrono::seconds(2);
        // After the microphone fails, it is opened again no sooner than this.
        static constexpr auto RETRY_DELAY = std::chrono::seconds(5);
        // The same problem notice is shown at most this often.
        static constexpr auto NOTICE_INTERVAL = std::chrono::seconds(30);
        // Barge-in: NPC voices are lowered to this while speech over them is not yet confirmed.
        static constexpr float DUCK_FACTOR = 0.35f;
        // Calibration: the quiet part, the speaking part, and the start of each part that is not measured.
        static constexpr auto CALIBRATION_QUIET = std::chrono::seconds(3);
        static constexpr auto CALIBRATION_SPEECH = std::chrono::seconds(4);
        static constexpr auto CALIBRATION_SETTLE = std::chrono::milliseconds(500);
        // Calibration needs the voice at least this far above the noise, in dB.
        static constexpr float CALIBRATION_MIN_GAP_DB = 6.0f;
        // Loudness speech mode: this far below or above the calibrated speaking level is a whisper or a shout.
        static constexpr float LOUDNESS_STEP_DB = 8.0f;
        static constexpr auto  NOISE_FLOOR_KEY = "speech.open_mic.noise_floor_dbfs";
        static constexpr auto  SPEECH_LEVEL_KEY = "speech.open_mic.speech_level_dbfs";

        // What the HUD shows.
        enum class State { OFF, MUTED, PAUSED, LISTENING, HEARING, TRANSCRIBING };

        static OpenMic& get();

        // kDataLoaded: starts the listener thread when [Voice] OpenMicKey is set. It stays idle until the
        // server reports open mic enabled. Returns false when open mic support stays off.
        bool start(bool argGesture = false, bool argSetupOnly = false);
        // Game-thread MCM commands and a stable list for the lifetime of one device picker.
        static std::vector<std::string> microphoneChoices(RE::StaticFunctionTag*);
        static std::string microphoneSetup(RE::StaticFunctionTag*, std::string argCommand, std::int32_t argIndex);
        // Live push-to-talk selection, copied before opening a stream.
        std::string recordingDevice() const;
        bool installed() const { return running.load(); }

        // Reads the server settings (any thread). Called after a compatible handshake that reports
        // open_mic, and after the in-game Settings window saves. A server without open_mic turns it off.
        void refreshSettings(const char* argReason);
        // The connection was lost or the server is not compatible: open mic stops listening.
        void onServerLost();

        // Game thread: a short press of [Voice] OpenMicKey outside menus and the chat.
        void toggleMute();

        // Any thread, from the menu listener: a menu opened, so listening pauses until the next player update.
        void onGameMenuOpened();

        // Game thread: a long hold of [Voice] OpenMicKey. Measures the room for CALIBRATION_QUIET, then the
        // player's normal voice for CALIBRATION_SPEECH, and saves both levels to the server. Needs open mic
        // listening; nothing is detected as speech meanwhile.
        void startCalibration();

        // Game thread, after each player update: works out whether listening is paused, hands a new onset to
        // PushToTalk, and updates the HUD state.
        void onInputPoll();

        // Push-to-talk, game thread: the speech mode loudness chose for utterance argId ("whisper", "shout"), or
        // empty. Read once.
        std::string speechModeFor(std::uint64_t argId);

        // Push-to-talk worker: waits until utterance argId ends, is discarded, or argStill returns false.
        // Returns the utterance once, or nothing.
        std::optional<OpenMicUtterance> awaitUtterance(std::uint64_t argId, const std::function<bool()>& argStill);

        // Push-to-talk worker: a take for utterance argId started or ended its upload.
        void setTranscribing(std::uint64_t argId, bool argTranscribing);

        // Any thread: the state the HUD shows, as one of "off", "muted", "paused", "listening", "hearing", "transcribing".
        const char* stateName() const;

        // Any thread: true while open mic is listening or has an utterance in progress.
        bool listening() const;

        // Any thread: the recording devices last listed, the Windows default first; empty before the first list.
        std::vector<MicrophoneDevice> devices() const;
        // Any thread: asks the listener thread to list the devices again (the Settings window is opening).
        void requestDeviceList();

        // Any thread: the server's NPC voice policy is barge_in.
        bool bargeIn() const;

        // Any thread: shows "CHIM: argText" on the game thread, at most once per NOTICE_INTERVAL for the same text.
        void notice(const std::string& argText);

    private:
        struct Settings {
            bool        serverReady = false;
            bool        enabled = false;
            bool        sttReady = false;
            bool        bargeIn = false;
            bool        pauseInCombat = false;
            bool        loudnessSpeechMode = false;
            std::string deviceId;
            int         maxPerMinute = 12;
            SegmenterSettings segmenter;
        };

        OpenMic() = default;

        // Listener thread: opens the microphone while open mic is wanted and feeds the segmenter.
        void run();
        // Listener thread: one block of samples from the microphone.
        void onSamples(const std::int16_t* argSamples, std::size_t argCount);
        // Listener thread: one block of samples while calibrating.
        void calibrate(const std::int16_t* argSamples, std::size_t argCount, std::chrono::steady_clock::time_point argNow);
        // Listener thread: lists the devices when asked; takes the lock itself.
        void listDevicesIfWanted();
        // Under mutex: open mic should be listening now.
        bool wantedLocked() const;
        void storeSettings(const ApiResponse& argResponse, const char* argReason);

        mutable std::mutex      mutex;
        std::condition_variable wakeUp;
        // Under mutex.
        Settings                settings;
        std::uint64_t           settingsGeneration = 0;
        bool                    muted = false;
        bool                    headsetOff = false;
        // The utterance in progress (from onset) and the last one finished; 0 when none.
        std::uint64_t           onsetId = 0;
        std::chrono::steady_clock::time_point onsetAt;
        bool                    onsetClaimed = false;
        // The onset came over an NPC line with barge-in allowed, so its take starts at once.
        bool                    onsetStrict = false;
        std::chrono::steady_clock::time_point finishedAt;
        // The finished utterance was already given to a take, or refused.
        bool                    finishedClaimed = true;
        std::uint64_t           finishedId = 0;
        std::optional<OpenMicUtterance> finishedUtterance;
        std::uint64_t           discardedId = 0;
        std::uint64_t           nextUtterance = 0;
        std::string             lastNotice;
        std::vector<MicrophoneDevice> deviceList;
        bool                    deviceListWanted = true;
        std::vector<MicrophoneDevice> picker;
        std::optional<std::string> selectedDevice;
        bool scanning = false;
        bool reconnect = false;
        bool testing = false;
        bool testFailed = false;
        int testPeak = 0;
        std::chrono::steady_clock::time_point testUntil{};
        std::chrono::steady_clock::time_point lastNoticeAt;
        // The loudness speech mode of the last utterance handed to a take, under mutex.
        std::uint64_t           speechModeId = 0;
        std::string             speechModeText;
        // Listener thread only.
        SpeechSegmenter         segmenter;
        bool                    ducked = false;
        std::vector<std::int16_t> calibrationFrame;
        std::vector<float>      quietLevels;
        std::vector<float>      speechLevels;
        std::chrono::steady_clock::time_point calibrationPhaseStart;
        // 0 none, 1 requested by the game thread, 2 measuring quiet, 3 measuring speech (listener thread).
        std::atomic<int>        calibration{0};
        std::uint64_t           appliedGeneration = 0;
        std::chrono::steady_clock::time_point npcAudioUntil;
        std::thread             worker;
        // Written by the game thread, read by the listener thread.
        std::atomic<bool>       paused{true};
        std::atomic<bool>       streaming{false};
        std::atomic<std::uint64_t> transcribing{0};
        // Set by the game thread: an open mic take is in progress.
        std::atomic<bool>       takeBusy{false};
        std::atomic<int>        state{static_cast<int>(State::OFF)};
        std::atomic<bool>       running{false};
    };
}
