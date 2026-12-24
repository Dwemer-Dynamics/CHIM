// Microphone implementation. WASAPI runs in shared mode with Windows converting the device format
// (AUTOCONVERTPCM), so any microphone arrives as 16 kHz mono 16-bit; only the Windows SDK is used.
// A device chosen by ID is looked up exactly as given and never replaced by another device.

#include "audio/Microphone.h"

#include <spdlog/spdlog.h>

#include <Windows.h>
#include <audioclient.h>
#include <mmdeviceapi.h>
#include <wrl/client.h>
// initguid.h first makes this file define PKEY_Device_FriendlyName instead of only declaring it.
#include <initguid.h>
#include <functiondiscoverykeys_devpkey.h>

#include <algorithm>
#include <cstdlib>
#include <cstring>
#include <format>
#include <limits>
#include <memory>
#include <optional>
#include <thread>
#include <vector>

namespace chim {
    namespace {
        using Microsoft::WRL::ComPtr;

        // Initializes COM on the recording thread for one take and undoes it when the take ends.
        class ComScope {
        public:
            // Multithreaded apartment: the recording thread has no window or message loop.
            ComScope() : result(CoInitializeEx(nullptr, COINIT_MULTITHREADED)) {}

            // Only a successful CoInitializeEx is paired with CoUninitialize.
            ~ComScope() {
                if (SUCCEEDED(result)) {
                    CoUninitialize();
                }
            }

            ComScope(const ComScope&) = delete;
            ComScope& operator=(const ComScope&) = delete;

            // A thread that already uses COM in the other mode can still use WASAPI.
            bool usable() const { return SUCCEEDED(result) || result == RPC_E_CHANGED_MODE; }

        private:
            HRESULT result;
        };

        // Stops the capture stream exactly once: explicitly when a take ends normally, so its result
        // can be checked, otherwise on the way out of record(). The COM objects release themselves.
        class StopOnExit {
        public:
            // Keeps the started client; it outlives this guard in record().
            explicit StopOnExit(IAudioClient* argClient) : client(argClient) {}

            // Fallback for exits that return no audio (failure, discard), so the result is not needed.
            ~StopOnExit() {
                if (!stopped) {
                    client->Stop();
                }
            }

            StopOnExit(const StopOnExit&) = delete;
            StopOnExit& operator=(const StopOnExit&) = delete;

            // Stops the stream now and returns Windows' answer; the destructor then does nothing.
            HRESULT stop() {
                stopped = true;
                return client->Stop();
            }

        private:
            IAudioClient* client;
            bool          stopped = false;
        };

        // Log names of the two ways a device is chosen.
        constexpr auto ROLE_CONFIGURED = "configured";
        constexpr auto ROLE_DEFAULT = "default_capture_console";
        // Shown when the device set in chim.ini cannot be used; the log has the details.
        constexpr auto CONFIGURED_DEVICE_PROBLEM = "The microphone in chim.ini ([Voice] MicrophoneDeviceId) cannot be used; see the CHIM log.";

        // The reason a WASAPI call failed, in words the player can act on.
        std::string describe(HRESULT argResult) {
            if (argResult == E_ACCESSDENIED) {
                return "Windows blocks microphone access (Settings > Privacy > Microphone).";
            }
            if (argResult == HRESULT_FROM_WIN32(ERROR_NOT_FOUND) || argResult == AUDCLNT_E_DEVICE_INVALIDATED) {
                return "No microphone is connected.";
            }
            if (argResult == AUDCLNT_E_DEVICE_IN_USE) {
                return "Another program is using the microphone.";
            }
            return "The microphone could not be opened.";
        }

        // argText (UTF-16 from Windows) as UTF-8; empty when it cannot be converted.
        std::string toUtf8(const wchar_t* argText) {
            const int bytes = argText ? WideCharToMultiByte(CP_UTF8, 0, argText, -1, nullptr, 0, nullptr, nullptr) : 0;
            if (bytes <= 1) {
                return {};
            }
            std::string text(static_cast<std::size_t>(bytes), '\0');
            WideCharToMultiByte(CP_UTF8, 0, argText, -1, text.data(), bytes, nullptr, nullptr);
            text.resize(static_cast<std::size_t>(bytes - 1));
            return text;
        }

        // argText (UTF-8 from the settings) as UTF-16 for Windows. Strict: a byte sequence that is not
        // valid UTF-8 gives nothing instead of being replaced. The caller rejects NUL bytes first.
        std::optional<std::wstring> toUtf16(const std::string& argText) {
            if (argText.empty() || argText.size() > static_cast<std::size_t>((std::numeric_limits<int>::max)())) {
                return std::nullopt;
            }
            const auto bytes = static_cast<int>(argText.size());
            const int  chars = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argText.data(), bytes, nullptr, 0);
            if (chars <= 0) {
                return std::nullopt;
            }
            std::wstring text(static_cast<std::size_t>(chars), L'\0');
            if (MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, argText.data(), bytes, text.data(), chars) != chars) {
                return std::nullopt;
            }
            return text;
        }

        // argDevice's endpoint ID exactly as Windows reports it; empty, with argResult telling why, when
        // it cannot be read. The string Windows allocates is freed even if the copy throws.
        std::wstring wideDeviceId(IMMDevice* argDevice, HRESULT& argResult) {
            LPWSTR rawId = nullptr;
            argResult = argDevice->GetId(&rawId);
            if (FAILED(argResult) || !rawId) {
                return {};
            }
            const std::unique_ptr<wchar_t, decltype(&CoTaskMemFree)> owner(rawId, &CoTaskMemFree);
            return std::wstring(rawId);
        }

        // argDevice's endpoint ID as UTF-8; empty when Windows does not report it.
        std::string deviceId(IMMDevice* argDevice) {
            HRESULT result = S_OK;
            return toUtf8(wideDeviceId(argDevice, result).c_str());
        }

        // argDevice's friendly name ("Microphone (USB Audio)") as UTF-8; empty when it cannot be read.
        std::string friendlyName(IMMDevice* argDevice) {
            std::string            name;
            ComPtr<IPropertyStore> properties;
            if (SUCCEEDED(argDevice->OpenPropertyStore(STGM_READ, &properties))) {
                PROPVARIANT value;
                PropVariantInit(&value);
                // Cleared even if the copy throws; clearing a value GetValue left empty is harmless.
                const std::unique_ptr<PROPVARIANT, decltype(&PropVariantClear)> clear(&value, &PropVariantClear);
                if (SUCCEEDED(properties->GetValue(PKEY_Device_FriendlyName, &value)) && value.vt == VT_LPWSTR) {
                    name = toUtf8(value.pwszVal);
                }
            }
            return name;
        }

        // Logs which device this take records from and how it was chosen (argRole): its name and
        // endpoint ID as Windows reports them. Diagnostic only; a property that cannot be read is logged as unknown.
        void logDevice(IMMDevice* argDevice, const char* argRole) {
            const auto id = deviceId(argDevice);
            const auto name = friendlyName(argDevice);
            spdlog::info("microphone_device role={} name=\"{}\" id={}", argRole, name.empty() ? "unknown" : name, id.empty() ? "unknown" : id);
        }

        // Finds the device named by argDeviceId for one take: it must exist, be active and be a recording
        // device. Each refusal is logged with its own step and the requested ID, and argTake.error tells the
        // player what to change. Returns nothing then; another device is never chosen instead.
        ComPtr<IMMDevice> findConfiguredDevice(IMMDeviceEnumerator* argDevices, const std::string& argDeviceId, std::string& argError) {
            const auto refuse = [&argError, &argDeviceId](const char* argStep, HRESULT argResult, const std::string& argDetail) {
                spdlog::warn("microphone_failed step={} role={} hresult={:08X} detail={} requested_id=\"{}\"", argStep, ROLE_CONFIGURED,
                    static_cast<std::uint32_t>(argResult), argDetail, argDeviceId);
                argError = argResult == E_ACCESSDENIED ? describe(argResult) : CONFIGURED_DEVICE_PROBLEM;
                return ComPtr<IMMDevice>();
            };

            // A NUL byte or text that is not UTF-8 is refused without logging the bytes themselves.
            const bool                  hasNul = argDeviceId.find('\0') != std::string::npos;
            std::optional<std::wstring> wideId;
            if (!hasNul) {
                wideId = toUtf16(argDeviceId);
            }
            if (!wideId) {
                spdlog::warn("microphone_failed step=conversion role={} detail={} requested_bytes={}", ROLE_CONFIGURED, hasNul ? "embedded_nul" : "not_utf8",
                    argDeviceId.size());
                argError = CONFIGURED_DEVICE_PROBLEM;
                return {};
            }
            ComPtr<IMMDevice> device;
            HRESULT           result = argDevices->GetDevice(wideId->c_str(), &device);
            if (FAILED(result)) {
                return refuse("get_device", result, "lookup");
            }
            // GetDevice also returns disabled, unplugged and playback devices; only an active recording device is used.
            DWORD state = 0;
            result = device->GetState(&state);
            if (FAILED(result) || state != DEVICE_STATE_ACTIVE) {
                return refuse("device_state", result, std::format("state={}", state));
            }
            ComPtr<IMMEndpoint> endpoint;
            EDataFlow           flow = eAll;
            result = device.As(&endpoint);
            if (SUCCEEDED(result)) {
                result = endpoint->GetDataFlow(&flow);
            }
            if (FAILED(result) || flow != eCapture) {
                return refuse("data_flow", result, std::format("flow={}", static_cast<int>(flow)));
            }
            return device;
        }

        // A started capture stream: the client (kept to stop it) and its capture service.
        struct OpenedCapture {
            ComPtr<IMMDeviceEnumerator> enumerator;
            std::string endpoint;
            ComPtr<IAudioClient>        client;
            ComPtr<IAudioCaptureClient> capture;
            WAVEFORMATEX                format{};
        };

        // Opens and starts the device named by argDeviceId, or the current default recording device when it
        // is empty, in shared mode, converted by Windows to 16 kHz mono 16-bit. On failure returns nothing,
        // logs the step and sets argError to words the player understands. The caller's ComScope must
        // outlive the result.
        std::optional<OpenedCapture> openCapture(const std::string& argDeviceId, std::string& argError) {
            const auto fail = [&argError](const char* argStep, HRESULT argResult) -> std::optional<OpenedCapture> {
                spdlog::warn("microphone_failed step={} hresult={:08X}", argStep, static_cast<std::uint32_t>(argResult));
                argError = describe(argResult);
                return std::nullopt;
            };
            ComPtr<IMMDeviceEnumerator> devices;
            HRESULT                     result = CoCreateInstance(__uuidof(MMDeviceEnumerator), nullptr, CLSCTX_ALL, IID_PPV_ARGS(&devices));
            if (FAILED(result)) {
                return fail("device_enumerator", result);
            }
            ComPtr<IMMDevice> device;
            if (argDeviceId.empty()) {
                result = devices->GetDefaultAudioEndpoint(eCapture, eConsole, &device);
                if (FAILED(result)) {
                    return fail("default_device", result);
                }
            } else {
                device = findConfiguredDevice(devices.Get(), argDeviceId, argError);
                if (!device) {
                    return std::nullopt;
                }
            }
            logDevice(device.Get(), argDeviceId.empty() ? ROLE_DEFAULT : ROLE_CONFIGURED);
            OpenedCapture opened;
            opened.enumerator = devices;
            opened.endpoint = deviceId(device.Get());
            result = device->Activate(__uuidof(IAudioClient), CLSCTX_ALL, nullptr, reinterpret_cast<void**>(opened.client.GetAddressOf()));
            if (FAILED(result)) {
                return fail("activate", result);
            }
            auto& format = opened.format;
            format.wFormatTag = WAVE_FORMAT_PCM;
            format.nChannels = Microphone::CHANNELS;
            format.nSamplesPerSec = Microphone::SAMPLE_RATE;
            format.wBitsPerSample = Microphone::BITS_PER_SAMPLE;
            format.nBlockAlign = static_cast<WORD>(Microphone::CHANNELS * Microphone::BITS_PER_SAMPLE / 8);
            format.nAvgBytesPerSec = Microphone::SAMPLE_RATE * format.nBlockAlign;
            // REFERENCE_TIME counts 100-nanosecond units.
            const auto bufferDuration =
                static_cast<REFERENCE_TIME>(std::chrono::duration_cast<std::chrono::nanoseconds>(Microphone::DEVICE_BUFFER).count() / 100);
            result = opened.client->Initialize(AUDCLNT_SHAREMODE_SHARED, AUDCLNT_STREAMFLAGS_AUTOCONVERTPCM | AUDCLNT_STREAMFLAGS_SRC_DEFAULT_QUALITY,
                bufferDuration, 0, &format, nullptr);
            if (FAILED(result)) {
                return fail("initialize", result);
            }
            result = opened.client->GetService(IID_PPV_ARGS(&opened.capture));
            if (FAILED(result)) {
                return fail("capture_service", result);
            }
            result = opened.client->Start();
            if (FAILED(result)) {
                return fail("start", result);
            }
            return opened;
        }
    }

    MicrophoneTake Microphone::record(const std::string& argDeviceId, const std::function<Control()>& argControl, std::chrono::milliseconds argMaxLength,
            const std::function<void(std::string_view)>& argSamples) {
        // 1. Open the device named by argDeviceId, or the current default recording device when it is
        //    empty, in shared mode, converted by Windows to 16 kHz mono 16-bit. Looked up for every take.
        // 2. Every POLL_INTERVAL copy the captured packets, then ask argControl whether to go on.
        // 3. End at FINISH, DISCARD, a device error or argMaxLength. The buffer is reserved once, so a
        //    take never grows beyond argMaxLength. A device error (such as the device being unplugged)
        //    drops everything recorded so far: no part of that take is ever returned.
        MicrophoneTake take;
        const auto     fail = [&take](const char* argStep, HRESULT argResult) {
            spdlog::warn("microphone_failed step={} hresult={:08X}", argStep, static_cast<std::uint32_t>(argResult));
            take.error = describe(argResult);
            return take;
        };

        ComScope com;
        if (!com.usable()) {
            return fail("com", E_FAIL);
        }
        auto opened = openCapture(argDeviceId, take.error);
        if (!opened) {
            return take;
        }
        auto&       client = opened->client;
        auto&       capture = opened->capture;
        const auto& format = opened->format;
        HRESULT     result = S_OK;
        StopOnExit stopOnExit(client.Get());
        // Marks the moment real capture begins (the device was logged above), so a test cue can wait for it.
        spdlog::info("microphone_capture_started");

        const auto  maxBytes = static_cast<std::size_t>(argMaxLength.count()) * SAMPLE_RATE / 1000 * format.nBlockAlign;
        std::string samples;
        samples.reserve(maxBytes);
        bool finished = false;
        while (!finished) {
            std::this_thread::sleep_for(POLL_INTERVAL);
            const auto previousSize = samples.size();
            UINT32 packetFrames = 0;
            while (SUCCEEDED(result = capture->GetNextPacketSize(&packetFrames)) && packetFrames > 0) {
                BYTE*  data = nullptr;
                UINT32 frames = 0;
                DWORD  flags = 0;
                result = capture->GetBuffer(&data, &frames, &flags, nullptr, nullptr);
                // AUDCLNT_S_BUFFER_EMPTY succeeds with no packet to read or release; wait for the next poll.
                if (FAILED(result) || result == AUDCLNT_S_BUFFER_EMPTY) {
                    break;
                }
                const auto bytes = (std::min)(static_cast<std::size_t>(frames) * format.nBlockAlign, maxBytes - samples.size());
                if ((flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0) {
                    samples.append(bytes, '\0');
                } else {
                    samples.append(reinterpret_cast<const char*>(data), bytes);
                }
                result = capture->ReleaseBuffer(frames);
                if (FAILED(result)) {
                    break;
                }
                if (samples.size() >= maxBytes) {
                    take.reachedLimit = true;
                    break;
                }
            }
            // A lost device (in GetNextPacketSize, GetBuffer or ReleaseBuffer) ends the take here; the
            // samples already copied are dropped with it.
            if (FAILED(result)) {
                return fail("capture", result);
            }
            if (take.reachedLimit) {
                break;
            }
            const auto control = argControl();
            // Hand off only copied samples after releasing the device buffer. The WAV stays complete.
            if (control != Control::DISCARD && argSamples && samples.size() > previousSize) {
                argSamples(std::string_view(samples).substr(previousSize));
            }
            if (control == Control::DISCARD) {
                take.discarded = true;
                return take;
            }
            finished = control == Control::FINISH;
        }

        // A device lost by the time the stream stops makes the whole take fail, like a loss above.
        result = stopOnExit.stop();
        if (FAILED(result)) {
            return fail("stop", result);
        }
        take.seconds = static_cast<double>(samples.size()) / format.nAvgBytesPerSec;
        if (take.reachedLimit) {
            return take;
        }
        for (std::size_t offset = 0; offset + 1 < samples.size(); offset += 2) {
            std::int16_t sample = 0;
            std::memcpy(&sample, samples.data() + offset, sizeof(sample));
            take.peak = (std::max)(take.peak, sample == INT16_MIN ? 32767 : std::abs(static_cast<int>(sample)));
        }
        take.wav = wavFile(samples);
        return take;
    }

    std::string Microphone::stream(const std::string& argDeviceId, const std::function<void(const std::int16_t*, std::size_t)>& argSink,
        const std::function<bool()>& argKeepGoing, bool argFollowDefault) {
        // Opens the device once and hands every captured packet to argSink as it arrives, until argKeepGoing
        // says stop or the device fails. A packet Windows marks silent is passed as zeros, so the sink always
        // sees continuous time. Nothing is kept here: the sink decides what to store.
        ComScope com;
        if (!com.usable()) {
            spdlog::warn("microphone_failed step=com hresult={:08X}", static_cast<std::uint32_t>(E_FAIL));
            return describe(E_FAIL);
        }
        std::string error;
        auto        opened = openCapture(argDeviceId, error);
        if (!opened) {
            return error;
        }
        StopOnExit stopOnExit(opened->client.Get());
        spdlog::info("microphone_stream_started");
        std::vector<std::int16_t> silence;
        HRESULT                   result = S_OK;
        // A headset can become the default while the old endpoint is still connected.
        auto nextCheck = std::chrono::steady_clock::now() + std::chrono::seconds(2);
        while (argKeepGoing()) {
            if (argFollowDefault && argDeviceId.empty() && std::chrono::steady_clock::now() >= nextCheck) {
                nextCheck += std::chrono::seconds(2);
                ComPtr<IMMDevice> current;
                if (FAILED(opened->enumerator->GetDefaultAudioEndpoint(eCapture, eConsole, &current)) ||
                    deviceId(current.Get()) != opened->endpoint) {
                    break;
                }
            }
            std::this_thread::sleep_for(POLL_INTERVAL);
            UINT32 packetFrames = 0;
            while (SUCCEEDED(result = opened->capture->GetNextPacketSize(&packetFrames)) && packetFrames > 0) {
                BYTE*  data = nullptr;
                UINT32 frames = 0;
                DWORD  flags = 0;
                result = opened->capture->GetBuffer(&data, &frames, &flags, nullptr, nullptr);
                if (FAILED(result) || result == AUDCLNT_S_BUFFER_EMPTY) {
                    break;
                }
                if ((flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0 || !data) {
                    silence.assign(frames, 0);
                    argSink(silence.data(), silence.size());
                } else {
                    argSink(reinterpret_cast<const std::int16_t*>(data), frames);
                }
                result = opened->capture->ReleaseBuffer(frames);
                if (FAILED(result)) {
                    break;
                }
            }
            if (FAILED(result)) {
                spdlog::warn("microphone_failed step=stream_capture hresult={:08X}", static_cast<std::uint32_t>(result));
                return describe(result);
            }
        }
        result = stopOnExit.stop();
        spdlog::info("microphone_stream_stopped hresult={:08X}", static_cast<std::uint32_t>(result));
        return {};
    }

    void Microphone::logCaptureDevices(const std::string& argSelectedId) noexcept {
        // 1. Read the default recording device's ID, then list every active recording device, marking
        //    the default and the one argSelectedId names (compared exactly, as Windows reports IDs).
        // 2. End with one summary line. A presence that could not be established is logged as unknown,
        //    because a failure here says nothing certain about the next take, which opens its own device.
        const char* role = argSelectedId.empty() ? ROLE_DEFAULT : ROLE_CONFIGURED;
        const char* defaultPresent = "unknown";
        const char* selectedPresent = argSelectedId.empty() ? "not_set" : "unknown";
        long long   count = -1;
        try {
            // The COM scope comes first, so every COM object below is released before COM is uninitialised.
            ComScope com;
            if (!com.usable()) {
                spdlog::warn("microphone_devices_failed step=com");
            } else {
                std::optional<std::wstring> selected;
                if (!argSelectedId.empty() && argSelectedId.find('\0') == std::string::npos) {
                    selected = toUtf16(argSelectedId);
                }
                if (!argSelectedId.empty() && !selected) {
                    selectedPresent = "invalid";
                }

                ComPtr<IMMDeviceEnumerator> devices;
                HRESULT                     result = CoCreateInstance(__uuidof(MMDeviceEnumerator), nullptr, CLSCTX_ALL, IID_PPV_ARGS(&devices));
                if (FAILED(result)) {
                    spdlog::warn("microphone_devices_failed step=device_enumerator hresult={:08X}", static_cast<std::uint32_t>(result));
                } else {
                    std::wstring      defaultId;
                    ComPtr<IMMDevice> defaultDevice;
                    result = devices->GetDefaultAudioEndpoint(eCapture, eConsole, &defaultDevice);
                    if (SUCCEEDED(result)) {
                        defaultId = wideDeviceId(defaultDevice.Get(), result);
                    }
                    if (SUCCEEDED(result) && !defaultId.empty()) {
                        defaultPresent = "yes";
                    } else if (result == HRESULT_FROM_WIN32(ERROR_NOT_FOUND)) {
                        defaultPresent = "no";
                    } else {
                        spdlog::warn("microphone_devices_failed step=default_device hresult={:08X}", static_cast<std::uint32_t>(result));
                    }

                    ComPtr<IMMDeviceCollection> collection;
                    UINT                        total = 0;
                    result = devices->EnumAudioEndpoints(eCapture, DEVICE_STATE_ACTIVE, &collection);
                    if (SUCCEEDED(result)) {
                        result = collection->GetCount(&total);
                    }
                    if (FAILED(result)) {
                        spdlog::warn("microphone_devices_failed step=enumerate hresult={:08X}", static_cast<std::uint32_t>(result));
                    } else {
                        // A device whose ID cannot be read leaves the selected device's presence unknown, not "no".
                        bool complete = true;
                        bool selectedFound = false;
                        for (UINT index = 0; index < total; ++index) {
                            ComPtr<IMMDevice> device;
                            std::wstring      id;
                            result = collection->Item(index, &device);
                            if (SUCCEEDED(result)) {
                                id = wideDeviceId(device.Get(), result);
                            }
                            if (FAILED(result) || id.empty()) {
                                complete = false;
                                spdlog::warn("microphone_devices_failed step=device index={} hresult={:08X}", index, static_cast<std::uint32_t>(result));
                                continue;
                            }
                            const bool isDefault = !defaultId.empty() && id == defaultId;
                            const bool isSelected = selected && id == *selected;
                            selectedFound = selectedFound || isSelected;
                            const auto name = friendlyName(device.Get());
                            const auto idText = toUtf8(id.c_str());
                            spdlog::info("microphone_available index={} default={} selected={} name=\"{}\" id={}", index, isDefault ? "yes" : "no",
                                isSelected ? "yes" : "no", name.empty() ? "unknown" : name, idText.empty() ? "unknown" : idText);
                        }
                        count = total;
                        if (selected) {
                            selectedPresent = selectedFound ? "yes" : (complete ? "no" : "unknown");
                        }
                    }
                }
            }
        } catch (const std::exception& argError) {
            // This function is noexcept, so a log that throws here is dropped like the summary below.
            try {
                spdlog::warn("microphone_devices_failed step=exception error={}", argError.what());
            } catch (...) {
            }
        } catch (...) {
            try {
                spdlog::warn("microphone_devices_failed step=exception error=unknown");
            } catch (...) {
            }
        }
        try {
            spdlog::info("microphone_devices role={} count={} default_present={} selected_present={}", role, count < 0 ? "unknown" : std::to_string(count),
                defaultPresent, selectedPresent);
        } catch (...) {
            // Nothing more can be done if the log itself fails; recording does not depend on this line.
        }
    }

    std::vector<MicrophoneDevice> Microphone::listCaptureDevices() noexcept {
        std::vector<MicrophoneDevice> list;
        try {
            ComScope com;
            if (!com.usable()) {
                spdlog::warn("microphone_list_failed step=com");
                return list;
            }
            ComPtr<IMMDeviceEnumerator> devices;
            HRESULT                     result = CoCreateInstance(__uuidof(MMDeviceEnumerator), nullptr, CLSCTX_ALL, IID_PPV_ARGS(&devices));
            if (FAILED(result)) {
                spdlog::warn("microphone_list_failed step=device_enumerator hresult={:08X}", static_cast<std::uint32_t>(result));
                return list;
            }
            std::wstring      defaultId;
            ComPtr<IMMDevice> defaultDevice;
            if (SUCCEEDED(devices->GetDefaultAudioEndpoint(eCapture, eConsole, &defaultDevice))) {
                HRESULT idResult = S_OK;
                defaultId = wideDeviceId(defaultDevice.Get(), idResult);
            }
            ComPtr<IMMDeviceCollection> collection;
            UINT                        total = 0;
            result = devices->EnumAudioEndpoints(eCapture, DEVICE_STATE_ACTIVE, &collection);
            if (SUCCEEDED(result)) {
                result = collection->GetCount(&total);
            }
            if (FAILED(result)) {
                spdlog::warn("microphone_list_failed step=enumerate hresult={:08X}", static_cast<std::uint32_t>(result));
                return list;
            }
            for (UINT index = 0; index < total; ++index) {
                ComPtr<IMMDevice> device;
                if (FAILED(collection->Item(index, &device))) {
                    continue;
                }
                HRESULT    idResult = S_OK;
                const auto wideId = wideDeviceId(device.Get(), idResult);
                auto       id = toUtf8(wideId.c_str());
                if (FAILED(idResult) || id.empty()) {
                    continue;
                }
                list.push_back({std::move(id), friendlyName(device.Get()), !defaultId.empty() && wideId == defaultId});
            }
            std::stable_partition(list.begin(), list.end(), [](const MicrophoneDevice& argDevice) { return argDevice.isDefault; });
        } catch (...) {
            list.clear();
            try {
                spdlog::warn("microphone_list_failed step=exception");
            } catch (...) {
            }
        }
        return list;
    }

    std::string Microphone::wavFile(const std::string& argSamples) {
        // The canonical 44-byte layout (RIFF, a 16-byte PCM fmt chunk, one data chunk), which is
        // exactly what the server's speech route accepts. All fields are little-endian.
        std::string file;
        file.reserve(WAV_HEADER_BYTES + argSamples.size());
        const auto append = [&file](std::uint32_t argValue, int argBytes) {
            for (int index = 0; index < argBytes; ++index) {
                file.push_back(static_cast<char>((argValue >> (8 * index)) & 0xFF));
            }
        };
        const auto dataBytes = static_cast<std::uint32_t>(argSamples.size());
        const auto blockAlign = static_cast<std::uint32_t>(CHANNELS * BITS_PER_SAMPLE / 8);
        file += "RIFF";
        append(static_cast<std::uint32_t>(WAV_HEADER_BYTES - 8) + dataBytes, 4);
        file += "WAVEfmt ";
        append(16, 4);
        append(1, 2);
        append(CHANNELS, 2);
        append(SAMPLE_RATE, 4);
        append(SAMPLE_RATE * blockAlign, 4);
        append(blockAlign, 2);
        append(BITS_PER_SAMPLE, 2);
        file += "data";
        append(dataBytes, 4);
        file += argSamples;
        return file;
    }
}
