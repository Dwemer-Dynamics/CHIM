// Two-step action resolution: the server resolves the NPC's intent after the reply's lines and sends
// it as a dialogue.action message. A typed or spoken player line says the plugin reads them
// ("dialogue_actions": 1). Companion orders are taken as from a reply line (CompanionOrders). A
// confirmed sale is taken the same way when the line also offered confirmed_trading_two_step
// (ConfirmedTrading); it still waits until that reply is accepted for playback. An inspect action
// walks the NPC to the target through Papyrus (CHIM_Helpers.InspectTarget). The completion native
// reads the target and asks the server for the NPC's comment (dialogue/observe, input_mode
// "action_result") in a qualified game context. A look-around action (inspect_surroundings) uses
// that same comment request after a fresh NPC-relative scan, with no target and no walk. A check of the answering NPC's own inventory
// (check_inventory) uses that same comment request after one ActorInventory read of that NPC. It does
// not read another actor and does not change the inventory. When the current connection's health
// answer has check_inventory_detail, that one read keeps equipped stacks first and the comment
// request also carries dialogue.inventory_observation. The sentence stays when that capability is
// absent or gone before the request is written. An end_conversation result is handed to
// EndConversation, which waits for that chain's closing line. A sheathe_weapon result is handed to
// SheatheWeapon, which asks that actor to sheathe without unequipping or taking a package, and only
// after the captured chain is checked again. A use_soulgaze result captures one Skyrim window frame
// for the frozen listener and posts it to vision describe. The returned description queues one bound scene response.
// A come_closer result is handed to ComeCloser, which
// walks that NPC toward the player on the shared approach slot (ActorApproach). A toast result is
// handed to Toast, which requests the two donor idles on that actor. A forgive_crime result is
// handed to ForgiveCrime, which clears the captured faction's violent and non-violent bounty after
// the same line is checked again. An add_bounty result is handed to AddBounty, which adds one crime
// to that captured faction after the same line is checked again. A pay_bounty result is handed to
// PayBounty, which pays that captured faction after the bound reply is spoken or the donor wait
// elapses, and only when the speech-stop generation is still the one the offer captured. A
// give_gold_to result is handed to GiveGoldTo, which gives the captured Gold001 amount to the
// captured player or nearby NPC after that same line is checked again. A give_item_to result is
// handed to GiveItemTo, which gives one captured plain stack to the captured player or nearby NPC,
// or walks a farther NPC and then gives that same stack, with no extra confirmation. A create_task or resolve_task result is handed to NpcTasks, which changes nothing in the game and
// only confirms that the message still belongs to the active direct line. An
// arrest_player result is handed to ArrestPlayer, which asks the player after that same wait.
// Submit sends the player to jail only when the jail cell is witnessed. Resist starts combat only
// after a one-shot Papyrus claim, and only a hostile guard fighting the player is applied. An open_inventory or accept_gift
// result is handed to OpenInventory,
// which opens the donor menu only after a one-shot claim and reports applied only from a later menu
// witness. A training result is handed to Training, which opens Game.ShowTrainingMenu for the
// captured trainer after its own one-shot claim. A cast_known_spell result is handed to
// CastSpellExecute, which checks the captured owner, target, load and cast_spell connection
// before it casts. Rechat and a Director scene are not started there. When the action message carries
// action_receipt 1, the outcome is reported once (ActionReceipts), except toast, which does not post
// one. Inspect and Come Closer do not remove a Background Life or companion package. See
// docs/design/dialogue-actions.md.
// Equip Gear also reports only from a fresh equipped observation.
// An action the user set to Ask first carries result.confirm. It waits until its reply is accepted for playback (as a
// two-step sale does), then asks Confirm or Cancel in the CHIM dialog, or in the game's message box when that dialog
// cannot own the screen. Confirm runs the action only while its receipt, load and direct line are still current;
// Cancel, a newer line, a load or no answer reports the receipt cancelled and no reply follows.
// Consume reports only after one DrinkPotion and a drop of exactly one from that stack.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>
#include <thread>
#include <unordered_map>
#include <unordered_set>

namespace chim {
    // Receives dialogue.action messages and runs the actions that finish in the game.
    class DialogueActions {
    public:
        // The dialogue.request flag and the queue payload type.
        static constexpr auto CAPABILITY = "dialogue_actions";
        static constexpr auto MESSAGE_TYPE = "dialogue.action";
        // Health capability, direct-request flag and dialogue.action name. The result field is the
        // JSON boolean true; the direct request sends the integer 1.
        static constexpr auto SURROUNDINGS_ACTION = "inspect_surroundings";
        // Same three roles as SURROUNDINGS_ACTION, for the answering NPC's own inventory.
        static constexpr auto CHECK_INVENTORY_ACTION = "check_inventory";
        // The input_mode of the follow-up observation, and the field naming the action it answers.
        static constexpr auto RESULT_INPUT_MODE = "action_result";
        static constexpr auto MESSAGE_FIELD = "action_message_id";
        // How long a started action may take before its follow-up is refused; the server allows 120 s.
        static constexpr auto ACTION_LIFETIME = std::chrono::seconds(90);
        // The server's limit for the observation text, in bytes.
        static constexpr std::size_t OBSERVATION_BYTES = 4000;

        // The one DialogueActions of the plugin.
        static DialogueActions& get();

        // API worker: a fetched dialogue.action payload of the session argOriginEpoch was ready for.
        // Checks it and hands each action to its owner; malformed or stale messages are logged and dropped.
        // Scene Safety holds the message while its NPC is in a game scene or vanilla dialogue; argSceneWaited
        // is true when that hold has just ended, so the message is not held again.
        void onMessage(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload, bool argSceneWaited = false);

        // Game thread (CHIM_Functions.sendActionObservation): reads what argNpc sees of argTarget for the
        // started action argActionId: the worn gear of a living target, everything a dead one carries.
        // Returns false when no such action is running for these actors.
        bool sendObservation(RE::Actor* argNpc, RE::Actor* argTarget, const std::string& argActionId, std::string_view argHelperToken = {});

        // Game thread (CHIM_Functions.requestActionDialogue): sends the observation of argActionId to the
        // server so argNpc comments on it, and ends the action. Returns false when there is nothing to send.
        bool requestDialogue(RE::Actor* argNpc, const std::string& argActionId, std::string_view argHelperToken = {});

        // Captures a bound inspection, then reads and submits its result in one qualified dispatch.
        void completeInspect(RE::Actor* argNpc, RE::Actor* argTarget, std::string argActionId, std::string argHelperToken);

        // Papyrus callback (CHIM_Functions.notifyInspectFailed): the inspect helper stopped before it could look.
        // argHelperToken must be the token passed into that helper call. The pending inspect is removed only
        // after the token, the NPC and the session match, and only when no observation was stored yet.
        bool notifyInspectFailed(RE::Actor* argNpc, const std::string& argActionId, const std::string& argHelperToken, const std::string& argReason);

        // Checks whether this exact Inspect helper still owns the pending action.
        bool isInspectCurrent(RE::Actor* actor, const std::string& actionId, const std::string& token);

        // Game thread: the actor died, entered bleedout or entered combat. Drops an inspect that has
        // not stored an observation yet. The approach slot is released by the caller when we still own it.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops every started action.
        void clear();

        // API worker: the NPC reply of argRequestId on argChainId was accepted for playback, or refused. An Ask-first
        // question of that reply waits for this; a refused reply cancels it.
        void noteReplyQueued(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId, bool argAccepted);

        // Game thread, from the player update. Shows the Ask-first question once its reply was accepted and the
        // screen is free, and ends one that expired or lost its dialog. Returns at once when none waits.
        void onPlayerUpdate();

        // Any thread: a new direct player line (argChainId) or a cancel or push-to-talk (empty argChainId).
        // A direct inspect of another chain ends: its walk is released, its follow-up comment is not
        // requested, and an unsent receipt reports cancelled with argReason. Later direct inspect, look
        // around and inventory messages of another chain are refused. Director scene actions are left alone.
        void noteDirectLine(const std::string& argChainId, const char* argReason);

        // Game thread, right after noteDirectLine for a direct line: freezes the actors that line sent (the player,
        // actors.present, actors.companions and actors.nearby) as the only targets a direct inspect of argChainId may
        // name. A cancel, another chain or a load empties the list.
        void freezeInspectCandidates(const std::string& argChainId, const nlohmann::json& argActors);

        // Farthest a direct inspect target may be from the NPC, in game units (about 117 m), whatever the
        // [Context] distances say. The target must also be within the scan distance of the player.
        static constexpr float MAX_INSPECT_DISTANCE = 8192.0f;

        // Game thread. Rechecks the named NPC and the frozen target, then starts inspect for a scene line.
        // argReceipt is the report on that fetched action, when the server asked for one. True once this call owns that report.
        bool runSceneInspect(const LoadSession& argSession, const std::string& argChainId, const std::string& argSceneId, std::uint32_t argLineIndex,
            RE::Actor& argActor, std::int64_t argCharacterId, std::uint64_t argConnection, std::int64_t argMessageId, const std::string& argTargetRid,
            const std::string& argTargetName, RE::FormID argTargetId, std::uint32_t argTargetHandle, std::optional<ActionReceipt> argReceipt);

        // Game thread. Rechecks the named NPC and starts inspect_surroundings for a scene line.
        // argReceipt is the report on that fetched action, when the server asked for one. True once the scan is handed off.
        bool runSceneSurroundings(const LoadSession& argSession, const std::string& argChainId, RE::Actor& argActor, std::int64_t argCharacterId,
            std::uint64_t argConnection, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

        // Game thread. Rechecks the named NPC and starts check_inventory for a scene line.
        // argReceipt is the report on that fetched action, when the server asked for one. True once the read is handed off.
        bool runSceneInventory(const LoadSession& argSession, const std::string& argChainId, RE::Actor& argActor, std::int64_t argCharacterId,
            std::uint64_t argConnection, std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

    private:
        using Clock = std::chrono::steady_clock;

        // An inspection handed to Papyrus, keyed by the dialogue.action message ID (as text).
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            RE::FormID npcId = 0;
            RE::FormID targetId = 0;
            RE::ActorHandle npcHandle;
            RE::ActorHandle targetHandle;
            std::uintptr_t npcIdentity = 0;
            std::uintptr_t targetIdentity = 0;
            std::string targetName;
            std::string chainId;
            std::string helperToken;
            std::string observation;
            std::optional<ActionReceipt> receipt;
            bool receiptSettled = false;
            Clock::time_point expires;
            bool scene = false;
        };

        // Game thread: checks the inspect target and starts CHIM_Helpers.InspectTarget.
        // argReceipt is set only when this message asked for an outcome report.
        void startInspect(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
            std::int64_t argCharacterId, const std::string& argTargetRid, const std::string& argTargetName, const std::string& argChainId,
            std::optional<ActionReceipt> argReceipt, bool argScene = false);

        // Game thread: rechecks the named NPC, replaces any pending inspect for them, scans once and
        // posts the comment. argReceipt is set only when this message asked for an outcome report.
        void startSurroundings(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
            std::int64_t argCharacterId, const std::string& argChainId, std::optional<ActionReceipt> argReceipt, bool argScene = false);

        // Game thread: rechecks the named NPC, replaces any pending inspect for them, reads that NPC's
        // own inventory once and posts the comment. A target on the action is not read. The read is
        // readNamedStacks while check_inventory_detail is current, and read() otherwise. argReceipt is
        // set only when this message asked for an outcome report.
        void startCheckInventory(std::int64_t argMessageId, const LoadSession& argSession, const std::string& argOwnerRid,
            std::int64_t argCharacterId, const std::string& argChainId, std::optional<ActionReceipt> argReceipt, bool argScene = false);

        // How long an Ask-first question may wait for its reply, a free screen and the player's answer.
        static constexpr auto CONFIRM_TIMEOUT = std::chrono::seconds(60);
        // Ask-first tokens stay above the other Kind::ACTION callers' small counters.
        static constexpr std::uint64_t ASK_TOKEN_BASE = 1ULL << 62;

        // One Ask-first action: the message to run again without confirm, and its receipt.
        struct Ask {
            std::int64_t messageId = 0;
            std::uint64_t originEpoch = 0;
            nlohmann::json allowed;
            ActionReceipt receipt;
            LoadSession session;
            std::string chainId;
            std::string requestId;
            RE::FormID npcId = 0;
            std::string label;
            std::uint64_t token = 0;
            Clock::time_point deadline{};
            Clock::time_point nextTry{};
            bool replyAccepted = false;
            bool shown = false;
        };

        // The latest NPC reply accepted or refused for playback; an Ask-first message may arrive before or after it.
        struct AskReply {
            std::string chainId;
            std::string requestId;
            std::string sessionId;
            bool accepted = false;
        };

        // API worker: the action asked to be confirmed (result.confirm). Holds it until its reply is accepted for
        // playback; onPlayerUpdate() then asks. A receipt is required so a cancel can be reported.
        void askFirst(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload,
            const std::optional<ActionReceipt>& argReceipt, const LoadSession& argSession);

        // Game thread, from the CHIM dialog or the game's message box. Confirm runs the held message again without
        // confirm when it is still current; otherwise the receipt is reported cancelled.
        static void onAskAnswer(std::uint64_t argToken, std::uint64_t argEpoch, bool argAccepted);

        // Caller holds mutex. Takes the held question and closes its dialog when it is on screen.
        std::optional<Ask> takeAskLocked();

        // Reports a taken question cancelled or expired with argReason, or drops it unreported after a load.
        static void endAsk(const Ask& argAsk, ActionReceipts::Outcome argOutcome, const char* argReason);

        // Takes a report that has not been sent yet, so the caller can post it without holding the lock.
        // A second take returns nothing.
        std::optional<ActionReceipt> takeReceipt(Pending& argPending);

        // Describes argTarget as argNpc sees it now; bounded by OBSERVATION_BYTES.
        static std::string describe(RE::Actor* argTarget, const std::string& argTargetName);

        // Expires a dispatched inspect even if its helper never calls back.
        void expireInspects(std::stop_token argStop);

        // Drops an unused reservation immediately and dispatches a live offset's clear.
        static void releaseInspectApproach(RE::FormID argNpcId, const std::string& argToken);

        // True while no direct line has been noted since the last load, or argChainId is the noted one.
        // On false, reports argReceipt cancelled (superseded) and logs the refusal.
        bool directChainCurrent(std::int64_t argMessageId, const char* argAction, const std::string& argChainId,
            std::optional<ActionReceipt>& argReceipt);

        std::mutex mutex;
        std::unordered_map<std::string, Pending> pending;
        // The chain of the latest direct player line; empty after a cancel. Unset until a line is noted.
        std::optional<std::string> activeChain;
        // The actors the latest direct line sent, and its chain. A direct inspect may name only one of them.
        std::string candidateChain;
        std::unordered_set<std::string> inspectCandidates;
        std::condition_variable_any wake;
        std::jthread expiryWorker;
        // One Ask-first question at a time, and the reply it waits for.
        std::optional<Ask> ask;
        std::optional<AskReply> askReply;
        std::uint64_t nextAskToken = ASK_TOKEN_BASE;
        // Set while a question is held, so the player update can return without taking the lock.
        std::atomic_bool asking{false};
    };
}
