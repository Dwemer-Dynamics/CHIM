// Worldspace LOD settings. See WorldLod.h. The file is read whole through the resource system, the way
// BglTerrain reads terrain textures, so archive and loose files of mods are both seen.
#include "skyrim/WorldLod.h"

#include "core/Text.h"

#include <array>
#include <cstring>
#include <format>

namespace chim {
    namespace {
        constexpr std::size_t FILE_BYTES = 16;

        // A level the LOD system can use: a power of two from 1 to MAX_LEVEL.
        bool isLevel(int argLevel) {
            return argLevel > 0 && argLevel <= WorldLod::MAX_LEVEL && (argLevel & (argLevel - 1)) == 0;
        }

        // Reads and checks LODSettings\<argEditorId>.lod; nothing when it is missing or malformed.
        std::optional<WorldLod::Settings> readSettings(const std::string& argEditorId) {
            RE::BSResourceNiBinaryStream stream(std::format("LODSettings\\{}.lod", argEditorId));
            if (!stream.good() || !stream.stream || stream.stream->totalSize != FILE_BYTES) {
                return std::nullopt;
            }
            std::array<std::uint8_t, FILE_BYTES> bytes{};
            if (!stream.read(bytes.data(), FILE_BYTES)) {
                return std::nullopt;
            }
            // Little-endian, as the game writes it; x64 Windows is little-endian too.
            std::int16_t  x0 = 0, y0 = 0;
            std::int32_t  stride = 0, minLevel = 0, maxLevel = 0;
            std::memcpy(&x0, bytes.data(), 2);
            std::memcpy(&y0, bytes.data() + 2, 2);
            std::memcpy(&stride, bytes.data() + 4, 4);
            std::memcpy(&minLevel, bytes.data() + 8, 4);
            std::memcpy(&maxLevel, bytes.data() + 12, 4);
            if (stride <= 0 || stride > WorldLod::MAX_STRIDE || !isLevel(minLevel) || !isLevel(maxLevel) || minLevel > maxLevel) {
                spdlog::warn("world_lod_invalid editor_id={} stride={} min_level={} max_level={}", argEditorId, stride, minLevel, maxLevel);
                return std::nullopt;
            }
            return WorldLod::Settings{x0, y0, stride, minLevel, maxLevel};
        }
    }

    std::optional<WorldLod::Settings> WorldLod::of(const RE::TESWorldSpace* argWorld) {
        // The answer, found or not, is kept for the process: the load order does not change while it runs.
        if (!argWorld) {
            return std::nullopt;
        }
        const auto formId = argWorld->GetFormID();
        {
            std::lock_guard lock(cacheMutex);
            if (const auto found = cache.find(formId); found != cache.end()) {
                return found->second;
            }
        }
        const auto editorId = Text::from(argWorld->GetFormEditorID());
        std::optional<Settings> settings;
        if (!editorId.empty() && editorId.find_first_of("\\/:*?\"<>|") == std::string::npos) {
            settings = readSettings(editorId);
        }
        if (settings) {
            spdlog::info("world_lod editor_id={} x0={} y0={} stride={} min_level={} max_level={}", editorId, settings->x0, settings->y0, settings->stride,
                settings->minLevel, settings->maxLevel);
        }
        std::lock_guard lock(cacheMutex);
        cache.emplace(formId, settings);
        return settings;
    }
}
