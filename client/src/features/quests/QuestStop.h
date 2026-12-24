// The player's stop of every CHIM AI quest of the playthrough, from the Utilities window. The DLL only
// asks: the server ends the quests' activations (POST /api/v1/quests/ai-stop, scope "clear"), and its
// quest-assets worker then sends "ai_quest.assets.retain" with the quests still active, so QuestAssets
// deletes the stopped quests' NPCs and placed objects. Saved quest drafts stay in the AI Quest Manager
// and can be activated again. Server side: chim api/v1/quests/ai-stop.php.

#pragma once

#include <cstdint>
#include <functional>
#include <string>

namespace chim {
    // Single shared service. Every public method runs on the game thread; the request runs on the
    // ApiClient worker and hands its answer back to the game thread, so the state is only touched there.
    class QuestStop {
    public:
        static constexpr auto STOP_PATH = "/api/v1/quests/ai-stop";

        // What the Utilities window shows.
        struct State {
            // A request is on its way; the button waits for its answer.
            bool        busy = false;
            std::string message;
        };

        // Called on the game thread each time the state changes.
        using StateHandler = std::function<void(const State&)>;

        // Returns the shared service.
        static QuestStop& get();

        // Sets who hears about the state (the Utilities window). Call once, at kDataLoaded.
        void setStateHandler(StateHandler argHandler);

        // Asks the server to stop every activated AI quest of the loaded game's playthrough.
        void stopAll();

        // Shows the state again, such as when the window opens. A state of an earlier load is dropped first.
        void show();

    private:
        QuestStop() = default;

        // Game thread: applies the answer of request argRequestId, unless a newer request or another load replaced it.
        void onAnswered(std::uint64_t argRequestId, std::uint64_t argOriginEpoch, const std::string& argMessage);

        // Drops the state of an earlier load, so a request lost to a load never keeps the button waiting.
        void forgetOtherLoad();

        // Tells the state handler.
        void report() const;

        StateHandler  handler;
        State         state;
        std::uint64_t stateEpoch = 0;
        std::uint64_t requestId = 0;
    };
}
