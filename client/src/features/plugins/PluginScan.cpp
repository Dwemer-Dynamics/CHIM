// PluginScan implementation. Hashing uses Windows CNG (bcrypt). File hashes are kept in a cache keyed
// by full path, size and last-write time, so a folder that did not change is not read again.

#include "features/plugins/PluginScan.h"

#include <spdlog/spdlog.h>

#include <Windows.h>
#include <bcrypt.h>

#include <algorithm>
#include <array>
#include <fstream>
#include <regex>
#include <set>
#include <string_view>
#include <system_error>
#include <unordered_map>
#include <utility>

namespace chim {
    namespace {
        namespace fs = std::filesystem;

        // Cache file layout version; a file with another version is rebuilt.
        constexpr int           CACHE_VERSION = 1;
        constexpr std::size_t   READ_CHUNK_BYTES = 1024 * 1024;
        constexpr std::uint32_t MAX_REQUIRES_GAME_FILES = 32;
        // requires.script_extender.
        constexpr std::uint32_t MAX_REQUIRES_SCRIPT_EXTENDER = 16;
        // The manifest allows 1-100 characters; a longer name is ignored and the id is shown instead.
        constexpr std::size_t   MAX_NAME_BYTES = 400;

        // SHA-256 through Windows CNG; the handles are released when it goes out of scope.
        class Sha256 {
        public:
            Sha256() {
                // One provider and one hash object per digest keeps the class simple; the cost is small next to file reads.
                ready = BCRYPT_SUCCESS(BCryptOpenAlgorithmProvider(&algorithm, BCRYPT_SHA256_ALGORITHM, nullptr, 0)) &&
                        BCRYPT_SUCCESS(BCryptCreateHash(algorithm, &hash, nullptr, 0, nullptr, 0, 0));
            }

            ~Sha256() {
                // Release in reverse order of creation.
                if (hash) {
                    BCryptDestroyHash(hash);
                }
                if (algorithm) {
                    BCryptCloseAlgorithmProvider(algorithm, 0);
                }
            }

            Sha256(const Sha256&) = delete;
            Sha256& operator=(const Sha256&) = delete;

            // Adds argSize bytes; false when hashing failed.
            bool append(const char* argData, std::size_t argSize) {
                return ready && BCRYPT_SUCCESS(BCryptHashData(hash, reinterpret_cast<PUCHAR>(const_cast<char*>(argData)), static_cast<ULONG>(argSize), 0));
            }

            // Ends the digest and returns it as lowercase hex, or nothing when hashing failed.
            std::optional<std::string> finish() {
                std::array<unsigned char, 32> bytes{};
                if (!ready || !BCRYPT_SUCCESS(BCryptFinishHash(hash, bytes.data(), static_cast<ULONG>(bytes.size()), 0))) {
                    return std::nullopt;
                }
                constexpr std::string_view HEX = "0123456789abcdef";
                std::string text;
                text.reserve(bytes.size() * 2);
                for (const auto byte : bytes) {
                    text.push_back(HEX[byte >> 4]);
                    text.push_back(HEX[byte & 0xF]);
                }
                return text;
            }

        private:
            BCRYPT_ALG_HANDLE  algorithm = nullptr;
            BCRYPT_HASH_HANDLE hash = nullptr;
            bool               ready = false;
        };

        // One remembered file hash.
        struct CachedHash {
            std::uint64_t size = 0;
            std::int64_t  writeTime = 0;
            std::string   sha256;
        };
        using HashCache = std::unordered_map<std::string, CachedHash>;

        // A path as UTF-8 with / separators.
        std::string toUtf8(const fs::path& argPath) {
            const auto text = argPath.generic_u8string();
            return std::string(text.begin(), text.end());
        }

        // ASCII lowercase copy, for game file names and case collisions.
        std::string lower(std::string argText) {
            std::transform(argText.begin(), argText.end(), argText.begin(), [](unsigned char argChar) {
                return static_cast<char>(argChar >= 'A' && argChar <= 'Z' ? argChar - 'A' + 'a' : argChar);
            });
            return argText;
        }

        // Windows links and junctions are never followed or uploaded.
        bool isReparsePoint(const fs::path& argPath) {
            const auto attributes = GetFileAttributesW(argPath.c_str());
            return attributes != INVALID_FILE_ATTRIBUTES && (attributes & FILE_ATTRIBUTE_REPARSE_POINT) != 0;
        }

        // A relative path the server accepts: at most MAX_PATH_BYTES, no control characters, no empty or dot-dot segment.
        bool isValidPath(const std::string& argPath) {
            if (argPath.empty() || argPath.size() > PluginScan::MAX_PATH_BYTES || argPath.front() == '/' || argPath.back() == '/' ||
                argPath.find("//") != std::string::npos) {
                return false;
            }
            for (const auto character : argPath) {
                const auto code = static_cast<unsigned char>(character);
                if (code < 0x20 || code == 0x7F || character == '\\') {
                    return false;
                }
            }
            return argPath != ".." && !argPath.starts_with("../") && argPath.find("/../") == std::string::npos && !argPath.ends_with("/..");
        }

        // True when any segment of argRelative starts with a dot, such as .git/ or .vs/.
        bool isHiddenPath(const fs::path& argRelative) {
            for (const auto& segment : argRelative) {
                const auto text = segment.native();
                if (!text.empty() && text.front() == L'.') {
                    return true;
                }
            }
            return false;
        }

        // Reads the cache; a missing, unreadable or foreign file gives an empty cache, which is then rebuilt.
        HashCache loadCache(const fs::path& argFile) {
            HashCache cache;
            if (argFile.empty()) {
                return cache;
            }
            std::ifstream stream(argFile, std::ios::binary);
            if (!stream) {
                return cache;
            }
            const auto document = nlohmann::json::parse(stream, nullptr, false);
            if (!document.is_object() || document.value("version", 0) != CACHE_VERSION || !document.contains("files") || !document["files"].is_object()) {
                spdlog::warn("plugin_hash_cache_rebuilt reason=unreadable");
                return cache;
            }
            for (const auto& [path, entry] : document["files"].items()) {
                if (entry.is_object() && entry.contains("size") && entry["size"].is_number_unsigned() && entry.contains("time") &&
                    entry["time"].is_number_integer() && entry.contains("sha256") && entry["sha256"].is_string() &&
                    entry["sha256"].get_ref<const std::string&>().size() == 64) {
                    cache[path] = {entry["size"].get<std::uint64_t>(), entry["time"].get<std::int64_t>(), entry["sha256"].get<std::string>()};
                }
            }
            return cache;
        }

        // Writes the cache through a temporary file, so a crash never leaves half a file behind.
        void saveCache(const fs::path& argFile, const HashCache& argCache) {
            if (argFile.empty()) {
                return;
            }
            auto files = nlohmann::json::object();
            for (const auto& [path, entry] : argCache) {
                files[path] = {{"size", entry.size}, {"time", entry.writeTime}, {"sha256", entry.sha256}};
            }
            const nlohmann::json document = {{"version", CACHE_VERSION}, {"files", std::move(files)}};
            auto temporary = argFile;
            temporary += L".tmp";
            {
                std::ofstream stream(temporary, std::ios::binary | std::ios::trunc);
                stream << document.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
                if (!stream) {
                    spdlog::warn("plugin_hash_cache_not_saved reason=write_failed");
                    return;
                }
            }
            std::error_code error;
            fs::rename(temporary, argFile, error);
            if (error) {
                spdlog::warn("plugin_hash_cache_not_saved reason=rename_failed error={}", error.message());
            }
        }

        // Hashes one file in chunks, or nothing when it cannot be read.
        std::optional<std::string> hashFile(const fs::path& argFile) {
            std::ifstream stream(argFile, std::ios::binary);
            if (!stream) {
                return std::nullopt;
            }
            Sha256 digest;
            std::string buffer(READ_CHUNK_BYTES, '\0');
            while (stream) {
                stream.read(buffer.data(), static_cast<std::streamsize>(buffer.size()));
                const auto count = static_cast<std::size_t>(stream.gcount());
                if (count > 0 && !digest.append(buffer.data(), count)) {
                    return std::nullopt;
                }
            }
            if (!stream.eof()) {
                return std::nullopt;
            }
            return digest.finish();
        }

        // Reads the manifest. Sets argPlugin.error to bad_manifest when it cannot be used, or to needs_newer_game_api when
        // requires.game_api_level is above this chim.dll's level. Returns false when the folder must be ignored because the
        // manifest names another id.
        bool readManifest(ScannedPlugin& argPlugin, const PluginScanInput& argInput) {
            const auto file = argPlugin.folder / PluginScan::MANIFEST_NAME;
            std::error_code error;
            const auto size = fs::file_size(file, error);
            if (error || size > PluginScan::MAX_MANIFEST_BYTES) {
                spdlog::warn("plugin_manifest_refused id={} reason={}", argPlugin.id, error ? "missing" : "too_large");
                argPlugin.error = "bad_manifest";
                return true;
            }
            std::ifstream stream(file, std::ios::binary);
            const auto manifest = nlohmann::json::parse(stream, nullptr, false);
            if (!manifest.is_object() || !manifest.contains("id") || !manifest["id"].is_string()) {
                spdlog::warn("plugin_manifest_refused id={} reason=not_parsed", argPlugin.id);
                argPlugin.error = "bad_manifest";
                return true;
            }
            if (manifest["id"].get_ref<const std::string&>() != argPlugin.id) {
                spdlog::warn("plugin_ignored folder={} reason=name_mismatch", argPlugin.id);
                return false;
            }
            // chim refuses the whole sync request when one entry's version is not SemVer, so such a manifest is
            // refused here and only its own plugin fails.
            static const std::regex VERSION_PATTERN(R"(^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$)");
            const auto version = manifest.find("version");
            if (version == manifest.end() || !version->is_string() || version->get_ref<const std::string&>().size() > 64 ||
                !std::regex_match(version->get_ref<const std::string&>(), VERSION_PATTERN)) {
                spdlog::warn("plugin_manifest_refused id={} reason=bad_version", argPlugin.id);
                argPlugin.error = "bad_manifest";
                return true;
            }
            argPlugin.version = version->get<std::string>();
            const auto name = manifest.find("name");
            if (name != manifest.end() && name->is_string() && name->get_ref<const std::string&>().size() <= MAX_NAME_BYTES) {
                argPlugin.name = name->get<std::string>();
            }
            // An invalid load_script is only ignored here; the server judges the manifest.
            static const std::regex SCRIPT_PATTERN("^[A-Za-z_][A-Za-z0-9_]{0,63}$");
            const auto loadScript = manifest.find("load_script");
            if (loadScript != manifest.end()) {
                if (loadScript->is_string() && std::regex_match(loadScript->get_ref<const std::string&>(), SCRIPT_PATTERN)) {
                    argPlugin.loadScript = loadScript->get<std::string>();
                } else {
                    spdlog::warn("plugin_load_script_ignored id={} reason=invalid", argPlugin.id);
                }
            }

            // requires.game_files, requires.script_extender and requires.game_api_level
            // are checked here because only the game knows what is loaded and which game API it has.
            const auto requirements = manifest.find("requires");
            if (requirements == manifest.end() || !requirements->is_object()) {
                return true;
            }
            const auto level = requirements->find("game_api_level");
            if (level != requirements->end() && level->is_number_integer() && level->get<std::int64_t>() > argInput.gameApiLevel) {
                spdlog::warn("plugin_refused id={} reason=needs_newer_game_api level={} have={}", argPlugin.id, level->get<std::int64_t>(),
                    argInput.gameApiLevel);
                argPlugin.error = "needs_newer_game_api";
                return true;
            }
            const auto gameFiles = requirements->find("game_files");
            if (gameFiles != requirements->end() && gameFiles->is_array()) {
                std::uint32_t count = 0;
                for (const auto& gameFile : *gameFiles) {
                    if (!gameFile.is_string() || ++count > MAX_REQUIRES_GAME_FILES) {
                        continue;
                    }
                    const auto& name = gameFile.get_ref<const std::string&>();
                    if (std::find(argInput.loadedGameFiles.begin(), argInput.loadedGameFiles.end(), lower(name)) == argInput.loadedGameFiles.end()) {
                        argPlugin.missing.push_back(name);
                    }
                }
            }
            std::uint32_t extenderCount = 0;
            const auto extender = requirements->find("script_extender");
            if (extender != requirements->end() && extender->is_array()) {
                for (const auto& sksePlugin : *extender) {
                    if (!sksePlugin.is_string() || ++extenderCount > MAX_REQUIRES_SCRIPT_EXTENDER) {
                        continue;
                    }
                    const auto& name = sksePlugin.get_ref<const std::string&>();
                    if ((!argInput.isSksePluginLoaded || !argInput.isSksePluginLoaded(name)) &&
                        std::find(argPlugin.missing.begin(), argPlugin.missing.end(), name) == argPlugin.missing.end()) {
                        argPlugin.missing.push_back(name);
                    }
                }
            }
            return true;
        }

        // Lists the folder's files and checks the layout limits. Sets argPlugin.error on the first problem.
        void listFiles(ScannedPlugin& argPlugin) {
            std::error_code error;
            fs::recursive_directory_iterator entry(argPlugin.folder, fs::directory_options::skip_permission_denied, error);
            std::set<std::string> lowerPaths;
            for (; !error && entry != fs::recursive_directory_iterator(); entry.increment(error)) {
                const auto relative = entry->path().lexically_relative(argPlugin.folder);
                std::error_code entryError;
                // Hidden folders and links are not entered, and their files are not listed.
                if (isHiddenPath(relative) || isReparsePoint(entry->path())) {
                    if (entry->is_directory(entryError)) {
                        entry.disable_recursion_pending();
                    }
                    continue;
                }
                if (!entry->is_regular_file(entryError)) {
                    continue;
                }
                const auto path = toUtf8(relative);
                if (path == PluginScan::LISTING_NAME) {
                    spdlog::info("plugin_file_ignored id={} path={} reason=reserved_name", argPlugin.id, path);
                    continue;
                }
                if (!isValidPath(path) || !lowerPaths.insert(lower(path)).second) {
                    spdlog::warn("plugin_refused id={} reason=bad_layout path={}", argPlugin.id, path);
                    argPlugin.error = "bad_layout";
                    return;
                }
                const auto size = entry->file_size(entryError);
                if (entryError) {
                    error = entryError;
                    break;
                }
                argPlugin.size += size;
                if (argPlugin.files.size() >= PluginScan::MAX_FILES || size > PluginScan::MAX_FILE_BYTES ||
                    argPlugin.size > PluginScan::MAX_FOLDER_BYTES) {
                    spdlog::warn("plugin_refused id={} reason=too_large path={} files={} size={}", argPlugin.id, path, argPlugin.files.size() + 1,
                        argPlugin.size);
                    argPlugin.error = "too_large";
                    return;
                }
                argPlugin.files.push_back({path, entry->path(), size, {}});
            }
            if (error) {
                spdlog::warn("plugin_refused id={} reason=bad_layout error=\"{}\"", argPlugin.id, error.message());
                argPlugin.error = "bad_layout";
            }
        }

        // Hashes every listed file, reusing cached hashes, then builds the list and the folder hash.
        void hashFiles(ScannedPlugin& argPlugin, const HashCache& argOldCache, HashCache& argNewCache) {
            // Byte order of the UTF-8 paths, as sha256sum lists them.
            std::sort(argPlugin.files.begin(), argPlugin.files.end(), [](const PluginFile& argLeft, const PluginFile& argRight) {
                return argLeft.path < argRight.path;
            });
            std::size_t hashed = 0;
            for (auto& file : argPlugin.files) {
                std::error_code error;
                const auto writeTime = fs::last_write_time(file.fullPath, error).time_since_epoch().count();
                const auto key = toUtf8(file.fullPath);
                const auto cached = argOldCache.find(key);
                if (!error && cached != argOldCache.end() && cached->second.size == file.size && cached->second.writeTime == writeTime) {
                    file.sha256 = cached->second.sha256;
                } else {
                    const auto digest = hashFile(file.fullPath);
                    if (!digest) {
                        spdlog::warn("plugin_refused id={} reason=bad_layout path={} detail=unreadable", argPlugin.id, file.path);
                        argPlugin.error = "bad_layout";
                        return;
                    }
                    file.sha256 = *digest;
                    ++hashed;
                }
                if (!error) {
                    argNewCache[key] = {file.size, writeTime, file.sha256};
                }
                argPlugin.listing += file.sha256 + "  " + file.path + "\n";
            }
            const auto folderHash = PluginScan::sha256(argPlugin.listing);
            if (!folderHash) {
                spdlog::error("plugin_refused id={} reason=bad_layout detail=hash_failed", argPlugin.id);
                argPlugin.error = "bad_layout";
                return;
            }
            argPlugin.folderHash = *folderHash;
            spdlog::info("plugin_hashed id={} files={} hashed={} cached={}", argPlugin.id, argPlugin.files.size(), hashed,
                argPlugin.files.size() - hashed);
        }
    }

    std::vector<ScannedPlugin> PluginScan::run(const PluginScanInput& argInput) {
        // 1. Folder names in ASCII order, valid ids only, at most MAX_PLUGINS.
        std::vector<ScannedPlugin> plugins;
        std::error_code error;
        if (!fs::is_directory(argInput.root, error)) {
            spdlog::info("plugin_scan_done count=0 reason=no_folder");
            return plugins;
        }
        static const std::regex ID_PATTERN("^[a-z][a-z0-9]*(-[a-z0-9]+)*$");
        std::vector<std::string> names;
        for (fs::directory_iterator entry(argInput.root, fs::directory_options::skip_permission_denied, error); !error && entry != fs::directory_iterator();
             entry.increment(error)) {
            const auto name = toUtf8(entry->path().filename());
            if (name.starts_with('.') || isReparsePoint(entry->path())) {
                continue;
            }
            std::error_code entryError;
            if (!entry->is_directory(entryError)) {
                spdlog::info("plugin_ignored path={} reason=not_a_folder", name);
                continue;
            }
            if (name.size() > 64 || !std::regex_match(name, ID_PATTERN)) {
                spdlog::warn("plugin_ignored folder={} reason=bad_id", name);
                continue;
            }
            names.push_back(name);
        }
        if (error) {
            spdlog::warn("plugin_scan_incomplete error=\"{}\"", error.message());
        }
        std::sort(names.begin(), names.end());
        if (names.size() > MAX_PLUGINS) {
            for (std::size_t index = MAX_PLUGINS; index < names.size(); ++index) {
                spdlog::warn("plugin_ignored folder={} reason=too_many", names[index]);
            }
            names.resize(MAX_PLUGINS);
        }

        // 2. Each folder: manifest, requires, file list and limits, then hashes.
        const auto oldCache = loadCache(argInput.cacheFile);
        HashCache  newCache;
        for (const auto& name : names) {
            ScannedPlugin plugin;
            plugin.id = name;
            plugin.folder = argInput.root / fs::path(std::u8string(name.begin(), name.end()));
            if (!readManifest(plugin, argInput)) {
                continue;
            }
            if (!plugin.error) {
                listFiles(plugin);
            }
            if (!plugin.error) {
                hashFiles(plugin, oldCache, newCache);
            }
            if (plugin.error) {
                plugin.folderHash.clear();
                plugin.listing.clear();
            }
            spdlog::info("plugin_scanned id={} version={} files={} size={} folder_hash={} missing={} error={}", plugin.id, plugin.version,
                plugin.files.size(), plugin.size, plugin.folderHash, plugin.missing.size(), plugin.error.value_or("none"));
            plugins.push_back(std::move(plugin));
        }
        saveCache(argInput.cacheFile, newCache);
        spdlog::info("plugin_scan_done count={}", plugins.size());
        return plugins;
    }

    nlohmann::json PluginScan::syncEntry(const ScannedPlugin& argPlugin) {
        // files and size cover the listed files only; the generated list itself is not counted.
        return {
            {"id", argPlugin.id},
            {"version", argPlugin.version},
            {"folder_hash", argPlugin.folderHash},
            {"files", argPlugin.files.size()},
            {"size", argPlugin.size},
            {"missing", argPlugin.missing},
            {"error", argPlugin.error ? nlohmann::json(*argPlugin.error) : nlohmann::json(nullptr)},
        };
    }

    std::optional<std::string> PluginScan::sha256(const std::string& argBytes) {
        // One digest over the whole string.
        Sha256 digest;
        if (!digest.append(argBytes.data(), argBytes.size())) {
            return std::nullopt;
        }
        return digest.finish();
    }
}
