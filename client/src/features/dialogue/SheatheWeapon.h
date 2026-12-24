// Sheathe weapon: a direct line may offer sheathe_weapon when the listener is a drawn, awake,
// conscious, loaded active follower the plugin manages. The dialogue.action asks that same actor to
// sheathe, and only a later kEndSheathe for them is reported as applied. The call is the actor
// sheathe used by AIAgentScriptProxy command 75 (DrawWeaponMagicHands(false)). It does not unequip,
// and it does not clear or replace an AI package. The generic Papyrus utility of the same name
// unequips the right-hand weapon first; this feature does not. Nothing is saved.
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

namespace chim {
    // Offers the direct-line flag and performs one sheath-only request for the captured actor.
    class SheatheWeapon {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "sheathe_weapon";
        // dialogue.action name and the result field. The field is JSON true; the request flag is integer 1.
        static constexpr auto ACTION = "sheathe_weapon";
        static constexpr auto RESULT_FIELD = "sheathe_weapon";
        // How long a kEndSheathe may still belong to the request. Checked from events and later lines,
        // not from a per-frame poll. A later sheathe is not reported as this request.
        static constexpr auto OBSERVATION_WINDOW = std::chrono::seconds(4);

        // The one SheatheWeapon of the plugin.
        static SheatheWeapon& get();

        // Game thread: true when argActor may be offered the flag on this direct line. Records the actor,
        // chain, load and capability generation a later action has to match.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection);

        // Game thread. The same eligibility as offer(), without replacing the direct-line offer.
        bool sceneEligible(RE::Actor& argActor, const LoadSession& argSession);

        // Game thread. Starts a sheathe for a scene line. The direct-line offer is left as it is.
        bool runScene(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            std::int64_t argMessageId, std::optional<ActionReceipt> argReceipt);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line. An engine
        // request already made keeps waiting for its event. argConnection is set only while this line
        // still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result.action is sheathe_weapon and whose result field is JSON true.
        // argReceipt is set only when that message asked for an outcome report. No closing message is read.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the existing weapon action-event task. argDrawn is false only for kEndSheathe.
        void onWeaponEvent(RE::Actor* argActor, bool argDrawn);

        // Game thread: the watched actor died or entered bleedout before a sheathe was observed.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and a sheathe still waiting to be observed.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // Why the actor cannot be asked to sheathe, when the gate is not open.
        enum class Block : std::uint8_t {
            // Not the managed, loaded actor this load still has.
            Unavailable,
            // Loaded and managed, but not a drawn, awake, conscious active follower.
            Ineligible,
        };

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied onto the game thread before the engine call.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<ActionReceipt> receipt;
        };

        // A sheathe already requested, waiting for kEndSheathe or a cancel.
        struct Watch {
            std::int64_t messageId = 0;
            LoadSession session;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::optional<ActionReceipt> receipt;
            Clock::time_point until;
        };

        // A watch the caller took off the record. reason is load, not_observed, interrupted, actor_lost
        // or unobservable. applied is true only for an observed sheathe.
        struct Ended {
            bool taken = false;
            bool applied = false;
            std::int64_t messageId = 0;
            RE::FormID actorId = 0;
            const char* reason = nullptr;
            std::optional<ActionReceipt> receipt;
        };

        SheatheWeapon() = default;

        // Game thread. nullopt is Block: Unavailable when the actor is not usable, Ineligible when the
        // flags fail. argCharacterId 0 accepts whatever character the registry has for this actor.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Caller holds mutex. Takes a watch whose window or load has already ended.
        Ended expireLocked(Clock::time_point argNow);

        // Queues the recheck and the engine call. Does not touch a package or an equipped stack.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured actor, then asks the engine to sheathe.
        void request(const Pending& argPending);

        // Logs the local unknown label. Does not post a receipt.
        static void labelUnknown(std::int64_t argMessageId, const char* argReason);

        // Posts argReceipt when it is set. A load uses discard instead.
        static void finish(Ended argEnded);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Watch> watch;
    };
}
