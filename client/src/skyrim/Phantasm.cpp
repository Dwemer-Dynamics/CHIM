// Shared access to the optional Phantasm renderer. See Phantasm.h.
#include "skyrim/Phantasm.h"

#include <Windows.h>
#include <cstddef>
#include <cstring>
#include <mutex>

namespace chim {
    namespace {
        namespace ph = PHANTASM_API;

        // CHIM opens no live views; stills answer through their own callback, so no event needs handling.
        void ignoreEvent(const ph::Event*, void*) {
        }
    }

    const ph::Interface1* Phantasm::api() {
        // The module handle is read each time: the table lives as long as the process once Phantasm is loaded.
        const auto module = GetModuleHandleW(L"Phantasm.dll");
        const auto getApi = module ? reinterpret_cast<ph::RequestPluginAPIFn>(GetProcAddress(module, "RequestPluginAPI")) : nullptr;
        auto* api = getApi ? static_cast<const ph::Interface1*>(getApi(ph::kInterface1)) : nullptr;
        if (!api || api->size < offsetof(ph::Interface1, pluginVersion) + sizeof(api->pluginVersion) ||
            api->interfaceVersion != ph::kInterface1 || !api->RegisterClient) {
            return nullptr;
        }
        return api;
    }

    ph::ClientId Phantasm::client() {
        // One registration per name per process, so a refusal is remembered rather than retried on every call.
        static std::mutex mutex;
        static ph::ClientId id = 0;
        static bool tried = false;
        std::lock_guard lock(mutex);
        if (!tried) {
            const auto* renderer = api();
            if (!renderer) {
                return 0;
            }
            tried = true;
            if (renderer->RegisterClient("chim", ignoreEvent, nullptr, &id) != ph::Result::Ok) {
                id = 0;
                spdlog::warn("phantasm_client_refused");
            }
        }
        return id;
    }

    const ph::Interface1* Phantasm::itemStills() {
        // The size says whether the table reaches the functions added after its first build.
        const auto* api = Phantasm::api();
        return api && api->size >= offsetof(ph::Interface1, RequestItemStill) + sizeof(api->RequestItemStill) &&
            api->RequestItemStill && api->CancelStill ? api : nullptr;
    }

    std::string Phantasm::centred(const ph::Still& argStill, unsigned argWidth, unsigned argHeight) {
        // Rows are copied whole; the margins stay transparent black.
        std::string rgba(static_cast<std::size_t>(argWidth) * argHeight * 4, '\0');
        const auto left = (argWidth - argStill.width) / 2;
        const auto top = (argHeight - argStill.height) / 2;
        for (unsigned row = 0; row < argStill.height; ++row) {
            std::memcpy(rgba.data() + (static_cast<std::size_t>(top + row) * argWidth + left) * 4,
                argStill.rgba + static_cast<std::size_t>(row) * argStill.width * 4, static_cast<std::size_t>(argStill.width) * 4);
        }
        return rgba;
    }
}
