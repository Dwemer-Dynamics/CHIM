// Finds loaded plugins and their records by plugin name, also for light (ESL) plugins on Skyrim VR.
// The pinned CommonLib has no light plugin list on VR and places every VR record in a full plugin
// slot, so a light plugin loaded on VR through skyrimvresl.dll is not found there. On the flat
// runtimes every call here gives exactly what the CommonLib call it replaces gives.

#pragma once

#include <cstdint>
#include <span>
#include <string_view>

namespace chim {
    // Plugin and record lookups by plugin name. Read only; call after kDataLoaded.
    class PluginForms {
    public:
        // The loaded plugin named argName, full or light, or nullptr when it is not in the load order.
        static const RE::TESFile* loadedFile(RE::TESDataHandler& argData, std::string_view argName);

        // The loaded light plugin in light slot argIndex (the xxx of FE xxx yyy), or nullptr.
        static const RE::TESFile* loadedLightFile(RE::TESDataHandler& argData, std::uint16_t argIndex);

        // The loaded light plugins in load order. Empty on VR without skyrimvresl.dll.
        static std::span<RE::TESFile* const> loadedLightFiles(RE::TESDataHandler& argData);

        // The FormID of local record argLocalId in plugin argName at its current load order slot, or 0
        // when the plugin is not loaded.
        static RE::FormID formId(RE::TESDataHandler& argData, RE::FormID argLocalId, std::string_view argName);

        // The record argLocalId of plugin argName (the winning override), or nullptr.
        static RE::TESForm* lookup(RE::TESDataHandler& argData, RE::FormID argLocalId, std::string_view argName);

        // As lookup(), but only when the record is exactly of type T, as TESDataHandler::LookupForm<T>.
        template <class T>
        static T* lookup(RE::TESDataHandler& argData, RE::FormID argLocalId, std::string_view argName) {
            auto* form = lookup(argData, argLocalId, argName);
            return form && form->Is(T::FORMTYPE) ? static_cast<T*>(form) : nullptr;
        }
    };
}
