// Offline checks for consume selection, binding and proof. This program does not link the game or the plugin.

#include "features/dialogue/ConsumeSelection.h"

#include <iostream>
#include <string>
#include <string_view>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    nlohmann::json item(const char* argName, const char* argRid, const char* argPlugin, std::int32_t argCount) {
        return {{"name", argName}, {"base_rid", argRid}, {"base_plugin", argPlugin}, {"count", argCount}, {"equipped", false}, {"consume_kind", "food"}};
    }

    nlohmann::json inventory(std::initializer_list<nlohmann::json> argItems) {
        return {{"owner_rid", "0001A694"}, {"items", argItems}, {"gold", 0}, {"truncated", false}};
    }

    chim::LoadSession session(std::uint64_t argEpoch, const char* argId) {
        return chim::LoadSession{argEpoch, argId, "play"};
    }

    chim::ConsumeSelection::Fence fenceFor(const nlohmann::json& argInventory) {
        chim::ConsumeSelection::Fence fence;
        fence.session = session(4, "session-a");
        fence.chainId = "chain-a";
        fence.ownerRid = "0001A694";
        fence.characterId = 42;
        fence.connection = 7;
        fence.identities = chim::ConsumeSelection::identitiesFrom(argInventory);
        return fence;
    }

    chim::ConsumeSelection::ActionView actionFor(const nlohmann::json& argConsume, std::int64_t argMessage = 11) {
        chim::ConsumeSelection::ActionView action;
        action.messageId = argMessage;
        action.session = session(4, "session-a");
        action.requestId = "request-a";
        action.chainId = "chain-a";
        action.ownerRid = "0001A694";
        action.characterId = 42;
        action.consume = argConsume;
        return action;
    }

    nlohmann::json selection(const char* argRid, const char* argPlugin) {
        return {{"base_rid", argRid}, {"base_plugin", argPlugin}};
    }
}

int main() {
    using chim::ConsumeSelection;
    const auto ale = inventory({item("Ale", "00034C5E", "Skyrim.esm", 2), item("Bread", "00065C97", "Skyrim.esm", 1)});
    const auto caps = nlohmann::json{{"consume", true}, {"equip_gear", true}};
    expect(ConsumeSelection::capabilityOn(caps), "capability true");
    expect(!ConsumeSelection::capabilityOn(nlohmann::json::object()), "old server omits consume");
    expect(!ConsumeSelection::capabilityOn({{"consume", 1}}), "integer capability stays off");
    expect(!ConsumeSelection::capabilityOn({{"consume", false}}), "false capability stays off");
    expect(ConsumeSelection::offerEnabled(true, true, true, ale), "direct line offers");
    expect(ConsumeSelection::offerEnabled(true, true, true, ale), "voice line uses the same direct gate");
    expect(!ConsumeSelection::offerEnabled(false, true, true, ale), "director and rechat are not offered");
    expect(!ConsumeSelection::offerEnabled(true, false, true, ale), "missing snapshot is not offered");
    expect(!ConsumeSelection::offerEnabled(true, true, false, ale), "old peer does not offer");

    const auto identities = ConsumeSelection::identitiesFrom(ale);
    expect(identities.size() == 2 && !identities[0].ambiguous && identities[0].basePlugin == "skyrim.esm" && identities[0].count == 2, "canonical plugin and count");
    const auto fence = fenceFor(ale);
    const auto ready = ConsumeSelection::decide(&fence, "chain-a", 7, 7, actionFor(selection("00034C5E", "skyrim.esm")));
    expect(ready.kind == ConsumeSelection::DecisionKind::Ready && ready.count == 2, "action route selects the captured count");
    expect(ConsumeSelection::reportDecision(ready.kind).route == ConsumeSelection::ReportRoute::None, "ready posts nothing yet");

    auto accepted = fence;
    accepted.acceptedMessageId = 11;
    const auto replay = ConsumeSelection::decide(&accepted, "chain-a", 7, 7, actionFor(selection("00034C5E", "skyrim.esm")));
    expect(replay.kind == ConsumeSelection::DecisionKind::Replay, "replay is ignored");
    const auto second = actionFor(selection("00065C97", "skyrim.esm"), 12);
    expect(ConsumeSelection::decide(&accepted, "chain-a", 7, 7, second).kind == ConsumeSelection::DecisionKind::Mismatch, "second action mismatches");

    auto counted = selection("00034C5E", "skyrim.esm");
    counted["count"] = 1;
    expect(ConsumeSelection::choose(fence.identities, counted).binding == ConsumeSelection::Binding::Malformed, "model count is malformed");
    expect(ConsumeSelection::choose(fence.identities, {{"target", "Ale"}}).binding == ConsumeSelection::Binding::Malformed, "name target is malformed");
    expect(ConsumeSelection::choose(fence.identities, {{"base_rid", "00034C5E"}, {"base_plugin", "skyrim.esm"}, {"command", "DrinkPotion"}}).binding ==
            ConsumeSelection::Binding::Malformed,
        "engine command is malformed");
    expect(ConsumeSelection::choose(fence.identities, {{"base_rid", "00034C5E"}, {"base_plugin", "skyrim.esm"}, {"extra", 1}}).binding ==
            ConsumeSelection::Binding::Malformed,
        "stack pointer is malformed");
    expect(ConsumeSelection::choose(fence.identities, selection("00034c5e", "skyrim.esm")).binding == ConsumeSelection::Binding::Malformed, "lowercase rid is malformed");
    expect(ConsumeSelection::choose(fence.identities, selection("00034C5E", "Skyrim.esm")).binding == ConsumeSelection::Binding::Malformed, "mixed-case plugin is malformed");
    expect(ConsumeSelection::reportDecision(ConsumeSelection::DecisionKind::Malformed).reason == std::string_view("binding_mismatch"), "malformed receipt");

    const auto twins = inventory({item("Ale", "00034C5E", "Skyrim.esm", 1), item("Ale", "0000000A", "Dawnguard.esm", 1)});
    const auto twinFence = fenceFor(twins);
    expect(ConsumeSelection::offerEnabled(true, true, true, twins), "same-name forms with distinct IDs are offered");
    const auto twinChoice = ConsumeSelection::decide(&twinFence, "chain-a", 7, 7, actionFor(selection("00034C5E", "skyrim.esm")));
    expect(twinChoice.kind == ConsumeSelection::DecisionKind::Ready, "exact ID resolves a same-name pair");

    const auto duplicated = inventory({item("Ale", "00034C5E", "Skyrim.esm", 1), item("Ale", "00034C5E", "Skyrim.esm", 1)});
    expect(ConsumeSelection::identitiesFrom(duplicated).size() == 1 && ConsumeSelection::identitiesFrom(duplicated)[0].ambiguous, "duplicate identity is ambiguous");

    expect(ConsumeSelection::decide(nullptr, "chain-a", 7, 7, actionFor(selection("00034C5E", "skyrim.esm"))).kind == ConsumeSelection::DecisionKind::Superseded,
        "missing offer is superseded");
    expect(ConsumeSelection::decide(&fence, "chain-b", 7, 7, actionFor(selection("00034C5E", "skyrim.esm"))).kind == ConsumeSelection::DecisionKind::Superseded,
        "a new line cancels");
    expect(ConsumeSelection::decide(&fence, "chain-a", std::nullopt, 7, actionFor(selection("00034C5E", "skyrim.esm"))).kind ==
            ConsumeSelection::DecisionKind::Superseded,
        "player cancel clears the connection");
    auto loaded = actionFor(selection("00034C5E", "skyrim.esm"));
    loaded.session = session(5, "session-b");
    expect(ConsumeSelection::decide(&fence, "chain-a", 7, 7, loaded).kind == ConsumeSelection::DecisionKind::Superseded, "save load epoch mismatches");
    expect(ConsumeSelection::reportLoad().route == ConsumeSelection::ReportRoute::Discard && std::string_view(ConsumeSelection::reportLoad().reason) == "load",
        "load discards the receipt");
    expect(!ConsumeSelection::stillBound(&accepted, "chain-a", 7, 8, session(4, "session-a"), "chain-a", 7, 11, 42, "0001A694"), "generation change is not still bound");

    ConsumeSelection::LiveFacts food;
    food.found = true;
    food.pluginMatches = true;
    food.food = true;
    food.count = 2;
    expect(ConsumeSelection::classify(food, 2) == ConsumeSelection::Kind::Ok, "food stack is drinkable");
    auto drink = food;
    drink.food = false;
    drink.medicine = true;
    expect(ConsumeSelection::classify(drink, 2) == ConsumeSelection::Kind::Ok, "potion stack is drinkable");
    auto poison = drink;
    poison.poison = true;
    expect(ConsumeSelection::classify(poison, 2) == ConsumeSelection::Kind::Poison, "poison is refused");
    expect(std::string_view(ConsumeSelection::reportKind(ConsumeSelection::Kind::Poison).reason) == "poison_item", "poison receipt");
    auto weapon = food;
    weapon.food = false;
    expect(ConsumeSelection::classify(weapon, 2) == ConsumeSelection::Kind::NotConsumable, "other forms are refused");
    auto quest = food;
    quest.quest = true;
    expect(ConsumeSelection::classify(quest, 2) == ConsumeSelection::Kind::Quest, "quest item is refused");
    auto stale = food;
    stale.count = 1;
    expect(ConsumeSelection::classify(stale, 2) == ConsumeSelection::Kind::Stale, "changed count is stale");
    auto lists = food;
    lists.extraLists = 2;
    expect(ConsumeSelection::classify(lists, 2) == ConsumeSelection::Kind::Ok, "two extra lists are one drink, picked on the game thread");
    auto mixed = food;
    mixed.extraLists = 1;
    mixed.decoratedCount = 1;
    expect(ConsumeSelection::classify(mixed, 2) == ConsumeSelection::Kind::Ok, "decorated and plain copies are one drink, picked on the game thread");
    auto twice = food;
    twice.multipleEntries = true;
    expect(ConsumeSelection::classify(twice, 2) == ConsumeSelection::Kind::Ambiguous, "two inventory entries for one base stay ambiguous");
    mixed.decoratedCount = 2;
    expect(ConsumeSelection::classify(mixed, 2) == ConsumeSelection::Kind::Ok, "a decorated list covering every unit is one stack");
    expect(ConsumeSelection::classify(ConsumeSelection::LiveFacts{}, 2) == ConsumeSelection::Kind::Absent, "missing stack is absent");

    expect(ConsumeSelection::prove(true, 2, 1) == ConsumeSelection::Proof::Applied, "one less remains");
    expect(ConsumeSelection::prove(true, 1, std::nullopt) == ConsumeSelection::Proof::Applied, "last item leaves");
    expect(std::string_view(ConsumeSelection::reportProof(ConsumeSelection::Proof::Applied).reason) == "item_consumed", "applied receipt");
    expect(ConsumeSelection::prove(false, 2, 2) == ConsumeSelection::Proof::EngineRefused, "engine refusal leaves the count");
    expect(ConsumeSelection::prove(true, 2, 2) == ConsumeSelection::Proof::Partial, "success without a drop is partial");
    expect(ConsumeSelection::prove(true, 4, 2) == ConsumeSelection::Proof::Partial, "a drop of more than one is partial");
    expect(ConsumeSelection::prove(false, 2, 1) == ConsumeSelection::Proof::Partial, "a refusal that still drops is partial");
    expect(ConsumeSelection::reportProof(ConsumeSelection::Proof::Partial).route == ConsumeSelection::ReportRoute::Unknown, "partial is unknown");
    const auto effects = std::string_view(ConsumeSelection::UNOBSERVED_EFFECTS);
    expect(effects.find("health") != std::string_view::npos && effects.find("magic_effect") != std::string_view::npos, "effects stay unobserved");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "consume selection checks passed\n";
    return 0;
}
