// Records the player's voice from the default Windows microphone, or one chosen by its endpoint ID,
// (WASAPI shared mode) as a 16 kHz mono 16-bit WAV, for push-to-talk, or streams it continuously for
// open mic. No game or network code: the caller decides which device, when to stop and what to do with
// the recording.

#pragma once

#include <chrono>
#include <cstdint>
#include <functional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // One finished recording. wav is empty when nothing was kept (discarded, failed or at the limit).
    struct MicrophoneTake {
        // Complete RIFF/WAVE file: 44-byte header, then the samples.
        std::string wav;
        double      seconds = 0;
        // Loudest sample, 0 to 32767, so the caller can tell silence from speech without decoding wav.
        int         peak = 0;
        // True when the recording reached argMaxLength before the caller finished it.
        bool        reachedLimit = false;
        // True when the caller asked to drop the recording.
        bool        discarded = false;
        // Reason the microphone could not record, in words the player understands; empty on success.
        std::string error;
    };

    // One active recording device, for the in-game microphone picker.
    struct MicrophoneDevice {
        // Endpoint ID exactly as Windows reports it, in UTF-8.
        std::string id;
        // Friendly name, such as "Microphone (USB Audio)"; empty when Windows does not report it.
        std::string name;
        bool        isDefault = false;
    };

    // Stateless recorder. Each call opens the microphone, records, and closes it again, so nothing is
    // held between calls and no thread is owned here.
    class Microphone {
    public:
        static constexpr std::uint32_t SAMPLE_RATE = 16000;
        static constexpr std::uint16_t CHANNELS = 1;
        static constexpr std::uint16_t BITS_PER_SAMPLE = 16;
        static constexpr std::size_t   WAV_HEADER_BYTES = 44;
        // How often the device buffer is emptied and the caller asked whether to continue.
        static constexpr auto POLL_INTERVAL = std::chrono::milliseconds(10);
        // Shared-mode device buffer; several polls long, so a late poll loses nothing.
        static constexpr auto DEVICE_BUFFER = std::chrono::milliseconds(200);

        // What the caller wants after each poll.
        enum class Control { KEEP_RECORDING, FINISH, DISCARD };

        // Records until argControl answers FINISH or DISCARD, or argMaxLength is reached. Blocks the
        // calling thread for the whole recording, so call it from a worker, never the game thread.
        // argControl runs on the calling thread about every POLL_INTERVAL and must be quick.
        // argDeviceId is a Windows endpoint ID in UTF-8, used exactly as given; empty records from the
        // current default recording device. A given device that cannot be used fails the take; another
        // device is never used instead. argSamples receives new PCM valid only during that call.
        static MicrophoneTake record(const std::string& argDeviceId, const std::function<Control()>& argControl, std::chrono::milliseconds argMaxLength,
            const std::function<void(std::string_view)>& argSamples = {});

        // Logs every active recording device (friendly name and the endpoint ID to copy into the
        // settings), which one is the Windows default, and whether argSelectedId is among them. Only
        // reads the device list; nothing is opened or recorded. Blocks briefly, so call it from a
        // worker, never the game thread. Every failure is logged here and never reaches the caller.
        static void logCaptureDevices(const std::string& argSelectedId) noexcept;

        // Lists the active recording devices, the Windows default first. Only reads the device list.
        // Blocks briefly, so call it from a worker. Empty when the list cannot be read (logged here).
        static std::vector<MicrophoneDevice> listCaptureDevices() noexcept;

        // Open mic: opens the device once (same choice and refusal rules as record()) and calls argSink with
        // every block of new samples (16 kHz mono 16-bit) about every POLL_INTERVAL, until argKeepGoing
        // returns false. Blocks the calling thread the whole time, so call it from a worker. Both callbacks
        // run on the calling thread and must be quick. Returns empty after a requested stop, or the reason
        // the microphone could not be opened or stopped working, in words the player understands.
        static std::string stream(const std::string& argDeviceId, const std::function<void(const std::int16_t*, std::size_t)>& argSink,
            const std::function<bool()>& argKeepGoing, bool argFollowDefault = false);

        // Builds the WAV file for argSamples (16 kHz mono 16-bit little-endian PCM), the exact layout the
        // server's speech route accepts.
        static std::string wavFile(const std::string& argSamples);
    };
}
