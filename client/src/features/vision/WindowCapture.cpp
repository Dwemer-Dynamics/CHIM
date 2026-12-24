// Bounded, in-memory Windows Graphics Capture for the foreground Skyrim window.
#include "features/vision/WindowCapture.h"
#include "core/LoadEpoch.h"

#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#include <d3d11.h>
#include <wincodec.h>
#include <windows.graphics.capture.interop.h>
#include <windows.graphics.directx.direct3d11.interop.h>
#include <winrt/Windows.Foundation.h>
#include <winrt/Windows.Graphics.Capture.h>
#include <winrt/Windows.Graphics.DirectX.Direct3D11.h>
#include <spdlog/spdlog.h>

#include <chrono>
#include <cmath>
#include <algorithm>
#include <stdexcept>
#include <thread>

namespace chim {
    namespace {
        using namespace Windows::Graphics::DirectX::Direct3D11;
        using namespace winrt::Windows::Graphics::Capture;
        using namespace std::chrono_literals;
        using Clock = std::chrono::steady_clock;
        constexpr int MAX_SIDE = 4096;
        constexpr std::uint64_t MAX_PIXELS = 8'388'608;

        // Reject windows outside this process, non-root windows, and unfocused or minimized output.
        bool isGameWindow(HWND argWindow) {
            DWORD owner = 0;
            if (!argWindow || argWindow != GetForegroundWindow() || GetAncestor(argWindow, GA_ROOT) != argWindow ||
                !IsWindowVisible(argWindow) || IsIconic(argWindow) || !GetWindowThreadProcessId(argWindow, &owner) ||
                owner != GetCurrentProcessId()) {
                return false;
            }
            return GetWindow(argWindow, GW_OWNER) == nullptr;
        }

        constexpr UINT SKY_SIDE = 465;

        // Decode one square of the header once. Keep only its pixels, never an apartment-bound decoder.
        std::string portraitSky() {
            winrt::com_ptr<IWICImagingFactory> factory;
            winrt::check_hresult(CoCreateInstance(CLSID_WICImagingFactory, nullptr, CLSCTX_INPROC_SERVER,
                IID_PPV_ARGS(factory.put())));
            winrt::com_ptr<IWICBitmapDecoder> decoder;
            winrt::check_hresult(factory->CreateDecoderFromFilename(L"Data/PrismaUI/views/CHIM/navbarback.png",
                nullptr, GENERIC_READ, WICDecodeMetadataCacheOnDemand, decoder.put()));
            winrt::com_ptr<IWICBitmapFrameDecode> frame;
            winrt::check_hresult(decoder->GetFrame(0, frame.put()));
            winrt::com_ptr<IWICBitmapSource> source;
            winrt::check_hresult(WICConvertBitmapSource(GUID_WICPixelFormat32bppRGBA, frame.get(), source.put()));
            const WICRect area{4690, 0, SKY_SIDE, SKY_SIDE};
            std::string pixels(SKY_SIDE * SKY_SIDE * 4, '\0');
            winrt::check_hresult(source->CopyPixels(&area, SKY_SIDE * 4, static_cast<UINT>(pixels.size()),
                reinterpret_cast<BYTE*>(pixels.data())));
            return pixels;
        }

        // Downscale and encode BGRA into a bounded in-memory JPEG. No file is created.
        std::string encodeJpeg(const D3D11_MAPPED_SUBRESOURCE& argPixels, UINT argWidth, UINT argHeight, PortraitPixels* argPortrait) {
            constexpr UINT MAX_SIDE = 1280;
            constexpr std::size_t MAX_BYTES = 512 * 1024;
            if (!argPixels.pData || argPixels.RowPitch < argWidth * 4 ||
                static_cast<std::uint64_t>(argPixels.RowPitch) * argHeight > UINT_MAX) {
                throw std::runtime_error("capture_pitch");
            }

            winrt::com_ptr<IWICImagingFactory> factory;
            winrt::check_hresult(CoCreateInstance(CLSID_WICImagingFactory, nullptr, CLSCTX_INPROC_SERVER,
                IID_PPV_ARGS(factory.put())));
            winrt::com_ptr<IWICBitmap> bitmap;
            // A game frame may leave alpha zero. Scale its portrait as opaque colour, as the JPEG will be.
            const auto& format = argPortrait ? GUID_WICPixelFormat32bppBGR : GUID_WICPixelFormat32bppBGRA;
            winrt::check_hresult(factory->CreateBitmapFromMemory(argWidth, argHeight, format,
                argPixels.RowPitch, argPixels.RowPitch * argHeight, static_cast<BYTE*>(argPixels.pData), bitmap.put()));
            winrt::com_ptr<IWICBitmapSource> source = bitmap.as<IWICBitmapSource>();
            // This optional preview must never prevent the original JPEG capture or upload.
            if (argPortrait) {
                try {
                    const auto width = std::min(argWidth, argHeight * 3 / 4);
                    const auto height = std::min(argHeight, argWidth * 4 / 3);
                    const WICRect area{int((argWidth - width) / 2), int((argHeight - height) / 2), int(width), int(height)};
                    winrt::com_ptr<IWICBitmapClipper> clip;
                    winrt::check_hresult(factory->CreateBitmapClipper(clip.put()));
                    winrt::check_hresult(clip->Initialize(source.get(), &area));
                    winrt::com_ptr<IWICBitmapScaler> portraitScaler;
                    winrt::check_hresult(factory->CreateBitmapScaler(portraitScaler.put()));
                    winrt::check_hresult(portraitScaler->Initialize(clip.get(), PortraitPixels::WIDTH, PortraitPixels::HEIGHT, WICBitmapInterpolationModeFant));
                    constexpr UINT pitch = PortraitPixels::WIDTH * 4;
                    std::string bytes(pitch * PortraitPixels::HEIGHT, '\0');
                    winrt::check_hresult(portraitScaler->CopyPixels(nullptr, pitch, static_cast<UINT>(bytes.size()), reinterpret_cast<BYTE*>(bytes.data())));
                    for (std::size_t i = 3; i < bytes.size(); i += 4) {
                        bytes[i] = static_cast<char>(255);
                    }
                    argPortrait->bytes = std::move(bytes);
                } catch (...) {
                    spdlog::warn("portrait_preview_unavailable");
                }
            }
            const auto longest = std::max(argWidth, argHeight);
            if (longest > MAX_SIDE) {
                argWidth = std::max(1u, argWidth * MAX_SIDE / longest);
                argHeight = std::max(1u, argHeight * MAX_SIDE / longest);
                winrt::com_ptr<IWICBitmapScaler> scaler;
                winrt::check_hresult(factory->CreateBitmapScaler(scaler.put()));
                winrt::check_hresult(scaler->Initialize(source.get(), argWidth, argHeight, WICBitmapInterpolationModeFant));
                source = scaler.as<IWICBitmapSource>();
            }
            winrt::com_ptr<IWICFormatConverter> converter;
            winrt::check_hresult(factory->CreateFormatConverter(converter.put()));
            winrt::check_hresult(converter->Initialize(source.get(), GUID_WICPixelFormat24bppBGR, WICBitmapDitherTypeNone,
                nullptr, 0, WICBitmapPaletteTypeCustom));

            // WIC's encoder writes only to a memory stream. Reject output above the server's limit.
            winrt::com_ptr<IStream> stream;
            winrt::check_hresult(CreateStreamOnHGlobal(nullptr, TRUE, stream.put()));
            winrt::com_ptr<IWICBitmapEncoder> encoder;
            winrt::check_hresult(factory->CreateEncoder(GUID_ContainerFormatJpeg, nullptr, encoder.put()));
            winrt::check_hresult(encoder->Initialize(stream.get(), WICBitmapEncoderNoCache));
            winrt::com_ptr<IWICBitmapFrameEncode> frame;
            winrt::com_ptr<IPropertyBag2> options;
            winrt::check_hresult(encoder->CreateNewFrame(frame.put(), options.put()));
            PROPBAG2 qualityProperty{};
            wchar_t qualityName[] = L"ImageQuality";
            qualityProperty.pstrName = qualityName;
            VARIANT quality{};
            quality.vt = VT_R4;
            quality.fltVal = 0.78f;
            winrt::check_hresult(options->Write(1, &qualityProperty, &quality));
            winrt::check_hresult(frame->Initialize(options.get()));
            winrt::check_hresult(frame->WriteSource(converter.get(), nullptr));
            winrt::check_hresult(frame->Commit());
            winrt::check_hresult(encoder->Commit());
            STATSTG info{};
            winrt::check_hresult(stream->Stat(&info, STATFLAG_NONAME));
            if (!info.cbSize.QuadPart || info.cbSize.QuadPart > MAX_BYTES) {
                throw std::runtime_error("capture_jpeg_size");
            }
            LARGE_INTEGER start{};
            winrt::check_hresult(stream->Seek(start, STREAM_SEEK_SET, nullptr));
            std::string jpeg(static_cast<std::size_t>(info.cbSize.QuadPart), '\0');
            ULONG read = 0;
            winrt::check_hresult(stream->Read(jpeg.data(), static_cast<ULONG>(jpeg.size()), &read));
            if (read != jpeg.size()) {
                throw std::runtime_error("capture_jpeg_read");
            }
            return jpeg;
        }

        // Own a separate device and frame pool for one capture. No game context, monitor, or hook is used.
        std::string captureWindow(HWND argWindow, std::uint64_t argEpoch, std::stop_token argStop,
            PortraitPixels* argPortrait, bool argVrMirror) {
            if (argStop.stop_requested() || !GraphicsCaptureSession::IsSupported() || !isGameWindow(argWindow) || !LoadEpoch::isReady(argEpoch)) {
                throw std::runtime_error("window_capture_unavailable");
            }
            // Check the title once with a timeout; the frame poll never sends window messages.
            wchar_t title[64]{};
            DWORD_PTR characters = 0;
            if (!SendMessageTimeoutW(argWindow, WM_GETTEXT, std::size(title), reinterpret_cast<LPARAM>(title),
                    SMTO_ABORTIFHUNG | SMTO_BLOCK, 50, &characters) || !characters ||
                std::wstring_view(title) != (argVrMirror ? L"Skyrim VR" : L"Skyrim Special Edition")) {
                throw std::runtime_error("window_title");
            }
            auto interop = winrt::get_activation_factory<GraphicsCaptureItem, IGraphicsCaptureItemInterop>();
            GraphicsCaptureItem item{nullptr};
            winrt::check_hresult(interop->CreateForWindow(argWindow, winrt::guid_of<GraphicsCaptureItem>(), winrt::put_abi(item)));
            const auto size = item.Size();
            if (size.Width <= 0 || size.Height <= 0 || size.Width > MAX_SIDE || size.Height > MAX_SIDE ||
                static_cast<std::uint64_t>(size.Width) * size.Height > MAX_PIXELS) {
                throw std::runtime_error("capture_size");
            }
            // Resolve system entry points on demand so a game-local D3D11 proxy cannot own this device.
            static const auto d3d11 = []() -> HMODULE {
                wchar_t directory[MAX_PATH]{};
                const auto length = GetSystemDirectoryW(directory, static_cast<UINT>(std::size(directory)));
                if (!length || length >= std::size(directory)) {
                    return nullptr;
                }
                const auto path = std::wstring(directory, length) + L"\\d3d11.dll";
                return LoadLibraryExW(path.c_str(), nullptr, LOAD_LIBRARY_SEARCH_SYSTEM32);
            }();
            const auto createDevice = d3d11 ? reinterpret_cast<decltype(&D3D11CreateDevice)>(
                GetProcAddress(d3d11, "D3D11CreateDevice")) : nullptr;
            const auto wrapDevice = d3d11 ? reinterpret_cast<decltype(&CreateDirect3D11DeviceFromDXGIDevice)>(
                GetProcAddress(d3d11, "CreateDirect3D11DeviceFromDXGIDevice")) : nullptr;
            if (!createDevice || !wrapDevice) {
                throw std::runtime_error("capture_d3d11_unavailable");
            }
            winrt::com_ptr<ID3D11Device> device;
            winrt::com_ptr<ID3D11DeviceContext> context;
            winrt::check_hresult(createDevice(nullptr, D3D_DRIVER_TYPE_HARDWARE, nullptr, D3D11_CREATE_DEVICE_BGRA_SUPPORT,
                nullptr, 0, D3D11_SDK_VERSION, device.put(), nullptr, context.put()));
            winrt::com_ptr<IInspectable> inspectable;
            winrt::check_hresult(wrapDevice(device.as<IDXGIDevice>().get(), inspectable.put()));
            auto pool = Direct3D11CaptureFramePool::CreateFreeThreaded(inspectable.as<winrt::Windows::Graphics::DirectX::Direct3D11::IDirect3DDevice>(),
                winrt::Windows::Graphics::DirectX::DirectXPixelFormat::B8G8R8A8UIntNormalized, 1, size);
            auto session = pool.CreateCaptureSession(item);
            session.IsCursorCaptureEnabled(false);
            session.StartCapture();
            const auto deadline = Clock::now() + 2s;
            Direct3D11CaptureFrame frame{nullptr};
            while (!argStop.stop_requested() && Clock::now() < deadline && isGameWindow(argWindow) && LoadEpoch::isReady(argEpoch)) {
                frame = pool.TryGetNextFrame();
                if (frame) {
                    break;
                }
                std::this_thread::sleep_for(5ms);
            }
            if (!frame || frame.ContentSize().Width != size.Width || frame.ContentSize().Height != size.Height) {
                throw std::runtime_error("no_frame_or_size_changed");
            }

            // Copy from the captured surface while its frame is alive. Poll only the private staging texture.
            auto access = frame.Surface().as<IDirect3DDxgiInterfaceAccess>();
            winrt::com_ptr<ID3D11Texture2D> source;
            winrt::check_hresult(access->GetInterface(winrt::guid_of<ID3D11Texture2D>(), source.put_void()));
            D3D11_TEXTURE2D_DESC desc{};
            source->GetDesc(&desc);
            if (desc.Width != static_cast<UINT>(size.Width) || desc.Height != static_cast<UINT>(size.Height) ||
                desc.Format != DXGI_FORMAT_B8G8R8A8_UNORM || desc.ArraySize != 1 || desc.MipLevels != 1 || desc.SampleDesc.Count != 1) {
                throw std::runtime_error("capture_surface_changed");
            }
            desc.Usage = D3D11_USAGE_STAGING;
            desc.BindFlags = 0;
            desc.CPUAccessFlags = D3D11_CPU_ACCESS_READ;
            desc.MiscFlags = 0;
            winrt::com_ptr<ID3D11Texture2D> staging;
            winrt::check_hresult(device->CreateTexture2D(&desc, nullptr, staging.put()));
            context->CopyResource(staging.get(), source.get());
            context->Flush();
            source = nullptr;
            access = nullptr;
            frame.Close();
            session.Close();
            pool.Close();

            D3D11_MAPPED_SUBRESOURCE pixels{};
            const auto mapDeadline = Clock::now() + 250ms;
            auto result = context->Map(staging.get(), 0, D3D11_MAP_READ, D3D11_MAP_FLAG_DO_NOT_WAIT, &pixels);
            while (!argStop.stop_requested() && result == DXGI_ERROR_WAS_STILL_DRAWING && Clock::now() < mapDeadline) {
                std::this_thread::sleep_for(2ms);
                result = context->Map(staging.get(), 0, D3D11_MAP_READ, D3D11_MAP_FLAG_DO_NOT_WAIT, &pixels);
            }
            winrt::check_hresult(result);
            // Unmap even when the encoder rejects the frame or the request was cancelled.
            struct Mapping {
                ID3D11DeviceContext* context;
                ID3D11Texture2D* texture;
                ~Mapping() { context->Unmap(texture, 0); }
            } mapping{context.get(), staging.get()};
            if (argStop.stop_requested() || !isGameWindow(argWindow) || !LoadEpoch::isReady(argEpoch)) {
                throw std::runtime_error("capture_stale");
            }
            if (argVrMirror) {
                // A disabled or sleeping mirror can return a black frame. Do not send it for description.
                bool lit = false;
                for (int y = 0; y < size.Height && !lit; y += 16) {
                    const auto* row = static_cast<const BYTE*>(pixels.pData) + y * pixels.RowPitch;
                    for (int x = 0; x < size.Width; x += 16) {
                        const auto* pixel = row + x * 4;
                        if (std::max({pixel[0], pixel[1], pixel[2]}) > 12) {
                            lit = true;
                            break;
                        }
                    }
                }
                if (!lit) {
                    throw std::runtime_error("vr_mirror_blank");
                }
            }
            return encodeJpeg(pixels, static_cast<UINT>(size.Width), static_cast<UINT>(size.Height), argPortrait);
        }
    }

    // Create an immutable image without touching the game's immediate context.
    std::shared_ptr<ID3D11ShaderResourceView> makePortraitTexture(void* argDevice, const PortraitPixels& argPixels) {
        auto* device = static_cast<ID3D11Device*>(argDevice);
        constexpr UINT pitch = PortraitPixels::WIDTH * 4;
        if (!device || argPixels.bytes.size() != pitch * PortraitPixels::HEIGHT) {
            return {};
        }
        D3D11_TEXTURE2D_DESC desc{};
        desc.Width = PortraitPixels::WIDTH;
        desc.Height = PortraitPixels::HEIGHT;
        desc.MipLevels = desc.ArraySize = desc.SampleDesc.Count = 1;
        desc.Format = DXGI_FORMAT_B8G8R8A8_UNORM;
        desc.Usage = D3D11_USAGE_IMMUTABLE;
        desc.BindFlags = D3D11_BIND_SHADER_RESOURCE;
        const D3D11_SUBRESOURCE_DATA data{argPixels.bytes.data(), pitch, 0};
        winrt::com_ptr<ID3D11Texture2D> texture;
        winrt::com_ptr<ID3D11ShaderResourceView> resource;
        if (FAILED(device->CreateTexture2D(&desc, &data, texture.put())) ||
            FAILED(device->CreateShaderResourceView(texture.get(), nullptr, resource.put()))) {
            return {};
        }
        return {resource.detach(), [](ID3D11ShaderResourceView* argView) { argView->Release(); }};
    }

    std::string encodeActorStill(std::string argRgba, unsigned argWidth, unsigned argHeight, PortraitPixels* argPortrait) {
        if (!argWidth || !argHeight || argWidth > MAX_SIDE || argHeight > MAX_SIDE ||
            argRgba.size() != 4ULL * argWidth * argHeight) {
            return {};
        }
        winrt::init_apartment(winrt::apartment_type::multi_threaded);
        struct Apartment {
            ~Apartment() { winrt::uninit_apartment(); }
        } apartment;
        static const auto sky = portraitSky();

        // Blend before both the live preview and the JPEG. The renderer premultiplies in linear light.
        auto* pixels = reinterpret_cast<BYTE*>(argRgba.data());
        const auto* stars = reinterpret_cast<const BYTE*>(sky.data());
        bool visible = false;
        for (unsigned y = 0; y < argHeight; ++y) {
            for (unsigned x = 0; x < argWidth; ++x) {
                auto* pixel = pixels + (y * argWidth + x) * 4;
                const auto alpha = pixel[3];
                visible |= alpha != 0;
                if (alpha < 255) {
                    const auto* background = stars + ((y * SKY_SIDE / argHeight) * SKY_SIDE + x * SKY_SIDE / argWidth) * 4;
                    for (int channel = 0; channel < 3; ++channel) {
                        if (!alpha) {
                            pixel[channel] = background[channel];
                        } else {
                            const auto light = std::pow(pixel[channel] / 255.0, 2.2) +
                                (1.0 - alpha / 255.0) * std::pow(background[channel] / 255.0, 2.2);
                            pixel[channel] = static_cast<BYTE>(255 * std::pow(std::min(1.0, light), 1.0 / 2.2));
                        }
                    }
                }
                std::swap(pixel[0], pixel[2]);
                pixel[3] = 255;
            }
        }
        if (!visible) {
            return {};
        }
        return encodeJpeg({argRgba.data(), argWidth * 4, 0}, argWidth, argHeight, argPortrait);
    }

    std::optional<std::string> captureSkyrimWindow(std::uintptr_t argWindow, std::uint64_t argEpoch, std::stop_token argStop,
            PortraitPixels* argPortrait, bool argVrMirror) {
        try {
            winrt::init_apartment(winrt::apartment_type::multi_threaded);
            struct Apartment {
                ~Apartment() { winrt::uninit_apartment(); }
            } apartment;
            try {
                return captureWindow(reinterpret_cast<HWND>(argWindow), argEpoch, argStop, argPortrait, argVrMirror);
            } catch (const winrt::hresult_error& error) {
                spdlog::warn("soulgaze_capture_unavailable hresult={:#x}", static_cast<std::uint32_t>(error.code().value));
            }
        } catch (const std::exception& error) {
            spdlog::warn("soulgaze_capture_unavailable reason={}", error.what());
        }
        return std::nullopt;
    }
}
