// Read-only Diaries: the NPCs who wrote diary entries in the loaded game and each one's diary book, a
// page of ten entries at a time. Native code owns the load, opening and request receipts; the page
// never calls the server. PrismaUI stays inside this view.
#pragma once

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <string>
#include <unordered_set>
#include "core/LoadEpoch.h"

namespace chim {
    class DiariesView {
    public:
        // diaries.js sets window.chimDiariesVersion; a page that answers another version is never shown.
        static constexpr auto PAGE_VERSION = "1";
        // Longest command the page may send; a longer one is malformed and ignored.
        static constexpr std::size_t MAX_COMMAND_LENGTH = 256;
        // Limits of what is passed to the page, as the server caps them.
        static constexpr std::size_t MAX_DIARISTS = 200;
        static constexpr std::size_t MAX_BOOK_ENTRIES = 10;
        static constexpr std::size_t MAX_ENTRY_LENGTH = 16000;
        static constexpr std::int64_t MAX_OFFSET = 1000;
        // Created after the other views; there is no new shortcut or saved setting.
        static void init();
        // The CHIM menu must release its actual focus before this view can take it.
        static void openFromMenu();
        // Save invalidation retires every response and removes all displayed text.
        static void onGameEnding();
        // Used by existing gameplay admission guards on the game thread.
        static bool isVisible() { return isOpen; }

    private:
        static void openReady();
        // DOM callbacks can arrive on another thread; generations invalidate the old page immediately.
        static void onDomReady(std::uint64_t argGeneration);
        // Only current opening/page/load commands can read, refresh or close this view.
        static void onCommand(std::string argJson, std::uint64_t argGeneration, std::uint64_t argEpoch);
        // Reads the list of diarists for argRequest. Results return to the game thread before touching the view.
        static void readDiarists(std::uint64_t argRequest);
        // Reads one page of argCharacter's diary book at argOffset for argRequest.
        static void readBook(std::uint64_t argRequest, std::int64_t argCharacter, std::int64_t argOffset);
        // Releases input and retires the current opening without reopening a parent.
        static void close();
        // Sends only constructed public values, never an HTTP body or error text. argData is JSON text.
        static void sendState(const std::string& argStatus, const char* argKind = "diarists", const std::string& argData = "null");
        static inline void* prisma = nullptr;
        static inline std::uint64_t view = 0;
        static inline std::atomic<std::uint64_t> latestGeneration{0};
        static inline std::uint64_t generation = 0;
        static inline std::uint64_t opening = 0;
        static inline std::uint64_t request = 0;
        static inline bool compatible = false;
        static inline bool isOpen = false;
        static inline LoadSession session;
        // The diarists the last list answered with; a book is read only for one of them.
        static inline std::unordered_set<std::int64_t> diarists;
        static inline std::int64_t bookAuthor = 0;
        static inline std::unordered_set<std::string> bookEntries;
        static void playEntry(const std::string& argEntry);
        static void stopEntry();
    };
}
