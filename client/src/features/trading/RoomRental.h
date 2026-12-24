// Renting one inn room. A direct line may offer rent_room while that line's listener is a managed
// innkeeper and RoomRentalBed can read one exact bed. The server answers on dialogue.action for a
// typed line and a spoken line alike, with one room_offer. The offer is bound to that line, that
// save, that connection generation and that innkeeper. The player is asked only after the same NPC
// reply has been accepted for playback. A Director scene captures the same innkeeper and bed on
// its own roster entry and does not replace that direct-line offer. After the scene line has been
// spoken, that capture is admitted into the same confirmation. ConfirmationView asks for payment;
// the game's Yes box is the fallback. Gold moves only after the bed grant has been proven, and
// only once. Nothing here is written into the save. One request is settled at a time.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/trading/RoomRentalBed.h"
#include "features/trading/TradeTransfer.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Offers a room, asks the player, grants the captured bed, then takes the captured gold.
    class RoomRental {
    public:
        // Health capability, dialogue.request flag and dialogue.action name.
        static constexpr auto CAPABILITY = "rent_room";
        static constexpr auto ACTION = CAPABILITY;
        // The dialogue.action object. Exactly chain_id, owner_rid, character_id and cost_gold.
        static constexpr auto RESULT_FIELD = "room_offer";
        static constexpr std::int32_t MIN_COST = 1;
        static constexpr std::int32_t MAX_COST = 100000;
        // How long the action may wait to be shown, and how long the player has to answer.
        static constexpr auto OFFER_LIFETIME = std::chrono::minutes(2);
        static constexpr auto CONFIRM_LIFETIME = std::chrono::seconds(60);
        // How long the helper's note may take. This is not the 24 hour rental.
        static constexpr auto PROOF_WAIT = std::chrono::seconds(15);
        // Stock RentRoomScript clears a granted room after this many game hours.
        static constexpr float LEASE_HOURS = 24.0f;
        static constexpr std::size_t MAX_NAME_BYTES = 160;
        // Confirmation dialogs share one token space. Purchase, payment and arrest tokens count up
        // from 1, so a room token starts in its own range and is not one of those.
        static constexpr std::uint64_t UI_TOKEN_BASE = 0x52454E5400000000ULL;

        // The one RoomRental of the plugin.
        static RoomRental& get();

        // Game thread, for a typed or spoken line to argListener. Replaces an earlier room request
        // that has not started its grant. Returns true when the request may carry CAPABILITY.
        // False when a grant is already under way, a result is still uncertain, or this listener
        // has no exact rentable bed.
        bool offer(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argGeneration);

        // The request of argChainId was not queued, so its action must not be accepted.
        void withdrawOffer(const std::string& argChainId);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line.
        // argGeneration is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argGeneration);

        // Game thread. Freezes this actor's exact bed for one Director scene. The direct-line offer
        // is not read or replaced. True only while argGeneration is the current rent_room capability
        // and RoomRentalBed can read that innkeeper's one rentable bed.
        bool captureScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argGeneration);

        // Any thread. Drops scene captures for argChainId. An empty id drops every scene capture.
        // Withdraws an unconfirmed scene confirmation for that same chain. A direct-line offer,
        // and a grant that has already started, stay on their own path.
        void releaseScenes(const std::string& argChainId = {});

        // Game thread, after the spoken scene line's action was fetched. Checks argPayload's room_offer
        // against the capture and argCost, then starts the existing confirmation. False when another
        // room request is already open or the actor, fee or capability does not match. The direct-line
        // offer is not replaced. argReceipt is kept for the confirmation's one outcome report.
        bool admitScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, std::int32_t argCost, const nlohmann::json& argPayload, std::optional<ActionReceipt> argReceipt);

        // API worker: a dialogue.action whose result.action is rent_room. The nested room_offer is
        // exactly chain_id, owner_rid, character_id and cost_gold. argReceipt is set only when that
        // message asked for one outcome. One report is sent when the attempt ends, or none.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // API worker: the first NPC reply segment for this line was accepted for playback, or refused
        // before it started. The confirmation waits for an accepted reply of this same request.
        void noteReplyPlayback(const std::string& argChainId, const std::string& argRequestId, const std::string& argSessionId,
            RE::FormID argSpeakerId, std::int64_t argCharacterId, bool argAccepted);

        // Any thread. Drops a request that has not started its grant. After the grant has started,
        // the same save rolls that bed back and still does not take gold. A load drops the attempt
        // and does not roll anything back. A paid room is left for the stock 24 hour clear.
        void cancelPending(const char* argReason);

        // Socket thread: the server link dropped.
        void onDisconnected() { cancelPending("disconnect"); }

        // Any thread, when a save epoch ends. The attempt cannot pay or roll back in the next save.
        void onGameEnding() { cancelPending("load"); }

        // Fences out a stock conversation that could rent the same bed through another innkeeper.
        void onVanillaDialogueOpened() { ++vanillaDialogueGeneration; }

        // Game thread, after each player update. Shows the question, applies one answer, checks one
        // helper note and retires uncertain state after stock expiry. Idle when nothing is open.
        void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

        // Any thread, from the payment dialog or the game's box. Queues the answer for the next player update.
        void queueAnswer(std::uint64_t argToken, std::uint64_t argEpoch, std::int32_t argAnswer);

        // Any thread. Last check before CHIM_Helpers.RentRoomGrant changes the bed. True only once, for
        // this token, this innkeeper, this bed and this save. A false result must not change the bed.
        // Off the game thread the native handles are not compared; answer() resolved both there just
        // before it queued the helper. A grant that has already started is left as it is.
        bool beginRentRoomGrant(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken);

        // Any thread. Queues one helper grant report. The bed owner and Variable09 are read later
        // on the game thread after the grant has started. A false report before that start is settled
        // on the next player update. This does not take gold.
        void noteRentRoomGrant(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argProved);

        // Any thread. Last check before CHIM_Helpers.RentRoomRollback restores the captured owner.
        // True only once, for the grant this token already started, on this same save.
        bool beginRentRoomRollback(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken);

        // Any thread. A helper that yielded must still own this mutation in the current save.
        bool canContinueMutation(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argRollback);

        // Any thread. Queues the helper's rollback report. The restored owner is read later on the game thread.
        void noteRentRoomRollback(RE::Actor* argInnkeeper, RE::TESObjectREFR* argBed, const std::string& argToken, bool argProved);

    private:
        using Clock = std::chrono::steady_clock;

        // Where the one open attempt is.
        enum class Stage : std::uint8_t { CONFIRM, GRANT, ROLLBACK };

        // What the bed and Variable09 show, read on the game thread after the helper returns.
        enum class BedState : std::uint8_t { GRANTED, ORIGINAL, OTHER, UNREADABLE };

        // The innkeeper, bed and owner frozen when the line was offered. Handles only; no live pointer.
        struct Frozen {
            LoadSession session;
            std::string chainId;
            std::string requestId;
            std::string npcName;
            std::string rid;
            std::int64_t characterId = 0;
            std::uint64_t generation = 0;
            std::uint64_t fence = 0;
            RE::ObjectRefHandle innkeeper;
            RE::FormID innkeeperId = 0;
            std::uint32_t innkeeperNative = 0;
            RE::FormID innkeeperBaseId = 0;
            RE::ObjectRefHandle bed;
            RE::FormID bedId = 0;
            std::uint32_t bedNative = 0;
            RoomRentalBed::OwnerKind ownerKind = RoomRentalBed::OwnerKind::NPC;
            RE::FormID ownerId = 0;
            Clock::time_point expires{};
        };

        // The first playback result for the reply this room belongs to.
        struct Playback {
            std::string chainId;
            std::string requestId;
            std::string sessionId;
            RE::FormID speakerId = 0;
            std::int64_t characterId = 0;
            std::uint64_t fence = 0;
            bool accepted = false;
        };

        // One accepted action. Gold snapshots are filled only after the player agrees.
        struct Request {
            Frozen frozen;
            std::int64_t messageId = 0;
            std::int32_t cost = 0;
            std::optional<ActionReceipt> receipt;
            Stage stage = Stage::CONFIRM;
            std::uint64_t uiToken = 0;
            std::string operationToken;
            bool shown = false;
            bool inDialog = false;
            bool chatNoticeSent = false;
            Clock::time_point confirmBy{};
            Clock::time_point proofBy{};
            bool grantDecided = false;
            bool grantBegun = false;
            bool rollbackDecided = false;
            bool rollbackBegun = false;
            bool charged = false;
            bool goldCaptured = false;
            bool scene = false;
            std::uint64_t vanillaDialogueAtGrant = 0;
            bool compensate = false;
            TradeStack playerGold;
            TradeStack npcGold;
            RE::FormID playerBaseId = 0;
            ActionReceipts::Outcome finishOutcome = ActionReceipts::Outcome::FAILED;
            const char* finishReason = "apply_failed";
        };

        // A box or dialog answer, as plain numbers.
        struct Answer {
            std::uint64_t token = 0;
            std::uint64_t epoch = 0;
            std::int32_t value = -1;
        };

        // The helper's note, with no bed read attached to it.
        struct Note {
            std::string token;
            bool proved = false;
        };

        // One bed whose transaction was uncertain. Cleared when the stock
        // 24 hour timer has passed, or when the bed is no longer in the granted state.
        struct Hold {
            LoadSession session;
            RE::ObjectRefHandle innkeeper;
            RE::FormID innkeeperId = 0;
            std::uint32_t innkeeperNative = 0;
            RE::ObjectRefHandle bed;
            RE::FormID bedId = 0;
            std::uint32_t bedNative = 0;
            RE::FormID playerBaseId = 0;
            float sinceHours = -1.0f;
        };

        // A native box whose request was withdrawn. Its later answer changes nothing.
        struct StaleBox {
            std::uint64_t token = 0;
            std::string notice;
        };

        // One outcome waiting to be posted outside the lock.
        struct Settlement {
            std::optional<ActionReceipt> receipt;
            ActionReceipts::Outcome outcome = ActionReceipts::Outcome::FAILED;
            const char* reason = nullptr;
            bool discard = false;
            bool report = false;
            std::string notice;
        };

        RoomRental() = default;

        // Caller holds mutex. The player update has work when any of these is set.
        void touchLocked();

        // Posts argSettlement once, or discards it. Empty when there is nothing to send.
        static void finish(Settlement argSettlement);

        // Shows argText on the HUD and in the chat. argEvent is the log name.
        static void notify(const std::string& argText, const char* argEvent = "rent_room_notice");

        // Queues the game's Yes/Cancel box. False when that box is not the one ConfirmedTrading qualified.
        static bool showBox(const std::string& argBody, std::uint64_t argToken, std::uint64_t argEpoch);

        // Caller holds mutex. Drops a confirmation that has not started its grant and returns its report.
        // argCloseToken is set when a payment dialog has to be closed.
        Settlement takeUnconfirmedLocked(const char* argReason, std::optional<std::uint64_t>& argCloseToken);

        // Caller holds mutex. Drops only an unconfirmed confirmation that a scene admitted.
        // A direct-line offer and a reply waiting on that offer are left in place.
        Settlement takeSceneLocked(const char* argReason, std::optional<std::uint64_t>& argCloseToken);

        // Game thread. The innkeeper, bed and owner offer() and captureScene() freeze. Nothing is stored.
        // The caller sets the fence. Null when this actor cannot rent on this capability generation.
        std::optional<Frozen> qualify(RE::Actor& argListener, const LoadSession& argSession, const std::string& argChainId,
            std::uint64_t argGeneration);

        // Game thread. The frozen innkeeper is still managed, and RoomRentalBed still reads the same bed
        // and the same owner. Generation, save and fence have to match. Gold is not read here.
        bool stillFree(const Frozen& argFrozen);

        // Game thread. The bound bed and Variable09 after a grant or a rollback. UNREADABLE when the
        // script bed cannot be resolved again.
        BedState readState(const Request& argRequest);

        // Game thread. Shows the payment question once the captured bed is still the frozen one.
        void present(RE::PlayerCharacter& argPlayer);

        // Game thread. Decline and a stale answer do not grant. Yes captures gold, then asks the helper to grant.
        void answer(const Answer& argAnswer, RE::PlayerCharacter& argPlayer);

        // Game thread. Reads the bed the helper just changed and either charges, rolls back, or stops.
        // A false note before the grant starts settles that attempt on this update without reading the bed.
        void verifyGrant();

        // Game thread. One takeGold of the snapshots captured when the player agreed. A proven no-op rolls back.
        void charge();

        // Game thread. Asks the helper to restore the captured owner. Does not take gold.
        void startRollback();

        // Game thread. Reads the restored owner and posts the outcome already chosen for this rollback.
        void verifyRollback();

        // Game thread. A missing note does not take gold.
        void expireProof();

        // Game thread. Drops a held bed once the stock 24 hour period has passed, or the grant is gone.
        void watchHold();

        // Game thread. Closes a payment dialog a cancellation asked to close.
        void closeRequested();

        // Caller holds mutex. Clears the attempt when its token matches and returns the one report.
        // argHold keeps the bed so another rental is not started.
        Settlement releaseLocked(const std::string& argToken, ActionReceipts::Outcome argOutcome, const char* argReason, bool argDiscard,
            const std::string& argNotice, bool argHold);

        // Drops the open attempt when argToken is still the one that has not started its grant.
        void failCurrent(const std::string& argToken, ActionReceipts::Outcome argOutcome, const char* argReason, const std::string& argNotice);

        // Keeps the bed, stops another rental, and posts UNKNOWN. Gold is not moved again.
        void keepUncertain(const std::string& argToken);

        std::mutex mutex;
        std::atomic_bool pending{false};
        std::atomic<std::uint64_t> fence{0};
        std::atomic<std::uint64_t> vanillaDialogueGeneration{0};
        std::uint64_t nextUiToken = UI_TOKEN_BASE;

        std::optional<Frozen> openOffer;
        std::vector<Frozen> sceneCaptures;
        std::optional<Playback> replyPlayback;
        std::optional<Request> awaitingPlayback;
        std::optional<Request> operation;
        std::optional<Answer> pendingAnswer;
        std::optional<Note> grantNote;
        std::optional<Note> rollbackNote;
        std::optional<Hold> hold;
        std::optional<std::uint64_t> closeToken;
        std::optional<StaleBox> staleBox;
    };
}
