// game.state. See GameStateRpc.h.

#include "features/rpc/GameStateRpc.h"

namespace chim {
    void GameStateRpc::install() {
        // The game thread is the point: a call that never runs there means the game is not running.
        RpcDispatcher::get().add(METHOD, RpcDispatcher::Thread::Game, getState);
    }

    RpcOutcome GameStateRpc::getState(const nlohmann::json& argParams) {
        // UI::GameIsPaused counts the open menus that pause the game; RpcDispatcher already answers
        // not_in_game for the main menu and loading screens before this runs.
        (void)argParams;
        auto*      ui = RE::UI::GetSingleton();
        const bool paused = ui && ui->GameIsPaused();
        return RpcOutcome::success({{"paused", paused}, {"menus", ui ? ui->numPausesGame : 0}});
    }
}
