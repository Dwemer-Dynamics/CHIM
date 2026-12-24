// Offline checks for the known-spell offer object. This program does not link the game or the plugin.

#include "features/actions/CastSpellOffer.h"
#include "features/actions/CastSpellRequest.h"

#include <algorithm>
#include <cstddef>
#include <format>
#include <iostream>
#include <string>
#include <type_traits>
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

    // A session whose ids and clock the offer can keep.
    chim::CastSpellOffer::Session session() {
        chim::CastSpellOffer::Session row;
        row.ownerRid = "0001A2B3";
        row.sessionId = "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee";
        row.playthroughId = "bbbbbbbb-cccc-4ddd-8eee-ffffffffffff";
        row.chainId = "cccccccc-dddd-4eee-8fff-000000000001";
        row.gamets = 12;
        row.gametm = 34;
        return row;
    }

    // One spell row. argEffects is the effect set, which may differ from argDelivery.
    chim::CastSpellOffer::Spell spell(std::string argRid, std::string argName, chim::SpellCastingSupport argCasting,
        chim::SpellDeliverySupport argDelivery, std::uint8_t argEffects, bool argHostile, bool argSupported, std::string argPlugin = {}) {
        chim::CastSpellOffer::Spell row;
        row.rid = std::move(argRid);
        row.name = std::move(argName);
        row.plugin = std::move(argPlugin);
        row.casting = argCasting;
        row.delivery = argDelivery;
        row.effectDeliveries = argEffects;
        row.hostile = argHostile;
        row.supported = argSupported;
        return row;
    }

    // One measured actor. Distance is still the raw range, not the sent whole number.
    chim::CastSpellOffer::ActorTarget actor(std::string argRid, std::string argName, bool argPlayer, float argDistance) {
        chim::CastSpellOffer::ActorTarget row;
        row.rid = std::move(argRid);
        row.name = std::move(argName);
        row.player = argPlayer;
        row.distance = argDistance;
        return row;
    }

    // The offer names these fields. Their order in the JSON text is not part of the offer.
    bool sameKeys(const nlohmann::json& argJson, const std::vector<std::string>& argExpected) {
        return argJson.is_object() && argJson.size() == argExpected.size() &&
            std::all_of(argExpected.begin(), argExpected.end(), [&](const std::string& argKey) {
                return argJson.contains(argKey);
            });
    }

    // True when the published rows and the offer object list the same forms, in the same order.
    bool samePublishedIds(const chim::CastSpellOffer::Frozen& argOffer) {
        const auto& spells = argOffer.wire()["spells"];
        const auto& targets = argOffer.wire()["targets"];
        if (!spells.is_array() || !targets.is_array() || spells.size() != argOffer.spells().size() || targets.size() != argOffer.actors().size()) {
            return false;
        }
        for (std::size_t index = 0; index < spells.size(); ++index) {
            if (spells[index]["rid"] != argOffer.spells()[index].rid) {
                return false;
            }
        }
        for (std::size_t index = 0; index < targets.size(); ++index) {
            if (targets[index]["rid"] != argOffer.actors()[index].rid || targets[index]["name"] != argOffer.actors()[index].name) {
                return false;
            }
        }
        return argOffer.wire()["owner_rid"] == argOffer.ownerRid();
    }

    // A caller cannot assemble an offer by hand. A built offer can still be copied and moved.
    static_assert(!std::is_aggregate_v<chim::CastSpellOffer::Frozen>, "callers cannot build an offer by listing its fields");
    static_assert(!std::is_default_constructible_v<chim::CastSpellOffer::Frozen>, "callers cannot default-construct an offer");
    static_assert(!std::is_constructible_v<chim::CastSpellOffer::Frozen, nlohmann::json, std::string, std::vector<chim::CastSpellOffer::PublishedSpell>,
                      std::vector<chim::CastSpellOffer::PublishedActor>>,
        "callers cannot construct an offer from a separate object and rows");
    static_assert(std::is_copy_constructible_v<chim::CastSpellOffer::Frozen> && std::is_move_constructible_v<chim::CastSpellOffer::Frozen>,
        "a built offer can still be copied and moved");
    static_assert(std::is_copy_assignable_v<chim::CastSpellOffer::Frozen> && std::is_move_assignable_v<chim::CastSpellOffer::Frozen>,
        "a built offer can still be copy-assigned and move-assigned");

    // True when one choice uses this published form.
    bool choiceRid(const std::vector<chim::CastSpellOffer::TargetCandidate>& argChoices, const std::string& argRid) {
        return std::any_of(argChoices.begin(), argChoices.end(), [&](const chim::CastSpellOffer::TargetCandidate& argChoice) {
            return argChoice.targetRid == argRid;
        });
    }
}

// Checks the offer object, its bounds, and the choices one spell's own delivery can name.
int main() {
    using chim::CastSpellOffer;
    using chim::SpellCastingSupport;
    using chim::SpellDeliverySupport;
    using chim::SpellSupport;
    const auto fire = SpellCastingSupport::FireAndForget;
    const auto concentration = SpellCastingSupport::Concentration;
    const auto selfKind = SpellDeliverySupport::Self;
    const auto touchKind = SpellDeliverySupport::Touch;
    const auto aimedKind = SpellDeliverySupport::Aimed;
    const auto actorKind = SpellDeliverySupport::TargetActor;
    const auto locationKind = SpellDeliverySupport::TargetLocation;
    const auto selfBit = SpellSupport::bit(selfKind);
    const auto touchBit = SpellSupport::bit(touchKind);
    const auto aimedBit = SpellSupport::bit(aimedKind);
    const auto actorBit = SpellSupport::bit(actorKind);
    const auto locationBit = SpellSupport::bit(locationKind);
    const auto origin = session();
    const auto player = actor("00000014", "Player", true, 120.5f);
    const auto villager = actor("00BB2001", "Near Label", false, 80.0f);

    expect(!CastSpellOffer::build(CastSpellOffer::Session{}, {}, {}, true), "missing session is not an offer");
    auto invalidOwner = origin;
    invalidOwner.ownerRid = "00000000";
    expect(!CastSpellOffer::build(invalidOwner, {}, {actor("00000014", "Player", true, 1.0f)}, true), "an invalid owner is not an offer");

    const auto healing = CastSpellOffer::build(origin,
        {spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true, "Skyrim.esm"),
            spell("00AA1002", "Mend Label", fire, aimedKind, aimedBit, false, true)},
        {player}, true);
    expect(healing.has_value(), "supported spells produce an offer");
    if (healing) {
        expect(sameKeys(healing->wire(), {"owner_rid", "session_id", "playthrough_id", "chain_id", "gamets", "gametm", "complete", "spells", "targets"}),
            "offer keys");
        expect(samePublishedIds(*healing), "published rows match the offer object");
        expect(healing->wire()["complete"] == true && healing->wire()["owner_rid"] == origin.ownerRid && healing->wire()["session_id"] == origin.sessionId &&
                healing->wire()["playthrough_id"] == origin.playthroughId && healing->wire()["chain_id"] == origin.chainId && healing->wire()["gamets"] == 12 &&
                healing->wire()["gametm"] == 34,
            "current session fields");
        expect(healing->wire()["spells"].size() == 2, "same display name stays two forms");
        expect(sameKeys(healing->wire()["spells"][0], {"rid", "name", "plugin", "casting", "delivery", "hostile"}), "spell keys with plugin");
        expect(healing->wire()["spells"][0]["rid"] == "00AA1001" && healing->wire()["spells"][0]["casting"] == "fire_and_forget" &&
                healing->wire()["spells"][0]["delivery"] == "self" && healing->wire()["spells"][0]["hostile"] == false &&
                healing->wire()["spells"][0]["plugin"] == "Skyrim.esm",
            "first spell form and delivery");
        expect(sameKeys(healing->wire()["spells"][1], {"rid", "name", "casting", "delivery", "hostile"}), "spell keys without plugin");
        expect(healing->wire()["spells"][1]["delivery"] == "aimed", "the spell's own delivery is the only one sent");
        expect(healing->wire()["targets"].size() == 1 && healing->wire()["targets"][0]["rid"] == "00000014" && healing->wire()["targets"][0]["player"] == true &&
                healing->wire()["targets"][0]["distance"].is_number_integer() && healing->wire()["targets"][0]["distance"] == 121,
            "actor distance is a whole number");
        expect(!healing->wire().contains("listener_spells") && healing->wire().dump().find("constant_effect") == std::string::npos, "prompt list is a different object");
    }

    const auto repeated = CastSpellOffer::build(origin,
        {spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true), spell("00aa1001", "Mend Label", fire, selfKind, selfBit, false, true)},
        {player, actor("00000014", "Player", true, 120.5f)}, true);
    expect(repeated.has_value() && repeated->wire()["complete"] == true && repeated->wire()["spells"].size() == 1 &&
            repeated->wire()["spells"][0]["rid"] == "00AA1001" && repeated->wire()["targets"].size() == 1,
        "the same listing is kept once");

    const auto clash = CastSpellOffer::build(origin, {},
        {actor("00BB2001", "Near Label", false, 10.0f), actor("00bb2001", "Near Label", false, 40.0f)}, true);
    expect(clash.has_value() && clash->wire()["complete"] == false && clash->wire()["targets"].empty(), "two different listings of one actor are left out");

    const auto spellClash = CastSpellOffer::build(origin,
        {spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true), spell("00AA1001", "Quick Label", fire, selfKind, selfBit, false, true)},
        {}, true);
    expect(spellClash.has_value() && spellClash->wire()["complete"] == false && spellClash->wire()["spells"].empty(),
        "two different listings of one spell are left out");

    auto foldedOwner = origin;
    foldedOwner.ownerRid = "0001a2b3";
    const auto folded = CastSpellOffer::build(foldedOwner, {spell("00aa1004", "Quiet Label", fire, selfKind, selfBit, false, true)}, {}, true);
    expect(folded.has_value() && folded->wire()["complete"] == true && folded->wire()["owner_rid"] == "0001A2B3" && folded->wire()["spells"].size() == 1 &&
            folded->wire()["spells"][0]["rid"] == "00AA1004",
        "form identity is eight uppercase digits");

    const auto held = CastSpellOffer::build(origin,
        {spell("00AA1005", "Held Label", concentration, aimedKind, aimedBit, true, true)}, {}, true);
    expect(held.has_value() && held->wire()["complete"] == true && held->wire()["spells"].empty() && held->wire().dump().find("concentration") == std::string::npos,
        "a known concentration spell is not a choice");

    const auto gaps = CastSpellOffer::build(origin,
        {spell("00000000", "Blank Label", fire, selfKind, selfBit, false, true),
            spell("00AA1102", "Unread Label", SpellCastingSupport::Unknown, aimedKind, aimedBit, true, false),
            spell("00AA1103", "Label  Twice", fire, selfKind, selfBit, false, true),
            spell("00AA1104", "Label\u0085", fire, selfKind, selfBit, false, true),
            spell("00AA1105", "Script Label", fire, selfKind, selfBit, false, true, "skyrim.esm"),
            spell("00AA1005", "Held Label", concentration, aimedKind, aimedBit, true, true),
            spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true)},
        {actor(origin.ownerRid, "Owner", false, 1.0f), actor("00000014", "Player", true, 10.0f), actor("00000014", "Player", true, 10.0f),
            actor("00000014", "Player", false, 11.0f), actor("00BB2002", "Far Label", false, 1024.1f), actor("00BB2001", "Near Label", true, 12.0f),
            actor("00bb2003", "Edge Label", false, 1024.004f)},
        true);
    expect(gaps.has_value() && gaps->wire()["complete"] == false, "a skipped spell or target marks the offer incomplete");
    if (gaps) {
        expect(gaps->wire()["spells"].size() == 1 && gaps->wire()["spells"][0]["rid"] == "00AA1001" && gaps->wire()["spells"][0]["casting"] == "fire_and_forget" &&
                gaps->wire()["spells"][0]["delivery"] == "self",
            "only the usable fire-and-forget spell remains");
        expect(gaps->wire()["targets"].size() == 1 && gaps->wire()["targets"][0]["rid"] == "00000014" && gaps->wire()["targets"][0]["player"] == true &&
                gaps->wire()["targets"][0]["distance"] == 10,
            "spoiled flags and out-of-range actors are left out");
    }

    const auto edge = CastSpellOffer::build(origin, {}, {actor("00BB2001", "Near Label", false, 1024.0f)}, true);
    expect(edge.has_value() && edge->wire()["complete"] == true && edge->wire()["targets"].size() == 1 && edge->wire()["targets"][0]["distance"] == 1024,
        "1024 is inside the range before rounding");

    const auto empty = CastSpellOffer::build(origin, {}, {}, true);
    expect(empty.has_value() && empty->wire()["complete"] == true && empty->wire()["spells"].empty() && empty->wire()["targets"].empty(), "an empty reading can be complete");

    std::vector<CastSpellOffer::Spell> many;
    for (int index = 0; index < 129; ++index) {
        many.push_back(spell(std::format("{:08X}", index + 1), std::string(CastSpellOffer::MAX_NAME_BYTES, 'S'), fire, selfKind, selfBit, false, true));
    }
    const auto bounded = CastSpellOffer::build(origin, many, {}, true);
    expect(bounded.has_value() && bounded->wire()["complete"] == false && bounded->wire()["spells"].size() > 0 &&
            bounded->wire()["spells"].size() < CastSpellOffer::MAX_SPELLS && bounded->wire().dump().size() <= CastSpellOffer::MAX_BYTES,
        "spell byte cap");

    std::vector<CastSpellOffer::Spell> counted;
    for (int index = 0; index < 129; ++index) {
        counted.push_back(spell(std::format("{:08X}", index + 1), "Spell", fire, selfKind, selfBit, false, true));
    }
    const auto countedOffer = CastSpellOffer::build(origin, counted, {}, true);
    expect(countedOffer.has_value() && countedOffer->wire()["complete"] == false && countedOffer->wire()["spells"].size() == CastSpellOffer::MAX_SPELLS,
        "spell count cap");

    std::vector<CastSpellOffer::ActorTarget> crowd;
    crowd.push_back(player);
    for (int index = 0; index < 32; ++index) {
        crowd.push_back(actor(std::format("{:08X}", 0x100 + index), "Near", false, 10.0f));
    }
    const auto capped = CastSpellOffer::build(origin, {}, crowd, true);
    expect(capped.has_value() && capped->wire()["complete"] == false && capped->wire()["targets"].size() == CastSpellOffer::MAX_ACTOR_TARGETS &&
            capped->wire()["targets"][0]["rid"] == "00000014",
        "at most 32 actor targets");

    const auto healingSpell = spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true);
    const auto aimedSpell = spell("00AA1003", "Bolt Label", fire, aimedKind, aimedBit, true, true);
    const auto touchSpell = spell("00AA1008", "Touch Label", fire, touchKind, touchBit, false, true);
    const auto actorSpell = spell("00AA1009", "Order Label", fire, actorKind, actorBit, false, true);
    const auto rune = spell("00AA100A", "Mark Label", fire, locationKind, locationBit, false, true);
    const auto mixed = spell("00AA100B", "Mixed Label", fire, selfKind, static_cast<std::uint8_t>(selfBit | touchBit), false, true);
    const auto sparks = spell("00AA1005", "Held Label", concentration, aimedKind, aimedBit, true, true);
    const std::vector<CastSpellOffer::ActorTarget> nearby = {player, villager};
    const auto publishedHealing = spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true, "Skyrim.esm");
    auto renamedHealing = publishedHealing;
    renamedHealing.name = "Quick Label";
    expect(healing.has_value() && CastSpellOffer::candidates(*healing, healingSpell).empty() &&
            CastSpellOffer::candidates(*healing, renamedHealing).empty() &&
            CastSpellOffer::candidates(*healing, publishedHealing).size() == 1,
        "only the published spell identity is a choice");

    const auto selfOffer = CastSpellOffer::build(origin, {healingSpell}, {}, true);
    const auto selfOnly = selfOffer ? CastSpellOffer::candidates(*selfOffer, healingSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(selfOffer.has_value() && selfOnly.size() == 1 && selfOnly[0].kind == CastSpellOffer::TargetCandidate::Kind::Self && !selfOnly[0].anchor &&
            selfOnly[0].targetRid.empty(),
        "self delivery is only self");

    const auto aimedEmpty = CastSpellOffer::build(origin, {aimedSpell}, {}, true);
    const auto aimedNone = aimedEmpty ? CastSpellOffer::candidates(*aimedEmpty, aimedSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(aimedEmpty.has_value() && aimedEmpty->wire()["spells"].size() == 1 && aimedNone.empty(), "no actor does not become self or a location");

    const auto pointOffer = CastSpellOffer::build(origin, {rune}, {}, true);
    const auto atPoint = pointOffer ? CastSpellOffer::candidates(*pointOffer, rune) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(pointOffer.has_value() && atPoint.size() == 1 && atPoint[0].kind == CastSpellOffer::TargetCandidate::Kind::Location &&
            atPoint[0].anchor == CastSpellOffer::TargetCandidate::Anchor::Self && atPoint[0].targetRid.empty(),
        "location at self needs no actor");

    const auto choiceOffer = CastSpellOffer::build(origin, {healingSpell, aimedSpell, touchSpell, actorSpell, rune, sparks}, nearby, true);
    expect(choiceOffer.has_value() && choiceOffer->wire()["complete"] == true && samePublishedIds(*choiceOffer), "choice offer lists the kept rows");
    const auto atActors = choiceOffer ? CastSpellOffer::candidates(*choiceOffer, rune) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(atActors.size() == 3 && atActors[0].anchor == CastSpellOffer::TargetCandidate::Anchor::Self &&
            atActors[1].kind == CastSpellOffer::TargetCandidate::Kind::Location && atActors[1].targetRid == "00000014" &&
            atActors[2].targetRid == "00BB2001" && atActors[1].anchor == CastSpellOffer::TargetCandidate::Anchor::Actor,
        "location names self and each offered actor");

    const auto touched = choiceOffer ? CastSpellOffer::candidates(*choiceOffer, touchSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(touched.size() == 2 && touched[0].kind == CastSpellOffer::TargetCandidate::Kind::Actor && touched[0].targetRid == "00000014" &&
            touched[1].kind == CastSpellOffer::TargetCandidate::Kind::Actor && touched[1].targetRid == "00BB2001" && touched[0].distance == 121.0f,
        "touch names each actor and not the caster");

    const auto commanded = choiceOffer ? CastSpellOffer::candidates(*choiceOffer, actorSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(commanded.size() == 2 && commanded[0].targetRid == "00000014" && commanded[1].targetRid == "00BB2001",
        "target-actor names each actor");

    const auto mixedChoices = choiceOffer ? CastSpellOffer::candidates(*choiceOffer, mixed) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(mixedChoices.empty(), "a mixed effect list has no choice");
    const auto mixedOffer = CastSpellOffer::build(origin, {mixed}, nearby, true);
    expect(mixedOffer.has_value() && mixedOffer->wire()["complete"] == false && mixedOffer->wire()["spells"].empty() &&
            CastSpellOffer::candidates(*mixedOffer, mixed).empty(),
        "a mixed effect list is not offered");

    const auto ownerOffer = CastSpellOffer::build(origin, {aimedSpell}, {actor(origin.ownerRid, "Owner", false, 1.0f), player}, true);
    const auto ownerSkipped = ownerOffer ? CastSpellOffer::candidates(*ownerOffer, aimedSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    expect(ownerOffer.has_value() && ownerOffer->wire()["targets"].size() == 1 && ownerSkipped.size() == 1 && ownerSkipped[0].targetRid == "00000014" &&
            !choiceRid(ownerSkipped, origin.ownerRid),
        "the owner is not an actor choice");
    expect(choiceOffer.has_value() && CastSpellOffer::candidates(*choiceOffer, sparks).empty(), "concentration has no choice");

    expect(selfOffer.has_value() && ownerOffer.has_value() && pointOffer.has_value() && choiceOffer.has_value() && !selfOnly.empty() &&
            !ownerSkipped.empty() && !atPoint.empty() && atActors.size() >= 3,
        "choices used by the result checks exist");
    if (selfOffer && ownerOffer && pointOffer && choiceOffer && !selfOnly.empty() && !ownerSkipped.empty() && !atPoint.empty() && atActors.size() >= 3) {
        const auto selfResult = CastSpellOffer::selection(*selfOffer, healingSpell, selfOnly[0]);
        const auto actorResult = CastSpellOffer::selection(*ownerOffer, aimedSpell, ownerSkipped[0]);
        const auto locationSelf = CastSpellOffer::selection(*pointOffer, rune, atPoint[0]);
        const auto locationActor = CastSpellOffer::selection(*choiceOffer, rune, atActors[1]);
        expect(selfResult && sameKeys(*selfResult, {"spell_rid", "target_kind"}) && (*selfResult)["spell_rid"] == "00AA1001" &&
                (*selfResult)["target_kind"] == "self",
            "self result");
        expect(actorResult && sameKeys(*actorResult, {"spell_rid", "target_kind", "target_rid"}) && (*actorResult)["spell_rid"] == "00AA1003" &&
                (*actorResult)["target_kind"] == "actor" && (*actorResult)["target_rid"] == "00000014" && !actorResult->contains("name"),
            "actor result");
        expect(locationSelf && sameKeys(*locationSelf, {"spell_rid", "target_kind", "anchor_kind"}) && (*locationSelf)["spell_rid"] == "00AA100A" &&
                (*locationSelf)["target_kind"] == "location" && (*locationSelf)["anchor_kind"] == "self" && !locationSelf->contains("target_rid"),
            "location at self result");
        expect(locationActor && sameKeys(*locationActor, {"spell_rid", "target_kind", "anchor_kind", "target_rid"}) &&
                (*locationActor)["anchor_kind"] == "actor" && (*locationActor)["target_rid"] == "00000014",
            "location at actor result");
        expect(!CastSpellOffer::selection(*ownerOffer, aimedSpell, selfOnly[0]), "an aimed spell has no self result");
        auto lowerActor = atActors[2];
        lowerActor.targetRid = "00bb2001";
        const auto upperResult = CastSpellOffer::selection(*choiceOffer, rune, lowerActor);
        expect(upperResult && (*upperResult)["target_rid"] == "00BB2001" && (*upperResult)["anchor_kind"] == "actor",
            "the result uses the published actor form");
    }
    const auto missing = spell("00000000", "Missing", fire, selfKind, selfBit, false, true);
    expect(selfOffer.has_value() && !CastSpellOffer::selection(*selfOffer, missing, CastSpellOffer::TargetCandidate{}), "a zero spell form is not a result");
    CastSpellOffer::TargetCandidate bareLocation;
    bareLocation.kind = CastSpellOffer::TargetCandidate::Kind::Location;
    expect(pointOffer.has_value() && !CastSpellOffer::selection(*pointOffer, rune, bareLocation), "a location without an anchor is not a result");
    CastSpellOffer::TargetCandidate spoofed;
    spoofed.kind = CastSpellOffer::TargetCandidate::Kind::Actor;
    spoofed.targetRid = "00BB2001";
    spoofed.name = "Near Label";
    spoofed.player = true;
    spoofed.distance = 80.0f;
    expect(choiceOffer.has_value() && !CastSpellOffer::selection(*choiceOffer, aimedSpell, spoofed), "a player flag on another actor is not a result");
    expect(choiceOffer.has_value() && !CastSpellOffer::selection(*choiceOffer, sparks, CastSpellOffer::TargetCandidate{}), "a concentration spell is not a result");

    expect(spellClash.has_value() && CastSpellOffer::candidates(*spellClash, spell("00AA1001", "Mend Label", fire, selfKind, selfBit, false, true)).empty() &&
            CastSpellOffer::candidates(*spellClash, spell("00AA1001", "Quick Label", fire, selfKind, selfBit, false, true)).empty(),
        "a conflicted spell has no choice");
    const auto actorClash = CastSpellOffer::build(origin, {aimedSpell},
        {actor("00BB2001", "Near Label", false, 10.0f), actor("00bb2001", "Near Label", false, 40.0f)}, true);
    CastSpellOffer::TargetCandidate conflictedActor;
    conflictedActor.kind = CastSpellOffer::TargetCandidate::Kind::Actor;
    conflictedActor.targetRid = "00BB2001";
    conflictedActor.name = "Near Label";
    conflictedActor.distance = 10.0f;
    expect(actorClash.has_value() && actorClash->wire()["spells"].size() == 1 && actorClash->wire()["targets"].empty() &&
            CastSpellOffer::candidates(*actorClash, aimedSpell).empty() && !CastSpellOffer::selection(*actorClash, aimedSpell, conflictedActor),
        "a conflicted actor has no choice");

    expect(countedOffer.has_value() && countedOffer->wire()["spells"].size() == CastSpellOffer::MAX_SPELLS &&
            CastSpellOffer::candidates(*countedOffer, counted.front()).size() == 1 &&
            CastSpellOffer::candidates(*countedOffer, counted.back()).empty() &&
            !CastSpellOffer::selection(*countedOffer, counted.back(), CastSpellOffer::TargetCandidate{}),
        "a spell past the count cap has no choice");
    expect(bounded.has_value() && CastSpellOffer::candidates(*bounded, many.front()).size() == 1 &&
            CastSpellOffer::candidates(*bounded, many.back()).empty(),
        "a spell past the byte cap has no choice");

    std::vector<CastSpellOffer::Spell> pressure = {rune, aimedSpell};
    for (int index = 0; index < 128; ++index) {
        pressure.push_back(spell(std::format("{:08X}", index + 1), std::string(CastSpellOffer::MAX_NAME_BYTES, 'S'), fire, selfKind, selfBit, false, true));
    }
    std::vector<CastSpellOffer::ActorTarget> fullActors;
    for (int index = 0; index < static_cast<int>(CastSpellOffer::MAX_ACTOR_TARGETS); ++index) {
        fullActors.push_back(actor(std::format("{:08X}", 0x20000 + index), std::string(CastSpellOffer::MAX_NAME_BYTES, 'A'), false, 1024.0f));
    }
    const auto pressed = CastSpellOffer::build(origin, pressure, fullActors, true);
    expect(pressed.has_value() && pressed->wire()["complete"] == false && pressed->wire()["targets"].size() == CastSpellOffer::MAX_ACTOR_TARGETS &&
            pressed->actors().size() == CastSpellOffer::MAX_ACTOR_TARGETS && pressed->wire()["spells"].size() > 0 &&
            pressed->wire()["spells"].size() < pressure.size() && pressed->wire().dump().size() <= CastSpellOffer::MAX_BYTES && samePublishedIds(*pressed),
        "targets keep their bytes when spells are long");
    if (pressed && pressed->actors().size() == CastSpellOffer::MAX_ACTOR_TARGETS) {
        const auto direct = CastSpellOffer::candidates(*pressed, aimedSpell);
        const auto located = CastSpellOffer::candidates(*pressed, rune);
        const auto lastRid = pressed->actors().back().rid;
        const auto lastAnchor = pressed->actors()[CastSpellOffer::MAX_LOCATION_ACTOR_ANCHORS - 1].rid;
        expect(direct.size() == CastSpellOffer::MAX_ACTOR_TARGETS && !direct.empty() && direct.back().targetRid == lastRid,
            "a direct spell names all 32 actors");
        expect(located.size() == CastSpellOffer::MAX_TARGET_CHOICES && located.size() == CastSpellOffer::MAX_LOCATION_ACTOR_ANCHORS + 1 &&
                !located.empty() && located.front().anchor == CastSpellOffer::TargetCandidate::Anchor::Self &&
                located.back().targetRid == lastAnchor && !choiceRid(located, lastRid),
            "location self plus actors stays within 32 choices");
        if (!direct.empty() && !located.empty()) {
            CastSpellOffer::TargetCandidate late = direct.back();
            late.kind = CastSpellOffer::TargetCandidate::Kind::Location;
            late.anchor = CastSpellOffer::TargetCandidate::Anchor::Actor;
            const auto directResult = CastSpellOffer::selection(*pressed, aimedSpell, direct.back());
            expect(directResult && (*directResult)["target_rid"] == lastRid && !CastSpellOffer::selection(*pressed, rune, late),
                "the last actor stays a direct target and is not a location anchor");
            expect(CastSpellOffer::candidates(*pressed, pressure.back()).empty(), "a long spell left out of the offer has no choice");
            CastSpellOffer::TargetCandidate byName = direct.front();
            byName.targetRid = "00ABCDEF";
            expect(!CastSpellOffer::selection(*pressed, aimedSpell, byName), "a display name is not an actor form");
            auto namedSpell = rune;
            namedSpell.rid = "00ABCDEF";
            expect(CastSpellOffer::candidates(*pressed, namedSpell).empty() && !CastSpellOffer::selection(*pressed, namedSpell, located.front()),
                "a display name is not a spell form");
            CastSpellOffer::TargetCandidate ownerTarget = direct.front();
            ownerTarget.targetRid = origin.ownerRid;
            expect(!CastSpellOffer::selection(*pressed, aimedSpell, ownerTarget), "the owner form is not an actor target");
            const auto keptAnchor = CastSpellOffer::selection(*pressed, rune, located.back());
            expect(keptAnchor && (*keptAnchor)["target_rid"] == lastAnchor && (*keptAnchor)["spell_rid"] == "00AA100A",
                "a location anchor uses the published actor form");
        }
    }

    const auto overCap = CastSpellOffer::build(origin, {aimedSpell}, crowd, true);
    const auto overChoices = overCap ? CastSpellOffer::candidates(*overCap, aimedSpell) : std::vector<CastSpellOffer::TargetCandidate>{};
    const std::string droppedRid = std::format("{:08X}", 0x100 + 31);
    CastSpellOffer::TargetCandidate droppedChoice;
    droppedChoice.kind = CastSpellOffer::TargetCandidate::Kind::Actor;
    droppedChoice.targetRid = droppedRid;
    droppedChoice.name = "Near";
    droppedChoice.distance = 10.0f;
    expect(overCap.has_value() && overCap->wire()["targets"].size() == CastSpellOffer::MAX_ACTOR_TARGETS && overCap->wire()["complete"] == false &&
            !choiceRid(overChoices, droppedRid) && !CastSpellOffer::selection(*overCap, aimedSpell, droppedChoice),
        "an actor past the 32-row cap has no choice");

    using chim::CastSpellRequest;
    const auto bound = CastSpellOffer::build(origin, {healingSpell}, {player}, true);
    expect(bound.has_value(), "request binding starts from a built offer");
    if (bound) {
        nlohmann::json body = {{"listener_spells", {{"owner_rid", origin.ownerRid}, {"spells", nlohmann::json::array()}}}};
        const auto listenerSpells = body["listener_spells"];
        expect(CastSpellRequest::attach(body, bound->wire(), origin.ownerRid, origin.playthroughId, origin.sessionId, origin.chainId, origin.gamets,
                    origin.gametm),
            "the offer is attached for the same line");
        expect(body["cast_spell"].is_number_integer() && body["cast_spell"] == 1 && body["cast_spell_offer"] == bound->wire() &&
                body["listener_spells"] == listenerSpells && !body["cast_spell_offer"].contains("listener_spells") &&
                !body.contains("spell_rid"),
            "the request keeps the prompt list and does not choose a spell");
        nlohmann::json drifted = body;
        expect(!CastSpellRequest::attach(drifted, bound->wire(), "00BB2001", origin.playthroughId, origin.sessionId, origin.chainId, origin.gamets,
                    origin.gametm) &&
                drifted == body,
            "another actor is not attached");
        expect(!CastSpellRequest::attach(drifted, bound->wire(), origin.ownerRid, origin.playthroughId, origin.sessionId, origin.chainId, origin.gamets,
                    origin.gametm + 1) &&
                drifted == body,
            "another clock is not attached");
        auto renamed = bound->wire();
        renamed["spells"][0]["name"] = "Other Label";
        expect(CastSpellRequest::matchesLine(renamed, origin.ownerRid, origin.playthroughId, origin.sessionId, origin.chainId, origin.gamets,
                    origin.gametm),
            "a display name does not change the line match");
        auto fractional = bound->wire();
        fractional["gamets"] = 12.5;
        expect(!CastSpellRequest::matchesLine(fractional, origin.ownerRid, origin.playthroughId, origin.sessionId, origin.chainId, origin.gamets,
                    origin.gametm),
            "a fractional clock is not the line clock");
        expect(CastSpellRequest::drop(body) && !body.contains("cast_spell") && !body.contains("cast_spell_offer") && body["listener_spells"] == listenerSpells,
            "dropping the offer leaves the prompt list");
    }
    expect(CastSpellRequest::capabilityOn({{"cast_spell", true}}), "JSON true enables capture");
    expect(!CastSpellRequest::capabilityOn(nlohmann::json::object()), "an older server omits cast_spell");
    expect(!CastSpellRequest::capabilityOn({{"cast_spell", false}}), "false stays off");
    expect(!CastSpellRequest::capabilityOn({{"cast_spell", 1}}), "an integer capability stays off");
    expect(!CastSpellRequest::capabilityOn({{"cast_spell", "true"}}), "a string capability stays off");
    expect(CastSpellRequest::allowsCapture(true, false, false), "a direct line can capture");
    expect(!CastSpellRequest::allowsCapture(true, true, false), "rechat is outside this capture");
    expect(!CastSpellRequest::allowsCapture(true, false, true), "a director scene is outside this capture");
    expect(!CastSpellRequest::allowsCapture(false, false, false), "a book or action line is outside this capture");

    if (failures != 0) {
        std::cerr << failures << " failed\n";
        return 1;
    }
    std::cout << "cast spell offer checks passed\n";
    return 0;
}
