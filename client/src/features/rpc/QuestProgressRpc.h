// Game methods "ai_quest.progress.get" and "ai_quest.progress.advance": read up to 32 CHIM AI quests
// and advance one, using the progress QuestProgress keeps in the co-save. Both calls name the exact
// playthrough, load session, quests and revisions, and every answer repeats them. This file only checks
// the call, passes it to QuestProgress and turns the answer back into JSON; it never touches Skyrim
// quests.

#pragma once

#include "features/quests/QuestProgress.h"
#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <optional>
#include <string>

namespace chim {
    // Registers and answers the two quest progress methods.
    class QuestProgressRpc {
    public:
        static constexpr auto GET_METHOD = "ai_quest.progress.get";
        static constexpr auto ADVANCE_METHOD = "ai_quest.progress.advance";

        // Registers both methods with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // Game thread. params is exactly {playthrough_id, session_id, quests}, where quests holds 1 to
        // 32 different {quest_id, revision}. Answers the scope, last_consumed_event_id and every quest
        // with current_step and last_event_id, or an error.
        static RpcOutcome getProgress(const nlohmann::json& argParams);

        // Game thread. params is the scope plus expected_step, action_id and event_id, and nothing
        // else. Answers the scope, current_step, last_event_id, action_id and outcome, or an error.
        static RpcOutcome advanceProgress(const nlohmann::json& argParams);

        // Binds the playthrough_id and session_id of argParams, already checked as UUIDs, to the ready
        // load. On failure, argFailure is set and nothing is returned.
        static std::optional<LoadSession> readSession(const nlohmann::json& argParams, RpcOutcome& argFailure);

        // Turns argResult into the reply, or argFailure into its error. The reply is sent only while
        // argSession, the load it was made for, is still the one being played.
        static RpcOutcome reply(const LoadSession& argSession, QuestProgress::Failure argFailure, nlohmann::json argResult);
    };
}
