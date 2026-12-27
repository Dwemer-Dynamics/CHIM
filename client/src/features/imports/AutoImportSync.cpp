// AutoImportSync implementation. Scans loose Data/CHIM/ CSV and JSON packs on a background thread
// and synchronises them with POST /api/v1/imports/sync and POST /api/v1/imports/upload.

#include "features/imports/AutoImportSync.h"

#include "features/plugins/PluginScan.h"

#include <spdlog/spdlog.h>

#include <Windows.h>

#include <algorithm>
#include <array>
#include <format>
#include <fstream>
#include <optional>
#include <set>
#include <sstream>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        namespace fs = std::filesystem;

        constexpr auto SYNC_PATH = "/api/v1/imports/sync";
        constexpr auto UPLOAD_PATH = "/api/v1/imports/upload";

        // ASCII lowercase copy for case-insensitive suffix and filename checks.
        std::string lowerAscii(std::string argText) {
            std::transform(argText.begin(), argText.end(), argText.begin(), [](unsigned char argChar) {
                return static_cast<char>(argChar >= 'A' && argChar <= 'Z' ? argChar - 'A' + 'a' : argChar);
            });
            return argText;
        }

        // Percent-encodes one query value so spaces and punctuation in mod filenames travel safely.
        std::string encodeQuery(const std::string& argText) {
            constexpr std::string_view HEX = "0123456789ABCDEF";
            std::string encoded;
            encoded.reserve(argText.size());
            for (const auto character : argText) {
                const auto code = static_cast<unsigned char>(character);
                if ((code >= 'a' && code <= 'z') || (code >= 'A' && code <= 'Z') || (code >= '0' && code <= '9') ||
                    code == '-' || code == '_' || code == '.' || code == '~') {
                    encoded.push_back(character);
                } else {
                    encoded.push_back('%');
                    encoded.push_back(HEX[code >> 4]);
                    encoded.push_back(HEX[code & 0xF]);
                }
            }
            return encoded;
        }

        // Windows links and junctions are skipped so scanning never escapes Data/CHIM/.
        bool isReparsePoint(const fs::path& argPath) {
            const auto attributes = GetFileAttributesW(argPath.c_str());
            return attributes != INVALID_FILE_ATTRIBUTES && (attributes & FILE_ATTRIBUTE_REPARSE_POINT) != 0;
        }

        // Matches a filename against the supported CHIM 3 / CHIM 4 auto-import suffixes.
        std::optional<std::string> kindForFilename(const std::string& argFilename) {
            static constexpr std::array<std::pair<std::string_view, std::string_view>, 9> SUFFIXES = {{
                {"_descriptions.csv", "descriptions"},
                {"_descriptions.json", "descriptions"},
                {"_gestures.csv", "gestures"},
                {"_prompts.csv", "prompts"},
                {"_bios.csv", "biographies"},
                {"_bios.json", "biographies"},
                {"_oghma.csv", "oghma"},
                {"_oghma.json", "oghma"},
                {"_dynamicoghma.json", "dynamic_oghma"},
            }};
            if (argFilename.empty() || argFilename.size() > 205 || argFilename.front() == '.' || argFilename.find("..") != std::string::npos) {
                return std::nullopt;
            }
            const auto lowered = lowerAscii(argFilename);
            for (const auto& [suffix, kind] : SUFFIXES) {
                if (lowered.size() > suffix.size() && lowered.ends_with(suffix)) {
                    return std::string(kind);
                }
            }
            return std::nullopt;
        }

        // Reads one bounded file into memory, or returns nothing when unreadable or over the limit.
        std::optional<std::string> readBoundedFile(const fs::path& argPath, std::uint64_t argMaxBytes) {
            std::error_code error;
            const auto size = fs::file_size(argPath, error);
            if (error || size == 0 || size > argMaxBytes) {
                return std::nullopt;
            }
            std::ifstream stream(argPath, std::ios::binary);
            if (!stream) {
                return std::nullopt;
            }
            std::string bytes(static_cast<std::size_t>(size), '\0');
            stream.read(bytes.data(), static_cast<std::streamsize>(bytes.size()));
            if (!stream || static_cast<std::size_t>(stream.gcount()) != bytes.size()) {
                return std::nullopt;
            }
            return bytes;
        }
    }

    AutoImportSync& AutoImportSync::get() {
        // Lives for the lifetime of the DLL; never destroyed on unload.
        static auto* instance = new AutoImportSync();
        return *instance;
    }

    void AutoImportSync::startScan() {
        // Start the background scanner once at kDataLoaded.
        std::lock_guard lock(mutex);
        if (started) {
            return;
        }
        started = true;
        worker = std::thread(&AutoImportSync::run, this);
    }

    void AutoImportSync::onHandshake(std::uint64_t argGeneration, bool argSupported) {
        // Stop any older connection's sync and wake the worker for this generation.
        std::stop_source previous;
        {
            std::lock_guard lock(mutex);
            if (argGeneration == requestedGeneration && argSupported == requestedSupported) {
                return;
            }
            requestedGeneration = argGeneration;
            requestedSupported = argSupported;
            previous = std::move(runningStop);
            runningStop = std::stop_source{};
        }
        previous.request_stop();
        wakeUp.notify_one();
    }

    void AutoImportSync::onConnectionLost() {
        // Cancel any in-flight sync or upload so reconnect starts cleanly.
        std::stop_source previous;
        {
            std::lock_guard lock(mutex);
            requestedSupported = false;
            previous = std::move(runningStop);
            runningStop = std::stop_source{};
        }
        previous.request_stop();
    }

    void AutoImportSync::run() {
        // Scan Data/CHIM/ once on startup, then react to each compatible handshake generation.
        auto scanned = scanFolder(fs::path(IMPORT_FOLDER));
        {
            std::lock_guard lock(mutex);
            files = std::move(scanned);
        }

        for (;;) {
            std::uint64_t generation = 0;
            bool supported = false;
            std::stop_token stop;
            {
                std::unique_lock lock(mutex);
                wakeUp.wait(lock, [&]() { return requestedGeneration != handledGeneration; });
                generation = requestedGeneration;
                supported = requestedSupported;
                handledGeneration = generation;
                stop = runningStop.get_token();
            }
            if (!supported || stop.stop_requested()) {
                continue;
            }
            try {
                runSync(generation, stop);
            } catch (const std::exception& argError) {
                spdlog::error("auto_import_sync_failed reason=exception error=\"{}\"", argError.what());
            }
        }
    }

    std::vector<ScannedImportFile> AutoImportSync::scanFolder(const fs::path& argRoot) {
        // Collect regular matching files directly under Data/CHIM/ in deterministic alphabetical order.
        std::vector<ScannedImportFile> result;
        std::error_code error;
        if (!fs::is_directory(argRoot, error)) {
            spdlog::info("auto_import_scan_done count=0 reason=no_folder");
            return result;
        }

        std::vector<fs::path> entries;
        for (fs::directory_iterator entry(argRoot, fs::directory_options::skip_permission_denied, error);
             !error && entry != fs::directory_iterator(); entry.increment(error)) {
            std::error_code entryError;
            if (isReparsePoint(entry->path()) || !entry->is_regular_file(entryError)) {
                continue;
            }
            entries.push_back(entry->path());
        }
        if (error) {
            spdlog::warn("auto_import_scan_incomplete error=\"{}\"", error.message());
        }

        std::sort(entries.begin(), entries.end(), [](const fs::path& argLeft, const fs::path& argRight) {
            return argLeft.filename().generic_u8string() < argRight.filename().generic_u8string();
        });

        std::set<std::string> seenLower;
        for (const auto& filePath : entries) {
            const auto u8Name = filePath.filename().generic_u8string();
            const std::string filename(u8Name.begin(), u8Name.end());
            const auto kind = kindForFilename(filename);
            if (!kind) {
                continue;
            }
            if (!seenLower.insert(lowerAscii(filename)).second) {
                continue;
            }
            if (result.size() >= MAX_FILES) {
                spdlog::warn("auto_import_file_ignored file={} reason=too_many", filename);
                continue;
            }
            std::error_code sizeError;
            const auto size = fs::file_size(filePath, sizeError);
            if (sizeError || size == 0 || size > MAX_FILE_BYTES) {
                spdlog::warn("auto_import_file_ignored file={} reason={} size={}", filename,
                    sizeError ? "unreadable" : (size == 0 ? "empty" : "too_large"), size);
                continue;
            }
            const auto bytes = readBoundedFile(filePath, MAX_FILE_BYTES);
            if (!bytes) {
                spdlog::warn("auto_import_file_ignored file={} reason=read_failed", filename);
                continue;
            }
            const auto digest = PluginScan::sha256(*bytes);
            if (!digest) {
                spdlog::warn("auto_import_file_ignored file={} reason=hash_failed", filename);
                continue;
            }
            result.push_back({filename, *kind, filePath, size, *digest});
        }
        spdlog::info("auto_import_scan_done count={}", result.size());
        return result;
    }

    void AutoImportSync::runSync(std::uint64_t argGeneration, std::stop_token argStop) {
        // Ask the server which scanned file hashes are missing, then upload only those files.
        std::vector<ScannedImportFile> snapshot;
        {
            std::lock_guard lock(mutex);
            snapshot = files;
        }
        if (snapshot.empty()) {
            return;
        }

        nlohmann::json list = nlohmann::json::array();
        for (const auto& file : snapshot) {
            list.push_back({
                {"filename", file.filename},
                {"kind", file.kind},
                {"sha256", file.sha256},
                {"size", file.size},
            });
        }
        const auto payload = nlohmann::json{{"files", std::move(list)}}.dump();
        const auto response = ApiClient::get().postAutoImportSync(payload, argStop);
        if (!isCurrent(argGeneration, argStop)) {
            return;
        }
        if (response.status != 200 || !response.body.is_object() || response.body.value("type", "") != "imports.synced" ||
            !response.body.contains("need") || !response.body["need"].is_array()) {
            spdlog::warn("auto_import_sync_failed status={} error={}", response.status, response.error);
            return;
        }

        const auto& need = response.body["need"];
        const auto skipped = response.body.contains("skipped") && response.body["skipped"].is_array() ? response.body["skipped"].size() : 0;
        spdlog::info("auto_import_sync_answered need={} skipped={}", need.size(), skipped);

        for (const auto& wanted : need) {
            if (!isCurrent(argGeneration, argStop)) {
                return;
            }
            if (!wanted.is_string()) {
                continue;
            }
            const auto& name = wanted.get_ref<const std::string&>();
            const auto found = std::find_if(snapshot.begin(), snapshot.end(), [&name](const ScannedImportFile& argFile) {
                return argFile.filename == name;
            });
            if (found != snapshot.end()) {
                uploadFile(*found, argGeneration, argStop);
            }
        }
    }

    void AutoImportSync::uploadFile(const ScannedImportFile& argFile, std::uint64_t argGeneration, std::stop_token argStop) {
        // Read the file fresh before uploading so a changed file sends its actual bytes and hash.
        const auto bytes = readBoundedFile(argFile.fullPath, MAX_FILE_BYTES);
        if (!bytes) {
            spdlog::warn("auto_import_file_failed file={} reason=read_failed", argFile.filename);
            return;
        }
        const auto digest = PluginScan::sha256(*bytes);
        if (!digest) {
            spdlog::warn("auto_import_file_failed file={} reason=hash_failed", argFile.filename);
            return;
        }
        const bool isJson = lowerAscii(argFile.filename).ends_with(".json");
        const auto path = std::format("{}?kind={}&filename={}&sha256={}", UPLOAD_PATH, encodeQuery(argFile.kind),
            encodeQuery(argFile.filename), *digest);
        const auto response = ApiClient::get().postAutoImportFile(path, *bytes, isJson ? "application/json" : "text/csv", argStop);
        if (!isCurrent(argGeneration, argStop)) {
            return;
        }
        if (response.status == 200 && response.body.is_object()) {
            const auto status = response.body.value("status", "unknown");
            spdlog::info("auto_import_file_done file={} kind={} status={}", argFile.filename, argFile.kind, status);
        } else {
            std::string reason = response.error;
            if (response.body.is_object() && response.body.contains("message") && response.body["message"].is_string()) {
                reason = response.body["message"].get<std::string>();
            }
            spdlog::warn("auto_import_file_failed file={} kind={} status={} reason=\"{}\"", argFile.filename, argFile.kind,
                response.status, reason);
        }
    }

    bool AutoImportSync::isCurrent(std::uint64_t argGeneration, std::stop_token argStop) const {
        // Keep uploads bound to the active handshake generation.
        std::lock_guard lock(mutex);
        return !argStop.stop_requested() && requestedSupported && requestedGeneration == argGeneration;
    }
}
