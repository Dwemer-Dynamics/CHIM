// NPC tasks: a direct line to a managed NPC may offer npc_tasks, so the server may answer with
// create_task (the NPC takes on a commitment) or resolve_task (the NPC finishes or drops one). Nothing
// runs in the game: when the message still belongs to this line, on the same connection and load, the
// plugin shows one short notification and reports task_confirmed. The server writes the task only after
// that receipt. A message without action_receipt 1 is ignored. Nothing is saved.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>
#include <string_view>

namespace chim {
    // Offers the direct-line flag and confirms the create_task and resolve_task messages for that line.
    class NpcTasks {
    public:
        // Health capability and the integer flag on a direct player line. There is no list.
        static constexpr auto CAPABILITY = "npc_tasks";
        // dialogue.action names, each with a result object of the same name.
        static constexpr auto CREATE_ACTION = "create_task";
        static constexpr auto RESOLVE_ACTION = "resolve_task";
        // Schedule proposals use the same current-line acknowledgement as reminders.
        static bool isSchedule(std::string_view action) {
            return action == "create_schedule" || action == "update_schedule" ||
                action == "cancel_schedule" || action == "resume_schedule";
        }

        // Longest task text, in characters.
        static constexpr std::size_t MAX_TEXT_CHARACTERS = 200;

        // The one NpcTasks of the plugin.
        static NpcTasks& get();

        // Game thread. True when argActor may offer the flag, and the line is recorded.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread. A direct line moved on. Drops a recorded line that is not this one.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so a task message for it is not one we offered.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A create_task or resolve_task dialogue.action. argReceipt is set only when the
        // message asked for an outcome report; without it the message is logged and ignored.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Any thread. A load or a new game drops the recorded line.
        void clear();

    private:
        // The direct line that carried the flag.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string npcName;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<std::int64_t> acceptedMessageIds;
        };

        // One accepted message, copied before the notification on the game thread.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::uint64_t connection = 0;
            std::string notice;
            ActionReceipt receipt;
        };

        NpcTasks() = default;

        // Game thread. Shows the notice and reports task_confirmed, unless the line moved on first.
        void confirm(Pending argPending);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
    };
}
