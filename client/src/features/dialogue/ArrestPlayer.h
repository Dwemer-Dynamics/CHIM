// Arrest player: a direct line may offer arrest_player when that line captured a managed guard and a
// known crime faction, including a known zero bounty. The dialogue.action names that same faction
// and no amount. The nested object is only faction_rid and faction_plugin. closing_message_id sits
// beside it and must be the last NPC reply bound for that line. One main-thread attempt waits out
// the same 12 second speech rule as pay bounty, then asks ConfirmationView::openArrest. Submit calls
// TESFaction::SendPlayerToJail(true, true) only after a fresh check. Resist calls Papyrus
// SetPlayerEnemy and StartCombat only after CHIM_Functions.beginResistArrest accepts the one-shot
// token. Applied is reported only from a jail-cell witness or from faction hostility plus combat
// with that guard. A queued jail flag, a dispatch, a dismiss, a missing dialog, or a stale answer
// does not try again. Stolen items are not read. Nothing is saved.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "ui/ConfirmationView.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <thread>

namespace chim {
    // Offers the direct-line flag and arrests or resists once for the captured jurisdiction.
    class ArrestPlayer {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "arrest_player";
        // dialogue.action name and the result object. The request flag is the integer 1.
        static constexpr auto ACTION = "arrest_player";
        static constexpr auto RESULT_FIELD = "arrest_player";
        // The reply message whose playback settles the wait. It is a sibling of the result object.
        static constexpr auto CLOSING_FIELD = "closing_message_id";
        // Donor ceiling. A spoken reply asks sooner. A failed reply with no speech-stop bump waits this long.
        static constexpr auto SPEECH_WAIT = std::chrono::seconds(12);

        // The one ArrestPlayer of the plugin.
        static ArrestPlayer& get();

        // Game thread: records the actor, player, faction and speech-stop generation this line captured.
        // Returns true only when that guard is still the managed actor and the bounty is still the same
        // known total. Zero is known. A negative or unknown total is not.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            RE::FormID argFactionId, const std::string& argFactionPlugin, std::int32_t argTotal, std::uint32_t argPlayerHandle);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line, and drops a
        // prompt still waiting on the previous line. argConnection is set only while this line still
        // carries the flag. Player cancel and push-to-talk call this before they stop speech.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: the chain's NPC reply was accepted for playback, or refused before it started.
        // Only an accepted reply becomes the last bound reply. A refusal leaves no bound reply.
        void noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, std::int64_t argMessageId, bool argAccepted);

        // Speaker thread, or the thread that refused the line: the same completion EndConversation records.
        // argSpoken is true only for a delivered line. A stop-generation change here cancels a waiting arrest.
        // A failed or skipped line without that change stays eligible for the 12 second wait.
        void noteReplyPlayback(std::int64_t argMessageId, const std::string& argRequestId, const std::string& argChainId,
            const std::string& argSessionId, std::uint64_t argOriginEpoch, RE::FormID argSpeakerId, bool argSpoken);

        // API worker: a dialogue.action whose result.action is arrest_player. The nested object is exactly
        // faction_rid and faction_plugin. closing_message_id must be the bound last reply.
        // argReceipt is set only when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the existing player update. Withdraws a dialog the view no longer owns.
        // Returns at once when no arrest dialog is waiting.
        void onPlayerUpdate();

        // Game thread. The arrest dialog answered. Dismiss, a stale token, or a failed recheck changes nothing.
        static void onAnswer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::ArrestAnswer argAnswer);

        // Any thread. Last check before SetPlayerEnemy and StartCombat. True only once for this token.
        // Off the game thread only the state checks and the FormIDs are compared; the answer read the actors, the
        // bounty and the hostility baseline on the game thread just before it queued the helper.
        bool beginResist(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken);

        // Qualified thread. SetPlayerEnemy and StartCombat have returned. Reads hostility and the guard's target
        // only when that guard, the player and the faction are the prompt's handles and form ids.
        // An unqualified call returns before those reads. A stale load is dropped before them.
        // Papyrus queues one proof hop and does not start combat again.
        void noteResist(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken);

        // Any thread: a load or a new game drops the offer and a prompt that has not been handed to the
        // game thread. A prompt already handed still checks the load before it changes the player.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // The last NPC reply accepted for the direct line that carries the flag.
        struct Reply {
            std::int64_t messageId = 0;
            std::string requestId;
            std::string sessionId;
            std::uint64_t originEpoch = 0;
            RE::FormID speakerId = 0;
            bool played = false;
            bool spoken = false;
            bool speechStopped = false;
        };

        // The direct line that carried the flag, including the faction and speech generation it captured.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            RE::FormID factionId = 0;
            std::string factionPlugin;
            std::int32_t total = 0;
            std::uint64_t stopGeneration = 0;
            std::optional<Reply> reply;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied before the game-thread attempt.
        struct Pending {
            std::int64_t messageId = 0;
            std::int64_t closingMessageId = 0;
            LoadSession session;
            std::string chainId;
            std::string requestId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID playerFormId = 0;
            std::uint32_t playerHandle = 0;
            RE::FormID factionId = 0;
            std::string factionPlugin;
            std::int32_t total = 0;
            std::uint64_t stopGeneration = 0;
            Clock::time_point deadline;
            std::optional<ActionReceipt> receipt;
        };

        // The dialog for one pending action. claimed is the one-shot that may call the engine.
        struct Prompt {
            Pending pending;
            std::uint64_t uiToken = 0;
            std::string claimToken;
            bool awaiting = false;
            Clock::time_point claimDeadline{};
            bool claimed = false;
            bool hostileBefore = false;
            bool fightingBefore = false;
        };

        ArrestPlayer() = default;

        // Starts the single waiter that sleeps until the one prompt's deadline. Not a scheduler.
        bool ensureWaiter();

        // Waits out SPEECH_WAIT for the one armed action, then hands it to the game thread.
        void runWaiter(std::stop_token argStop);

        // Caller holds mutex. Removes the armed wait and advances the ticket so the old deadline cannot fire.
        std::optional<Pending> takeWaitingLocked();

        // Queues the one recheck and the dialog. A missing task interface does not try again.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured guard, then opens the arrest dialog once.
        void present(Pending argPending);

        // Game thread: Submit or Resist after the dialog's token matched.
        void answer(std::uint64_t argToken, std::uint64_t argEpoch, ConfirmationView::ArrestAnswer argAnswer);

        // Any thread. beginResist for a call outside the game thread. Reads no live engine state. A refused
        // token is settled and its dialog closed.
        bool beginResistOffGameThread(RE::Actor* argGuard, RE::Actor* argPlayer, RE::TESFaction* argFaction, const std::string& argToken);

        // Game thread. SendPlayerToJail for a claim that just passed its last check.
        void submit(Pending argPending);

        // Closes the arrest dialog for argToken when this thread may touch the view.
        static void closeDialog(std::uint64_t argToken);

        std::mutex mutex;
        std::condition_variable_any wake;
        std::once_flag waiterStarted;
        std::uint64_t waitTicket = 0;
        std::uint64_t nextUiToken = 0;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> waiting;
        std::optional<Prompt> prompt;
        std::jthread waiter;
    };
}
