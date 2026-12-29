// Applies Menu Scale through Magelight view dimensions or PrismaUI document zoom.
#include "ui/UiHostBridge.h"
#include "skyrim/Papyrus.h"
#include <algorithm>
#include <format>
#include <vector>

namespace chim {
    namespace {
        // Some hosts have no backbuffer at registration time. Use the same scale on first show.
        float displayScale(std::int32_t argWidth, std::int32_t argHeight) {
            if (argHeight >= 2160 && argWidth >= 2240) {
                return 1.75F;
            }
            if (argHeight >= 1440 && argWidth >= 1600) {
                return 1.25F;
            }
            return 1.0F;
        }

        // The player's Menu Scale as a factor (1 to 2). An unreadable setting keeps the normal size.
        float menuScale() {
            const float percent = Papyrus::uiScale();
            if (!(percent >= 100.0F)) {
                return 1.0F;
            }
            return (std::min)(percent, 200.0F) / 100.0F;
        }

        // Pages of the other host that have reported a document, so a Menu Scale change can zoom them again.
        std::mutex                 prismaPagesMutex;
        std::vector<std::uint64_t> prismaPages;

        // Sets argView's page zoom on the other host (game thread). A new document has no zoom, so the normal
        // size needs no script there; a live change back to 100% clears the zoom it set.
        void zoomPrismaPage(std::uint64_t argView, bool argLiveChange) {
            auto* prisma = static_cast<PRISMA_UI_API::IVPrismaUI1*>(UiHost::request());
            const float scale = menuScale();
            if (!prisma || !prisma->IsValid(argView) || (scale == 1.0F && !argLiveChange)) {
                return;
            }
            const auto zoom = scale == 1.0F ? std::string() : std::format("{:.2f}", scale);
            const auto script = std::format("document.documentElement.style.zoom = '{}';", zoom);
            prisma->Invoke(argView, script.c_str());
            spdlog::info("ui_scale_applied host=prismaui view={} scale={:.2f}", argView, scale);
        }
    }

    // The bridged host's device scale for a view: the resolution's size times the Menu Scale, within the
    // 1 to 3 it accepts.
    float MagelightBridge::viewScale(std::int32_t argWidth, std::int32_t argHeight) {
        return std::clamp(displayScale(argWidth, argHeight) * menuScale(), 1.0F, 3.0F);
    }

    // Apply a new backbuffer size without showing hidden pages or rebuilding their documents.
    void MagelightBridge::resizeView(PrismaView argView) {
        bool needsSize = false;
        bool hud = false;
        {
            std::lock_guard lock(mutex);
            if (const auto it = views.find(argView); it != views.end()) {
                needsSize = it->second.needsSize;
                hud = it->second.hud;
            }
        }
        // Only clear the retry flag after the host accepts a scale for a real display size.
        if (needsSize) {
            std::int32_t width = 0;
            std::int32_t height = 0;
            api->GetDisplaySize(&width, &height);
            const float scale = viewScale(width, height);
            if (width > 0 && height > 0 && api->SetViewScale(argView, scale) == ML::Result::Ok) {
                if (hud) {
                    const int strip = (std::min)(width, static_cast<int>(320 * scale));
                    api->SetViewBounds(argView, width - strip, 0, strip, height);
                }
                std::lock_guard lock(mutex);
                if (const auto it = views.find(argView); it != views.end()) {
                    it->second.needsSize = false;
                }
            }
        }
    }

    // Rescales every view to the current display size and Menu Scale (game thread). With argRebuild, a
    // hidden page that refuses the new scale is reloaded at it instead. A shown page is never reloaded,
    // so an open window and its text field keep their state; it retries when it is next shown.
    void MagelightBridge::rescaleViews(bool argRebuild) {
        if (rendererDead) {
            return;
        }
        struct Change {
            PrismaView view;
            bool       hidden;
            bool       hud;
        };
        std::vector<Change> changes;
        {
            std::lock_guard lock(mutex);
            for (auto& [id, state] : views) {
                state.needsSize = true;
                changes.push_back({id, state.hidden, state.hud});
            }
        }
        std::int32_t width = 0;
        std::int32_t height = 0;
        api->GetDisplaySize(&width, &height);
        for (const auto& change : changes) {
            resizeView(change.view);
            // The HUD strip also needs its bounds, which only resizeView sets; it retries on show.
            if (!argRebuild || !change.hidden || change.hud || width <= 0 || height <= 0) {
                continue;
            }
            bool refused = false;
            {
                std::lock_guard lock(mutex);
                if (const auto it = views.find(change.view); it != views.end()) {
                    refused = it->second.needsSize;
                }
            }
            if (!refused) {
                continue;
            }
            if (api->QueryCapability("rebuildscale") != 1 ||
                api->RebuildViewAtScale(change.view, viewScale(width, height)) != ML::Result::Ok) {
                spdlog::warn("ui_scale_failed view={} reason={}", change.view, lastError());
                continue;
            }
            std::lock_guard lock(mutex);
            if (const auto it = views.find(change.view); it != views.end()) {
                it->second.needsSize = false;
            }
        }
        spdlog::info("ui_scale_applied host=magelight scale={:.2f} views={}", viewScale(width, height), changes.size());
    }

    void UiHost::applyUiScale() {
        // VR panels are sized by [VR] PanelScale.
        if (REL::Module::IsVR()) {
            return;
        }
        postFromPageCallback([]() {
            if (auto* bridge = MagelightBridge::current.load()) {
                bridge->rescaleViews(true);
                return;
            }
            // Copy the list so page calls run outside the registry lock.
            std::vector<std::uint64_t> pages;
            {
                std::lock_guard lock(prismaPagesMutex);
                pages = prismaPages;
            }
            for (const auto page : pages) {
                zoomPrismaPage(page, true);
            }
        });
    }

    // Remember loaded PrismaUI documents for later scale changes.
    void UiHost::scalePage(std::uint64_t argView) {
        if (argView == 0 || REL::Module::IsVR() || MagelightBridge::current.load()) {
            return;
        }
        postFromPageCallback([argView]() {
            {
                std::lock_guard lock(prismaPagesMutex);
                if (std::ranges::find(prismaPages, argView) == prismaPages.end()) {
                    prismaPages.push_back(argView);
                }
            }
            zoomPrismaPage(argView, false);
        });
    }
}
