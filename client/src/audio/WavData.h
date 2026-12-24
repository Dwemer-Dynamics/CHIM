// A WAV file held in memory: its format, where the samples are, how long it lasts and where it is
// silent. It has no game or audio-device dependency, so it can be parsed on any thread.

#pragma once

#include <cstddef>
#include <cstdint>
#include <memory>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // A stretch of a WAV file quieter than the silence threshold, in seconds from the start.
    struct SilenceSpan {
        double startSeconds = 0;
        double endSeconds = 0;
    };

    // Parsed, read-only WAV data. Shared between the speaker and the audio thread as a
    // shared_ptr<const WavData>, so its bytes live until both are done with them.
    class WavData {
    public:
        // Fraction of full scale below which a 16-bit sample counts as silent.
        static constexpr double SILENCE_THRESHOLD = 0.05;
        // Shortest quiet stretch reported as a silence.
        static constexpr double MIN_SILENCE_SECONDS = 0.15;

        // Parses argBytes as a RIFF/WAVE file by walking its chunks. Returns nullptr and fills argError
        // when the header, the "fmt " chunk or the "data" chunk is missing or out of bounds.
        static std::shared_ptr<const WavData> parse(std::string argBytes, std::string& argError);

        // Raw "fmt " chunk, laid out like WAVEFORMATEX (and WAVEFORMATEXTENSIBLE when longer).
        const std::vector<std::uint8_t>& format() const { return formatChunk; }

        // Pointer to the first sample byte and the number of sample bytes.
        const std::uint8_t* samples() const { return reinterpret_cast<const std::uint8_t*>(bytes.data()) + dataOffset; }
        std::size_t sampleBytes() const { return dataSize; }

        // The whole file as received, header included (Better Facial Animations reads it itself).
        std::string_view fileBytes() const { return bytes; }

        std::uint16_t channels() const { return channelCount; }
        std::uint32_t sampleRate() const { return samplesPerSecond; }
        std::uint16_t bitsPerSample() const { return sampleBits; }

        // Playing time in seconds.
        double durationSeconds() const;

        // True when this range of 16-bit PCM frames contains signal above the silence threshold.
        bool hasSignal(std::size_t argFirstFrame, std::size_t argEndFrame) const;

        // Quiet stretches of at least MIN_SILENCE_SECONDS that start after argSkipSeconds. Only 16-bit
        // PCM is analysed; other formats return no silences, so lip sync simply never pauses.
        std::vector<SilenceSpan> findSilences(double argSkipSeconds) const;

    private:
        WavData() = default;

        std::string               bytes;
        std::vector<std::uint8_t> formatChunk;
        std::size_t               dataOffset = 0;
        std::size_t               dataSize = 0;
        std::uint16_t             formatTag = 0;
        std::uint16_t             channelCount = 0;
        std::uint32_t             samplesPerSecond = 0;
        std::uint32_t             bytesPerSecond = 0;
        std::uint16_t             sampleBits = 0;
    };
}
