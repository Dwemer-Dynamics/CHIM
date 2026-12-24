// Load order and rid formatting. See ReferenceResolver.h.

#include "features/references/ReferenceResolver.h"
#include "skyrim/PluginForms.h"

#include "net/ApiClient.h"

#include <charconv>
#include <format>

namespace chim {
    void ReferenceResolver::sendLoadOrder(std::function<void()> argOnAccepted) {
        // The load order is built here, on the game thread, because TESDataHandler is engine data;
        // only the finished JSON goes to the network worker.
        dataLoaded = true;
        auto loadOrder = buildLoadOrder();
        if (loadOrder.is_null()) {
            return;
        }
        const auto fileCount = loadOrder["game_files"].size();
        const bool queued = ApiClient::get().post(LOAD_ORDER_PATH, std::move(loadOrder), [fileCount, onAccepted = std::move(argOnAccepted)](const ApiResponse& argResponse) {
            if (argResponse.status == 200) {
                const auto stored = argResponse.body.is_object() ? argResponse.body.value("game_files", 0) : 0;
                spdlog::info("load_order_synchronized sent={} stored={}", fileCount, stored);
                if (onAccepted) {
                    onAccepted();
                }
            } else if (argResponse.status == 0) {
                spdlog::warn("load_order_failed reason=no_response error={}", argResponse.error);
            } else {
                const auto error = argResponse.body.is_object() && argResponse.body.contains("error") ? argResponse.body["error"].dump() : "";
                spdlog::warn("load_order_rejected status={} error={}", argResponse.status, error);
            }
        });
        if (queued) {
            spdlog::info("load_order_queued game_files={}", fileCount);
        }
    }

    void ReferenceResolver::sendLoadOrderIfDataLoaded() {
        // A socket that connects during the loading screen is covered by the kDataLoaded send.
        if (dataLoaded) {
            sendLoadOrder();
        }
    }

    std::string ReferenceResolver::toRid(RE::FormID argFormId) {
        // 0x14 becomes "00000014", the exact form the server stores and returns.
        return std::format("{:08X}", argFormId);
    }

    std::string ReferenceResolver::owningPlugin(RE::FormID argFormId) {
        // The prefix is the only reliable owner: a form's source file list may start with a plugin
        // that only overrides it (seen with USSEP and Alternate Start on Skyrim.esm references).
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler) {
            return {};
        }
        const auto      prefix = argFormId >> 24;
        const RE::TESFile* file = nullptr;
        if (prefix == 0xFE) {
            file = PluginForms::loadedLightFile(*dataHandler, static_cast<std::uint16_t>((argFormId >> 12) & 0xFFF));
        } else if (prefix < 0xFE) {
            file = dataHandler->LookupLoadedModByIndex(static_cast<std::uint8_t>(prefix));
        }
        return file ? std::string(file->GetFilename()) : std::string();
    }

    RE::FormID ReferenceResolver::localFormId(RE::FormID argFormId) {
        // Same split as owningPlugin(): FE xxx yyy keeps yyy, any other prefix keeps the low six digits.
        return (argFormId >> 24) == 0xFE ? (argFormId & 0xFFF) : (argFormId & 0xFFFFFF);
    }

    bool ReferenceResolver::isRuntimeForm(RE::FormID argFormId) {
        // FF is the load order slot the engine reserves for forms it creates, such as PlaceAtMe copies.
        return (argFormId >> 24) == 0xFF;
    }

    std::optional<RE::FormID> ReferenceResolver::parseRid(std::string_view argText) {
        // from_chars accepts no sign or prefix, so "0x14" and "-1" are refused like other junk.
        RE::FormID formId = 0;
        if (argText.empty() || argText.size() > 8) {
            return std::nullopt;
        }
        const auto [end, error] = std::from_chars(argText.data(), argText.data() + argText.size(), formId, 16);
        if (error != std::errc() || end != argText.data() + argText.size()) {
            return std::nullopt;
        }
        return formId;
    }

    RE::Actor* ReferenceResolver::findActor(std::string_view argPlugin, RE::FormID argLocalFormId) {
        // LookupForm places the local FormID in the plugin's current load order slot, normal or light.
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler || argPlugin.empty()) {
            return nullptr;
        }
        return PluginForms::lookup<RE::Actor>(*dataHandler, argLocalFormId, argPlugin);
    }

    RE::Actor* ReferenceResolver::findActor(RE::FormID argFormId) {
        // A runtime FormID is already complete; it only has to exist and be an actor.
        return RE::TESForm::LookupByID<RE::Actor>(argFormId);
    }

    nlohmann::json ReferenceResolver::buildLoadOrder() {
        // The data handler's compiled file lists hold only the loaded game files, already in load order.
        // Skyrim VR has light plugins only through skyrimvresl.dll, whose list PluginForms reads.
        auto* dataHandler = RE::TESDataHandler::GetSingleton();
        if (!dataHandler) {
            spdlog::error("load_order_skipped reason=no_data_handler");
            return nullptr;
        }

        auto gameFiles = nlohmann::json::array();
        const auto* const* mods = dataHandler->GetLoadedMods();
        for (std::uint32_t index = 0; mods && index < dataHandler->GetLoadedModCount(); ++index) {
            if (const auto* file = mods[index]) {
                gameFiles.push_back({{"name", std::string(file->GetFilename())}, {"compile_index", file->GetCompileIndex()}});
            }
        }
        for (const auto* file : PluginForms::loadedLightFiles(*dataHandler)) {
            if (file) {
                gameFiles.push_back({{"name", std::string(file->GetFilename())}, {"is_light", true}, {"small_file_compile_index", file->GetSmallFileCompileIndex()}});
            }
        }
        return {{"type", "load_order"}, {"game_files", std::move(gameFiles)}};
    }
}
