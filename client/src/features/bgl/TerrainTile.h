// One terrain tile of the Background Life map, built from the player's own terrain LOD textures:
// the colour texture, hill-shaded with its normal map, encoded as JPEG. No game or CommonLibSSE
// dependency; it is a separate library because DirectXTex and WIC need Windows 10 headers.
#pragma once

#include <cstddef>
#include <cstdint>
#include <span>
#include <string>
#include <vector>

namespace chim::TerrainTile {
    // Changes when the shading or encoding changes, so tiles built by an older CHIM are rebuilt.
    constexpr std::uint32_t BUILDER_VERSION = 1;
    // Largest texture accepted, in bytes and in pixels per side.
    constexpr std::size_t MAX_TEXTURE_BYTES = 32 * 1024 * 1024;
    constexpr std::size_t MAX_SIDE = 2048;
    // Largest side of the encoded tile; a larger texture is scaled down to it.
    constexpr std::size_t OUT_SIDE = 512;
    constexpr float JPEG_QUALITY = 0.86f;

    // A content signature of the two textures and the builder version (FNV-1a, 64 bits).
    std::uint64_t signature(std::span<const std::uint8_t> argColour, std::span<const std::uint8_t> argNormal);

    // Decodes argColour (any DDS format DirectXTex reads, BC1 to BC7 or uncompressed), shades it with
    // argNormal when that is not empty, and writes JPEG bytes to argOut. COM must be initialised on the
    // calling thread. False with a short reason in argError when a texture can't be read or encoded.
    bool build(std::span<const std::uint8_t> argColour, std::span<const std::uint8_t> argNormal, std::vector<std::uint8_t>& argOut,
        std::string& argError);
}
