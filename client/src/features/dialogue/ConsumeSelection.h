// Consume selection. Plain data only: the fenced listener_inventory identities, the action object,
// and the live-stack facts the game thread fills in. No game objects and no request state.
// Single-step and two-step resolution both use these checks. The spoken line is not a third route.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Names one stack from a listener_inventory snapshot and checks a later consume action against it.
    class ConsumeSelection {
    public:
        // Health capability, direct-request flag and dialogue.action name. The result field is an object.
        static constexpr auto CAPABILITY = "consume";
        static constexpr auto ACTION = "consume";
        static constexpr auto RESULT_FIELD = "consume";
        // Potion results DrinkPotion does not read back. applied does not claim any of these changed.
        static constexpr auto UNOBSERVED_EFFECTS = "health,magicka,stamina,actor_value,magic_effect,duration,addiction";

        // One base the snapshot attached. ambiguous stacks are not a choice.
        struct Identity {
            bool eligible = false;
            std::string baseRid;
            std::string basePlugin;
            std::int32_t count = 0;
            bool ambiguous = false;
        };

        // Why a consume object did not name one captured stack.
        enum class Binding : std::uint8_t {
            Ready,
            Malformed,
            Absent,
            Ambiguous,
        };

        // The stack choose() accepted. count is the snapshot count, never a model argument.
        struct Choice {
            Binding binding = Binding::Malformed;
            std::string baseRid;
            std::string basePlugin;
            std::int32_t count = 0;
        };

        // The offer recorded for one direct line, copied so the check can run without the game.
        struct Fence {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<Identity> identities;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // The action message fields the check needs. consume is result.consume, or null when missing.
        struct ActionView {
            std::int64_t messageId = 0;
            LoadSession session;
            std::string requestId;
            std::string chainId;
            std::string ownerRid;
            std::int64_t characterId = 0;
            nlohmann::json consume = nullptr;
        };

        // What the action message may do with this fence.
        enum class DecisionKind : std::uint8_t {
            Ready,
            Replay,
            Superseded,
            Mismatch,
            Malformed,
            Absent,
            Ambiguous,
        };

        struct Decision {
            DecisionKind kind = DecisionKind::Malformed;
            std::string baseRid;
            std::string basePlugin;
            std::int32_t count = 0;
        };

        // Facts read from one live inventory walk. The game thread fills them. classify() does not look again.
        struct LiveFacts {
            bool found = false;
            bool multipleEntries = false;
            std::size_t extraLists = 0;
            std::int32_t decoratedCount = 0;
            bool leveled = false;
            bool pluginMatches = false;
            bool deleted = false;
            bool quest = false;
            bool poison = false;
            bool food = false;
            bool medicine = false;
            std::int32_t count = 0;
        };

        // Why DrinkPotion must not be called.
        enum class Kind : std::uint8_t {
            Ok,
            Absent,
            Ambiguous,
            Quest,
            Poison,
            NotConsumable,
            Stale,
        };

        // Inventory proof after the one DrinkPotion call. Partial is not applied and is not undone.
        enum class Proof : std::uint8_t {
            Applied,
            EngineRefused,
            Partial,
        };

        // How a result is reported. None posts nothing. Discard drops a receipt that must not be sent.
        enum class ReportRoute : std::uint8_t {
            None,
            Refused,
            Cancelled,
            Failed,
            Unknown,
            Applied,
            Discard,
        };

        struct ReportPlan {
            ReportRoute route = ReportRoute::None;
            const char* reason = nullptr;
        };

        // True only when server.capabilities.consume is the JSON boolean true.
        static bool capabilityOn(const nlohmann::json& argCapabilities);

        // True when this request may carry the integer flag. A role without the snapshot or the
        // capability does not. At least one unambiguous identity is required.
        static bool offerEnabled(bool argDirectLine, bool argHasSnapshot, bool argCapabilityOn, const nlohmann::json& argInventory);

        // Identities the snapshot actually attached. Duplicate base IDs are ambiguous.
        static std::vector<Identity> identitiesFrom(const nlohmann::json& argInventory);

        // result.consume must be exactly base_rid and base_plugin. A count, name, target or command is malformed.
        static Choice choose(const std::vector<Identity>& argIdentities, const nlohmann::json& argConsume);

        // Binds one action to the actor, chain, load and connection that offered the selection.
        static Decision decide(const Fence* argFence, const std::string& argActiveChain, const std::optional<std::uint64_t>& argActiveConnection,
            const std::optional<std::uint64_t>& argLiveConnection, const ActionView& argAction);

        // True when the game thread may still act on a decision that already accepted argMessageId.
        static bool stillBound(const Fence* argFence, const std::string& argActiveChain, const std::optional<std::uint64_t>& argActiveConnection,
            const std::optional<std::uint64_t>& argLiveConnection, const LoadSession& argSession, const std::string& argChainId,
            std::uint64_t argConnection, std::int64_t argMessageId, std::int64_t argCharacterId, const std::string& argOwnerRid);

        // Food, drink or a non-poison potion, one stack, still the captured count.
        static Kind classify(const LiveFacts& argFacts, std::int32_t argCapturedCount);

        // engineAccepted is DrinkPotion's return. after is nullopt when that stack is gone.
        static Proof prove(bool argEngineAccepted, std::int32_t argBefore, const std::optional<std::int32_t>& argAfter);

        // Receipt route for a decision that did not call DrinkPotion. Ready and Replay post nothing here.
        static ReportPlan reportDecision(DecisionKind argKind);

        // Receipt route for a stack classify() refused.
        static ReportPlan reportKind(Kind argKind);

        // Receipt route for prove(). Applied is the only success.
        static ReportPlan reportProof(Proof argProof);

        // A load or new game drops the receipt instead of posting it.
        static ReportPlan reportLoad();
    };
}
