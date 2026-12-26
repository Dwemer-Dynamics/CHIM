// Consume selection checks. See ConsumeSelection.h. The snapshot text is the same listener_inventory
// object Equip Gear fences. Nothing here touches the actor or the engine.

#include "features/dialogue/ConsumeSelection.h"

#include <algorithm>
#include <limits>
#include <string_view>

namespace chim {
    namespace {
        // The text at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return {};
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // The integer at argObject[argKey], or nothing when it is missing or not a JSON integer.
        std::optional<std::int64_t> integer(const nlohmann::json& argObject, const char* argKey) {
            if (!argObject.is_object()) {
                return std::nullopt;
            }
            const auto found = argObject.find(argKey);
            if (found == argObject.end() || !found->is_number_integer()) {
                return std::nullopt;
            }
            return found->get<std::int64_t>();
        }

        // File names in the inventory snapshot are compared in lower-case ASCII.
        std::string lowerPlugin(std::string argPlugin) {
            for (auto& character : argPlugin) {
                if (character >= 'A' && character <= 'Z') {
                    character = static_cast<char>(character + ('a' - 'A'));
                }
            }
            return argPlugin;
        }

        // True for the eight-digit uppercase rid listener_inventory attaches as base_rid.
        bool canonicalRid(std::string_view argText) {
            if (argText.size() != 8) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool hex = (character >= '0' && character <= '9') || (character >= 'A' && character <= 'F');
                if (!hex) {
                    return false;
                }
            }
            return true;
        }

        // The action plugin has to already be the canonical lower-case form. Mixed case is not a match.
        bool canonicalPlugin(std::string_view argPlugin) {
            if (argPlugin.empty() || argPlugin.size() > 255) {
                return false;
            }
            return std::ranges::none_of(argPlugin, [](unsigned char argCharacter) { return argCharacter >= 'A' && argCharacter <= 'Z'; });
        }

        // A snapshot count DrinkPotion can reduce by one and still fit in the inventory integer.
        bool capturedCount(std::int64_t argCount) {
            return argCount >= 1 && argCount <= static_cast<std::int64_t>(std::numeric_limits<std::int32_t>::max());
        }
    }

    bool ConsumeSelection::capabilityOn(const nlohmann::json& argCapabilities) {
        // An integer 1, a string or a missing field is the old answer: this action stays off.
        if (!argCapabilities.is_object()) {
            return false;
        }
        const auto found = argCapabilities.find(CAPABILITY);
        return found != argCapabilities.end() && found->is_boolean() && found->get<bool>();
    }

    std::vector<ConsumeSelection::Identity> ConsumeSelection::identitiesFrom(const nlohmann::json& argInventory) {
        // Rows without a base and a plugin are not choices. Two rows that share a base ID are
        // kept and marked, so a later action cannot pick one of them.
        std::vector<Identity> identities;
        if (!argInventory.is_object()) {
            return identities;
        }
        const auto items = argInventory.find("items");
        if (items == argInventory.end() || !items->is_array()) {
            return identities;
        }
        for (const auto& item : *items) {
            if (!item.is_object()) {
                continue;
            }
            const auto rid = text(item, "base_rid");
            const auto plugin = lowerPlugin(text(item, "base_plugin"));
            const auto count = integer(item, "count");
            if (!canonicalRid(rid) || !canonicalPlugin(plugin) || !count || !capturedCount(*count)) {
                continue;
            }
            const auto existing = std::ranges::find_if(identities, [&](const Identity& argIdentity) {
                return argIdentity.baseRid == rid;
            });
            if (existing != identities.end()) {
                existing->ambiguous = true;
                continue;
            }
            const auto kind = text(item, "consume_kind");
            const bool eligible = !text(item, "name").empty() && (kind == "food" || kind == "drink" || kind == "potion");
            identities.push_back(Identity{eligible, rid, plugin, static_cast<std::int32_t>(*count), false});
        }
        return identities;
    }

    bool ConsumeSelection::offerEnabled(bool argDirectLine, bool argHasSnapshot, bool argCapabilityOn, const nlohmann::json& argInventory) {
        // Director, rechat, books and action results are not direct lines. No snapshot, no flag.
        if (!argDirectLine || !argHasSnapshot || !argCapabilityOn) {
            return false;
        }
        const auto identities = identitiesFrom(argInventory);
        return std::ranges::any_of(identities, [](const Identity& argIdentity) { return argIdentity.eligible && !argIdentity.ambiguous; });
    }

    ConsumeSelection::Choice ConsumeSelection::choose(const std::vector<Identity>& argIdentities, const nlohmann::json& argConsume) {
        // Exactly the two identity fields. A count, a stack pointer, a target name or a command is refused.
        Choice choice;
        if (!argConsume.is_object() || argConsume.size() != 2 || !argConsume.contains("base_rid") || !argConsume.contains("base_plugin")) {
            return choice;
        }
        const auto rid = text(argConsume, "base_rid");
        const auto plugin = text(argConsume, "base_plugin");
        if (!canonicalRid(rid) || !canonicalPlugin(plugin)) {
            return choice;
        }
        const auto found = std::ranges::find_if(argIdentities, [&](const Identity& argIdentity) {
            return argIdentity.baseRid == rid && argIdentity.basePlugin == plugin;
        });
        if (found == argIdentities.end() || !found->eligible) {
            choice.binding = Binding::Absent;
            return choice;
        }
        if (found->ambiguous) {
            choice.binding = Binding::Ambiguous;
            choice.baseRid = found->baseRid;
            choice.basePlugin = found->basePlugin;
            return choice;
        }
        choice.binding = Binding::Ready;
        choice.baseRid = found->baseRid;
        choice.basePlugin = found->basePlugin;
        choice.count = found->count;
        return choice;
    }

    ConsumeSelection::Decision ConsumeSelection::decide(const Fence* argFence, const std::string& argActiveChain,
        const std::optional<std::uint64_t>& argActiveConnection, const std::optional<std::uint64_t>& argLiveConnection, const ActionView& argAction) {
        // Shape is checked first, then the line that offered the snapshot, then which stack it named.
        const auto choice = choose(argFence ? argFence->identities : std::vector<Identity>{}, argAction.consume);
        const bool shaped = choice.binding != Binding::Malformed && !argAction.requestId.empty() && !argAction.chainId.empty() &&
            canonicalRid(argAction.ownerRid) && argAction.characterId > 0;
        if (!shaped) {
            return {};
        }
        if (argFence && argFence->acceptedMessageId && *argFence->acceptedMessageId == argAction.messageId) {
            return Decision{DecisionKind::Replay, {}, {}, 0};
        }
        if (!argFence || !argLiveConnection || !argActiveConnection || argActiveChain != argAction.chainId ||
            *argActiveConnection != *argLiveConnection || argFence->chainId != argAction.chainId || argFence->connection != *argLiveConnection ||
            argFence->session != argAction.session) {
            return Decision{DecisionKind::Superseded, {}, {}, 0};
        }
        if (argFence->acceptedMessageId || argFence->ownerRid != argAction.ownerRid || argFence->characterId != argAction.characterId) {
            return Decision{DecisionKind::Mismatch, {}, {}, 0};
        }
        if (choice.binding == Binding::Absent) {
            return Decision{DecisionKind::Absent, {}, {}, 0};
        }
        if (choice.binding == Binding::Ambiguous) {
            return Decision{DecisionKind::Ambiguous, {}, {}, 0};
        }
        return Decision{DecisionKind::Ready, choice.baseRid, choice.basePlugin, choice.count};
    }

    bool ConsumeSelection::stillBound(const Fence* argFence, const std::string& argActiveChain,
        const std::optional<std::uint64_t>& argActiveConnection, const std::optional<std::uint64_t>& argLiveConnection,
        const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection, std::int64_t argMessageId,
        std::int64_t argCharacterId, const std::string& argOwnerRid) {
        // The accepted message stays current only while that same line, load and connection are still the offer.
        return argFence && argFence->acceptedMessageId && *argFence->acceptedMessageId == argMessageId && argFence->chainId == argChainId &&
            argFence->connection == argConnection && argFence->session == argSession && argFence->ownerRid == argOwnerRid &&
            argFence->characterId == argCharacterId && argActiveChain == argChainId && argActiveConnection && argLiveConnection &&
            *argActiveConnection == argConnection && *argLiveConnection == argConnection;
    }

    ConsumeSelection::Kind ConsumeSelection::classify(const LiveFacts& argFacts, std::int32_t argCapturedCount) {
        // One current base of food, drink or a potable potion. Poison and every other form stop here.
        // Copies split over several extra lists (ownership, a plain bottle beside an owned one) are
        // the same drink: the game thread picks one of them, so they are not ambiguous. So are copies that came from a
        // leveled list of the NPC's base container: only a base that is itself a leveled list is refused here.
        if (!argFacts.found) {
            return Kind::Absent;
        }
        if (argFacts.multipleEntries || argFacts.leveled) {
            return Kind::Ambiguous;
        }
        if (!argFacts.pluginMatches || argFacts.deleted || argFacts.count != argCapturedCount || argFacts.count < 1 || argCapturedCount < 1) {
            return Kind::Stale;
        }
        if (argFacts.quest) {
            return Kind::Quest;
        }
        if (argFacts.poison) {
            return Kind::Poison;
        }
        if (!argFacts.food && !argFacts.medicine) {
            return Kind::NotConsumable;
        }
        return Kind::Ok;
    }

    ConsumeSelection::Proof ConsumeSelection::prove(bool argEngineAccepted, std::int32_t argBefore, const std::optional<std::int32_t>& argAfter) {
        // applied needs the engine's own success and a drop of exactly one. Any other pair is not undone.
        if (argBefore < 1) {
            return Proof::Partial;
        }
        const auto expected = argBefore - 1;
        if (!argAfter) {
            return argEngineAccepted && expected == 0 ? Proof::Applied : Proof::Partial;
        }
        if (argEngineAccepted && *argAfter == expected) {
            return Proof::Applied;
        }
        if (!argEngineAccepted && *argAfter == argBefore) {
            return Proof::EngineRefused;
        }
        return Proof::Partial;
    }

    ConsumeSelection::ReportPlan ConsumeSelection::reportDecision(DecisionKind argKind) {
        // Ready is carried on to the game thread. Replay is ignored. The rest are final.
        switch (argKind) {
            case DecisionKind::Ready:
            case DecisionKind::Replay:
                return {};
            case DecisionKind::Superseded:
                return {ReportRoute::Cancelled, "superseded"};
            case DecisionKind::Mismatch:
            case DecisionKind::Malformed:
                return {ReportRoute::Refused, "binding_mismatch"};
            case DecisionKind::Absent:
                return {ReportRoute::Refused, "item_absent"};
            case DecisionKind::Ambiguous:
                return {ReportRoute::Refused, "ambiguous_stack"};
        }
        return {ReportRoute::Refused, "binding_mismatch"};
    }

    ConsumeSelection::ReportPlan ConsumeSelection::reportKind(Kind argKind) {
        // These stops happen before DrinkPotion. Ok has no receipt of its own.
        switch (argKind) {
            case Kind::Ok:
                return {};
            case Kind::Absent:
                return {ReportRoute::Refused, "item_absent"};
            case Kind::Ambiguous:
                return {ReportRoute::Refused, "ambiguous_stack"};
            case Kind::Quest:
                return {ReportRoute::Refused, "quest_item"};
            case Kind::Poison:
                return {ReportRoute::Refused, "poison_item"};
            case Kind::NotConsumable:
                return {ReportRoute::Refused, "item_not_consumable"};
            case Kind::Stale:
                return {ReportRoute::Refused, "stale_item"};
        }
        return {ReportRoute::Refused, "item_absent"};
    }

    ConsumeSelection::ReportPlan ConsumeSelection::reportProof(Proof argProof) {
        // A partial change is unknown. The plugin does not put the item back or try again.
        switch (argProof) {
            case Proof::Applied:
                return {ReportRoute::Applied, "item_consumed"};
            case Proof::EngineRefused:
                return {ReportRoute::Refused, "engine_refused"};
            case Proof::Partial:
                return {ReportRoute::Unknown, "not_observed"};
        }
        return {ReportRoute::Unknown, "not_observed"};
    }

    ConsumeSelection::ReportPlan ConsumeSelection::reportLoad() {
        // The old game's receipt is not posted into the load that replaced it.
        return {ReportRoute::Discard, "load"};
    }
}
