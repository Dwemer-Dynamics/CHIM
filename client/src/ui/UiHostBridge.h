// Private Magelight adapter shared by the UiHost implementation files.
// UiHost::request owns the single bridge. Keep SDK declarations out of the public view headers.
#pragma once

#include "ui/UiHost.h"
#ifndef UNICODE
#define UNICODE
#endif
#include <Windows.h>
#include "ui/MagelightUI_API.h"
#include "ui/PrismaUI_API.h"

#include <array>
#include <atomic>
#include <chrono>
#include <filesystem>
#include <mutex>
#include <unordered_map>

namespace chim {
    namespace ML = MAGELIGHT_API;

    // Offers PrismaUI's view interface on top of Magelight, so the views need no second code path.
    // Pages share their existing assets. Only one interactive view holds the host's UI mode.
    class MagelightBridge : public PRISMA_UI_API::IVPrismaUI1 {
    public:
        bool start(const ML::MagelightApi4* argApi);
        void setFocusLostHandler(PrismaView argView, void (*argHandler)());
        bool post(std::function<void()>& argWork);

        // PrismaUI entry points used by the existing views.
        PrismaView CreateView(const char* argHtmlPath, PRISMA_UI_API::OnDomReadyCallback argOnDomReady) noexcept override;
        void Invoke(PrismaView argView, const char* argScript, PRISMA_UI_API::JSCallback argCallback) noexcept override;
        void InteropCall(PrismaView argView, const char* argFunctionName, const char* argArgument) noexcept override;
        void RegisterJSListener(PrismaView argView, const char* argFunctionName, PRISMA_UI_API::JSListenerCallback argCallback) noexcept override;
        bool HasFocus(PrismaView argView) noexcept override;
        bool Focus(PrismaView argView, bool argPauseGame, bool) noexcept override;
        void Unfocus(PrismaView argView) noexcept override;
        void Show(PrismaView argView) noexcept override;
        void Hide(PrismaView argView) noexcept override;
        bool IsHidden(PrismaView argView) noexcept override;
        int GetScrollingPixelSize(PrismaView argView) noexcept override;
        void SetScrollingPixelSize(PrismaView argView, int argPixelSize) noexcept override;
        bool IsValid(PrismaView argView) noexcept override;
        void Destroy(PrismaView argView) noexcept override;
        void SetOrder(PrismaView argView, int argOrder) noexcept override;
        int GetOrder(PrismaView argView) noexcept override;
        void CreateInspectorView(PrismaView) noexcept override;
        void SetInspectorVisibility(PrismaView argView, bool argVisible) noexcept override;
        bool IsInspectorVisible(PrismaView argView) noexcept override;
        void SetInspectorBounds(PrismaView, float, float, unsigned int, unsigned int) noexcept override;
        bool HasAnyActiveFocus() noexcept override;

        void resizeView(PrismaView argView);
        void rescaleViews(bool argRebuild);

        // Eight 192 x 256 textures use at most 1.5 MiB of pixel data. Only the game thread touches them.
        struct Portrait {
            ML::ImageId texture = 0;
            std::string image;
            std::uint32_t handle = 0;
            std::uint64_t epoch = 0;
        };
        std::array<Portrait, 8> portraits{};
        std::size_t nextPortrait = 0;
        bool supportsPortraits() const;
        const char* portraitUrl(ML::ImageId argId) const;
        void clearPortraits();
        void updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels);

        bool enableMainMenu(PrismaView argView);
        bool supportsVr() const;
        void bindVrShortcut(PrismaView argView, UiHost::VrShortcut argShortcut, void (*argToggle)());
        void registerLauncher(PrismaView argView, void (*argOpen)(), void (*argToggle)());
        bool supportsGamepad(PrismaView argView) const;

        void prepare(PrismaView argView, bool (*argReady)(), std::function<void()> argOpen);
        void pollOpening();

        // The input handler only signals cancellation. All view calls stay on the game thread.
        std::atomic<bool> cancelRequested{false};
        std::atomic<bool> openingActive{false};

        // The bridge in use, set once start() succeeded; null while PrismaUI (or nothing) is the host.
        static inline std::atomic<MagelightBridge*> current{nullptr};

    private:
        static constexpr int DEFAULT_SCROLL_STEP = 40;

        // What the bridge keeps per view.
        struct ViewState {
            PRISMA_UI_API::OnDomReadyCallback onDomReady = nullptr;
            void (*onFocusLost)() = nullptr;
            bool directional = false;
            bool retrying = false;
            bool hidden = false;
            bool needsSize = false;
            bool hud = false;
            int scrollStep = DEFAULT_SCROLL_STEP;
        };

        static float viewScale(std::int32_t argWidth, std::int32_t argHeight);
        std::string lastError() const;
        void setHidden(PrismaView argView, bool argHidden);
        void setPointerThrough(PrismaView argView, bool argThrough);

        // Magelight calls these with the identities registered for each view.
        static void onDomReady(ML::ViewId argView);
        static void onPageCall(ML::ViewId, const char* argArgument, void* argUser);
        static void onScriptResult(ML::ViewId argView, const char* argResult, const char* argException, void* argUser);
        static void onEvent(const ML::EventData* argEvent, void* argUser);

        // Only the game thread owns the continuation. A page response carries no engine pointers.
        struct PendingOpen {
            PrismaView view = 0;
            std::uint64_t epoch = 0;
            std::uintptr_t ticket = 0;
            std::chrono::steady_clock::time_point deadline{};
            bool (*ready)() = nullptr;
            std::function<void()> open;
        };
        PendingOpen pending;
        std::uintptr_t nextTicket = 0;
        std::atomic<std::uintptr_t> waitingTicket{0};

        const ML::MagelightApi4*        api = nullptr;
        ML::ModId                       mod = 0;
        std::filesystem::path           viewsFolder;
        PRISMA_UI_API::IVPrismaUI1*     otherHost = nullptr;
        std::atomic<PrismaView>         focused{0};
        std::atomic<PrismaView>         entered{0};
        std::atomic<bool>               rendererDead{false};
        std::uint32_t                   createdViews = 0;
        std::mutex                      mutex;
        std::unordered_map<PrismaView, ViewState> views;
    };
}
