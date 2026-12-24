// Reads the plugin folders a mod installs in Data/CHIM/Plugins/<id>/ (manifest plugin.json) and describes
// each one for the sync request: manifest id and version, the file list with SHA-256 hashes, the folder
// hash, missing game files and SKSE plugins, and any problem found. It touches no game objects, so it runs on a
// background thread. The rules are in docs/plugins/layout.md and docs/plugins/sync.md.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <filesystem>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // One file of a plugin folder, as listed and uploaded.
    struct PluginFile {
        // Relative path with / separators, UTF-8.
        std::string           path;
        std::filesystem::path fullPath;
        std::uint64_t         size = 0;
        // 64 lowercase hex digits.
        std::string           sha256;
    };

    // One scanned plugin folder.
    struct ScannedPlugin {
        std::string                id;
        // From the manifest; empty when the manifest could not be read.
        std::string                version;
        // The manifest's display name for HUD lines; empty when the manifest has none.
        std::string                name;
        // The manifest's load_script: the Papyrus script whose global OnChimGameLoaded() runs once per game load while
        // the plugin is enabled. Empty when the manifest has none or it is not a valid script name.
        std::string                loadScript;
        std::filesystem::path      folder;
        std::vector<PluginFile> files;
        std::uint64_t              size = 0;
        // The generated file list in sha256sum format; the folder hash is its SHA-256.
        std::string                listing;
        // Empty while error is set.
        std::string                folderHash;
        // Game file and SKSE plugin names from requires that are not loaded.
        std::vector<std::string>   missing;
        // A reason from sync.md, such as bad_manifest, bad_layout, too_large or needs_newer_game_api.
        std::optional<std::string> error;
    };

    // What the scan needs to know about the running game, collected on the game thread first.
    struct PluginScanInput {
        std::filesystem::path root;
        // The hash cache file; an empty path turns the cache off.
        std::filesystem::path cacheFile;
        // Loaded game file names (.esm, .esp, .esl), lowercase.
        std::vector<std::string> loadedGameFiles;
        // Answers whether an SKSE plugin with that name is loaded. Called on the scan thread.
        std::function<bool(const std::string&)> isSksePluginLoaded;
        // CHIM_API.GetApiLevel() of this chim.dll, for requires.game_api_level.
        std::int32_t gameApiLevel = 0;
    };

    // Scans plugin folders and builds the sync request entries.
    class PluginScan {
    public:
        static constexpr std::size_t   MAX_PLUGINS = 128;
        static constexpr std::size_t   MAX_FILES = 5000;
        static constexpr std::uint64_t MAX_FILE_BYTES = 16ull * 1024 * 1024;
        static constexpr std::uint64_t MAX_FOLDER_BYTES = 64ull * 1024 * 1024;
        static constexpr std::size_t   MAX_PATH_BYTES = 240;
        static constexpr std::size_t   MAX_MANIFEST_BYTES = 64 * 1024;
        // The name the generated list is uploaded under. A real file with this name at the folder root is ignored.
        static constexpr auto          LISTING_NAME = "checksums.sha256";
        static constexpr auto          MANIFEST_NAME = "plugin.json";

        // Scans every plugin folder under argInput.root, at most MAX_PLUGINS in ASCII order, and
        // rewrites the hash cache. Logs every folder it reads, ignores or refuses.
        static std::vector<ScannedPlugin> run(const PluginScanInput& argInput);

        // One entry of plugins[] in the sync request.
        static nlohmann::json syncEntry(const ScannedPlugin& argPlugin);

        // SHA-256 of argBytes as 64 lowercase hex digits, or nothing when hashing failed.
        static std::optional<std::string> sha256(const std::string& argBytes);
    };
}
