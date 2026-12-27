// Consume: a direct line may offer consume when it already carries listener_inventory and the live
// health answer has server.capabilities.consume as JSON true. The dialogue.action names one base
// from that snapshot. The game thread resolves that one stack and calls Actor::DrinkPotion once.
// applied requires that call's success and a drop of exactly one. Effects of the potion are not
// read back. Nothing is saved. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"
#include "features/dialogue/ConsumeSelection.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <optional>
#include <string>

namespace chim {
    // Offers the direct-line flag and drinks one captured inventory base for the answering actor.
    class ConsumeItem {
    public:
        static constexpr auto CAPABILITY = ConsumeSelection::CAPABILITY;
        static constexpr auto ACTION = ConsumeSelection::ACTION;
        static constexpr auto RESULT_FIELD = ConsumeSelection::RESULT_FIELD;

        // The one ConsumeItem of the plugin.
        static ConsumeItem& get();

        // Game thread: true when argActor may be offered the flag for this direct line. Records the
        // actor, chain, load, capability generation and the identities listener_inventory just attached.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            const nlohmann::json& argInventory);

        // Game thread: a direct line moved on. Drops a captured offer that is not this line.
        // argConnection is set only while this line still carries the flag.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread: the direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker: a dialogue.action whose result.action is consume. argReceipt is set only when
        // that message asked for an outcome report. Single-step and two-step both arrive here.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread: the watched actor died or entered bleedout before DrinkPotion.
        void onActorLost(RE::FormID argActorId);

        // Any thread: a load or a new game drops the offer and a drink that has not been proved.
        void clear();

        // Game thread: the HUD line for a drink argActor took, also shown when a toast drinks.
        // Empty when either name is missing, so a blank notice is not shown.
        static std::string noticeFor(RE::Actor& argActor, const std::string& argItem);
        // Game thread. Shows a consume notice on the HUD and, while the CHIM chat window is open, also in its log as a
        // system line: the window covers the HUD notices, so a drink taken while the player types went unseen (log 16600).
        static void showNotice(const std::string& argNotice);

    private:
        // Why the actor cannot be asked to drink, when the gate is not open.
        enum class Block : std::uint8_t {
            Unavailable,
            Ineligible,
        };

        // The actor and character a passing gate names.
        struct Gate {
            std::int64_t characterId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // The direct line that carried the flag, plus the actor handle the fence does not store.
        struct Offer {
            ConsumeSelection::Fence fence;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
        };

        // One accepted action, copied onto the game thread before the engine call.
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
            bool issued = false;
            std::optional<ActionReceipt> receipt;
        };

        ConsumeItem() = default;

        // Game thread. nullopt is Block::Unavailable when the actor is not usable, Ineligible when the
        // actor is loaded but not alive. argCharacterId 0 accepts whatever character the registry has.
        std::optional<Gate> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId, Block& argBlock);

        // Posts or drops argPlan. A load uses discard. Ready and replay do not come here.
        static void finish(std::int64_t argMessageId, RE::FormID argActorId, ConsumeSelection::ReportPlan argPlan,
            std::optional<ActionReceipt> argReceipt, const std::string& argNotice);

        // Queues the recheck. DrinkPotion runs only on the game thread, once.
        void schedule(Pending argPending);

        // Game thread: rechecks the captured actor and stack, then calls DrinkPotion once.
        void request(Pending argPending);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::optional<Pending> pending;
    };
}
