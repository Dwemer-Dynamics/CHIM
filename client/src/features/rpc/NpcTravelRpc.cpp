// npc.travel. See NpcTravelRpc.h.

#include "features/rpc/NpcTravelRpc.h"

#include "core/LoadEpoch.h"
#include "core/Uuid.h"
#include "features/npcs/NpcTravel.h"
#include "features/references/ReferenceResolver.h"

#include <array>

namespace chim {
    void NpcTravelRpc::install() {
        // Moves change game references, so the call runs on the game thread.
        RpcDispatcher::get().add(METHOD, RpcDispatcher::Thread::Game, travel);
    }

    RpcOutcome NpcTravelRpc::travel(const nlohmann::json& argParams) {
        constexpr std::array IDS = {"playthrough_id", "session_id", "request_id"};
        if (!argParams.is_object() || argParams.size() != IDS.size() + 3) {
            return RpcOutcome::failure("bad_params", "A load, request ID, plugin, refid and action are required.");
        }
        for (const auto field : IDS) {
            const auto value = argParams.find(field);
            if (value == argParams.end() || !value->is_string() || !Uuid::isValid(value->get_ref<const std::string&>())) {
                return RpcOutcome::failure("bad_params", "Load and request IDs must be lowercase UUIDs.");
            }
        }
        const auto plugin = argParams.value("plugin", nlohmann::json());
        const auto refid = argParams.value("refid", nlohmann::json());
        const auto action = argParams.value("action", nlohmann::json());
        if (!plugin.is_string() || !refid.is_string() || !action.is_string()) {
            return RpcOutcome::failure("bad_params", "plugin, refid and action must be text.");
        }
        const auto& move = action.get_ref<const std::string&>();
        if (move != "visit" && move != "teleport" && move != "return") {
            return RpcOutcome::failure("bad_params", "action must be visit, teleport or return.");
        }
        const auto localFormId = ReferenceResolver::parseRid(refid.get<std::string>());
        if (!localFormId) {
            return RpcOutcome::failure("bad_params", "refid must be 1 to 8 hexadecimal digits.");
        }

        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session || !RE::PlayerCharacter::GetSingleton()) {
            return RpcOutcome::failure("not_in_game", "No game session is ready.");
        }
        if (argParams.at("playthrough_id") != session->playthroughId || argParams.at("session_id") != session->sessionId) {
            return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
        }
        auto* actor = ReferenceResolver::findActor(plugin.get<std::string>(), *localFormId);
        if (!actor || actor->IsPlayerRef()) {
            return RpcOutcome::failure("actor_not_found", "No actor matches the reference.");
        }

        // The player is not moved while a menu pauses the game; the in-game window closes itself first instead.
        auto outcome = NpcTravel::Outcome::BLOCKED;
        if (move == "visit") {
            auto* ui = RE::UI::GetSingleton();
            if (ui && !ui->GameIsPaused()) {
                outcome = NpcTravel::visit(*actor);
            }
        } else if (move == "teleport") {
            outcome = NpcTravel::teleport(*actor);
        } else {
            outcome = NpcTravel::returnBack(*actor);
        }
        const char* word = "done";
        if (outcome == NpcTravel::Outcome::BLOCKED) {
            word = "blocked";
        } else if (outcome == NpcTravel::Outcome::NO_RETURN) {
            word = "no_return";
        } else if (outcome == NpcTravel::Outcome::FULL) {
            word = "full";
        }

        nlohmann::json result = argParams;
        result["outcome"] = word;
        result["can_return"] = NpcTravel::hasReturn(actor->GetFormID());
        auto answer = RpcOutcome::success(std::move(result));
        answer.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return answer;
    }
}
