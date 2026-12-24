// The player's stop of every AI quest. See QuestStop.h. One request is on its way at a time; the answer
// only says how many quests the server stopped. The world objects go later, when the server's
// "ai_quest.assets.retain" call reaches QuestAssets.

#include "features/quests/QuestStop.h"

#include "core/LoadEpoch.h"
#include "net/ApiClient.h"
#include "skyrim/GameTask.h"

#include <nlohmann/json.hpp>

#include <utility>

namespace chim {
    QuestStop& QuestStop::get() {
        // Heap allocated and never deleted, like the other shared game-thread services.
        static auto* instance = new QuestStop();
        return *instance;
    }

    void QuestStop::setStateHandler(StateHandler argHandler) {
        // Set once at kDataLoaded, on the game thread, before the window can open.
        handler = std::move(argHandler);
    }

    void QuestStop::show() {
        // A load since the last request ends its wait; the window then shows the button ready again.
        forgetOtherLoad();
        report();
    }

    void QuestStop::stopAll() {
        // 1. One request at a time: a second press while waiting only shows the state again.
        // 2. The request names the playthrough and session of the game being played; the server refuses
        //    any other, and the request is withdrawn, not sent, when another game loads first.
        forgetOtherLoad();
        if (state.busy) {
            report();
            return;
        }
        const auto originEpoch = LoadEpoch::ready();
        const auto session = LoadEpoch::sessionOf(originEpoch);
        if (!session || session->playthroughId.empty()) {
            state.message = "Start or load a game first, then try again.";
            report();
            return;
        }
        auto body = nlohmann::json{{"type", "ai_quest.stop"},
            {"playthrough_id", session->playthroughId},
            {"session_id", session->sessionId},
            {"scope", "clear"}};
        const auto id = ++requestId;
        const auto queued = ApiClient::get().post(
            STOP_PATH, std::move(body),
            [id, originEpoch](const ApiResponse& argResponse) {
                // Worker thread: the answer is turned into the message here and only that text goes back.
                std::string message;
                if (argResponse.withdrawn) {
                    message = "A game was loaded before the request was sent, so no quest was stopped.";
                } else if (!argResponse.connected) {
                    message = "The CHIM server could not be reached, so no quest was stopped.";
                } else if (argResponse.status == 200 && argResponse.body.is_object() && argResponse.body.contains("stopped_count") &&
                           argResponse.body.at("stopped_count").is_number_unsigned()) {
                    const auto count = argResponse.body.at("stopped_count").get<std::uint64_t>();
                    if (count == 0) {
                        message = "No AI quest was running.";
                    } else {
                        message = "Stopped " + std::to_string(count) + (count == 1 ? " AI quest." : " AI quests.") +
                            " Its NPCs and placed objects go once nobody sees them; saved quests stay in the AI Quest Manager.";
                    }
                } else if (argResponse.status == 409) {
                    message = "The server is not following this game yet, so no quest was stopped. Try again in a moment.";
                } else {
                    message = "The server could not stop the quests. Try again later.";
                }
                spdlog::info("ai_quest_stop_answered status={} withdrawn={}", argResponse.status, argResponse.withdrawn);
                const auto* tasks = SKSE::GetTaskInterface();
                if (!tasks) {
                    spdlog::warn("ai_quest_stop_answer_dropped reason=no_task_interface");
                    return;
                }
                GameTask::add(tasks, [id, originEpoch, message = std::move(message)]() { QuestStop::get().onAnswered(id, originEpoch, message); });
            },
            originEpoch);
        if (!queued) {
            state.message = "The server connection is not available; check ApiUrl in chim.ini.";
            report();
            return;
        }
        state.busy = true;
        state.message = "Asking the server to stop every AI quest...";
        report();
    }

    void QuestStop::onAnswered(std::uint64_t argRequestId, std::uint64_t argOriginEpoch, const std::string& argMessage) {
        // An answer for a replaced request or another load is dropped; forgetOtherLoad() already freed the button.
        if (argRequestId != requestId || argOriginEpoch != stateEpoch) {
            return;
        }
        state.busy = false;
        state.message = argMessage;
        report();
    }

    void QuestStop::forgetOtherLoad() {
        // A new request ID makes the answer of the older request be ignored when it arrives.
        const auto epoch = LoadEpoch::ready();
        if (stateEpoch == epoch) {
            return;
        }
        ++requestId;
        state = State();
        stateEpoch = epoch;
    }

    void QuestStop::report() const {
        // Game thread, so the handler may call into the Utilities window directly.
        if (handler) {
            handler(state);
        }
    }
}
