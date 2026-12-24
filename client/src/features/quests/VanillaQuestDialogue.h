// Vanilla and modded quest progression from CHIM dialogue. It is switched on and off only in the
// server's settings (quest.vanilla.enabled, on by default; quest.vanilla.shadow, on by default), which
// the plugin mirrors: it reads both at connect and at every load, flips to off when a decision answer
// says off, and while it holds off (or nothing yet) a played reply reads them again, at most once a
// minute. A value not read yet counts as off (enabled) and on (shadow), so nothing is listed or sent
// until the first read answers. After an NPC's reply to the player has been recorded as played, the
// quest lines the game would offer that NPC are sent to the server on a worker of their own, outside the
// ordered request queue, because the server may wait seconds for its decision model. In shadow mode
// the answer is only logged; otherwise the chosen line runs, but only while its quest is still at the
// stage it was listed at, the NPC is still near, the same game is loaded and no newer player line,
// cancel or cell change came first. When the server's run answer says "confirm": "ask" (its default,
// quest.vanilla.confirm), the player is first shown the line in the CHIM confirmation dialog; Cancel, a
// dialog that cannot open, or anything newer drops the run with no game change and no follow-up reply,
// and Allow checks every guard again before the line runs.

#pragma once

#include "net/ApiClient.h"
#include "skyrim/QuestDialogue.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstdint>
#include <deque>
#include <memory>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <utility>
#include <vector>

namespace chim {
    class VanillaQuestDialogue {
    public:
        static constexpr auto ENABLED_KEY = "quest.vanilla.enabled";
        static constexpr auto SHADOW_KEY = "quest.vanilla.shadow";

        static VanillaQuestDialogue& get();

        // True when the server's quest.vanilla.enabled was read as on.
        static bool enabled();

        // Any thread: reads both server switches again (GET /api/v1/edit/config/{key}); argReason is logged.
        void refreshSettings(const char* argReason);

        // Request worker: an ordinary NPC reply to the player was recorded as played by the server. Lists
        // the NPC's offered quest lines on the game thread and asks the server on a worker of its own.
        void onReplyPlayed(std::int64_t argMessageId, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch, const std::string& argSessionId);

        // Any thread: a new player line, a cancel or a player cell change; any decision in flight is dropped.
        void invalidate(const char* argReason);

        // Game thread (topic event): a dialogue line ended; a player line's linked topics are offered next.
        void onTopicInfoEnded(RE::FormID argSpeakerId, RE::FormID argInfoId);

        // Any thread: a quest stage was set; confirms a run that is waiting.
        void onQuestStage(RE::FormID argQuestId, std::uint16_t argStage);

        // Any thread: a quest started; confirms a run that is waiting.
        void onQuestStarted(RE::FormID argQuestId);

        // Any thread: a game was loaded or started; runs, action IDs and linked topics of the old one go.
        void onLoadStarted();

    private:
        // One offered line as it was sent, kept to check the server's answer against it.
        struct SentOption {
            RE::FormID    infoId = 0;
            RE::FormID    questId = 0;
            std::uint16_t listedStage = 0;
            std::string   normalizedPrompt;
            std::string   prompt;  // as the menu shows it, for the confirmation question
            bool          linkOnly = false;
            std::string   questName;
        };
        // Everything one request was made under.
        struct Sent {
            std::int64_t            messageId = 0;
            RE::FormID              speakerId = 0;
            std::uint64_t           originEpoch = 0;
            std::string             sessionId;
            std::uint64_t           generation = 0;
            std::vector<SentOption> options;
        };
        // A form as the server names it: its defining plugin and local FormID.
        struct FormKey {
            std::string plugin;
            RE::FormID  localId = 0;
        };
        // The server's "run" answer, checked and copied out of the JSON on the worker thread.
        struct RunOrder {
            FormKey              info;
            FormKey              quest;
            int                  expectedStage = -1;
            std::string          actionId;
            std::vector<FormKey> targetQuests;
            // The player is asked before the line runs; only an explicit "none" from the server skips it.
            bool                 ask = true;
        };
        // A run shown in the confirmation dialog, waiting for the player's answer. Game thread only.
        struct Confirming {
            std::uint64_t token = 0;
            Sent          sent;
            RunOrder      run;
        };
        // A run waiting for a stage event of its quest, or of a quest its fragment sets.
        struct Pending {
            std::vector<std::pair<RE::FormID, std::uint16_t>> stagesBefore;
            std::string                                       actionId;
        };
        // One mirrored server switch: 1 on, 0 off, -1 not read.
        struct Mirror {
            std::atomic<int> state{-1};
        };

        // Game thread: lists the options and starts the decision request on its own worker.
        void sendDecision(std::int64_t argMessageId, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch, const std::string& argSessionId,
            std::uint64_t argGeneration);

        // Decision worker: logs the server's answer and, for a usable live "run", queues the run.
        void onAnswer(const Sent& argSent, const ApiResponse& argResponse);

        // Decision worker: the checked run order of an answer, or none when any part is malformed.
        static std::optional<RunOrder> parseRun(const nlohmann::json& argRun);

        // Game thread: checks every guard again and runs the chosen line; argConfirmed once the player allowed it.
        void apply(const Sent& argSent, const RunOrder& argRun, bool argConfirmed = false);

        // Game thread: shows the run in the confirmation dialog; a dialog that cannot open drops the run.
        void askPlayer(const Sent& argSent, const RunOrder& argRun, RE::Actor& argSpeaker);

        // Game thread (ConfirmationView): the player's answer. Only Allow on the open question runs anything.
        static void onConfirmAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Any thread: closes an open confirmation question; its run is dropped.
        void dropConfirming(const char* argReason);

        // Game thread: tells the server a dispatched run ran, on a worker of its own.
        void reportRan(const Sent& argSent, const std::string& argActionId);

        // Game thread: logs whether the quest moved, after the run finished or timed out.
        void confirm(const std::string& argActionId, std::uint64_t argEpoch);

        // Game thread: a run ended without its fragments returning; it stops waiting for confirmation.
        void dropPending(const std::string& argActionId, const char* argReason);

        // Worker thread: stores one GET answer for a switch; anything unusable makes it unknown.
        void storeSetting(bool argShadow, const ApiResponse& argResponse, const char* argReason);

        // The request body of one option, or null when it cannot be sent within the server's limits.
        static std::optional<nlohmann::json> optionJson(const QuestDialogue::Option& argOption);

        Mirror enabledMirror;
        Mirror shadowMirror;
        // Steady-clock milliseconds of the last re-read a played reply asked for while the switch was not on.
        std::atomic<std::int64_t> lastReplyRefresh{0};
        // Bumped by every invalidation; a decision made under another generation never runs.
        std::atomic<std::uint64_t> generation{0};
        // The decision request in flight, if any; a newer one cancels it. Guarded by stateMutex.
        std::shared_ptr<std::stop_source> inFlight;
        // Runs waiting for confirmation and action IDs already run in this game; guarded by stateMutex.
        std::mutex              stateMutex;
        std::optional<Pending>  pending;
        std::deque<std::string> appliedActions;
        // The one run waiting in the confirmation dialog; guarded by stateMutex.
        std::optional<Confirming>  confirming;
        std::atomic<std::uint64_t> confirmTokens{0};
    };
}
