// quests.active.get. See ActiveQuestsRpc.h.

#include "features/rpc/ActiveQuestsRpc.h"

#include "core/LoadEpoch.h"
#include "core/Uuid.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/QuestJournal.h"

#include <array>
#include <string>
#include <string_view>

namespace chim {
    namespace {
        // The exact field set of a call, every one a lowercase UUID repeated in the answer.
        constexpr std::array<std::string_view, 3> FIELDS = {"playthrough_id", "session_id", "request_id"};
    }

    void ActiveQuestsRpc::install() {
        // A bound game call runs on the game thread, only for the connection and load it arrived on,
        // and its answer is dropped once the deadline passes.
        RpcDispatcher::get().add(METHOD, RpcDispatcher::Thread::BoundGame, getActiveQuests);
    }

    RpcOutcome ActiveQuestsRpc::getActiveQuests(const nlohmann::json& argParams) {
        // 1. The whole call is checked first, then bound to the ready load before the journal is read.
        // 2. A runtime the journal was not checked against is refused apart from a failed read, then
        //    QuestJournal reads the tracked quests; a quest whose plugin cannot be named or whose local
        //    FormID is 0 is left out and the answer becomes partial.
        // 3. The load is checked again after the read, and the answer is sent only while that same load
        //    is still the one being played.
        bool exact = argParams.is_object() && argParams.size() == FIELDS.size();
        for (std::size_t index = 0; exact && index < FIELDS.size(); ++index) {
            const auto value = argParams.find(std::string(FIELDS[index]));
            exact = value != argParams.end() && value->is_string() && Uuid::isValid(value->get_ref<const std::string&>());
        }
        if (!exact) {
            return RpcOutcome::failure("bad_params", "params must be exactly playthrough_id, session_id and request_id, all lowercase UUIDs.");
        }
        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        if (!session) {
            return RpcOutcome::failure("not_in_game", "No game session is ready.");
        }
        if (session->playthroughId != argParams.at("playthrough_id").get_ref<const std::string&>() ||
            session->sessionId != argParams.at("session_id").get_ref<const std::string&>()) {
            return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
        }
        if (!QuestJournal::supported()) {
            return RpcOutcome::failure("unsupported_runtime", "The quest journal is read only on the Skyrim runtime it was checked on.");
        }
        auto* player = RE::PlayerCharacter::GetSingleton();
        auto reading = player ? QuestJournal::readActive(*player) : std::optional<ActiveQuestReading>();
        if (!reading) {
            return RpcOutcome::failure("quests_unavailable", "The quest journal cannot be read in this game.");
        }
        bool complete = reading->complete;
        nlohmann::json quests = nlohmann::json::array();
        for (auto& quest : reading->quests) {
            // A local FormID of 0 is not one the server accepts, so that quest is unresolved too.
            auto       plugin = ReferenceResolver::owningPlugin(quest.formId);
            const auto localId = ReferenceResolver::localFormId(quest.formId);
            if (ReferenceResolver::isRuntimeForm(quest.formId) || localId == 0 || !QuestJournal::isPlainText(plugin, MAX_PLUGIN_BYTES)) {
                complete = false;
                continue;
            }
            quests.push_back({
                {"plugin", std::move(plugin)},
                {"form_id", ReferenceResolver::toRid(localId)},
                {"name", std::move(quest.name)},
                {"objectives", std::move(quest.objectives)},
            });
        }
        if (!LoadEpoch::matches(*session)) {
            return RpcOutcome::failure("session_mismatch", "The load session changed while the journal was read.");
        }
        nlohmann::json result = nlohmann::json::object();
        for (const auto field : FIELDS) {
            result[std::string(field)] = argParams.at(std::string(field));
        }
        result["complete"] = complete;
        result["quests"] = std::move(quests);
        auto outcome = RpcOutcome::success(std::move(result));
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }
}
