// Manages game-thread portrait textures and looks up images for the current load.
#include "ui/UiHostBridge.h"
#include "core/LoadEpoch.h"
#include "features/vision/WindowCapture.h"

namespace chim {
    // The texture path needs an accelerated renderer on a flat display.
    bool MagelightBridge::supportsPortraits() const {
        return !rendererDead && !REL::Module::IsVR() && api->QueryCapability("textureImage") == 1 &&
            api->IsGpuAccelerated();
    }

    // Avoid querying the texture registry after the renderer has stopped.
    const char* MagelightBridge::portraitUrl(ML::ImageId argId) const {
        return rendererDead ? nullptr : api->ImageUrl(argId);
    }

    // Release each host texture before forgetting the actor that occupied its slot.
    void MagelightBridge::clearPortraits() {
        for (auto& portrait : portraits) {
            if (portrait.texture) {
                api->UnregisterImage(portrait.texture);
            }
            portrait = {};
        }
        nextPortrait = 0;
    }

    // Never associate a frame with a name alone. The server must have accepted that exact image.
    void MagelightBridge::updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels) {
        if (!argHandle || !LoadEpoch::ready() || !supportsPortraits()) {
            return;
        }
        // Retire the old binding before validating a replacement for the same actor.
        auto slot = portraits.size();
        for (std::size_t i = 0; i < portraits.size(); ++i) {
            if (portraits[i].handle == argHandle) {
                slot = i;
                portraits[i].handle = 0;
                portraits[i].image.clear();
                break;
            }
        }
        if (argImage.size() != 36 || argPixels.bytes.empty()) {
            return;
        }
        auto* renderer = RE::BSGraphics::Renderer::GetRendererDataSingleton();
        auto resource = makePortraitTexture(renderer ? renderer->forwarder : nullptr, argPixels);
        if (!resource) {
            return;
        }
        if (slot == portraits.size()) {
            slot = nextPortrait++ % portraits.size();
        }
        auto& portrait = portraits[slot];
        if (portrait.texture) {
            api->UpdateTextureImage(portrait.texture, resource.get());
            api->InvalidateImage(portrait.texture);
        } else {
            const auto name = "portrait" + std::to_string(slot);
            if (api->RegisterTextureImageEx(mod, name.c_str(), resource.get(), PortraitPixels::WIDTH,
                PortraitPixels::HEIGHT, &portrait.texture) != ML::Result::Ok) {
                return;
            }
        }
        portrait.image = argImage;
        portrait.handle = argHandle;
        portrait.epoch = LoadEpoch::ready();
    }

    // Skip uploads on hosts without texture support.
    bool UiHost::supportsPortraits() {
        auto* bridge = MagelightBridge::current.load();
        return bridge && bridge->supportsPortraits();
    }

    // Keep the texture and its actor binding on the active bridge.
    void UiHost::updatePortrait(std::uint32_t argHandle, std::string_view argImage, const PortraitPixels& argPixels) {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->updatePortrait(argHandle, argImage, argPixels);
        }
    }

    // Only return a registered texture belonging to this load and matching the requested actor or image.
    std::string UiHost::portraitFor(std::string_view argImage, std::uint32_t argHandle) {
        auto* bridge = MagelightBridge::current.load();
        if (bridge && (argHandle || !argImage.empty())) {
            for (const auto& portrait : bridge->portraits) {
                if (portrait.texture && portrait.handle && LoadEpoch::isReady(portrait.epoch) &&
                    (argHandle ? portrait.handle == argHandle : portrait.image == argImage)) {
                    const auto* url = bridge->portraitUrl(portrait.texture);
                    return url ? url : "";
                }
            }
        }
        return {};
    }

    // Discard bindings when the game switches loads.
    void UiHost::clearPortraits() {
        if (auto* bridge = MagelightBridge::current.load()) {
            bridge->clearPortraits();
        }
    }
}
