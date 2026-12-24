// NPC tasks. The offer records which direct line carried npc_tasks. A create_task or resolve_task message
// is checked against that record on the API worker and again on the game thread, and only then is the
// notification shown and task_confirmed reported. Any other receipt makes the server write nothing.

#include "features/dialogue/NpcTasks.h"

#include "core/AgentRegistry.h"
#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/InventoryDetail.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/GameTask.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <cctype>
#include <format>
#include <utility>

namespace chim {
    namespace {
        constexpr std::size_t MAX_NPC_NAME_BYTES = 96;
        // The notification line is short. The full text still reaches the server unchanged.
        constexpr std::size_t MAX_NOTICE_TEXT_BYTES = 120;
        // Remembered message ids per line, so a replayed message is not confirmed twice.
        constexpr std::size_t MAX_ACCEPTED = 16;

        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not an integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            try {
                return found->get<std::int64_t>();
            } catch (const nlohmann::json::exception&) {
                return std::nullopt;
            }
        }

        // True for a lower-case UUID in the 8-4-4-4-12 layout.
        bool lowerUuid(const std::string& argValue) {
            if (argValue.size() != 36) {
                return false;
            }
            for (std::size_t index = 0; index < argValue.size(); ++index) {
                const char character = argValue[index];
                if (index == 8 || index == 13 || index == 18 || index == 23) {
                    if (character != '-') {
                        return false;
                    }
                } else if (!((character >= '0' && character <= '9') || (character >= 'a' && character <= 'f'))) {
                    return false;
                }
            }
            return true;
        }

        // True when argValue has 1 to argLimit characters and is not only spaces. Characters are
        // counted as UTF-8 code points, so an accented name counts once per letter.
        bool validTaskText(const std::string& argValue, std::size_t argLimit) {
            std::size_t characters = 0;
            bool visible = false;
            for (const char byte : argValue) {
                const auto value = static_cast<unsigned char>(byte);
                if ((value & 0xC0u) != 0x80u) {
                    ++characters;
                }
                if (!std::isspace(value)) {
                    visible = true;
                }
            }
            return visible && characters >= 1 && characters <= argLimit;
        }
    }

    NpcTasks& NpcTasks::get() {
        // One instance for the process. The recorded line is not saved.
        static NpcTasks instance;
        return instance;
    }

    bool NpcTasks::offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection) {
        // Game thread. Only the registered managed character of this load may take on a task.
        if (argChainId.empty() || argConnection == 0 || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) ||
            argActor.IsPlayerRef() || argActor.IsDeleted() || argActor.IsDisabled() || !argActor.Is3DLoaded()) {
            return false;
        }
        const auto rid = ReferenceResolver::toRid(argActor.GetFormID());
        const auto agent = AgentRegistry::get().find(rid);
        const auto handle = argActor.GetHandle().native_handle();
        if (!agent || agent->state != Agent::State::MANAGED || agent->characterId <= 0 || agent->sessionId != argSession.sessionId ||
            (agent->actorHandle != 0 && agent->actorHandle != handle)) {
            return false;
        }
        auto npcName = Text::limit(Text::from(argActor.GetDisplayFullName()), MAX_NPC_NAME_BYTES);
        std::lock_guard lock(mutex);
        capturedOffer = Offer{argSession, argChainId, rid, std::move(npcName), agent->characterId, argConnection, {}};
        spdlog::info("npc_tasks_offered chain_id={} character_id={}", argChainId, agent->characterId);
        return true;
    }

    void NpcTasks::noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection) {
        // A queued confirmation reads activeChain before it shows anything, so it reports superseded once this moves on.
        std::lock_guard lock(mutex);
        activeChain = argChainId;
        activeConnection = argConnection;
        const bool same = capturedOffer && argConnection && capturedOffer->chainId == argChainId && capturedOffer->connection == *argConnection;
        if (!same) {
            capturedOffer.reset();
        }
    }

    void NpcTasks::withdrawOffer(const std::string& argChainId) {
        // The line never left the plugin, so a task message for it is not one we offered.
        std::lock_guard lock(mutex);
        if (capturedOffer && capturedOffer->chainId == argChainId) {
            capturedOffer.reset();
        }
    }

    void NpcTasks::onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
        std::optional<ActionReceipt> argReceipt) {
        // Without a receipt nothing can confirm the task, so the server would never write it. Nothing is shown.
        const auto result = argPayload.value("result", nlohmann::json::object());
        const auto action = text(result, "action");
        if (!argReceipt) {
            spdlog::info("npc_task_ignored message_id={} action={} reason=no_receipt", argMessageId, action);
            return;
        }
        // The nested object has exactly the fields its action names, each in range.
        const bool schedule = isSchedule(action);
        const bool creating = schedule || action == CREATE_ACTION;
        const auto task = result.find(action);
        const bool isObject = (creating || action == RESOLVE_ACTION) && task != result.end() && task->is_object();
        const auto taskId = isObject ? text(*task, "task_id") : std::string();
        const auto taskText = isObject ? text(*task, "text") : std::string();
        const auto revision = isObject && !creating ? integer(*task, "revision") : std::nullopt;
        const auto outcome = isObject && !creating ? text(*task, "outcome") : std::string();
        bool shaped = isObject && lowerUuid(taskId) && validTaskText(taskText, MAX_TEXT_CHARACTERS);
        if (shaped && creating) {
            shaped = schedule ? task->size() == 4 && task->contains("proposal") && task->at("proposal").is_object() &&
                task->contains("notify") && task->at("notify").is_boolean() : task->size() == 2;
        } else if (shaped) {
            shaped = task->size() == 4 && revision && *revision > 0 && (outcome == "done" || outcome == "dropped");
        }
        const auto chainId = text(argPayload, "chain_id");
        const auto owner = text(result, "owner_rid");
        const auto characterId = integer(result, "character_id");
        if (!shaped || chainId.empty() || owner.empty() || !characterId || *characterId <= 0) {
            spdlog::info("npc_task_rejected message_id={} action={} reason=binding_mismatch", argMessageId, action);
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::REFUSED, "binding_mismatch");
            return;
        }
        const auto connection = ServerHandshake::get().npcTasksGeneration();
        std::optional<Pending> ready;
        bool replay = false;
        {
            std::lock_guard lock(mutex);
            const bool current = connection && activeChain == chainId && activeConnection && *activeConnection == *connection && capturedOffer &&
                capturedOffer->chainId == chainId && capturedOffer->connection == *connection && capturedOffer->session == argSession &&
                capturedOffer->ownerRid == owner && capturedOffer->characterId == *characterId;
            if (current) {
                auto& accepted = capturedOffer->acceptedMessageIds;
                if (std::find(accepted.begin(), accepted.end(), argMessageId) != accepted.end()) {
                    replay = true;
                } else if (accepted.size() < MAX_ACCEPTED) {
                    accepted.push_back(argMessageId);
                    const auto shown = Text::limit(InventoryDetail::cleanName(taskText, taskText.size()), MAX_NOTICE_TEXT_BYTES);
                    std::string notice;
                    if (schedule) {
                        if (task->at("notify").get<bool>()) {
                            notice = std::format("{} proposes: {}", capturedOffer->npcName, shown);
                        }
                    } else if (creating) {
                        notice = std::format("{} will remember: {}", capturedOffer->npcName, shown);
                    } else if (outcome == "done") {
                        notice = std::format("{}: done - {}", capturedOffer->npcName, shown);
                    } else {
                        notice = std::format("{} drops: {}", capturedOffer->npcName, shown);
                    }
                    ready = Pending{argMessageId, argSession, chainId, *connection, std::move(notice), *argReceipt};
                }
            }
        }
        if (replay) {
            spdlog::info("npc_task_replay message_id={}", argMessageId);
            return;
        }
        if (!ready) {
            spdlog::info("npc_task_rejected message_id={} action={} reason=superseded", argMessageId, action);
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::info("npc_task_rejected message_id={} action={} reason=helper_unavailable", argMessageId, action);
            ActionReceipts::get().report(*argReceipt, ActionReceipts::Outcome::FAILED, "helper_unavailable");
            return;
        }
        GameTask::add(tasks, [this, pending = std::move(*ready)]() { confirm(pending); });
    }

    void NpcTasks::confirm(Pending argPending) {
        // Game thread. A load discards the report; a new line or a cancel since the check is superseded.
        if (!LoadEpoch::matches(argPending.session)) {
            spdlog::info("npc_task_result message_id={} reason=load", argPending.messageId);
            ActionReceipts::get().discard(argPending.receipt);
            return;
        }
        const auto connection = ServerHandshake::get().npcTasksGeneration();
        bool superseded = false;
        {
            std::lock_guard lock(mutex);
            superseded = activeChain != argPending.chainId || activeConnection != argPending.connection || connection != argPending.connection;
        }
        if (superseded) {
            spdlog::info("npc_task_result message_id={} reason=superseded", argPending.messageId);
            ActionReceipts::get().report(argPending.receipt, ActionReceipts::Outcome::CANCELLED, "superseded");
            return;
        }
        spdlog::info("npc_task_applied message_id={} action={} chain_id={}", argPending.messageId, argPending.receipt.action, argPending.chainId);
        if (!argPending.notice.empty()) {
            RE::SendHUDMessage::ShowHUDMessage(argPending.notice.c_str(), nullptr, false);
        }
        ActionReceipts::get().report(argPending.receipt, ActionReceipts::Outcome::APPLIED, "task_confirmed");
    }

    void NpcTasks::clear() {
        // A load drops the recorded line. A queued confirmation sees the load and discards its report.
        std::lock_guard lock(mutex);
        capturedOffer.reset();
        activeChain.clear();
        activeConnection.reset();
    }
}
