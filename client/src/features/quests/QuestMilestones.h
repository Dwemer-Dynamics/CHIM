// Quest milestones for the server's dynamic lore: the quest stages and deaths the server watches are
// reported as they happen and checked once after every load. The watch list is read
// (GET /api/v1/quests/watch, with its ETag) at a compatible handshake while a game is played, after
// every save/loaded the server accepted, and after a watch_stale answer; there is no polling. Only
// watched milestones are ever sent, so radiant and background quests never leave the game. Live
// milestones go out in batches of up to 16 after at most 2 s (POST /api/v1/quests/progress, type
// "live"); the first read after a load compares the game with the server's known list and sends the
// difference (type "snapshot"). Game reads happen in SKSE tasks and every request goes through the
// ApiClient queue, so the game thread never waits for the network. Civil War holds are read from the
// game's CWOwner keyword data on each watched hold location: in the load snapshot, and HOLD_CHECK_DELAY
// after a stage of a hold probe quest (sieges, the finale, the peace council), when the war's scripts
// have set the new owner. A changed owner is reported once; a past owner is never removed. Each listed hold's
// sitting Jarl (the candidate in the Jarl faction, as vanilla quests test it) is read at the same moments and
// reported when it differs. The houses a rule names and the player's bounty in each hold are read at the same moments
// and whenever the player settles in a new location: a house the player came to own is reported once, a bounty
// whenever it changes.

#pragma once

#include "core/LoadEpoch.h"
#include "features/quests/QuestMilestoneWatch.h"
#include "net/ApiClient.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    class QuestMilestones {
    public:
        static constexpr auto WATCH_PATH = "/api/v1/quests/watch";
        static constexpr auto PROGRESS_PATH = "/api/v1/quests/progress";

        static QuestMilestones& get();

        // Game thread (SaveState::activate): argSession starts. Everything of the old game is forgotten
        // and the watch is empty until the read that follows this load, which also runs the snapshot.
        void onLoadStarted(const LoadSession& argSession);

        // API worker: the save/loaded (or a new game's save/created) of argSession was answered 200.
        // Reads the watch at the loaded argGamets.
        void onSaveServerReady(const LoadSession& argSession, std::int64_t argGamets);

        // Any thread: a compatible handshake. Reads the watch when a game is being played.
        void onHandshake();

        // Any thread (TESQuestStageEvent sink): one hash lookup; a watched, new stage is queued, and a
        // stage of a hold probe quest schedules one hold check.
        void onQuestStage(RE::FormID argQuestId, std::uint16_t argStage);

        // Game thread (death event): a watched actor base that died is queued, tracked or not.
        void onActorDeath(RE::Actor* argVictim);

        // Game thread (ContextEvents, once the player stayed in a new location): reads house ownership and bounties
        // and sends what changed.
        void onPlayerLocationSettled();

    private:
        using Item = QuestMilestoneWatch::Item;

        // One POST as it was sent, kept for the answer's retry or re-read.
        struct Sent {
            LoadSession       session;
            bool              live = true;
            nlohmann::json    body;
            std::vector<Item> items;
            bool              mayReread = true;
            bool              mayRetry = true;
        };

        // The last 200 watch of a playthrough, answered again by a 304.
        struct Cached {
            std::string                       playthroughId;
            std::string                       etag;
            std::optional<QuestMilestoneWatch::Watch> watch;
        };

        // Any thread: queues the GET for argSession at argGamets; argReason is logged.
        void readWatch(const LoadSession& argSession, std::int64_t argGamets, const char* argReason);

        // Any thread: reads the watch again from a game task, at the current game time.
        void rereadWatch(const LoadSession& argSession, const char* argReason);

        // API worker: turns a watch answer into a watch to install, or logs why there is none.
        void onWatchAnswer(const LoadSession& argSession, const ApiResponse& argResponse, const char* argReason);

        // Game thread: installs argWatch, runs the snapshot after a load and resends stale live items.
        void applyWatch(const LoadSession& argSession, QuestMilestoneWatch::Watch argWatch);

        // Game thread: checks every watched stage and actor and sends the difference to the known list.
        void sendSnapshot(const LoadSession& argSession);

        // Game thread: reads the side holding each watched hold and returns the changes to report;
        // argSnapshot as in QuestMilestoneWatch::acceptHolds.
        std::vector<Item> readHoldChanges(const LoadSession& argSession, bool argSnapshot);

        // Game thread: reads each listed hold's sitting Jarl and returns the changes to report; argSnapshot as in
        // QuestMilestoneWatch::acceptJarls.
        std::vector<Item> readJarlChanges(const LoadSession& argSession, bool argSnapshot);

        // Game thread: the houses the player came to own and the bounties that changed; argSnapshot as in acceptBounties.
        std::vector<Item> readPlayerChanges(const LoadSession& argSession, bool argSnapshot);

        // Any thread: one hold check HOLD_CHECK_DELAY from now, unless one is already waiting.
        void scheduleHoldCheck(const LoadSession& argSession);

        // Game thread: the scheduled hold check; changes go out as one live report.
        void checkHolds(const LoadSession& argSession);

        // Any thread: acts on what the queue said about a new live item.
        void afterQueue(const LoadSession& argSession, QuestMilestoneWatch::Flush argFlush);

        // Any thread: takes one live batch and sends it from a game task. argFromTimer: the 2 s ended.
        void flush(const LoadSession& argSession, bool argFromTimer);

        // Game thread: reads each item's journal entry and alias fills, then posts argItems as live
        // batches of at most 16.
        void sendLive(const LoadSession& argSession, std::vector<Item> argItems, bool argMayReread);

        // Game thread: the shared body fields at this moment.
        QuestMilestoneWatch::Header header(const LoadSession& argSession);

        // Any thread: queues one POST and handles its answer.
        void post(Sent argSent);

        // API worker: logs an answer and drops, retries or re-reads as the server asks.
        void onProgressAnswer(const Sent& argSent, const ApiResponse& argResponse);

        std::mutex                   mutex;
        QuestMilestoneWatch          state;
        std::optional<LoadSession>   session;
        // The next successful watch read runs the snapshot.
        bool                         snapshotPending = false;
        // A snapshot answered watch_stale is recomputed and sent once more, never twice.
        bool                         snapshotMayReread = true;
        // The load whose hold check is waiting; later probe stages of that load join it.
        std::optional<LoadSession>   holdCheckPending;
        // Live items answered watch_stale, resent once after the re-read.
        std::vector<Item>            staleLive;
        Cached                       cached;
    };
}
