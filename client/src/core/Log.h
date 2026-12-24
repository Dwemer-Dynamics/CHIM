// Plugin log: opens chim.log in the SKSE log folder, bounds that active file with spdlog, and
// keeps the previous session's files beside it. The log stays on this machine; nothing here is sent.

#pragma once

#include <nlohmann/json.hpp>

#include <cstddef>
#include <string>
#include <string_view>

namespace chim {
    // Local file log. The active file is size-capped; startup moves the previous session aside.
    class Log {
    public:
        static constexpr auto LOG_FILE_NAME = "chim.log";
        // Appended to a finished session file (chim.log.1, chim.1.log.1). Not an spdlog index.
        static constexpr auto PREVIOUS_LOG_SUFFIX = ".1";
        // Active chim.log is rotated by spdlog once it passes this size. The rotated name is chim.1.log.
        static constexpr std::size_t MAX_ACTIVE_BYTES = 4 * 1024 * 1024;
        // How many rotated files spdlog keeps for the session that is running. The oldest is dropped.
        static constexpr std::size_t MAX_BACKUP_FILES = 1;

        // request_id, message_id, chain_id and session_id copied only when they are short tokens.
        struct Correlation {
            std::string requestId;
            std::string messageId;
            std::string chainId;
            std::string sessionId;

            // One log fragment. A missing id is a dash.
            std::string format() const;
        };

        // Moves the previous session's chim.log and chim.1.log aside, opens a size-capped chim.log
        // and makes it the default logger. Returns false when the folder is unknown or the file cannot
        // be created. Called once on the main thread before other threads exist.
        static bool open();

        // Reports only a known transport scheme. The rest of the URL stays out of the log.
        static std::string_view transport(std::string_view argUrl);

        // Ids already present on argBody, or one object under data, payload or params. Nothing else is copied.
        static Correlation correlation(const nlohmann::json& argBody);

        // Type of argBody and the presence of an error field, without copying any body text.
        static std::string answer(const nlohmann::json& argBody);

        // argValue when it is a short token, "-" when it is empty, otherwise "redacted".
        static std::string shown(std::string_view argValue);
    };
}
