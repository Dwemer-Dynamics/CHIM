// AudioManager implementation. Every XAudio2 and X3DAudio call happens in run(), on the audio
// thread, so the old plugin's voice mutex and its try_lock workarounds are not needed.

#include "audio/AudioManager.h"

#include <spdlog/spdlog.h>

#define XAUDIO2_HELPER_FUNCTIONS
#include <objbase.h>
#include <x3daudio.h>
#include <xaudio2.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <vector>

namespace chim {
    namespace {
        // XAudio callbacks record facts only. The audio worker owns all voice calls.
        struct VoiceCompletion final : IXAudio2VoiceCallback {
            std::atomic<bool> ended{false};
            std::atomic<bool> failed{false};

            void STDMETHODCALLTYPE OnVoiceProcessingPassStart(UINT32) override {}
            void STDMETHODCALLTYPE OnVoiceProcessingPassEnd() override {}
            void STDMETHODCALLTYPE OnBufferStart(void*) override {}
            void STDMETHODCALLTYPE OnBufferEnd(void*) override {}
            void STDMETHODCALLTYPE OnLoopEnd(void*) override {}

            // The end-of-stream marker distinguishes a full stream from a flushed buffer.
            void STDMETHODCALLTYPE OnStreamEnd() override { ended = true; }
            void STDMETHODCALLTYPE OnVoiceError(void*, HRESULT) override { failed = true; }
        };

        // A critical engine error disqualifies output for this engine's remaining lifetime.
        struct EngineCompletion final : IXAudio2EngineCallback {
            std::atomic<bool> failed{false};

            void STDMETHODCALLTYPE OnProcessingPassStart() override {}
            void STDMETHODCALLTYPE OnProcessingPassEnd() override {}
            void STDMETHODCALLTYPE OnCriticalError(HRESULT) override { failed = true; }
        };
    }

    AudioManager& AudioManager::get(std::size_t argChannel) {
        // Keep the controls alive until process exit. Channel zero owns the shared device.
        static const auto channels = [] {
            std::array<AudioManager*, OUTPUT_COUNT> result{};
            for (auto& channel : result) {
                channel = new AudioManager();
            }
            return result;
        }();
        return *channels.at(argChannel);
    }

    bool AudioManager::anyPlaying() {
        // The capture thread reads only the mixer’s published playback IDs.
        for (std::size_t i = 0; i < OUTPUT_COUNT; ++i) {
            if (get(i).playingId() != 0) {
                return true;
            }
        }
        return false;
    }

    bool AudioManager::start(float argDistanceScaler, bool argRecoverOutput, float argBackgroundGain) {
        if (this != &get()) {
            return get().start(argDistanceScaler, argRecoverOutput, argBackgroundGain);
        }
        // Only stores settings and starts the thread; the device is opened on the thread itself.
        std::lock_guard lock(get().mutex);
        if (started) {
            return true;
        }
        distanceScaler = argDistanceScaler;
        backgroundGain = std::clamp(argBackgroundGain, 0.01f, 0.6f);
        try {
            worker = std::thread(&AudioManager::run, this, argRecoverOutput);
        } catch (const std::system_error& argError) {
            spdlog::error("audio_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        started = true;
        return true;
    }

    std::uint64_t AudioManager::play(std::shared_ptr<const WavData> argWav, float argVolume, bool argTrackOutput, bool argBackground,
        const AudioPlacement& argPlacement) {
        // A new line ID tells the audio thread to drop the old voice and build a new one.
        std::lock_guard lock(get().mutex);
        desired.wav = std::move(argWav);
        desired.lineId = nextLineId++;
        desired.paused = false;
        desired.trackOutput = argTrackOutput;
        desired.background = argBackground;
        desired.volume = std::clamp(argVolume, 0.0f, MAX_VOLUME);
        desired.placement = argPlacement;
        desired.placementChanged = true;
        get().wakeUp.notify_one();
        return desired.lineId;
    }

    std::uint64_t AudioManager::stop() {
        // An empty line with a new ID releases the voice.
        std::lock_guard lock(get().mutex);
        desired.wav.reset();
        desired.lineId = nextLineId++;
        get().wakeUp.notify_one();
        return desired.lineId;
    }

    void AudioManager::setPaused(bool argPaused) {
        // Applied on the next tick.
        std::lock_guard lock(get().mutex);
        desired.paused = argPaused;
        get().wakeUp.notify_one();
    }

    void AudioManager::setVolume(float argVolume) {
        // Applied on the next tick, after the fade-in if one is running.
        std::lock_guard lock(get().mutex);
        desired.volume = std::clamp(argVolume, 0.0f, MAX_VOLUME);
    }

    void AudioManager::setDuck(float argFactor) {
        get().duck = std::clamp(argFactor, 0.0f, 1.0f);
    }

    void AudioManager::setPlacement(const AudioPlacement& argPlacement) {
        // Only the latest placement matters, so it replaces any one not applied yet.
        std::lock_guard lock(get().mutex);
        desired.placement = argPlacement;
        desired.placementChanged = true;
    }

    void AudioManager::run(bool argRecoverOutput) {
        // Opens the device, then loops for the whole process (sleeping while nothing plays): copy the desired state, rebuild the
        // voice when the line changes, apply pause, volume (with fade-in) and position, and publish
        // the elapsed time. Without a device the loop still runs and reports nothing playing.
        EngineCompletion engineCompletion;
        const HRESULT com = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
        IXAudio2*               engine = nullptr;
        IXAudio2MasteringVoice* master = nullptr;
        bool monitorsErrors = false;
        X3DAUDIO_HANDLE positioner{};
        XAUDIO2_VOICE_DETAILS masterDetails{};
        std::vector<float> matrix;
        // Keep device teardown and creation on this worker, after releasing any source voice.
        const auto closeOutput = [&]() {
            for (std::size_t i = 0; i < OUTPUT_COUNT; ++i) {
                get(i).initialized = false;
            }
            audibleForeground = false;
            if (monitorsErrors) {
                engine->UnregisterForCallbacks(&engineCompletion);
                monitorsErrors = false;
            }
            if (master) {
                master->DestroyVoice();
                master = nullptr;
            }
            if (engine) {
                engine->Release();
                engine = nullptr;
            }
            engineCompletion.failed = false;
        };
        const auto openOutput = [&]() {
            if (FAILED(com) || FAILED(XAudio2Create(&engine)) || FAILED(engine->CreateMasteringVoice(&master))) {
                closeOutput();
                return;
            }
            monitorsErrors = SUCCEEDED(engine->RegisterForCallbacks(&engineCompletion));
            DWORD channelMask = 0;
            master->GetVoiceDetails(&masterDetails);
            master->GetChannelMask(&channelMask);
            X3DAudioInitialize(channelMask, X3DAUDIO_SPEED_OF_SOUND, positioner);
            matrix.resize(masterDetails.InputChannels);
            for (std::size_t i = 0; i < OUTPUT_COUNT; ++i) {
                get(i).initialized = true;
            }
            spdlog::info("audio_started output_channels={} channel_mask={:08X}", masterDetails.InputChannels, channelMask);
        };
        openOutput();
        if (!master) {
            spdlog::error("audio_disabled reason=xaudio2_init_failed");
        }
        constexpr auto RETRY_DELAY = std::chrono::seconds(2);
        auto nextRetry = std::chrono::steady_clock::now() + RETRY_DELAY;

        // Listener and emitter orientation as in the old plugin, whose heading maths SpeakerManager keeps.
        X3DAUDIO_LISTENER listener{};
        listener.OrientFront = {0.0f, -1.0f, 0.0f};
        listener.OrientTop = {0.0f, 0.0f, 1.0f};
        X3DAUDIO_EMITTER emitter{};
        emitter.ChannelCount = 1;
        emitter.OrientFront = {0.0f, 1.0f, 0.0f};
        emitter.OrientTop = {0.0f, 0.0f, 1.0f};
        emitter.InnerRadiusAngle = X3DAUDIO_PI / 4.0f;
        emitter.CurveDistanceScaler = distanceScaler > 0 ? distanceScaler : 1.0f;

        // Keep buffers and callbacks alive independently until their own voice is destroyed.
        struct Playback {
            VoiceCompletion voiceCompletion;
            IXAudio2SourceVoice*           voice = nullptr;
            std::shared_ptr<const WavData> voiceWav;
            std::uint64_t                  voiceId = 0;
            bool                           voicePaused = false;
            bool                           nearby = false;
            float                          appliedVolume = -1.0f;
            float                          muffle = 0.0f;
            std::chrono::steady_clock::time_point filterTime{};
            bool                           outputEligible = false;
            bool                           outputWasNonzero = false;
            bool                           previousGain = false;
            std::uint64_t                  previousSamples = 0;
            std::chrono::steady_clock::time_point voiceStarted = std::chrono::steady_clock::now();
        };
        std::array<Playback, OUTPUT_COUNT> slots{};
        float background = 1.0f;
        std::size_t lastVoices = 0;
        float lastGain = 1.0f;
        auto lastMix = std::chrono::steady_clock::now();
        const auto tick = [&](AudioManager& argSlot, Playback& argPlayback, Desired wanted) {
            auto& [voiceCompletion, voice, voiceWav, voiceId, voicePaused, nearby, appliedVolume, muffle, filterTime, outputEligible,
                   outputWasNonzero, previousGain, previousSamples, voiceStarted] = argPlayback;
            const auto release = [&]() {
                if (voice) {
                    voice->Stop(0);
                    voice->DestroyVoice();
                    voice = nullptr;
                }
                voiceWav.reset();
            };
            // Applies the low-pass filter matching a normalized muffle factor (0 clear to 1 submerged).
            const auto applyMuffleFilter = [&](float argMuffle) {
                const float rate = static_cast<float>(voiceWav->sampleRate());
                const float cutoff = argMuffle <= 0.5f ? std::lerp(rate / 6.0f, 2400.0f, argMuffle * 2.0f)
                                                       : std::lerp(2400.0f, 650.0f, argMuffle * 2.0f - 1.0f);
                const XAUDIO2_FILTER_PARAMETERS filter{LowPassFilter, XAudio2CutoffFrequencyToRadians(cutoff, voiceWav->sampleRate()), 1.0f};
                if (FAILED(voice->SetFilterParameters(&filter))) {
                    spdlog::warn("voice_filter_failed line={}", voiceId);
                }
            };
            // Only mono voices are positioned; other layouts keep XAudio2's default mix.
            const auto applyPlacement = [&](const AudioPlacement& argPlace) {
                if (voiceWav->channels() != 1 || matrix.empty()) {
                    return;
                }
                const bool hasPosition = !argPlace.centered && std::isfinite(argPlace.x) &&
                    std::isfinite(argPlace.y) && std::isfinite(argPlace.z);
                emitter.Position = hasPosition
                    ? X3DAUDIO_VECTOR{argPlace.x / UNITS_PER_METRE, argPlace.y / UNITS_PER_METRE, argPlace.z / UNITS_PER_METRE}
                    : X3DAUDIO_VECTOR{0, 0, 0};
                X3DAUDIO_DSP_SETTINGS dsp{};
                dsp.SrcChannelCount = 1;
                dsp.DstChannelCount = masterDetails.InputChannels;
                dsp.pMatrixCoefficients = matrix.data();
                X3DAudioCalculate(positioner, &listener, &emitter, X3DAUDIO_CALCULATE_MATRIX, &dsp);
                if (distanceScaler <= 0) {
                    // No distance attenuation: keep the direction, scale the loudest channel back to 1.
                    const float loudest = *std::max_element(matrix.begin(), matrix.end());
                    if (loudest > 0.0001f) {
                        for (auto& coefficient : matrix) {
                            coefficient /= loudest;
                        }
                    }
                }
                const HRESULT matrixResult = voice->SetOutputMatrix(master, 1, masterDetails.InputChannels, matrix.data());
                outputEligible = outputEligible && SUCCEEDED(matrixResult) &&
                    std::ranges::any_of(matrix, [](float coefficient) { return std::abs(coefficient) > 0.0001f; });
            };

            if (wanted.lineId != voiceId) {
                release();
                argSlot.playing = 0;
                voiceId = wanted.lineId;
                nearby = wanted.background;
                outputEligible = wanted.trackOutput && monitorsErrors && std::isfinite(wanted.volume) && wanted.volume > 0.0f;
                outputWasNonzero = false;
                previousGain = false;
                previousSamples = 0;
                voiceCompletion.ended = false;
                voiceCompletion.failed = false;
                if (master && wanted.wav) {
                    const auto& format = wanted.wav->format();
                    WAVEFORMATEX header{};
                    std::copy_n(format.data(), std::min(format.size(), sizeof(WAVEFORMATEX)), reinterpret_cast<std::uint8_t*>(&header));
                    const auto* waveFormat = format.size() >= sizeof(WAVEFORMATEX) ? reinterpret_cast<const WAVEFORMATEX*>(format.data()) : &header;
                    if (format.size() < sizeof(WAVEFORMATEX)) {
                        header.cbSize = 0;
                    }
                    XAUDIO2_BUFFER buffer{};
                    buffer.AudioBytes = static_cast<UINT32>(wanted.wav->sampleBytes());
                    buffer.pAudioData = wanted.wav->samples();
                    buffer.Flags = XAUDIO2_END_OF_STREAM;
                    if (SUCCEEDED(engine->CreateSourceVoice(&voice, waveFormat, XAUDIO2_VOICE_USEFILTER, XAUDIO2_DEFAULT_FREQ_RATIO, &voiceCompletion)) &&
                        SUCCEEDED(voice->SubmitSourceBuffer(&buffer)) && SUCCEEDED(voice->SetVolume(0.0f))) {
                        voiceWav = wanted.wav;
                        voicePaused = false;
                        appliedVolume = 0.0f;
                        const float initialMuffle = std::isfinite(wanted.placement.muffle) ? std::clamp(wanted.placement.muffle, 0.0f, 1.0f) : 0.0f;
                        muffle = initialMuffle;
                        filterTime = std::chrono::steady_clock::now();
                        // Apply initial muffle and spatial matrix before starting the voice so the first audible
                        // sample is already positioned and filtered.
                        if (muffle > 0.0f) {
                            applyMuffleFilter(muffle);
                        }
                        applyPlacement(wanted.placement);
                        wanted.placementChanged = false;
                        if (SUCCEEDED(voice->Start(0))) {
                            voiceStarted = std::chrono::steady_clock::now();
                            argSlot.playing = voiceId;
                            argSlot.elapsed = 0.0;
                        } else {
                            spdlog::error("audio_play_failed line={} channels={} rate={}", voiceId, wanted.wav->channels(), wanted.wav->sampleRate());
                            release();
                        }
                    } else {
                        spdlog::error("audio_play_failed line={} channels={} rate={}", voiceId, wanted.wav->channels(), wanted.wav->sampleRate());
                        release();
                    }
                }
                // Published after the voice was rebuilt or released, so a waiting stop sees its result.
                argSlot.applied = voiceId;
            }
            if (!voice) {
                return;
            }

            if (wanted.paused != voicePaused) {
                voicePaused = wanted.paused;
                const HRESULT pauseResult = voicePaused ? voice->Stop(XAUDIO2_PLAY_TAILS) : voice->Start(0);
                outputEligible = outputEligible && SUCCEEDED(pauseResult);
                // The fade-in restarts after a pause, so resuming does not click either.
                voiceStarted = std::chrono::steady_clock::now();
            }

            const auto  sinceStart = std::chrono::steady_clock::now() - voiceStarted;
            const float fade = std::min(1.0f, std::chrono::duration<float>(sinceStart).count() / std::chrono::duration<float>(FADE_IN).count());
            // Ramp over 80 ms, including the return to the transparent filter.
            const auto filterNow = std::chrono::steady_clock::now();
            const float step = std::chrono::duration<float>(filterNow - filterTime).count() / 0.08f;
            filterTime = filterNow;
            const float target = std::isfinite(wanted.placement.muffle) ? std::clamp(wanted.placement.muffle, 0.0f, 1.0f) : 0.0f;
            if (target != muffle) {
                const float next = muffle + std::clamp(target - muffle, -step, step);
                applyMuffleFilter(next);
                muffle = next;
            }
            const float environmentGain = 1.0f - 0.292f * std::min(1.0f, 2.0f * muffle);
            // Open mic retains its original foreground gain. Background priority is applied only once.
            const bool centeredVoice = !nearby && (&argSlot == this || &argSlot == &get(EXTRA_VOICE) || &argSlot == &get(DIARY));
            const float volume = wanted.volume * gameGain.load() * environmentGain * fade * (centeredVoice ? duck.load() : background);
            outputEligible = outputEligible && std::isfinite(wanted.volume) && wanted.volume > 0.0f;
            if (volume != appliedVolume) {
                const HRESULT volumeResult = voice->SetVolume(volume);
                outputEligible = outputEligible && SUCCEEDED(volumeResult);
                if (SUCCEEDED(volumeResult)) {
                    appliedVolume = volume;
                }
            }

            if (wanted.placementChanged) {
                applyPlacement(wanted.placement);
            }

            XAUDIO2_VOICE_STATE state{};
            voice->GetState(&state);
            // The stream counter may reset at end-of-stream. Qualify only signal observed
            // advancing under gain during a preceding sample interval.
            if (previousGain && !voicePaused && state.SamplesPlayed > previousSamples) {
                if (!outputWasNonzero && voiceWav->hasSignal(previousSamples, state.SamplesPlayed)) {
                    outputWasNonzero = true;
                    argSlot.outputStarted = voiceId;
                }
            }
            previousGain = !voicePaused && appliedVolume > 0.0f && outputEligible;
            previousSamples = state.SamplesPlayed;
            if (state.BuffersQueued == 0) {
                argSlot.elapsed = voiceWav->durationSeconds();
                argSlot.completed = voiceId;
                const bool finished = voiceCompletion.ended.load();
                release();
                std::lock_guard lock(get().mutex);
                if (finished && outputEligible && outputWasNonzero && !voiceCompletion.failed && !engineCompletion.failed &&
                    argSlot.desired.lineId == voiceId && argSlot.desired.volume > 0.0f) {
                    argSlot.outputCompleted = voiceId;
                }
                // Observers of silence must already see this line's final output proof.
                argSlot.playing = 0;
            } else {
                argSlot.elapsed = static_cast<double>(state.SamplesPlayed) / voiceWav->sampleRate();
            }
        };

        while (true) {
            if (argRecoverOutput && engineCompletion.failed) {
                // Consume interrupted IDs and destroy every source before replacing the device.
                for (std::size_t i = 0; i < slots.size(); ++i) {
                    auto& slot = slots[i];
                    if (slot.voice) {
                        slot.voice->DestroyVoice();
                        slot.voice = nullptr;
                    }
                    slot.voiceWav.reset();
                    get(i).playing = 0;
                }
                closeOutput();
                spdlog::warn("audio_output_lost");
            }
            if (argRecoverOutput && !master && std::chrono::steady_clock::now() >= nextRetry) {
                openOutput();
                nextRetry = std::chrono::steady_clock::now() + RETRY_DELAY;
            }
            std::array<Desired, OUTPUT_COUNT> lines{};
            {
                std::unique_lock lock(mutex);
                const auto changed = [&]() {
                    for (std::size_t i = 0; i < slots.size(); ++i) {
                        if (get(i).desired.lineId != slots[i].voiceId) {
                            return true;
                        }
                    }
                    return false;
                };
                if (std::any_of(slots.begin(), slots.end(), [](const Playback& slot) { return slot.voice != nullptr; })) {
                    wakeUp.wait_for(lock, AUDIO_TICK, changed);
                } else if (argRecoverOutput) {
                    wakeUp.wait_until(lock, master ? std::chrono::steady_clock::now() + RETRY_DELAY : nextRetry, changed);
                } else {
                    wakeUp.wait(lock, changed);
                }
                if (argRecoverOutput && engineCompletion.failed) {
                    audibleForeground = false;
                    continue;
                }
                for (std::size_t i = 0; i < slots.size(); ++i) {
                    lines[i] = get(i).desired;
                    get(i).desired.placementChanged = false;
                }
            }
            tick(get(), slots[0], std::move(lines[0]));
            const auto now = std::chrono::steady_clock::now();
            const float step = std::chrono::duration<float>(now - lastMix).count() / 0.08f;
            lastMix = now;
            const bool foreground = (slots[0].voice && !slots[0].voicePaused) ||
                (slots[EXTRA_VOICE].voice && !slots[EXTRA_VOICE].nearby && !slots[EXTRA_VOICE].voicePaused);
            const bool priority = microphoneHeld.load() || duck.load() < 1.0f || foreground;
            const float target = priority ? backgroundGain.load() : 1.0f;
            background += std::clamp(target - background, -step, step);
            for (std::size_t i = 1; i < slots.size(); ++i) {
                tick(get(i), slots[i], std::move(lines[i]));
            }
            // A muted or paused line must not lower the game's music.
            audibleForeground = std::ranges::any_of(slots, [](const Playback& slot) {
                return slot.voice && !slot.nearby && !slot.voicePaused && slot.appliedVolume > 0.0f;
            });
            const auto voices = static_cast<std::size_t>(std::ranges::count_if(slots, [](const auto& slot) {
                return slot.voice && !slot.voicePaused;
            }));
            if ((voices > 1 || lastVoices > 1 || (voices && !slots[0].voice)) &&
                (voices != lastVoices || (background == target && lastGain != target))) {
                spdlog::info("multichat_mix voices={} foreground={} background_gain={:.2f}", voices,
                    foreground, background);
                lastGain = background;
            }
            lastVoices = voices;
        }
    }
}
