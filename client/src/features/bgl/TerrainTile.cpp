// Terrain tile builder: DDS decode with DirectXTex, a hill shade lit from the north-west, and a JPEG
// written through WIC. Runs on the terrain worker thread, never on the game thread.
#include "features/bgl/TerrainTile.h"

#include <Windows.h>
#include <DirectXTex.h>
#include <ocidl.h>
#include <wincodec.h>

#include <algorithm>
#include <cmath>

namespace chim::TerrainTile {
    namespace {
        // Light from the north-west and above, as a unit-ish vector in the normal map's space
        // (x east, y north, z up), and how strongly the shade is mixed into the colour.
        constexpr float LIGHT_X = -0.55f;
        constexpr float LIGHT_Y = 0.55f;
        constexpr float LIGHT_Z = 0.62f;
        constexpr float SHADE_FLOOR = 70.0f / 255.0f;
        constexpr float SHADE_RANGE = 185.0f / 255.0f;
        constexpr float SHADE_MIX = 0.55f;
        // A little contrast around mid grey; a fixed pivot keeps neighbouring tiles seamless.
        constexpr float CONTRAST = 1.15f;
        constexpr float PIVOT = 128.0f;

        std::uint64_t fnv(std::uint64_t argHash, std::span<const std::uint8_t> argBytes) {
            for (const auto byte : argBytes) {
                argHash ^= byte;
                argHash *= 0x100000001b3ULL;
            }
            return argHash;
        }

        // The top mip of a DDS texture as 8-bit RGBA, scaled to argWidth x argHeight when they are not 0.
        bool decode(std::span<const std::uint8_t> argBytes, std::size_t argWidth, std::size_t argHeight, DirectX::ScratchImage& argOut,
            std::string& argError) {
            if (argBytes.empty() || argBytes.size() > MAX_TEXTURE_BYTES) {
                argError = "size";
                return false;
            }
            DirectX::TexMetadata  meta{};
            DirectX::ScratchImage loaded;
            if (FAILED(DirectX::LoadFromDDSMemory(argBytes.data(), argBytes.size(), DirectX::DDS_FLAGS_NONE, &meta, loaded))) {
                argError = "dds";
                return false;
            }
            if (meta.dimension != DirectX::TEX_DIMENSION_TEXTURE2D || meta.width == 0 || meta.height == 0 || meta.width > MAX_SIDE ||
                meta.height > MAX_SIDE) {
                argError = "shape";
                return false;
            }
            const auto* top = loaded.GetImage(0, 0, 0);
            if (!top) {
                argError = "dds";
                return false;
            }
            DirectX::ScratchImage rgba;
            HRESULT               result = S_OK;
            if (DirectX::IsCompressed(meta.format)) {
                result = DirectX::Decompress(*top, DXGI_FORMAT_R8G8B8A8_UNORM, rgba);
            } else if (meta.format == DXGI_FORMAT_R8G8B8A8_UNORM) {
                result = rgba.InitializeFromImage(*top);
            } else {
                result = DirectX::Convert(*top, DXGI_FORMAT_R8G8B8A8_UNORM, DirectX::TEX_FILTER_DEFAULT, DirectX::TEX_THRESHOLD_DEFAULT, rgba);
            }
            if (FAILED(result)) {
                argError = "format";
                return false;
            }
            const auto width = argWidth ? argWidth : meta.width;
            const auto height = argHeight ? argHeight : meta.height;
            if (width == meta.width && height == meta.height) {
                argOut = std::move(rgba);
                return true;
            }
            if (FAILED(DirectX::Resize(*rgba.GetImage(0, 0, 0), width, height, DirectX::TEX_FILTER_LINEAR | DirectX::TEX_FILTER_FORCE_NON_WIC, argOut))) {
                argError = "resize";
                return false;
            }
            return true;
        }

        std::uint8_t channel(float argValue) {
            return static_cast<std::uint8_t>(std::clamp(std::lround(argValue), 0L, 255L));
        }
    }

    std::uint64_t signature(std::span<const std::uint8_t> argColour, std::span<const std::uint8_t> argNormal) {
        auto hash = fnv(0xcbf29ce484222325ULL, argColour);
        const std::uint8_t separator[] = {0xff, static_cast<std::uint8_t>(argNormal.empty() ? 0 : 1)};
        hash = fnv(hash, separator);
        hash = fnv(hash, argNormal);
        const std::uint8_t version[] = {static_cast<std::uint8_t>(BUILDER_VERSION), static_cast<std::uint8_t>(BUILDER_VERSION >> 8)};
        return fnv(hash, version);
    }

    bool build(std::span<const std::uint8_t> argColour, std::span<const std::uint8_t> argNormal, std::vector<std::uint8_t>& argOut,
        std::string& argError) {
        DirectX::ScratchImage colour;
        if (!decode(argColour, 0, 0, colour, argError)) {
            argError = "colour_" + argError;
            return false;
        }
        // A colour texture larger than OUT_SIDE is scaled down; the normal map follows the colour's size.
        auto* image = colour.GetImage(0, 0, 0);
        const auto side = std::max(image->width, image->height);
        if (side > OUT_SIDE) {
            DirectX::ScratchImage smaller;
            if (FAILED(DirectX::Resize(*image, image->width * OUT_SIDE / side, image->height * OUT_SIDE / side,
                    DirectX::TEX_FILTER_BOX | DirectX::TEX_FILTER_FORCE_NON_WIC, smaller))) {
                argError = "colour_resize";
                return false;
            }
            colour = std::move(smaller);
            image = colour.GetImage(0, 0, 0);
        }
        DirectX::ScratchImage normal;
        std::string           normalError;
        const bool            shaded = !argNormal.empty() && decode(argNormal, image->width, image->height, normal, normalError);
        const auto*           normalImage = shaded ? normal.GetImage(0, 0, 0) : nullptr;
        for (std::size_t y = 0; y < image->height; ++y) {
            auto*       row = image->pixels + y * image->rowPitch;
            const auto* normalRow = normalImage ? normalImage->pixels + y * normalImage->rowPitch : nullptr;
            for (std::size_t x = 0; x < image->width; ++x) {
                auto* pixel = row + x * 4;
                float shade = 1.0f;
                if (normalRow) {
                    const auto* n = normalRow + x * 4;
                    const float nx = n[0] / 127.5f - 1.0f;
                    const float ny = n[1] / 127.5f - 1.0f;
                    const float nz = n[2] / 127.5f - 1.0f;
                    const float light = std::max(0.0f, LIGHT_X * nx + LIGHT_Y * ny + LIGHT_Z * nz);
                    shade = std::min(1.0f, SHADE_FLOOR + SHADE_RANGE * light);
                }
                for (int c = 0; c < 3; ++c) {
                    const float base = pixel[c];
                    const float mixed = base * (1.0f - SHADE_MIX) + base * shade * SHADE_MIX;
                    pixel[c] = channel(PIVOT + (mixed - PIVOT) * CONTRAST);
                }
                pixel[3] = 255;
            }
        }
        DirectX::Blob blob;
        const auto    quality = [](IPropertyBag2* argBag) {
            PROPBAG2 option{};
            option.pstrName = const_cast<wchar_t*>(L"ImageQuality");
            VARIANT value;
            VariantInit(&value);
            value.vt = VT_R4;
            value.fltVal = JPEG_QUALITY;
            argBag->Write(1, &option, &value);
        };
        if (FAILED(DirectX::SaveToWICMemory(*image, DirectX::WIC_FLAGS_NONE, DirectX::GetWICCodec(DirectX::WIC_CODEC_JPEG), blob,
                &GUID_WICPixelFormat24bppBGR, quality))) {
            argError = "encode";
            return false;
        }
        const auto* bytes = static_cast<const std::uint8_t*>(blob.GetBufferPointer());
        argOut.assign(bytes, bytes + blob.GetBufferSize());
        if (!argNormal.empty() && !shaded) {
            // The tile is still usable without its shade; the caller logs the reason.
            argError = "normal_" + normalError;
        }
        return true;
    }
}
