// Picks the web UI host the CHIM views run on: Magelight UI when a recent enough version is installed,
// otherwise PrismaUI. Magelight is reached through a bridge that offers PrismaUI's view interface, so
// every view keeps its PrismaUI calls and page files whichever host draws them.

#pragma once

#include <cstdint>
#include <functional>
#include <string_view>
#include <string>

namespace chim {
    struct PortraitPixels;
    // Shared by every view. request() decides the host once; opening and polling run on the game thread.
    class UiHost {
    public:
        // Returns the host as a PRISMA_UI_API::IVPrismaUI1*, or null when neither host is installed.
        // The first call decides the host for the session; call it at kDataLoaded or later.
        static void* request();

        // Name of the engine menu the host opens while one of its views has the keyboard and mouse.
        static std::string_view focusMenuName();

        // True when Magelight draws the views. While any of its views that take the pointer is shown, Magelight keeps
        // an engine menu open over the game, which other mods read as a menu in the way.
        static bool isMagelight();

        // Runs argHandler on the game thread when the host takes argView's focus away by itself, such as
        // Magelight's own close key or a load. PrismaUI never does this, so it never calls the handler.
        static void onFocusLost(std::uint64_t argView, void (*argHandler)());

        // Optional host features. Other hosts retain the normal synchronous opening path.
        // Game-thread portrait lookups use the exact gallery image or the pinned actor of this load.
        static bool supportsPortraits();
        static void updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels);
        static std::string portraitFor(std::string_view argImage, std::uint32_t argHandle = 0);
        static void clearPortraits();

        enum class VrShortcut { Menu, Chat, Utilities };
        // Only report a live host that advertises headset rendering.
        static bool supportsVr();
        static void bindVrShortcut(std::uint64_t argView, VrShortcut argShortcut, void (*argToggle)());
        static bool enableMainMenu(std::uint64_t argView);
        static void registerLauncher(std::uint64_t argView, void (*argOpen)(), void (*argToggle)());
        static bool supportsGamepad(std::uint64_t argView);
        static void openWhenReady(std::uint64_t argView, bool (*argReady)(), std::function<void()> argOpen);
        static void cancelOpening();
        static void enableOpeningPump();
        static bool openingPending();
        static void pollOpening();

        // Applies the player's Menu Scale to every CHIM window now. Flatscreen only; VR panels keep their size.
        static void applyUiScale();
        // Zooms a page to the Menu Scale once its document is ready. The bridged host scales whole views
        // instead, so this does nothing there. Any thread.
        static void scalePage(std::uint64_t argView);

        // Hands the work to Magelight inside its page callbacks or defers the post on VR.
        // Flat PrismaUI callbacks continue to use the normal game task queue directly.
        static void postFromPageCallback(std::function<void()> argWork);
    };
}
