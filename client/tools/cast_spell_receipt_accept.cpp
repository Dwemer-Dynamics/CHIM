// Offline checks for a known-spell selection and its receipt decision.
// This program does not link the game or the plugin, and it does not cast.

#include "features/actions/CastSpellReceipt.h"

#include <format>
#include <iostream>
#include <string>
#include <vector>

namespace {
    int failures = 0;

    // Records one failed check. A passing check is silent.
    void expect(bool argPassed, const char* argName) {
        if (!argPassed) {
            std::cerr << "FAIL " << argName << '\n';
            ++failures;
        }
    }

    // One published fire-and-forget spell row.
    chim::CastSpellReceipt::SpellRow spell(std::string argRid, std::string argDelivery, std::string argCasting = "fire_and_forget") {
        chim::CastSpellReceipt::SpellRow row;
        row.rid = std::move(argRid);
        row.delivery = std::move(argDelivery);
        row.casting = std::move(argCasting);
        return row;
    }

    // One published actor row. Only the form is kept.
    chim::CastSpellReceipt::TargetRow target(std::string argRid) {
        chim::CastSpellReceipt::TargetRow row;
        row.rid = std::move(argRid);
        return row;
    }

    // The receipt decision for these witness flags.
    chim::CastSpellReceipt::Decision decision(bool argDispatched, bool argLocation, bool argActor, bool argCast, bool argEffect) {
        chim::CastSpellReceipt::Evidence evidence;
        evidence.dispatched = argDispatched;
        evidence.location = argLocation;
        evidence.actorTarget = argActor;
        evidence.castSeen = argCast;
        evidence.effectSeen = argEffect;
        return chim::CastSpellReceipt::decide(evidence);
    }
}

int main() {
    // A selection is a form and a target kind. A name or a coordinate is not a selection.
    using chim::CastSpellReceipt;
    const auto selfOrder = CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "self"}});
    expect(selfOrder && selfOrder->kind == CastSpellReceipt::Kind::Self && selfOrder->spellRid == "00AA1004", "self selection");
    const auto actorOrder = CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "actor"}, {"target_rid", "00000014"}});
    expect(actorOrder && actorOrder->kind == CastSpellReceipt::Kind::Actor && actorOrder->targetRid == "00000014", "actor selection");
    const auto locationSelf = CastSpellReceipt::parse({{"anchor_kind", "self"}, {"spell_rid", "00aa1004"}, {"target_kind", "location"}});
    expect(locationSelf && locationSelf->anchor == CastSpellReceipt::Anchor::Self && locationSelf->targetRid.empty(), "location at caster");
    const auto locationActor = CastSpellReceipt::parse(
        {{"spell_rid", "00aa1004"}, {"target_kind", "location"}, {"anchor_kind", "actor"}, {"target_rid", "00000014"}});
    expect(locationActor && locationActor->anchor == CastSpellReceipt::Anchor::Actor, "location at actor");

    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "self"}, {"name", "Heal"}}), "a display name is not a selection");
    expect(!CastSpellReceipt::parse({{"spell_rid", "Heal"}, {"target_kind", "self"}}), "a spell name is not a form");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "actor"}, {"target_rid", "Lydia"}}), "a target name is not a form");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "self"}, {"x", 1}, {"y", 2}, {"z", 3}}), "coordinates are not a selection");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "self"}, {"target_rid", "00000014"}}), "self does not take a target");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "location"}, {"anchor_kind", "self"}, {"target_rid", "00000014"}}),
        "location at the caster does not take a target");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00000000"}, {"target_kind", "self"}}), "a zero form is not a selection");
    expect(!CastSpellReceipt::parse({{"spell_rid", "00aa1004"}, {"target_kind", "actor"}}), "an actor selection names a form");
    if (!selfOrder || !actorOrder || !locationSelf || !locationActor) {
        std::cerr << "FAIL required selections\n";
        return 1;
    }

    const std::vector<CastSpellReceipt::SpellRow> spells = {spell("00AA1004", "self"), spell("00AA1005", "aimed"), spell("00AA1006", "target_location"),
        spell("00AA1007", "self", "concentration")};
    const std::vector<CastSpellReceipt::TargetRow> targets = {target("00000014"), target("00BB2001")};
    const auto selfMatch = CastSpellReceipt::match(*selfOrder, "0001A2B3", spells, targets);
    expect(selfMatch.match == CastSpellReceipt::Match::Ok && selfMatch.delivery == "self" && selfMatch.targetIndex < 0, "self matches its spell");
    const auto aimed = CastSpellReceipt::match(*actorOrder, "0001A2B3", spells, targets);
    expect(aimed.match == CastSpellReceipt::Match::Delivery, "a self spell does not take an actor target");
    const auto aimedOrder = CastSpellReceipt::parse({{"spell_rid", "00AA1005"}, {"target_kind", "actor"}, {"target_rid", "00000014"}});
    if (!aimedOrder) {
        std::cerr << "FAIL aimed selection\n";
        return 1;
    }
    const auto aimedMatch = CastSpellReceipt::match(*aimedOrder, "0001A2B3", spells, targets);
    expect(aimedMatch.match == CastSpellReceipt::Match::Ok && aimedMatch.actorTarget && aimedMatch.targetIndex == 0, "aimed matches a published actor");
    const auto ownerTarget = CastSpellReceipt::parse({{"spell_rid", "00AA1005"}, {"target_kind", "actor"}, {"target_rid", "0001A2B3"}});
    const auto missing = CastSpellReceipt::parse({{"spell_rid", "00AA1999"}, {"target_kind", "self"}});
    if (!ownerTarget || !missing) {
        std::cerr << "FAIL owner or missing selection\n";
        return 1;
    }
    expect(CastSpellReceipt::match(*ownerTarget, "0001A2B3", spells, targets).match == CastSpellReceipt::Match::Target, "the owner is not a target");
    expect(CastSpellReceipt::match(*missing, "0001A2B3", spells, targets).match == CastSpellReceipt::Match::Spell, "an unpublished spell does not match");
    expect(CastSpellReceipt::match(CastSpellReceipt::Order{"00AA1007", CastSpellReceipt::Kind::Self, CastSpellReceipt::Anchor::None, {}}, "0001A2B3",
               {spell("00AA1007", "self", "concentration")}, targets)
               .match == CastSpellReceipt::Match::Delivery,
        "concentration is not this cast");
    std::vector<CastSpellReceipt::TargetRow> many;
    for (int index = 0; index < 32; ++index) {
        many.push_back(target(std::format("{:08X}", index + 1)));
    }
    const auto farAnchor = CastSpellReceipt::parse({{"spell_rid", "00AA1006"}, {"target_kind", "location"}, {"anchor_kind", "actor"}, {"target_rid", "00000020"}});
    const auto nearAnchor = CastSpellReceipt::parse({{"spell_rid", "00AA1006"}, {"target_kind", "location"}, {"anchor_kind", "actor"}, {"target_rid", "00000001"}});
    if (!farAnchor || !nearAnchor) {
        std::cerr << "FAIL location anchor selection\n";
        return 1;
    }
    expect(CastSpellReceipt::match(*farAnchor, "0001A2B3", spells, many).match == CastSpellReceipt::Match::Target, "location keeps the first 31 anchors");
    expect(CastSpellReceipt::match(*nearAnchor, "0001A2B3", spells, many).match == CastSpellReceipt::Match::Ok, "the first location anchor matches");

    const auto failed = decision(false, false, false, false, false);
    expect(failed.outcome == chim::ActionReceipts::Outcome::FAILED && std::string(failed.reason) == "dispatch_not_run", "no dispatch is failed");
    const auto dispatched = decision(true, false, false, false, false);
    expect(dispatched.outcome == chim::ActionReceipts::Outcome::UNKNOWN && std::string(dispatched.reason) == "dispatch_confirmed", "dispatch alone is unknown");
    const auto selfSeen = decision(true, false, false, true, false);
    expect(selfSeen.outcome == chim::ActionReceipts::Outcome::APPLIED && std::string(selfSeen.reason) == "cast_witnessed", "a witnessed self cast is applied");
    const auto actorMissed = decision(true, false, true, true, false);
    expect(actorMissed.outcome == chim::ActionReceipts::Outcome::UNKNOWN, "an actor cast without the effect is unknown");
    // effectSeen is only a spell the executor found absent before the cast. A pre-existing effect is not this case.
    const auto actorSeen = decision(true, false, true, true, true);
    expect(actorSeen.outcome == chim::ActionReceipts::Outcome::APPLIED && std::string(actorSeen.reason) == "effect_witnessed", "an actor cast with a new effect is applied");
    const auto actorEffectOnly = decision(true, false, true, false, true);
    expect(actorEffectOnly.outcome == chim::ActionReceipts::Outcome::UNKNOWN, "an effect without the cast is unknown");
    const auto location = decision(true, true, false, true, true);
    expect(location.outcome == chim::ActionReceipts::Outcome::UNKNOWN && std::string(location.reason) == "dispatch_confirmed", "a location cast stays unknown");
    const auto echoed = CastSpellReceipt::selection(*selfOrder);
    expect(echoed.size() == 2 && echoed.value("spell_rid", "") == "00AA1004" && echoed.value("target_kind", "") == "self", "a receipt repeats the selection");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "cast_spell_receipt_accept ok\n";
    return 0;
}
