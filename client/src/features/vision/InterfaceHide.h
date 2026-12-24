// Hides Skyrim's own interface (HUD, compass, crosshair, subtitles: what the console's "tm" toggles) while a
// Soulgaze frame is taken, so the picture shows the scene and not the menus. A portrait capture also narrows the
// camera's field of view to 60 (what the console's "fov 60" did in the original plugin) so the NPC fills more of
// the frame.
#pragma once

#include <cstdint>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>

namespace chim {
    struct PortraitPixels;
    class InterfaceHide {
    public:
        // Worker only. Hides the interface on the game thread, waits for frames drawn without it, captures the
        // window and queues the interface back, also when the capture throws or is stopped. Without a task
        // interface it captures as before, with the interface shown. A positive argFov narrows the field of view to
        // it for the capture (never widens it) and puts the player's own field of view back afterwards.
        static std::optional<std::string> capture(const SKSE::TaskInterface* argTasks, std::uintptr_t argWindow, std::uint64_t argEpoch,
                                                  std::stop_token argStop, float argFov = 0.0f, PortraitPixels* argPortrait = nullptr);

        // Field of view for NPC portrait captures, in degrees.
        static constexpr float PORTRAIT_FOV = 60.0f;

    private:
        // Game thread. Takes one hold; the first hold hides the interface if it is shown and narrows the field of view.
        static void hide(float argFov);
        // Game thread. Drops one hold; the last one shows the interface again if this class hid it and puts the
        // field of view back if this class changed it.
        static void restore();
        // Game thread. Narrows the frustum again if the engine rebuilt it; queued by the capture's keeper.
        static void reapply();
        // Game thread, mutex held. Narrows the rendering camera's frustum by zoomRatio unless it already is.
        static void narrow();
        // True when two frusta have the same four sides.
        static bool sameSides(const RE::NiFrustum& argLeft, const RE::NiFrustum& argRight);

        static inline std::mutex mutex;
        static inline int holds = 0;
        static inline bool hiddenHere = false;
        static inline bool fovChanged = false;
        static inline float zoomRatio = 1.0f;
        // The rendering camera's frustum before and after narrowing, to put it back.
        static inline RE::NiFrustum previousFrustum{};
        static inline RE::NiFrustum appliedFrustum{};
    };
}
