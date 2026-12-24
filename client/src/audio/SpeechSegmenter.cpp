// SpeechSegmenter implementation. Frames are 20 ms. The noise floor is a minimum statistic: the quietest
// frame of the last FLOOR_WINDOW_FRAMES, reached at once downwards and smoothly upwards. Speech has quiet
// gaps between syllables, so the floor stays on the background noise while the player talks, while a
// steady sound (a fan, music, a hum) lifts the floor within two seconds and stops counting as speech.
// libfvad runs in mode 2 (aggressive) and in mode 3 for the strict onset; it calls broadband noise and
// pure tones voiced, which the floor and the steadiness check take care of.

#include "audio/SpeechSegmenter.h"

#include <fvad.h>

#include <algorithm>
#include <cmath>
#include <cstdlib>

namespace chim {
    namespace {
        // Frames the floor's minimum is taken over (2 s), and how far per frame the floor rises towards it.
        constexpr std::size_t FLOOR_WINDOW_FRAMES = 100;
        constexpr float       FLOOR_RISE = 0.10f;
        // An utterance whose speech frames vary less than this (dB, standard deviation) is a steady sound, not speech.
        constexpr double      STEADY_SOUND_DB = 1.5;
        constexpr float FLOOR_MIN = -90.0f;
        constexpr float FLOOR_MAX = -25.0f;
        // Automatic margin without calibration, and its bounds with calibration.
        constexpr float AUTO_MARGIN = 10.0f;
        constexpr float AUTO_MARGIN_MIN = 6.0f;
        constexpr float AUTO_MARGIN_MAX = 25.0f;
        // Quiet kept at the end of an utterance; the rest of the end delay is trimmed.
        constexpr int   TAIL_KEPT_MS = 200;
        constexpr int   VAD_MODE = 2;
        constexpr int   VAD_STRICT_MODE = 3;

        int clampInt(int argValue, int argLow, int argHigh) { return (std::max)(argLow, (std::min)(argHigh, argValue)); }
    }

    SpeechSegmenter::SpeechSegmenter() : vad(fvad_new()) {
        if (vad) {
            fvad_set_sample_rate(vad, static_cast<int>(SAMPLE_RATE));
            fvad_set_mode(vad, VAD_MODE);
        }
        pending.reserve(FRAME_SAMPLES);
    }

    SpeechSegmenter::~SpeechSegmenter() {
        if (vad) {
            fvad_free(vad);
        }
    }

    void SpeechSegmenter::configure(const SegmenterSettings& argSettings) {
        settings = argSettings;
        settings.endDelayMs = clampInt(settings.endDelayMs, 300, 3000);
        settings.minSpeechMs = clampInt(settings.minSpeechMs, 200, 2000);
        if (settings.marginDb) {
            settings.marginDb = clampInt(*settings.marginDb, 3, 30);
        }
        settings.onsetMs = clampInt(settings.onsetMs, FRAME_MS, 1000);
        settings.strictOnsetMs = clampInt(settings.strictOnsetMs, settings.onsetMs, 2000);
        settings.maxUtteranceMs = clampInt(settings.maxUtteranceMs, 1000, 15000);
        settings.prerollMs = clampInt(settings.prerollMs, 0, 1000);
        if (!floorKnown && settings.noiseFloorDbfs) {
            floor = std::clamp(*settings.noiseFloorDbfs, FLOOR_MIN, FLOOR_MAX);
            floorKnown = true;
        }
    }

    void SpeechSegmenter::reset() {
        state = State::IDLE;
        pending.clear();
        preroll.clear();
        current = {};
        speechDbSum = 0;
        speechDbSquares = 0;
        candidateFrames = 0;
        candidateSpeechFrames = 0;
        silenceMs = 0;
        if (vad) {
            fvad_reset(vad);
            fvad_set_sample_rate(vad, static_cast<int>(SAMPLE_RATE));
            fvad_set_mode(vad, VAD_MODE);
        }
    }

    float SpeechSegmenter::marginDb() const {
        if (settings.marginDb) {
            return static_cast<float>(*settings.marginDb);
        }
        if (settings.noiseFloorDbfs && settings.speechLevelDbfs && *settings.speechLevelDbfs > *settings.noiseFloorDbfs) {
            return std::clamp((*settings.speechLevelDbfs - *settings.noiseFloorDbfs) * 0.5f, AUTO_MARGIN_MIN, AUTO_MARGIN_MAX);
        }
        return AUTO_MARGIN;
    }

    float SpeechSegmenter::dbfs(const std::int16_t* argSamples, std::size_t argCount) {
        if (argCount == 0) {
            return SILENCE_DBFS;
        }
        double sum = 0;
        for (std::size_t index = 0; index < argCount; ++index) {
            const double sample = argSamples[index];
            sum += sample * sample;
        }
        const double rms = std::sqrt(sum / static_cast<double>(argCount));
        return rms < 1.0 ? SILENCE_DBFS : static_cast<float>(20.0 * std::log10(rms / 32768.0));
    }

    void SpeechSegmenter::push(const std::int16_t* argSamples, std::size_t argCount, bool argGated, bool argStrict) {
        for (std::size_t index = 0; index < argCount; ++index) {
            pending.push_back(argSamples[index]);
            if (pending.size() == FRAME_SAMPLES) {
                processFrame(pending.data(), argGated, argStrict);
                pending.clear();
            }
        }
    }

    void SpeechSegmenter::processFrame(const std::int16_t* argFrame, bool argGated, bool argStrict) {
        const float level = dbfs(argFrame, FRAME_SAMPLES);
        lastLevel = level;
        const bool strict = argStrict && state != State::ACTIVE;
        bool       voiced = true;
        if (vad) {
            fvad_set_mode(vad, strict ? VAD_STRICT_MODE : VAD_MODE);
            voiced = fvad_process(vad, argFrame, FRAME_SAMPLES) == 1;
        }
        if (!floorKnown) {
            floor = std::clamp(level, FLOOR_MIN, FLOOR_MAX);
            floorKnown = true;
        }
        // Gated and strict frames (an NPC is speaking, or listening is paused) never move the floor.
        if (!argGated && !argStrict) {
            levels.push_back(level);
            if (levels.size() > FLOOR_WINDOW_FRAMES) {
                levels.pop_front();
            }
            const float quietest = std::clamp(*std::min_element(levels.begin(), levels.end()), FLOOR_MIN, FLOOR_MAX);
            floor = quietest < floor ? quietest : floor + FLOOR_RISE * (quietest - floor);
        }
        const float margin = marginDb() + (strict ? static_cast<float>(settings.strictExtraMarginDb) : 0.0f);
        const bool  speech = voiced && level >= floor + margin;

        const auto prerollFrames = static_cast<std::size_t>(settings.prerollMs / FRAME_MS);
        const int  onsetFrames = (strict ? settings.strictOnsetMs : settings.onsetMs) / FRAME_MS;

        if (state != State::ACTIVE) {
            preroll.emplace_back(argFrame, argFrame + FRAME_SAMPLES);
            // Room for the pre-roll and a whole onset window, so the onset's own frames are kept too.
            while (preroll.size() > prerollFrames + static_cast<std::size_t>(2 * (settings.strictOnsetMs / FRAME_MS))) {
                preroll.pop_front();
            }
        }

        switch (state) {
            case State::IDLE:
                if (argGated || !speech) {
                    return;
                }
                state = State::CANDIDATE;
                candidateFrames = 1;
                candidateSpeechFrames = 1;
                speechDbSum = level;
                speechDbSquares = static_cast<double>(level) * level;
                break;
            case State::CANDIDATE:
                if (argGated) {
                    state = State::IDLE;
                    return;
                }
                ++candidateFrames;
                if (speech) {
                    ++candidateSpeechFrames;
                    speechDbSum += level;
                    speechDbSquares += static_cast<double>(level) * level;
                }
                break;
            case State::ACTIVE: {
                current.samples.insert(current.samples.end(), argFrame, argFrame + FRAME_SAMPLES);
                if (speech) {
                    current.speechMs += FRAME_MS;
                    speechDbSum += level;
                    speechDbSquares += static_cast<double>(level) * level;
                    silenceMs = 0;
                } else {
                    silenceMs += FRAME_MS;
                }
                const auto lengthMs = static_cast<int>(current.samples.size() * 1000 / SAMPLE_RATE);
                if (lengthMs >= settings.maxUtteranceMs) {
                    finish(true);
                } else if (silenceMs >= settings.endDelayMs) {
                    finish(false);
                }
                return;
            }
        }

        if (candidateSpeechFrames >= onsetFrames) {
            // The utterance starts with the pre-roll before the first candidate frame.
            const std::size_t keep = (std::min)(preroll.size(), prerollFrames + static_cast<std::size_t>(candidateFrames));
            current = {};
            current.samples.reserve(static_cast<std::size_t>(settings.maxUtteranceMs) * SAMPLE_RATE / 1000);
            for (auto frame = preroll.end() - static_cast<std::ptrdiff_t>(keep); frame != preroll.end(); ++frame) {
                current.samples.insert(current.samples.end(), frame->begin(), frame->end());
            }
            preroll.clear();
            current.speechMs = candidateSpeechFrames * FRAME_MS;
            silenceMs = 0;
            state = State::ACTIVE;
            events.push_back(Event::ONSET);
        } else if (candidateFrames >= 2 * onsetFrames) {
            state = State::IDLE;
        }
    }

    void SpeechSegmenter::finish(bool argReachedLimit) {
        auto utterance = std::move(current);
        current = {};
        state = State::IDLE;
        candidateFrames = 0;
        candidateSpeechFrames = 0;
        const int    speechFrames = utterance.speechMs / FRAME_MS;
        const double mean = speechFrames > 0 ? speechDbSum / speechFrames : 0.0;
        const double spread = speechFrames > 1 ? std::sqrt((std::max)(0.0, speechDbSquares / speechFrames - mean * mean)) : 0.0;
        if (utterance.speechMs < settings.minSpeechMs || spread < STEADY_SOUND_DB) {
            events.push_back(Event::DISCARDED);
            silenceMs = 0;
            speechDbSum = 0;
            speechDbSquares = 0;
            return;
        }
        // Keep only TAIL_KEPT_MS of the quiet that ended it.
        const int trimMs = argReachedLimit ? 0 : (std::max)(0, silenceMs - TAIL_KEPT_MS);
        const auto trimSamples = (std::min)(utterance.samples.size(), static_cast<std::size_t>(trimMs) * SAMPLE_RATE / 1000);
        utterance.samples.resize(utterance.samples.size() - trimSamples);
        for (const auto sample : utterance.samples) {
            utterance.peak = (std::max)(utterance.peak, sample == INT16_MIN ? 32767 : std::abs(static_cast<int>(sample)));
        }
        utterance.speechDbfs = speechFrames > 0 ? static_cast<float>(speechDbSum / speechFrames) : SILENCE_DBFS;
        utterance.reachedLimit = argReachedLimit;
        silenceMs = 0;
        speechDbSum = 0;
        speechDbSquares = 0;
        finished = std::move(utterance);
        events.push_back(Event::UTTERANCE);
    }

    SpeechSegmenter::Event SpeechSegmenter::takeEvent() {
        if (events.empty()) {
            return Event::NONE;
        }
        const auto event = events.front();
        events.pop_front();
        return event;
    }

    std::optional<SegmentedUtterance> SpeechSegmenter::takeUtterance() {
        auto utterance = std::move(finished);
        finished.reset();
        return utterance;
    }
}
