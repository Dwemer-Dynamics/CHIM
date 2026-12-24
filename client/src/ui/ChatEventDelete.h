// Deletes public conversation lines of the current load for the chat's Delete Events control and the
// delete button of each Recent Context line. The server's history read supplies the event ids; its
// history delete removes only the lines it allows and names every line it kept, so the chat can say
// exactly what was deleted and what survived.
#pragma once

#include <array>
#include <cstdint>
#include <functional>
#include <nlohmann/json.hpp>
#include <string>
#include <vector>
#include "core/LoadEpoch.h"

namespace chim {
    class ChatEventDelete {
    public:
        // The counts the Delete Events select offers, as in the original chatbox.
        static constexpr std::array<int, 5> COUNTS{5, 10, 20, 50, 100};
        // The server deletes at most this many listed ids per request (PrismaHistoryDelete::MAX_EVENT_IDS).
        static constexpr std::size_t MAX_IDS_PER_REQUEST = 50;
        // Longest line text the history read returns, and the chat shows (ChatView::MAX_LINE_LENGTH).
        static constexpr std::size_t MAX_TEXT_LENGTH = 1000;

        // One shown Recent Context line: who said it ("player" or "npc") and its text.
        struct Line {
            std::string kind;
            std::string text;
        };

        // Game thread. Receives the finished result, described in ChatEventDelete.cpp, exactly once.
        using Report = std::function<void(const nlohmann::json&)>;

        // Game thread: true while a delete is waiting for the server. Only one runs at a time.
        static bool isBusy() { return busy; }

        // Game thread: deletes the newest argCount public lines of the load argSession, as the
        // history read lists them. argCount must be one of COUNTS.
        static void deleteRecent(const LoadSession& argSession, int argCount, Report argReport);

        // Game thread: deletes the shown line argLine. argOccurrence counts the newer shown lines with
        // the same kind and text, so the right one of several identical lines is chosen.
        static void deleteLine(const LoadSession& argSession, Line argLine, int argOccurrence, Report argReport);

    private:
        // One saved line as the history read lists it.
        struct Item {
            std::int64_t id = 0;
            Line         line;
        };

        // What a delete has learnt so far; reported once when it ends.
        struct Progress {
            LoadSession         session;
            std::string         mode;
            int                 asked = 0;
            int                 found = 0;
            std::vector<Item>   pending;
            std::vector<Item>   deleted;
            int                 earlierLoad = 0;
            int                 referenced = 0;
            int                 notPublic = 0;
            int                 absent = 0;
            std::string         failure;
            Report              report;
        };

        // Reads the load's public history, newest first, then hands the items to argNext on the game thread.
        // An empty failure means the read succeeded.
        static void readHistory(const LoadSession& argSession, std::function<void(std::vector<Item>, std::string)> argNext);

        // Sends the next batch of at most MAX_IDS_PER_REQUEST pending ids, or finishes when none are left.
        static void deleteNext(Progress argProgress);

        // Ends a delete: frees the control and gives the result to its report.
        static void finish(const Progress& argProgress);

        // Text compared after cutting it like the chat does and trimming surrounding spaces.
        static std::string comparable(const std::string& argText);

        static inline bool busy = false;
    };
}
