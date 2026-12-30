// Plays the plugin's voice lines through XAudio2 (not Skyrim's audio), positioned with X3DAudio.
// One thread owns every XAudio2 object; other threads only describe what they want played, so
// no XAudio2 call ever races another.

#pragma once

#include "audio/WavData.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <memory>
#include <mutex>
#include <thread>

namespace chim {
    // Where the voice comes from: speaker minus listener position, rotated by the listener's heading
    // (see SpeakerManager), in game units. centered plays it at the listener, with no direction.
    struct AudioPlacement {
        float x = 0;
        float y = 0;
        float z = 0;
        bool  centered = true;
        float muffle = 0.0f;  // 0 clear, 0.5 obstructed, 1 submerged
    };

    // Independent voice slots share one device and worker. Callers set the desired state (line,
    // paused, volume, placement); the audio thread applies it within AUDIO_TICK.
    class AudioManager {
    public:
        // How often the audio thread applies changes and refreshes the elapsed time.
        static constexpr auto AUDIO_TICK = std::chrono::milliseconds(10);
        // A new line fades in over this time, avoiding a click.
        static constexpr auto FADE_IN = std::chrono::milliseconds(50);
        // Game units per X3DAudio unit; the old plugin used the same scale.
        static constexpr float UNITS_PER_METRE = 100.0f;
        static constexpr float MAX_VOLUME = 5.0f;

        // Returns the shared player. It lives for the whole process and is never destroyed:
        // SKSE never unloads plugins, and joining a thread during DLL unload is unsafe.
        static constexpr std::size_t EXTRA_VOICE = 3;
        static constexpr std::size_t MAX_CHANNELS = EXTRA_VOICE + 1;
        // The diary has its own centered output. It never occupies a dialogue queue.
        static constexpr std::size_t DIARY = MAX_CHANNELS;
        static constexpr std::size_t OUTPUT_COUNT = DIARY + 1;
        static AudioManager& get(std::size_t argChannel = 0);
        // Microphone gating must see all sources on the device.
        static bool anyPlaying();

        // The game thread supplies slider gain and reads the worker's audible foreground state.
        void setGameGain(float argGain) { gameGain.store(argGain); }
        bool foregroundPlaying() const { return audibleForeground.load(); }

        // Starts the audio thread, which creates XAudio2 on itself. argDistanceScaler is X3DAudio's
        // curve distance scaler; 0 keeps the voice positioned but without distance attenuation.
        // VR can reopen a lost default output for subsequent lines.
        bool start(float argDistanceScaler, bool argRecoverOutput = false, float argBackgroundGain = 0.4f);
        // Report actual output initialization separately from worker startup.
        bool outputReady() const { return initialized.load(); }

        // Starts argWav from the beginning at argVolume (1 = normal), replacing only this slot.
        // Returns an ID to compare with playingId().
        std::uint64_t play(std::shared_ptr<const WavData> argWav, float argVolume, bool argTrackOutput = false, bool argBackground = false);

        // Stops and releases the current line. Returns the ID of the stop request, to compare with
        // appliedId(): playingId() alone may read 0 before an earlier play() was applied.
        std::uint64_t stop();

        // Pauses or resumes the current line.
        void setPaused(bool argPaused);

        // Changes the current line's volume (1 = normal, up to MAX_VOLUME).
        void setVolume(float argVolume);

        // Open mic: scales every line's volume by argFactor (0 to 1, 1 = no duck) from the next tick, while
        // the player may be starting to speak over an NPC. Any thread.
        void setDuck(float argFactor);

        // The speaker holds the microphone token. Background voices continue at reduced volume.
        void setMicrophoneHeld(bool argHeld) { microphoneHeld = argHeld; }
        bool isMicrophoneHeld() const { return microphoneHeld.load(); }

        // The handshake validates this percentage before publishing it to the mixer.
        void setBackgroundVolume(int argPercent) { backgroundGain.store(static_cast<float>(argPercent) / 100.0f); }

        // Moves the current line's source.
        void setPlacement(const AudioPlacement& argPlacement);

        // ID of the line the audio thread is playing, or 0 once it has finished or failed.
        std::uint64_t playingId() const { return playing.load(); }

        // Last line whose entire audio buffer was consumed, never a failed or cancelled line.
        std::uint64_t completedId() const { return completed.load(); }

        // Last tracked line that advanced over nonzero samples under positive gain.
        std::uint64_t outputStartedId() const { return outputStarted.load(); }

        // Last decoded line fully processed without a known error or a muted output.
        std::uint64_t outputCompletedId() const { return outputCompleted.load(); }

        // Seconds of the current line played so far, refreshed every AUDIO_TICK.
        double elapsedSeconds() const { return elapsed.load(); }

        // ID of the last play() or stop() request the audio thread has carried out. IDs only grow, so
        // appliedId() >= stop()'s answer with playingId() == 0 means that stop has silenced the voice.
        std::uint64_t appliedId() const { return applied.load(); }

    private:
        // What callers asked for. Written under the primary mutex by any thread, read by the audio thread.
        struct Desired {
            std::shared_ptr<const WavData> wav;
            std::uint64_t                  lineId = 0;
            bool                           paused = false;
            bool                           trackOutput = false;
            float                          volume = 1.0f;
            bool                           background = false;
            AudioPlacement                 placement;
            bool                           placementChanged = false;
        };

        AudioManager() = default;

        // Audio thread: creates XAudio2, then applies the desired state every AUDIO_TICK forever.
        void run(bool argRecoverOutput);

        std::mutex              mutex;
        std::condition_variable wakeUp;
        Desired                 desired;
        std::uint64_t           nextLineId = 1;
        std::thread             worker;
        std::atomic_bool initialized{false};
        bool                    started = false;
        float                   distanceScaler = 2.0f;
        std::atomic<std::uint64_t> playing{0};
        std::atomic<std::uint64_t> completed{0};
        std::atomic<std::uint64_t> outputStarted{0};
        std::atomic<std::uint64_t> outputCompleted{0};
        std::atomic<std::uint64_t> applied{0};
        std::atomic<double>        elapsed{0.0};
        std::atomic<float>         gameGain{1.0f};
        std::atomic_bool           audibleForeground{false};
        std::atomic<float>         duck{1.0f};
        std::atomic_bool           microphoneHeld{false};
        std::atomic<float>         backgroundGain{0.4f};
    };
}
