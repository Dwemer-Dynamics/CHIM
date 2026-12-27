// Cuts a continuous 16 kHz mono 16-bit microphone stream into utterances for open mic: where speech
// starts (onset) and where it ends (after a quiet delay), keeping a short pre-roll so the first word is
// not clipped. A frame is speech when it is louder than the tracked background noise by a margin AND the
// WebRTC voice activity detector (libfvad) calls it speech; an utterance whose level barely varies (a hum,
// a tone, a fan) is dropped, so steady noise, music and most game sounds are not sent. Pure audio: no game, network or thread code; the caller feeds samples and
// reads the results on its own thread.

#pragma once

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <optional>
#include <vector>

struct Fvad;

namespace chim {
    // How speech is detected and cut. Values outside the documented ranges are clamped by configure().
    struct SegmenterSettings {
        // Quiet after the last speech frame that ends the utterance (300 to 3000 ms).
        int                  endDelayMs = 800;
        // An utterance with less speech than this is discarded (200 to 2000 ms).
        int                  minSpeechMs = 400;
        // dB above the noise floor that counts as speech (3 to 30); empty is automatic.
        std::optional<int>   marginDb;
        // Calibrated levels in dBFS; empty until calibrated.
        std::optional<float> noiseFloorDbfs;
        std::optional<float> speechLevelDbfs;
        // Speech needed within twice this time to start an utterance.
        int                  onsetMs = 200;
        // Stricter onset used while an NPC is speaking and barge-in is allowed: more speech and a higher margin.
        int                  strictOnsetMs = 400;
        int                  strictExtraMarginDb = 6;
        // An utterance is ended (and kept) at this length; the server takes at most 30 s.
        int                  maxUtteranceMs = 30000;
        // Audio kept from before the onset.
        int                  prerollMs = 400;
    };

    // One finished utterance.
    struct SegmentedUtterance {
        std::vector<std::int16_t> samples;
        // Speech frames inside it, in milliseconds.
        int                       speechMs = 0;
        // Mean level of its speech frames, in dBFS.
        float                     speechDbfs = -120.0f;
        // Loudest sample, 0 to 32767.
        int                       peak = 0;
        // True when it was ended by maxUtteranceMs rather than by quiet.
        bool                      reachedLimit = false;
    };

    class SpeechSegmenter {
    public:
        static constexpr std::uint32_t SAMPLE_RATE = 16000;
        // 20 ms, a frame size libfvad accepts at 16 kHz.
        static constexpr std::size_t   FRAME_SAMPLES = 320;
        static constexpr int           FRAME_MS = 20;
        static constexpr float         SILENCE_DBFS = -120.0f;

        // What happened to the utterance in progress, read once with takeEvent().
        enum class Event { NONE, ONSET, UTTERANCE, DISCARDED };

        SpeechSegmenter();
        ~SpeechSegmenter();
        SpeechSegmenter(const SpeechSegmenter&) = delete;
        SpeechSegmenter& operator=(const SpeechSegmenter&) = delete;

        // Applies new settings; an utterance in progress keeps going under them.
        void configure(const SegmenterSettings& argSettings);

        // Drops any utterance in progress and the pre-roll; the noise floor is kept.
        void reset();

        // Feeds argCount samples. argGated: no new utterance may start (an NPC is speaking and barge-in is
        // off, a menu is open, the mic is paused). argStrict: an NPC is speaking and barge-in is on, so the
        // stricter onset applies. Neither kind of frame updates the floor, so NPC voices never raise it. An
        // utterance already started continues in both cases.
        void push(const std::int16_t* argSamples, std::size_t argCount, bool argGated, bool argStrict);

        // The oldest event not yet read, or NONE. After UTTERANCE, takeUtterance() returns it.
        Event takeEvent();

        // The utterance announced by the last UTTERANCE event, once.
        std::optional<SegmentedUtterance> takeUtterance();

        // True between ONSET and the end of that utterance.
        bool active() const { return state == State::ACTIVE; }

        // True while speech has started but is not yet confirmed as an onset.
        bool candidate() const { return state == State::CANDIDATE; }

        // Level of the last frame and the tracked noise floor, in dBFS, for calibration and the HUD.
        float levelDbfs() const { return lastLevel; }
        float noiseFloorDbfs() const { return floor; }

        // The margin in use now, in dB, after the automatic rule.
        float marginDb() const;

        // RMS level of argCount samples in dBFS (SILENCE_DBFS for digital silence).
        static float dbfs(const std::int16_t* argSamples, std::size_t argCount);

    private:
        enum class State { IDLE, CANDIDATE, ACTIVE };

        void processFrame(const std::int16_t* argFrame, bool argGated, bool argStrict);
        void finish(bool argReachedLimit);

        SegmenterSettings settings;
        Fvad*             vad = nullptr;
        State             state = State::IDLE;
        // Partial frame carried to the next push().
        std::vector<std::int16_t> pending;
        // Pre-roll frames while IDLE or CANDIDATE.
        std::deque<std::vector<std::int16_t>> preroll;
        // The utterance being recorded.
        SegmentedUtterance current;
        double             speechDbSum = 0;
        double             speechDbSquares = 0;
        // Levels of the last ungated frames, for the floor's minimum.
        std::deque<float>  levels;
        int                candidateFrames = 0;
        int                candidateSpeechFrames = 0;
        int                silenceMs = 0;
        float              floor = -60.0f;
        bool               floorKnown = false;
        float              lastLevel = SILENCE_DBFS;
        std::deque<Event>  events;
        std::optional<SegmentedUtterance> finished;
    };
}
