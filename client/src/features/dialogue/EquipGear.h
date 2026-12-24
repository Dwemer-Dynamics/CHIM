// Removal uses the same token and proof window, with a separate watch and an unworn inventory read.
// Equip gear: a direct line may offer equip_gear when it already carries listener_inventory and the
// live health answer has server.capabilities.equip_gear as JSON true. The dialogue.action names one
// base from that snapshot. The plugin queues CHIM_Helpers.EquipOwnedItem. That helper accepts a
// one-shot token, then calls Actor.EquipItem(item, true, true) as the next call. applied is reported
// only from the read after that call returns, or from an equip event after the return. The native SDK's
// ActorEquipManager::EquipObject has no prevent-removal argument, so that engine call is not used.
// Nothing is added or removed. Nothing is saved.
// See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Offers the direct-line flag and equips one captured inventory base for the answering actor.
    class EquipGear {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "equip_gear";
        // dialogue.action name and the result object. The request flag is the integer 1.
        static constexpr auto ACTION = "equip_gear";
        static constexpr auto RESULT_FIELD = "equip_gear";
        // The other pieces of an outfit inside that object, left out for one piece, and the most pieces in all.
        static constexpr auto ALSO_FIELD = "also";
        static constexpr std::size_t MAX_PIECES = 10;
        // How long worn proof may still arrive after EquipItem returns. The existing player update
        // expires it. An equip event before that return is not this request.
        static constexpr auto OBSERVATION_WINDOW = std::chrono::seconds(4);

        // Equip and remove own independent watches.
        static EquipGear& get();
        // Removal has its own offer, token and proof window.
        static EquipGear& remover();
        static constexpr auto REMOVE = "remove_gear";

        // Game thread: true when argActor may be offered the flag for this direct line. Records the
        // actor, chain, load, capability generation and the base identities listener_inventory just
        // attached. A later action has to match that record.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            const nlohmann::json& argInventory);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line. An EquipItem
        // already requested keeps its observation window. argConnection is set only while this line still
        // carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result.action is equip_gear and whose result.equip_gear
        // object is the captured base, with any further pieces of the outfit in "also". argReceipt is set only
        // when that message asked for an outcome report; it tells how the first piece ended.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the equip event. Ignored until note() has seen EquipItem return. Only the
        // requested base can prove this request.
        void onEquipEvent(RE::FormID argActorId, std::uint32_t argNativeHandle, RE::FormID argBaseId, bool argEquipped);

        // Last check for this one-shot token. True only when EquipItem may be the next call. On the game thread
        // it reads the actor and the live stack again. Off it (a VM thread) it compares only the token, the
        // binding and the form ids, and relies on request(), which read them on the game thread just before.
        bool begin(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken);

        // Qualified thread. EquipItem returned for this token. The first worn read that can report it.
        // An unqualified call is ignored here. A window that has already ended is not extended and is not worn proof.
        // Papyrus queues one proof hop, and this return is not worn proof.
        void note(RE::Actor* argNpc, RE::TESForm* argItem, const std::string& argToken);

        // Game thread, from the existing player update. Expires a watch whose proof window has ended.
        void onPlayerUpdate();

        // Why a named base is not equipped. Ok is a stack EquipItem may change. The others do not call Papyrus.
        enum class ItemBlock : std::uint8_t {
            Ok,
            Absent,
            Ambiguous,
            Unequippable,
            Quest,
            Unverified,
        };

        // Game thread: the watched actor died or entered bleedout before the stack was proven worn.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and an equip still waiting to be proven.
        void clear();

    private:
        using Clock = std::chrono::steady_clock;

        // Why the actor cannot be asked to equip, when the gate is not open.
        enum class Block : std::uint8_t {
            // Not the managed, loaded actor this load still has.
            Unavailable,
            // Loaded and managed, but not alive.
            Ineligible,
        };

        // One base the original listener_inventory attached and the server may name.
        struct Identity {
            std::string baseRid;
            std::string basePlugin;
            std::int32_t count = 0;
            bool ambiguous = false;
        };

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag, with the inventory bases that line sent.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<Identity> identities;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted action, copied onto the game thread before the Papyrus call.
        struct Pending {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::string baseRid;
            std::string basePlugin;
            std::int32_t count = 0;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::optional<ActionReceipt> receipt;
        };

        // One EquipOwnedItem already queued, waiting for worn proof or a cancel.
        struct Watch {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string chainId;
            std::string baseRid;
            std::string basePlugin;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            RE::FormID formId = 0;
            std::int32_t count = 0;
            std::string token;
            // begin accepted this token. EquipItem is the next call, or it already ran.
            bool issued = false;
            // note saw EquipItem return. Only then can worn proof be reported.
            bool returned = false;
            std::optional<ActionReceipt> receipt;
            Clock::time_point until;
        };

        // A watch the caller took off the record. applied is true only after worn or equipped proof.
        struct Ended {
            bool taken = false;
            bool applied = false;
            std::int64_t messageId = 0;
            RE::FormID actorId = 0;
            const char* reason = nullptr;
            std::optional<ActionReceipt> receipt;
        };

        // The mode stays fixed across loads and worker callbacks.
        explicit EquipGear(bool argRemoving) : removing(argRemoving) {}
        const bool removing;
        std::optional<std::uint64_t> connectionGeneration() const;

        // Game thread. nullopt is Block: Unavailable when the actor is not usable, Ineligible when the
        // actor is loaded but not alive. argCharacterId 0 accepts whatever character the registry has.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Caller holds mutex. Takes a watch whose window or load has already ended.
        Ended expireLocked(Clock::time_point argNow);

        // Caller holds mutex. Drops the watch and the player-update hint together, and starts the outfit's next piece.
        void releaseWatchLocked();

        // Queues the recheck and the helper. EquipItem runs only inside that helper.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured actor and stack, then queues EquipOwnedItem once.
        void request(const Pending& argPending);

        // Drops an unreturned watch and reports argOutcome. A watch already returned is left alone.
        void reject(std::int64_t argMessageId, const char* argReason, ActionReceipts::Outcome argOutcome);

        // Game thread. Worn proof for a call that has already returned. Unproven and still present waits.
        void prove(std::int64_t argMessageId);

        // Game thread. True when the watched stack is still the same count and is worn or equipped.
        // A missing or different stack sets argLost and returns false.
        bool proven(const Watch& argWatch, bool& argLost);

        // Logs the local unknown label. Does not post a receipt.
        void labelUnknown(std::int64_t argMessageId, const char* argReason);

        // Posts argReceipt when it is set. A load uses discard instead. applied names the observed change.
        // not_game_thread is refused. A stale line stays cancelled.
        void finish(Ended argEnded);

        std::mutex mutex;
        // True while a watch exists, so the player update can skip the lock when none does.
        std::atomic<bool> observing{false};
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Watch> watch;
        // The pieces of the accepted action still to put on, after the one being watched. They hold no receipt.
        std::deque<Pending> outfit;
    };
}
