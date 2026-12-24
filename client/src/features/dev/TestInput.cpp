// TestInput implementation. File work runs on the watcher thread; the line is sent from a game task.

#include "features/dev/TestInput.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "skyrim/GameTask.h"
#include "ui/ChatView.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <atomic>
#include <chrono>
#include <fstream>
#include <optional>
#include <string>
#include <system_error>
#include <thread>
#include <utility>

namespace chim {
    namespace {
        namespace fs = std::filesystem;

        constexpr auto POLL_INTERVAL = std::chrono::seconds(1);
    }

    void TestInput::start() {
        // The thread is never joined: like the other process-long workers it ends with the game.
        static std::atomic<bool> started{false};
        const auto& folderText = Config::get().devTestInputFolder;
        if (folderText.empty() || started.exchange(true)) {
            return;
        }
        const fs::path folder(std::u8string(folderText.begin(), folderText.end()));
        std::error_code error;
        spdlog::warn("dev_test_input_started folder={} exists={}", folderText, fs::is_directory(folder, error));
        std::thread([folder]() {
            while (true) {
                std::this_thread::sleep_for(POLL_INTERVAL);
                try {
                    takeOldest(folder);
                } catch (const std::exception& argError) {
                    spdlog::warn("dev_test_input_dropped reason=exception error=\"{}\"", argError.what());
                }
            }
        }).detach();
    }

    void TestInput::takeOldest(const fs::path& argFolder) {
        // 1. Files wait while no game is ready, so lines written before a load are sent once it is.
        if (!LoadEpoch::isReady(LoadEpoch::ready())) {
            return;
        }
        std::optional<std::pair<fs::file_time_type, fs::path>> oldest;
        std::error_code error;
        for (fs::directory_iterator entry(argFolder, error); !error && entry != fs::directory_iterator(); entry.increment(error)) {
            std::error_code entryError;
            auto extension = entry->path().extension().wstring();
            std::transform(extension.begin(), extension.end(), extension.begin(), [](wchar_t argChar) {
                return argChar >= L'A' && argChar <= L'Z' ? static_cast<wchar_t>(argChar - L'A' + L'a') : argChar;
            });
            if (extension != L".txt" || !entry->is_regular_file(entryError)) {
                continue;
            }
            const auto written = entry->last_write_time(entryError);
            if (!entryError && (!oldest || written < oldest->first)) {
                oldest = std::make_pair(written, entry->path());
            }
        }
        if (!oldest) {
            return;
        }

        // 2. Read at most one byte past the limit, then delete. A file still held open by its writer cannot be deleted
        //    yet and is read again on the next check, so it is never sent twice or half written.
        std::string text;
        {
            std::ifstream stream(oldest->second, std::ios::binary);
            if (!stream) {
                return;
            }
            text.resize(MAX_FILE_BYTES + 1);
            stream.read(text.data(), static_cast<std::streamsize>(text.size()));
            text.resize(static_cast<std::size_t>(stream.gcount()));
        }
        std::error_code removeError;
        if (!fs::remove(oldest->second, removeError) || removeError) {
            return;
        }
        if (text.size() > MAX_FILE_BYTES) {
            spdlog::warn("dev_test_input_dropped reason=too_large");
            return;
        }

        // 3. One line, as the chat page sends it: no BOM, line breaks as spaces, outer spaces trimmed.
        if (text.starts_with("\xEF\xBB\xBF")) {
            text.erase(0, 3);
        }
        std::replace_if(text.begin(), text.end(), [](char argChar) { return argChar == '\r' || argChar == '\n' || argChar == '\t'; }, ' ');
        const auto first = text.find_first_not_of(' ');
        if (first == std::string::npos) {
            return;
        }
        text = text.substr(first, text.find_last_not_of(' ') - first + 1);
        GameTask::add(SKSE::GetTaskInterface(), [text = std::move(text)]() {
            std::string reason;
            if (ChatView::sendTestLine(text, reason)) {
                spdlog::info("dev_test_input_sent bytes={}", text.size());
            } else {
                spdlog::warn("dev_test_input_dropped reason={}", reason);
            }
        });
    }
}
