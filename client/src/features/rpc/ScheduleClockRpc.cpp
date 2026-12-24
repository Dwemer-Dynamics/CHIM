// schedule.clock.get. See ScheduleClockRpc.h.

#include "features/rpc/ScheduleClockRpc.h"

#include "core/Uuid.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorPosition.h"
#include "features/saves/SaveState.h"

#include <array>
#include <string>
#include <string_view>

namespace chim {
    namespace {
        // The session fields every schedule call carries, both lowercase UUIDs repeated in the answer.
        constexpr std::array<std::string_view, 2> FIELDS = {"playthrough_id", "session_id"};
    }

    void ScheduleClockRpc::install() {
        // A bound task runs on the game thread through AddTask, so the clock is served whether or
        // not the player update hook is installed. The dispatcher keeps the connection the call
        // arrived on and skips the handler, before the calendar is read, when that connection has
        // been replaced. It still refuses the call after its deadline, after another load began or
        // while no game is loaded.
        RpcDispatcher::get().add(METHOD, RpcDispatcher::Thread::BoundTask, getClock);
        // Editor and background reads are scoped to the same exact load as schedule dispatch.
        RpcDispatcher::get().add("schedule.routines.get", RpcDispatcher::Thread::BoundTask, [](const nlohmann::json& params) {
            RpcOutcome refusal;
            const auto session = bindSession(params, {"plugin", "refid"}, refusal);
            if (!session) {
                return refusal;
            }
            if (!params["plugin"].is_string() || !params["refid"].is_string()) {
                return RpcOutcome::failure("bad_params", "Expected a placed actor reference.");
            }
            const auto id = ReferenceResolver::parseRid(params["refid"].get<std::string>());
            auto* actor = id && *id && *id <= 0xFFFFFF ? ReferenceResolver::findActor(params["plugin"].get<std::string>(), *id) : nullptr;
            if (!actor) {
                return RpcOutcome::failure("actor_not_found", "No matching actor.");
            }
            auto result = params;
            result["routines"] = ActorPosition::routines(*actor);
            if (!LoadEpoch::matches(*session)) {
                return RpcOutcome::failure("session_mismatch", "The load changed.");
            }
            return RpcOutcome::success(std::move(result));
        });
    }

    std::optional<LoadSession> ScheduleClockRpc::bindSession(const nlohmann::json& argParams, std::initializer_list<std::string_view> argOther,
        RpcOutcome& argRefusal) {
        // The key set must be exact: the two session fields and the caller's own keys, nothing else.
        // Both session fields are lowercase UUIDs and name the ready load, never another one.
        bool exact = argParams.is_object() && argParams.size() == FIELDS.size() + argOther.size();
        for (std::size_t index = 0; exact && index < FIELDS.size(); ++index) {
            const auto value = argParams.find(std::string(FIELDS[index]));
            exact = value != argParams.end() && value->is_string() && Uuid::isValid(value->get_ref<const std::string&>());
        }
        for (const auto key : argOther) {
            exact = exact && argParams.contains(std::string(key));
        }
        if (!exact) {
            argRefusal = RpcOutcome::failure("bad_params",
                "params must be exactly playthrough_id and session_id, both lowercase UUIDs, and the method's own fields.");
            return std::nullopt;
        }
        auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            argRefusal = RpcOutcome::failure("not_in_game", "No game session is ready.");
            return std::nullopt;
        }
        if (session->playthroughId != argParams.at("playthrough_id").get_ref<const std::string&>() ||
            session->sessionId != argParams.at("session_id").get_ref<const std::string&>()) {
            argRefusal = RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
            return std::nullopt;
        }
        return session;
    }

    RpcOutcome ScheduleClockRpc::getClock(const nlohmann::json& argParams) {
        // The whole call is checked first, then bound to the ready load before the calendar is read.
        // SaveState gives the time as gamets only when the calendar names a real moment. The load is
        // checked again after the read. Only SaveState changes the load, on this same thread.
        RpcOutcome refusal;
        const auto session = bindSession(argParams, {}, refusal);
        if (!session) {
            return refusal;
        }
        const auto gamets = SaveState::exactGamets();
        if (!gamets) {
            return RpcOutcome::failure("clock_unavailable", "The game calendar cannot give the current time.");
        }
        if (!LoadEpoch::matches(*session)) {
            return RpcOutcome::failure("session_mismatch", "The load session changed while the clock was read.");
        }
        nlohmann::json result = nlohmann::json::object();
        for (const auto field : FIELDS) {
            result[std::string(field)] = argParams.at(std::string(field));
        }
        result["gamets"] = *gamets;
        return RpcOutcome::success(std::move(result));
    }
}
