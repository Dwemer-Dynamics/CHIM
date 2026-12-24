// The game's local map image for the Background Life map: copied out of the render target the map menu
// shows, read back to the CPU without waiting on the GPU, and encoded as JPEG. No game or CommonLibSSE
// dependency; it is in the chim_terrain library because Direct3D 11, DirectXTex and WIC need Windows 10
// headers. The Direct3D objects are passed as plain pointers that the caller takes from the engine.
#pragma once

#include <cstddef>
#include <cstdint>
#include <string>
#include <vector>

namespace chim::LocalMapImage {
    // Largest region copied, in pixels per side, and the largest side of the encoded image.
    constexpr std::uint32_t MAX_COPY_SIDE = 4096;
    constexpr std::uint32_t OUT_SIDE = 1024;
    constexpr float         JPEG_QUALITY = 0.85f;

    // Part of a texture, in pixels: columns left..right-1 and rows top..bottom-1 (row 0 is the top).
    struct Region {
        std::uint32_t left = 0;
        std::uint32_t top = 0;
        std::uint32_t right = 0;
        std::uint32_t bottom = 0;
    };

    // A copy waiting in a staging texture. Owns one reference to it; release() drops it.
    struct Pending {
        void*         staging = nullptr;
        std::uint32_t width = 0;
        std::uint32_t height = 0;
        std::uint32_t format = 0;
    };

    // Pixels on the CPU, rows packed at pitch bytes, in the render target's DXGI format.
    struct Pixels {
        std::vector<std::uint8_t> bytes;
        std::uint32_t             width = 0;
        std::uint32_t             height = 0;
        std::uint32_t             pitch = 0;
        std::uint32_t             format = 0;
    };

    // What the encode saw, for the log: the alpha range and whether alpha was applied.
    struct Stats {
        float alphaMin = 0.0f;
        float alphaMax = 0.0f;
        float alphaMean = 0.0f;
        bool  alphaUsed = false;
        float lumaSpread = 0.0f;
    };

    // Whether Direct3D serialises calls on argContext (the immediate ID3D11DeviceContext) from any thread:
    // the device's multithread protection is on. copy() and read() then hold that lock themselves.
    bool contextProtected(void* argContext);

    // The size of a 2D texture, or false when argTexture is not one. Any thread.
    bool size(void* argTexture, std::uint32_t& argWidth, std::uint32_t& argHeight);

    // Copies argRegion of mip 0 of argTexture (an ID3D11Texture2D) into a new staging texture through
    // argContext (the immediate ID3D11DeviceContext). Holds its own reference to argTexture only during the
    // call. The copy is queued on the GPU; nothing waits for it. Must run where the immediate context may
    // be used: any thread when contextProtected(), else the engine's render thread between frames. False
    // with a short reason in argError.
    bool copy(void* argDevice, void* argContext, void* argTexture, const Region& argRegion, Pending& argOut, std::string& argError);

    enum class Read : std::uint8_t { Done, NotReady, Failed };
    // Maps argPending without waiting: NotReady while the GPU is still copying, else the pixels are moved
    // to argOut and argPending is released. The same thread rule as copy().
    Read read(void* argContext, Pending& argPending, Pixels& argOut, std::string& argError);

    // Drops the staging texture, if any. Any thread.
    void release(Pending& argPending);

    // Converts argPixels to 8-bit colour, applies alpha over argGround when alpha varies, scales to at most
    // OUT_SIDE and writes JPEG bytes to argOut. False with "blank" when the image is one flat colour (the
    // target held no map). COM must be initialised on the calling thread. Never the render thread.
    bool encode(const Pixels& argPixels, std::uint32_t argGround, std::vector<std::uint8_t>& argOut, Stats& argStats, std::string& argError);
}
