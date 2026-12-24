// Game method "schedule.clock.get": the current in-game time of the exact playthrough and load
// session the call names, as one gamets value. It checks the call, binds it to that load and reads
// SaveState's gamets. It never writes to the game, moves an actor or keeps anything. The schedule
// task calls use the same session check. The call is a bound task, so a connection that was
// replaced before the game thread runs it is skipped before the calendar is read.

#pragma once

#include "core/LoadEpoch.h"
#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <initializer_list>
#include <optional>
#include <string_view>

namespace chim {
    // Registers and answers the schedule clock method.
    class ScheduleClockRpc {
    public:
        static constexpr auto METHOD = "schedule.clock.get";

        // Registers the method as a bound task. Called once from the plugin entry point. The
        // dispatcher skips a call whose connection was replaced before the handler runs.
        static void install();

        // Game thread. argParams must hold exactly playthrough_id and session_id, both lowercase UUIDs,
        // plus the argOther keys, and the two must name the ready load. Answers that load's session, or
        // nothing with argRefusal set to bad_params, not_in_game or session_mismatch. The values of the
        // argOther keys are the caller's to check.
        static std::optional<LoadSession> bindSession(const nlohmann::json& argParams, std::initializer_list<std::string_view> argOther,
            RpcOutcome& argRefusal);

    private:
        // Game thread. params is exactly {playthrough_id, session_id}, both lowercase UUIDs.
        // Answers them with gamets, or an error.
        static RpcOutcome getClock(const nlohmann::json& argParams);
    };
}
