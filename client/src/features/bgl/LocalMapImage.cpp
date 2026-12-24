// Local map image: a GPU copy into a staging texture, a non-blocking map on a later frame, and a JPEG
// encode on a worker thread. See LocalMapImage.h.
#include "features/bgl/LocalMapImage.h"

#include <Windows.h>
#include <d3d11_4.h>
#include <wincodec.h>
#include <wrl/client.h>

#include <DirectXTex.h>

#include <algorithm>
#include <cmath>
#include <cstring>

namespace chim::LocalMapImage {
    namespace {
        using Microsoft::WRL::ComPtr;

        // Holds Direct3D's own lock of the immediate context while it lives, when the device protects the
        // context for calls from several threads; otherwise does nothing.
        class ContextLock {
        public:
            explicit ContextLock(ID3D11DeviceContext* argContext) {
                // Without protection the caller is already on the context's own thread.
                if (argContext && SUCCEEDED(argContext->QueryInterface(IID_PPV_ARGS(multithread.GetAddressOf()))) && multithread->GetMultithreadProtected()) {
                    multithread->Enter();
                    entered = true;
                }
            }
            ~ContextLock() {
                // Leave only what was entered.
                if (entered) {
                    multithread->Leave();
                }
            }
            ContextLock(const ContextLock&) = delete;
            ContextLock& operator=(const ContextLock&) = delete;

        private:
            ComPtr<ID3D11Multithread> multithread;
            bool                      entered = false;
        };

        // A typeless format read as its unsigned-normalised twin; 0 when the format is not supported.
        DXGI_FORMAT readable(DXGI_FORMAT argFormat) {
            switch (argFormat) {
                case DXGI_FORMAT_R8G8B8A8_TYPELESS:
                case DXGI_FORMAT_R8G8B8A8_UNORM:
                case DXGI_FORMAT_R8G8B8A8_UNORM_SRGB:
                    return DXGI_FORMAT_R8G8B8A8_UNORM;
                case DXGI_FORMAT_B8G8R8A8_TYPELESS:
                case DXGI_FORMAT_B8G8R8A8_UNORM:
                case DXGI_FORMAT_B8G8R8A8_UNORM_SRGB:
                    return DXGI_FORMAT_B8G8R8A8_UNORM;
                case DXGI_FORMAT_B8G8R8X8_TYPELESS:
                case DXGI_FORMAT_B8G8R8X8_UNORM:
                case DXGI_FORMAT_B8G8R8X8_UNORM_SRGB:
                    return DXGI_FORMAT_B8G8R8X8_UNORM;
                case DXGI_FORMAT_R10G10B10A2_TYPELESS:
                case DXGI_FORMAT_R10G10B10A2_UNORM:
                    return DXGI_FORMAT_R10G10B10A2_UNORM;
                case DXGI_FORMAT_R16G16B16A16_TYPELESS:
                case DXGI_FORMAT_R16G16B16A16_FLOAT:
                    return DXGI_FORMAT_R16G16B16A16_FLOAT;
                case DXGI_FORMAT_R16G16B16A16_UNORM:
                    return DXGI_FORMAT_R16G16B16A16_UNORM;
                case DXGI_FORMAT_R11G11B10_FLOAT:
                    return DXGI_FORMAT_R11G11B10_FLOAT;
                default:
                    return DXGI_FORMAT_UNKNOWN;
            }
        }

        // The pixels as R8G8B8A8 bytes, rows packed. The 8-bit formats are copied as they are, so an sRGB
        // target keeps the values the menu shows; the others are converted by DirectXTex.
        bool toRgba(const Pixels& argPixels, std::vector<std::uint8_t>& argOut) {
            const auto format = readable(static_cast<DXGI_FORMAT>(argPixels.format));
            const auto width = static_cast<std::size_t>(argPixels.width);
            const auto height = static_cast<std::size_t>(argPixels.height);
            argOut.resize(width * height * 4);
            if (format == DXGI_FORMAT_R8G8B8A8_UNORM || format == DXGI_FORMAT_B8G8R8A8_UNORM || format == DXGI_FORMAT_B8G8R8X8_UNORM) {
                const bool bgr = format != DXGI_FORMAT_R8G8B8A8_UNORM;
                const bool opaque = format == DXGI_FORMAT_B8G8R8X8_UNORM;
                for (std::size_t y = 0; y < height; ++y) {
                    const auto* in = argPixels.bytes.data() + y * argPixels.pitch;
                    auto*       out = argOut.data() + y * width * 4;
                    for (std::size_t x = 0; x < width; ++x, in += 4, out += 4) {
                        out[0] = bgr ? in[2] : in[0];
                        out[1] = in[1];
                        out[2] = bgr ? in[0] : in[2];
                        out[3] = opaque ? 255 : in[3];
                    }
                }
                return true;
            }
            DirectX::Image image{width, height, format, argPixels.pitch, static_cast<std::size_t>(argPixels.pitch) * height,
                const_cast<std::uint8_t*>(argPixels.bytes.data())};
            DirectX::ScratchImage converted;
            if (FAILED(DirectX::Convert(image, DXGI_FORMAT_R8G8B8A8_UNORM, DirectX::TEX_FILTER_DEFAULT, DirectX::TEX_THRESHOLD_DEFAULT, converted))) {
                return false;
            }
            const auto* result = converted.GetImage(0, 0, 0);
            for (std::size_t y = 0; y < height; ++y) {
                std::memcpy(argOut.data() + y * width * 4, result->pixels + y * result->rowPitch, width * 4);
            }
            return true;
        }
    }

    bool contextProtected(void* argContext) {
        // The protection is a device-wide setting the game chose; CHIM only reads it.
        auto*                     context = static_cast<ID3D11DeviceContext*>(argContext);
        ComPtr<ID3D11Multithread> multithread;
        return context && SUCCEEDED(context->QueryInterface(IID_PPV_ARGS(multithread.GetAddressOf()))) && multithread->GetMultithreadProtected();
    }

    bool size(void* argTexture, std::uint32_t& argWidth, std::uint32_t& argHeight) {
        // GetDesc reads the description only; it does not touch the context.
        auto* texture = static_cast<ID3D11Texture2D*>(argTexture);
        if (!texture) {
            return false;
        }
        D3D11_TEXTURE2D_DESC desc{};
        texture->GetDesc(&desc);
        argWidth = desc.Width;
        argHeight = desc.Height;
        return desc.Width > 0 && desc.Height > 0;
    }

    bool copy(void* argDevice, void* argContext, void* argTexture, const Region& argRegion, Pending& argOut, std::string& argError) {
        auto* device = static_cast<ID3D11Device*>(argDevice);
        auto* context = static_cast<ID3D11DeviceContext*>(argContext);
        if (!device || !context || !argTexture) {
            argError = "no_device";
            return false;
        }
        // Our own reference for the length of the copy; the renderer keeps its own.
        ComPtr<ID3D11Texture2D> source(static_cast<ID3D11Texture2D*>(argTexture));
        D3D11_TEXTURE2D_DESC    desc{};
        source->GetDesc(&desc);
        if (desc.SampleDesc.Count != 1) {
            argError = "multisampled";
            return false;
        }
        if (readable(desc.Format) == DXGI_FORMAT_UNKNOWN) {
            argError = "format_" + std::to_string(static_cast<int>(desc.Format));
            return false;
        }
        const auto width = argRegion.right > argRegion.left ? argRegion.right - argRegion.left : 0;
        const auto height = argRegion.bottom > argRegion.top ? argRegion.bottom - argRegion.top : 0;
        if (width == 0 || height == 0 || argRegion.right > desc.Width || argRegion.bottom > desc.Height || width > MAX_COPY_SIDE || height > MAX_COPY_SIDE) {
            argError = "region";
            return false;
        }
        D3D11_TEXTURE2D_DESC stagingDesc{};
        stagingDesc.Width = width;
        stagingDesc.Height = height;
        stagingDesc.MipLevels = 1;
        stagingDesc.ArraySize = 1;
        stagingDesc.Format = desc.Format;
        stagingDesc.SampleDesc.Count = 1;
        stagingDesc.Usage = D3D11_USAGE_STAGING;
        stagingDesc.CPUAccessFlags = D3D11_CPU_ACCESS_READ;
        ComPtr<ID3D11Texture2D> staging;
        if (FAILED(device->CreateTexture2D(&stagingDesc, nullptr, staging.GetAddressOf()))) {
            argError = "staging";
            return false;
        }
        const D3D11_BOX   box{argRegion.left, argRegion.top, 0, argRegion.right, argRegion.bottom, 1};
        const ContextLock lock(context);
        context->CopySubresourceRegion(staging.Get(), 0, 0, 0, 0, source.Get(), D3D11CalcSubresource(0, 0, desc.MipLevels), &box);
        argOut.staging = staging.Detach();
        argOut.width = width;
        argOut.height = height;
        argOut.format = static_cast<std::uint32_t>(desc.Format);
        return true;
    }

    Read read(void* argContext, Pending& argPending, Pixels& argOut, std::string& argError) {
        // DO_NOT_WAIT returns at once while the copy is still on the GPU; the caller tries again next frame.
        auto* context = static_cast<ID3D11DeviceContext*>(argContext);
        auto* staging = static_cast<ID3D11Texture2D*>(argPending.staging);
        if (!context || !staging) {
            argError = "no_device";
            release(argPending);
            return Read::Failed;
        }
        const ContextLock        lock(context);
        D3D11_MAPPED_SUBRESOURCE mapped{};
        const auto               result = context->Map(staging, 0, D3D11_MAP_READ, D3D11_MAP_FLAG_DO_NOT_WAIT, &mapped);
        if (result == DXGI_ERROR_WAS_STILL_DRAWING) {
            return Read::NotReady;
        }
        if (FAILED(result) || !mapped.pData) {
            argError = "map";
            release(argPending);
            return Read::Failed;
        }
        std::size_t rowBytes = 0, sliceBytes = 0;
        const auto  format = readable(static_cast<DXGI_FORMAT>(argPending.format));
        if (FAILED(DirectX::ComputePitch(format, argPending.width, argPending.height, rowBytes, sliceBytes)) || rowBytes > mapped.RowPitch) {
            context->Unmap(staging, 0);
            argError = "pitch";
            release(argPending);
            return Read::Failed;
        }
        argOut.width = argPending.width;
        argOut.height = argPending.height;
        argOut.pitch = static_cast<std::uint32_t>(rowBytes);
        argOut.format = argPending.format;
        argOut.bytes.resize(rowBytes * argPending.height);
        const auto* in = static_cast<const std::uint8_t*>(mapped.pData);
        for (std::uint32_t y = 0; y < argPending.height; ++y) {
            std::memcpy(argOut.bytes.data() + y * rowBytes, in + static_cast<std::size_t>(y) * mapped.RowPitch, rowBytes);
        }
        context->Unmap(staging, 0);
        release(argPending);
        return Read::Done;
    }

    void release(Pending& argPending) {
        // Releasing a Direct3D object is safe from any thread.
        if (argPending.staging) {
            static_cast<ID3D11Texture2D*>(argPending.staging)->Release();
            argPending.staging = nullptr;
        }
    }

    bool encode(const Pixels& argPixels, std::uint32_t argGround, std::vector<std::uint8_t>& argOut, Stats& argStats, std::string& argError) {
        // Runs on the worker thread, never the render thread: conversion, checks, scaling and the JPEG.
        std::vector<std::uint8_t> rgba;
        if (argPixels.width == 0 || argPixels.height == 0 || !toRgba(argPixels, rgba)) {
            argError = "convert";
            return false;
        }
        const auto pixels = static_cast<std::size_t>(argPixels.width) * argPixels.height;
        // Alpha counts only when it varies across the image; a target written with flat alpha (all clear
        // or all opaque) is read as colour alone.
        std::uint8_t lowest = 255, highest = 0;
        double       alphaSum = 0.0;
        for (std::size_t i = 0; i < pixels; ++i) {
            const auto alpha = rgba[i * 4 + 3];
            lowest = (std::min)(lowest, alpha);
            highest = (std::max)(highest, alpha);
            alphaSum += alpha;
        }
        argStats.alphaMin = lowest / 255.0f;
        argStats.alphaMax = highest / 255.0f;
        argStats.alphaMean = static_cast<float>(alphaSum / static_cast<double>(pixels) / 255.0);
        argStats.alphaUsed = lowest < 64 && highest > 192;
        const std::uint8_t ground[3] = {static_cast<std::uint8_t>(argGround >> 16), static_cast<std::uint8_t>(argGround >> 8),
            static_cast<std::uint8_t>(argGround)};
        // Luma spread over a sample of pixels: a flat image is a target that held no map.
        double sum = 0.0, squares = 0.0;
        std::size_t samples = 0;
        for (std::size_t i = 0; i < pixels; ++i) {
            auto* pixel = rgba.data() + i * 4;
            if (argStats.alphaUsed) {
                const float alpha = pixel[3] / 255.0f;
                for (int c = 0; c < 3; ++c) {
                    pixel[c] = static_cast<std::uint8_t>(std::lround(pixel[c] * alpha + ground[c] * (1.0f - alpha)));
                }
            }
            pixel[3] = 255;
            if (i % 7 == 0) {
                const double luma = 0.299 * pixel[0] + 0.587 * pixel[1] + 0.114 * pixel[2];
                sum += luma;
                squares += luma * luma;
                ++samples;
            }
        }
        const double mean = samples ? sum / static_cast<double>(samples) : 0.0;
        argStats.lumaSpread = static_cast<float>(std::sqrt((std::max)(0.0, samples ? squares / static_cast<double>(samples) - mean * mean : 0.0)));
        if (argStats.lumaSpread < 3.0f) {
            argError = "blank";
            return false;
        }
        DirectX::Image image{argPixels.width, argPixels.height, DXGI_FORMAT_R8G8B8A8_UNORM, static_cast<std::size_t>(argPixels.width) * 4,
            static_cast<std::size_t>(argPixels.width) * 4 * argPixels.height, rgba.data()};
        DirectX::ScratchImage smaller;
        const DirectX::Image* output = &image;
        const auto            longest = (std::max)(argPixels.width, argPixels.height);
        if (longest > OUT_SIDE) {
            const auto width = (std::max<std::size_t>)(1, static_cast<std::size_t>(argPixels.width) * OUT_SIDE / longest);
            const auto height = (std::max<std::size_t>)(1, static_cast<std::size_t>(argPixels.height) * OUT_SIDE / longest);
            if (FAILED(DirectX::Resize(image, width, height, DirectX::TEX_FILTER_BOX | DirectX::TEX_FILTER_FORCE_NON_WIC, smaller))) {
                argError = "resize";
                return false;
            }
            output = smaller.GetImage(0, 0, 0);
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
        if (FAILED(DirectX::SaveToWICMemory(*output, DirectX::WIC_FLAGS_NONE, DirectX::GetWICCodec(DirectX::WIC_CODEC_JPEG), blob,
                &GUID_WICPixelFormat24bppBGR, quality))) {
            argError = "encode";
            return false;
        }
        const auto* bytes = static_cast<const std::uint8_t*>(blob.GetBufferPointer());
        argOut.assign(bytes, bytes + blob.GetBufferSize());
        return true;
    }
}
