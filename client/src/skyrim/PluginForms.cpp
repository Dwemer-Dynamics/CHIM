// Plugin and record lookups that also see light plugins on Skyrim VR. See PluginForms.h.

#include "skyrim/PluginForms.h"

#include <Windows.h>

namespace chim {
    namespace {
        // The compiled plugin lists skyrimvresl.dll keeps on VR, or nullptr when it is not loaded.
        // VR itself has no light plugin list; that DLL exports this one for other SKSE plugins.
        const RE::TESFileCollection* vrCompiledFiles() {
            using Getter = const RE::TESFileCollection* (*)();
            const auto module = GetModuleHandleW(L"skyrimvresl");
            const auto getter = module ? reinterpret_cast<Getter>(GetProcAddress(module, "GetCompiledFileCollectionExtern")) : nullptr;
            return getter ? getter() : nullptr;
        }

        // True when argFile is named argName, ignoring case as the game does.
        bool isNamed(const RE::TESFile& argFile, std::string_view argName) {
            const std::string_view name(argFile.fileName);
            return name.size() == argName.size() && _strnicmp(name.data(), argName.data(), name.size()) == 0;
        }
    }

    const RE::TESFile* PluginForms::loadedFile(RE::TESDataHandler& argData, std::string_view argName) {
        // Full plugins first; a light plugin is then looked for in the runtime's own light list.
        if (const auto* file = argData.LookupLoadedModByName(argName)) {
            return file;
        }
        for (const auto* file : loadedLightFiles(argData)) {
            if (file && isNamed(*file, argName)) {
                return file;
            }
        }
        return nullptr;
    }

    const RE::TESFile* PluginForms::loadedLightFile(RE::TESDataHandler& argData, std::uint16_t argIndex) {
        // The light slot is the file's small compile index on every runtime that has light plugins.
        for (const auto* file : loadedLightFiles(argData)) {
            if (file && file->GetSmallFileCompileIndex() == argIndex) {
                return file;
            }
        }
        return nullptr;
    }

    std::span<RE::TESFile* const> PluginForms::loadedLightFiles(RE::TESDataHandler& argData) {
        // VR reads the list from skyrimvresl.dll; the flat runtimes read the data handler's.
        if (REL::Module::IsVR()) {
            const auto* files = vrCompiledFiles();
            return files ? std::span<RE::TESFile* const>(files->smallFiles.data(), files->smallFiles.size()) : std::span<RE::TESFile* const>();
        }
        auto* const* files = argData.GetLoadedLightMods();
        return files ? std::span<RE::TESFile* const>(files, argData.GetLoadedLightModCount()) : std::span<RE::TESFile* const>();
    }

    RE::FormID PluginForms::formId(RE::TESDataHandler& argData, RE::FormID argLocalId, std::string_view argName) {
        // Only VR differs: CommonLib places every VR record in a full plugin slot. A light plugin sits in
        // slot FE with its light index in the next three digits, as on the flat runtimes.
        if (!REL::Module::IsVR()) {
            return argData.LookupFormID(argLocalId, argName);
        }
        const auto* file = loadedFile(argData, argName);
        if (!file) {
            return 0;
        }
        if (file->GetCompileIndex() == 0xFE) {
            return 0xFE000000 | (static_cast<RE::FormID>(file->GetSmallFileCompileIndex()) << 12) | (argLocalId & 0xFFF);
        }
        return (static_cast<RE::FormID>(file->GetCompileIndex()) << 24) | (argLocalId & 0xFFFFFF);
    }

    RE::TESForm* PluginForms::lookup(RE::TESDataHandler& argData, RE::FormID argLocalId, std::string_view argName) {
        // The flat runtimes keep CommonLib's own lookup; VR looks up the FormID placed above.
        if (!REL::Module::IsVR()) {
            return argData.LookupForm(argLocalId, argName);
        }
        const auto id = formId(argData, argLocalId, argName);
        return id ? RE::TESForm::LookupByID(id) : nullptr;
    }
}
