// Encodes one frame from Skyrim's foreground window without changing its renderer.
#pragma once

#include <cstdint>
#include <optional>
#include <memory>
#include <stop_token>
#include <string>

struct ID3D11ShaderResourceView;

namespace chim {
    // Opaque BGRA copy of the same centred 3:4 area as the gallery portrait.
    struct PortraitPixels {
        static constexpr std::uint32_t WIDTH = 192;
        static constexpr std::uint32_t HEIGHT = 256;
        std::string bytes;
    };

    // Game thread. The texture belongs to the display device, never the capture device.
    std::shared_ptr<ID3D11ShaderResourceView> makePortraitTexture(void* argDevice, const PortraitPixels& argPixels);

    // Worker only. Encode an isolated actor still without changing the game camera.
    std::string encodeActorStill(std::string argRgba, unsigned argWidth, unsigned argHeight, PortraitPixels* argPortrait);

    // Worker only. The window and epoch were frozen on the game thread.
    std::optional<std::string> captureSkyrimWindow(std::uintptr_t argWindow, std::uint64_t argEpoch, std::stop_token argStop, PortraitPixels* argPortrait = nullptr, bool argVrMirror = false);
}
