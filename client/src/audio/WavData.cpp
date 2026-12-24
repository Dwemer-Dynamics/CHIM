// WAV parsing and silence detection. See WavData.h.

#include "audio/WavData.h"

#include <algorithm>
#include <cmath>
#include <cstdlib>
#include <cstring>

namespace chim {
    namespace {
        // Little-endian reads from an unaligned byte buffer.
        std::uint16_t read16(const std::uint8_t* argData) {
            return static_cast<std::uint16_t>(argData[0] | (argData[1] << 8));
        }

        std::uint32_t read32(const std::uint8_t* argData) {
            return static_cast<std::uint32_t>(argData[0] | (argData[1] << 8) | (argData[2] << 16) | (static_cast<std::uint32_t>(argData[3]) << 24));
        }

        constexpr std::uint16_t PCM_FORMAT = 1;
        constexpr std::size_t   RIFF_HEADER_SIZE = 12;
        constexpr std::size_t   CHUNK_HEADER_SIZE = 8;
        constexpr std::size_t   MIN_FORMAT_SIZE = 16;
    }

    std::shared_ptr<const WavData> WavData::parse(std::string argBytes, std::string& argError) {
        // Chunks are walked one by one instead of assuming fixed offsets, because TTS engines add
        // LIST or fact chunks before "data". Every chunk is bounds-checked against the buffer.
        std::shared_ptr<WavData> wav(new WavData());
        wav->bytes = std::move(argBytes);
        const auto* data = reinterpret_cast<const std::uint8_t*>(wav->bytes.data());
        const auto  size = wav->bytes.size();
        if (size < RIFF_HEADER_SIZE || std::memcmp(data, "RIFF", 4) != 0 || std::memcmp(data + 8, "WAVE", 4) != 0) {
            argError = "not_a_riff_wave_file";
            return nullptr;
        }

        bool        hasFormat = false;
        bool        hasData = false;
        std::size_t offset = RIFF_HEADER_SIZE;
        while (offset + CHUNK_HEADER_SIZE <= size) {
            const auto* chunk = data + offset;
            const auto  chunkSize = static_cast<std::size_t>(read32(chunk + 4));
            const auto  body = offset + CHUNK_HEADER_SIZE;
            if (body + chunkSize > size) {
                argError = "chunk_out_of_bounds";
                return nullptr;
            }
            if (std::memcmp(chunk, "fmt ", 4) == 0 && chunkSize >= MIN_FORMAT_SIZE) {
                wav->formatChunk.assign(data + body, data + body + chunkSize);
                wav->formatTag = read16(data + body);
                wav->channelCount = read16(data + body + 2);
                wav->samplesPerSecond = read32(data + body + 4);
                wav->bytesPerSecond = read32(data + body + 8);
                wav->sampleBits = read16(data + body + 14);
                hasFormat = true;
            } else if (std::memcmp(chunk, "data", 4) == 0) {
                wav->dataOffset = body;
                wav->dataSize = chunkSize;
                hasData = true;
            }
            // Chunks are padded to an even size.
            offset = body + chunkSize + (chunkSize % 2);
        }

        if (!hasFormat || !hasData || wav->dataSize == 0 || wav->channelCount == 0 || wav->samplesPerSecond == 0) {
            argError = "missing_fmt_or_data_chunk";
            return nullptr;
        }
        if (wav->bytesPerSecond == 0) {
            wav->bytesPerSecond = wav->samplesPerSecond * wav->channelCount * (wav->sampleBits / 8);
        }
        return wav;
    }

    double WavData::durationSeconds() const {
        // The data chunk length over the byte rate; 0 when the rate is unknown.
        return bytesPerSecond ? static_cast<double>(dataSize) / bytesPerSecond : 0.0;
    }

    bool WavData::hasSignal(std::size_t argFirstFrame, std::size_t argEndFrame) const {
        // Unknown sample layouts keep ordinary playback but cannot qualify a Rechat receipt.
        if (formatTag != PCM_FORMAT || sampleBits != 16) {
            return false;
        }
        const auto frames = dataSize / sizeof(std::int16_t) / channelCount;
        const auto end = std::min(argEndFrame, frames) * channelCount;
        const auto threshold = static_cast<int>(SILENCE_THRESHOLD * 32767);
        for (std::size_t sample = std::min(argFirstFrame, frames) * channelCount; sample < end; ++sample) {
            if (std::abs(static_cast<std::int16_t>(read16(samples() + sample * sizeof(std::int16_t)))) >= threshold) {
                return true;
            }
        }
        return false;
    }

    std::vector<SilenceSpan> WavData::findSilences(double argSkipSeconds) const {
        // A frame is silent when any of its channels is below the threshold, as the old plugin did.
        // Stretches starting within argSkipSeconds (the pre-clip) are ignored: they are the
        // lead-in, not a pause in the speech.
        std::vector<SilenceSpan> silences;
        if (formatTag != PCM_FORMAT || sampleBits != 16) {
            return silences;
        }
        const auto* samples16 = reinterpret_cast<const std::int16_t*>(samples());
        const auto  frames = dataSize / sizeof(std::int16_t) / channelCount;
        const auto  threshold = static_cast<int>(SILENCE_THRESHOLD * 32767);

        bool        inSilence = false;
        std::size_t silenceStart = 0;
        const auto  close = [&](std::size_t argEnd) {
            const double start = static_cast<double>(silenceStart) / samplesPerSecond;
            const double end = static_cast<double>(argEnd) / samplesPerSecond;
            if (end - start >= MIN_SILENCE_SECONDS && start > argSkipSeconds) {
                silences.push_back({start, end});
            }
        };
        for (std::size_t frame = 0; frame < frames; ++frame) {
            bool silent = false;
            for (std::uint16_t channel = 0; channel < channelCount; ++channel) {
                if (std::abs(samples16[frame * channelCount + channel]) < threshold) {
                    silent = true;
                    break;
                }
            }
            if (silent && !inSilence) {
                inSilence = true;
                silenceStart = frame;
            } else if (!silent && inSilence) {
                inSilence = false;
                close(frame);
            }
        }
        if (inSilence) {
            close(frames);
        }
        return silences;
    }
}
