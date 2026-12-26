// Combat dialogue actions: attack, brawl and surrender. A direct player line may offer each one with its own
// integer flag beside dialogue_actions and action_receipts, while this connection's health answer has
// server.capabilities.combat_actions as JSON true. Attack also sends combat_targets: the player and nearby
// actors within FollowActor::RANGE, then actors hostile to the NPC or the player up to HOSTILE_RANGE, as exact
// {rid, name, player, distance} rows. A later dialogue.action names
// one action with result.<action> = {target_rid}; brawl and surrender always name the player.
//
// Nothing happens until the player confirms in the Prisma confirmation view (Confirm/Cancel). Cancel, Escape,
// a lost dialog, a newer line, push-to-talk or a reply cancel hard-cancel the action: a cancelled receipt is
// posted and no reply is created. Confirm runs one CHIM_Helpers function:
// - CombatAttack: StartCombat on the confirmed target. Nothing is restored.
// - CombatBrawl: a non-lethal fist fight with the player. The NPC's weapons and spells are unequipped, the
//   NPC is made essential, and the fight ends when either side drops to a quarter of its health, after 90
//   seconds, or when the NPC unloads. Equipment, essential flag, Aggression, relationship rank and the
//   player's crime gold with the NPC's crime faction are then put back.
// - CombatSurrender: StopCombat with Aggression 0, held for 60 seconds, then Aggression is put back.
// Applied is reported only when the helper observed the combat state it asked for.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    class CombatActions {
    public:
        static constexpr auto ATTACK = "attack";
        static constexpr auto BRAWL = "brawl";
        static constexpr auto SURRENDER = "surrender";
        // Frozen attack targets on the request.
        static constexpr auto TARGETS = "combat_targets";
        // Farthest hostile attack target, in game units. The server's CombatAction::HOSTILE_RANGE matches it.
        static constexpr float HOSTILE_RANGE = 4096.0f;
        // Request flag: decide combat actions before the reply. The server marks such an attack or surrender combat_direct.
        static constexpr auto DECIDE_FIRST = "combat_decide_first";
        static constexpr auto DIRECT = "combat_direct";
        // How long an unconfirmed offer or an open question stays valid.
        static constexpr auto OFFER_LIFETIME = std::chrono::minutes(2);
        static constexpr auto ANSWER_LIFETIME = std::chrono::seconds(60);

        static CombatActions& get();

        // True when argAction is attack, brawl or surrender.
        static bool isCombat(const std::string& argAction);

        // Game thread, for a direct line to a managed NPC. Adds the eligible flags and, with attack, the
        // combat_targets list to argBody, and keeps the live handles. Returns true when any flag was added.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argBody);

        // Any thread. The direct line moved on. Keeps the captured offer only for argChainId on argConnection.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread, from DialogueActions::noteDirectLine. A question or a waiting action of another line is
        // hard-cancelled with argReason: the dialog is closed and a cancelled receipt is posted. No reply follows.
        void cancelOtherLines(const std::string& argChainId, const char* argReason);

        // Any thread: the request of argChainId was not queued.
        void withdrawOffer(const std::string& argChainId);

        // Any thread: a load, a new game or a disconnect. Drops the offer and closes an open question.
        void clear();

        // API worker. result.<action> is exactly {target_rid}. The binding is checked here and again on the game thread.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the player update. Withdraws a question the dialog no longer owns, or one that expired.
        void onPlayerUpdate();

        // Game thread. The confirmation view answered.
        static void onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Game thread, from CHIM_Functions.notifyCombatAction. argActor is null when the actor changed.
        void onHelperResult(RE::Actor* argActor, const std::string& argToken, const std::string& argReason);

    private:
        struct Target {
            RE::FormID formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string rid;
            std::string name;
            bool player = false;
        };

        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::chrono::steady_clock::time_point expiresAt;
            std::vector<std::string> actions;
            std::vector<Target> targets;
            // The player, captured on the game thread. Brawl and surrender name only this actor.
            Target player;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, from the dialog until the helper reports.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string action;
            RE::FormID actorId = 0;
            std::uint32_t actorHandle = 0;
            Target target;
            std::optional<ActionReceipt> receipt;
            std::uint64_t uiToken = 0;
            std::string helperToken;
            bool asking = false;
            bool running = false;
            std::chrono::steady_clock::time_point answerBy;
        };

        CombatActions() = default;

        // Game thread: rechecks the actors and opens the question once.
        void present(std::uint64_t argUiToken);

        // Game thread: Confirm was pressed for argUiToken. Rechecks and runs the helper.
        void run(std::uint64_t argUiToken);

        // Any thread: removes the pending action and reports argOutcome. Closes its dialog when this is the game thread.
        void finish(std::optional<Pending> argPending, ActionReceipts::Outcome argOutcome, const char* argReason);

        std::mutex mutex;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> pending;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::uint64_t nextUiToken = 0;
    };
}
