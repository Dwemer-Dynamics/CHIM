// Typed result for one direct-line known spell. Plain values only: no game objects and no network post.
// The selection is the object CastSpellOffer::selection writes. A display name, a coordinate and any
// other field is not a selection. Dispatch without the exact witness stays unknown. Applied is only
// the witnessed case. Location stays unknown. Concentration, constant-effect and coordinate casts
// are not decided here.

#pragma once

#include "features/actions/CastSpellOffer.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace chim {
    // Parses one published selection and decides the receipt from what was actually witnessed.
    class CastSpellReceipt {
    public:
        // dialogue.action name. This is not the passive cast_spell context event.
        static constexpr auto ACTION = "cast_known_spell";
        // result.cast_known_spell. The shape is spell_rid, target_kind, and the anchor fields selection() writes.
        static constexpr auto RESULT_FIELD = "cast_known_spell";
        // Posted when the exact caster and spell were seen. An actor target uses the effect reason instead.
        static constexpr auto REASON_APPLIED = "cast_witnessed";
        // Posted when the exact caster, spell and target effect were seen.
        static constexpr auto REASON_EFFECT = "effect_witnessed";
        // Spell.Cast ran, or was only dispatched, and the exact witness did not. This is not an expiry.
        static constexpr auto UNKNOWN_REASON = "dispatch_confirmed";
        // Spell.Cast did not run.
        static constexpr auto REASON_FAILED = "dispatch_not_run";
        // The published spell is not one this actor can cast now.
        static constexpr auto REASON_UNKNOWN_SPELL = "unknown_spell";
        // The captured target is not the live handle the offer stored.
        static constexpr auto REASON_UNREACHABLE = "target_unreachable";
        // The live spell is not the fire-and-forget delivery the offer named.
        static constexpr auto REASON_DELIVERY = "wrong_delivery";
        // The caster is in combat before Spell.Cast.
        static constexpr auto REASON_COMBAT = "combat";
        // The caster is in bleedout before Spell.Cast.
        static constexpr auto REASON_BLEEDOUT = "bleedout";

        enum class Kind { Self, Actor, Location };
        enum class Anchor { None, Self, Actor };

        // Why the selection does not name one published fire-and-forget row.
        enum class Match : std::uint8_t { Ok, Spell, Delivery, Target };

        // One selection. spellRid and targetRid are eight uppercase hex digits. A name is not stored.
        struct Order {
            std::string spellRid;
            Kind kind = Kind::Self;
            Anchor anchor = Anchor::None;
            std::string targetRid;
        };

        // One spell row the offer published. casting is the offer's word, not an engine value.
        struct SpellRow {
            std::string rid;
            std::string delivery;
            std::string casting;
        };

        // One actor row the offer published, in that offer's order. The first 31 can anchor a location.
        struct TargetRow {
            std::string rid;
        };

        // The published row a selection names. targetIndex is -1 when the caster is the only actor.
        struct MatchResult {
            Match match = Match::Spell;
            std::string delivery;
            std::string casting;
            bool location = false;
            bool actorTarget = false;
            int targetIndex = -1;
        };

        // What the executor saw after the one-shot token. Flags are exact reads, not guesses.
        struct Evidence {
            bool dispatched = false;
            bool location = false;
            bool actorTarget = false;
            bool castSeen = false;
            bool effectSeen = false;
        };

        // The outcome and reason ActionReceipts can post. reason is one of the existing reason words.
        struct Decision {
            ActionReceipts::Outcome outcome = ActionReceipts::Outcome::UNKNOWN;
            const char* reason = UNKNOWN_REASON;
        };

        // The selection object, or nothing when a field is missing, mistyped, extra, or not a form.
        // self has no target. actor has target_rid. location has anchor_kind, and target_rid only for an actor anchor.
        static std::optional<Order> parse(const nlohmann::json& argObject);

        // The published fire-and-forget row and target this order names.
        // A concentration row, a delivery that does not fit the target kind, the owner, and a location
        // anchor past the first 31 actors do not match. Display names are not read.
        static MatchResult match(const Order& argOrder, std::string_view argOwnerRid, const std::vector<SpellRow>& argSpells,
            const std::vector<TargetRow>& argTargets);

        // The selection object a receipt repeats. The keys are the ones parse() accepts for this order.
        static nlohmann::json selection(const Order& argOrder);

        // Applied only for a witnessed self cast, or an actor cast whose new effect was seen on that target.
        // effectSeen means that effect was absent before the cast. A location cast and every dispatch
        // that was not witnessed stay unknown with dispatch_confirmed. No dispatch is failed.
        // The server accepts cancelled with superseded and expired with lifetime. This decision returns neither.
        static Decision decide(const Evidence& argEvidence);
    };
}
