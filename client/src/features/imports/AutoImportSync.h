// Scans loose CSV and JSON content files in Data/CHIM/ at kDataLoaded and uploads any that the
// connected CHIM server has not imported yet. Mirrors CHIM 3's automatic Data/CHIM/ CSV drop-folder
// workflow with SHA-256 deduplication so unchanged files are never re-uploaded on normal startups.
// Runs on its own background worker thread and never touches Skyrim game objects or delays dialogue.

#pragma once

#include "net/ApiClient.h"

#include <condition_variable>
#include <cstdint>
#include <filesystem>
#include <mutex>
#include <stop_token>
#include <string>
#include <thread>
#include <vector>

namespace chim {
    // One scanned loose import file in Data/CHIM/.
    struct ScannedImportFile {
        std::string           filename;
        std::string           kind;
        std::filesystem::path fullPath;
        std::uint64_t         size = 0;
        std::string           sha256;
    };

    // Shared automatic importer for loose Data/CHIM/ files. Public methods are safe from any thread.
    class AutoImportSync {
    public:
        static constexpr auto        IMPORT_FOLDER = "Data/CHIM";
        static constexpr std::size_t MAX_FILES = 128;
        static constexpr std::uint64_t MAX_FILE_BYTES = 4ull * 1024 * 1024;

        // Returns the shared instance, which lives for the whole process.
        static AutoImportSync& get();

        // Game thread at kDataLoaded: starts the background worker that scans Data/CHIM/ once.
        void startScan();

        // Handshake callback: triggers one sync when the server advertises csv_auto_import.
        void onHandshake(std::uint64_t argGeneration, bool argSupported);

        // Connection lost: cancels any running sync or file upload at the next boundary.
        void onConnectionLost();

    private:
        AutoImportSync() = default;

        // Worker thread: scans Data/CHIM/ once, then runs one sync for each supported handshake.
        void run();

        // Scans regular files directly inside Data/CHIM/ matching supported suffixes and computes SHA-256 hashes.
        static std::vector<ScannedImportFile> scanFolder(const std::filesystem::path& argRoot);

        // Runs one sync check and uploads every file the server asks for.
        void runSync(std::uint64_t argGeneration, std::stop_token argStop);

        // Uploads one file to POST /api/v1/imports/upload with its query metadata and logs the result.
        void uploadFile(const ScannedImportFile& argFile, std::uint64_t argGeneration, std::stop_token argStop);

        // True while argGeneration is still the active supported handshake and stop was not requested.
        bool isCurrent(std::uint64_t argGeneration, std::stop_token argStop) const;

        mutable std::mutex             mutex;
        std::condition_variable        wakeUp;
        std::thread                    worker;
        bool                           started = false;
        std::vector<ScannedImportFile> files;
        std::uint64_t                  requestedGeneration = 0;
        bool                           requestedSupported = false;
        std::uint64_t                  handledGeneration = 0;
        std::stop_source               runningStop;
    };
}
