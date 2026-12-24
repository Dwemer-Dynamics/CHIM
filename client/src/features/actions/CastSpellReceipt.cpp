// Typed known-spell receipt. See CastSpellReceipt.h. Nothing here reads the game or posts a receipt.

#include "features/actions/CastSpellReceipt.h"

#include <initializer_list>

namespace chim {
    namespace {
        constexpr std::string_view ZERO_RID = "00000000";

        // The string at argObject[argKey], or empty when it is missing or not a string.
        std::string text(const nlohmann::json& argObject, const char* argKey) {
            const auto found = argObject.find(argKey);
            return found != argObject.end() && found->is_string() ? found->get<std::string>() : std::string();
        }

        // Eight hex digits in uppercase. Zero and any other text, including a display name, are not a form.
        std::optional<std::string> formIdentity(std::string_view argRid) {
            if (argRid.size() != 8) {
                return std::nullopt;
            }
            std::string identity(8, '0');
            for (std::size_t index = 0; index < argRid.size(); ++index) {
                const auto character = static_cast<unsigned char>(argRid[index]);
                if (character >= '0' && character <= '9') {
                    identity[index] = static_cast<char>(character);
                } else if (character >= 'A' && character <= 'F') {
                    identity[index] = static_cast<char>(character);
                } else if (character >= 'a' && character <= 'f') {
                    identity[index] = static_cast<char>(character - 'a' + 'A');
                } else {
                    return std::nullopt;
                }
            }
            if (identity == ZERO_RID) {
                return std::nullopt;
            }
            return identity;
        }

        // True when this object has only the keys a selection of this kind is allowed to carry.
        bool exactKeys(const nlohmann::json& argObject, std::initializer_list<const char*> argKeys) {
            if (argObject.size() != argKeys.size()) {
                return false;
            }
            for (const char* key : argKeys) {
                if (!argObject.contains(key)) {
                    return false;
                }
            }
            return true;
        }

        // True when this published delivery can use this target kind. A concentration row is not a cast here.
        bool deliveryFits(std::string_view argDelivery, CastSpellReceipt::Kind argKind) {
            if (argKind == CastSpellReceipt::Kind::Self) {
                return argDelivery == CastSpellOffer::DELIVERY_SELF;
            }
            if (argKind == CastSpellReceipt::Kind::Actor) {
                return argDelivery == CastSpellOffer::DELIVERY_TOUCH || argDelivery == CastSpellOffer::DELIVERY_AIMED ||
                    argDelivery == CastSpellOffer::DELIVERY_TARGET_ACTOR;
            }
            return argDelivery == CastSpellOffer::DELIVERY_TARGET_LOCATION;
        }
    }

    std::optional<CastSpellReceipt::Order> CastSpellReceipt::parse(const nlohmann::json& argObject) {
        // Extra keys are refused, so a name, a coordinate, or a plugin cannot stand in for a form.
        if (!argObject.is_object()) {
            return std::nullopt;
        }
        const auto kindText = text(argObject, "target_kind");
        const auto spell = formIdentity(text(argObject, "spell_rid"));
        if (!spell) {
            return std::nullopt;
        }
        Order order;
        order.spellRid = *spell;
        if (kindText == CastSpellOffer::TARGET_SELF) {
            if (!exactKeys(argObject, {"spell_rid", "target_kind"})) {
                return std::nullopt;
            }
            order.kind = Kind::Self;
            return order;
        }
        if (kindText == CastSpellOffer::TARGET_ACTOR) {
            if (!exactKeys(argObject, {"spell_rid", "target_kind", "target_rid"})) {
                return std::nullopt;
            }
            const auto target = formIdentity(text(argObject, "target_rid"));
            if (!target) {
                return std::nullopt;
            }
            order.kind = Kind::Actor;
            order.targetRid = *target;
            return order;
        }
        if (kindText != CastSpellOffer::TARGET_LOCATION) {
            return std::nullopt;
        }
        const auto anchorText = text(argObject, "anchor_kind");
        if (anchorText == CastSpellOffer::ANCHOR_SELF) {
            if (!exactKeys(argObject, {"spell_rid", "target_kind", "anchor_kind"})) {
                return std::nullopt;
            }
            order.kind = Kind::Location;
            order.anchor = Anchor::Self;
            return order;
        }
        if (anchorText != CastSpellOffer::ANCHOR_ACTOR) {
            return std::nullopt;
        }
        if (!exactKeys(argObject, {"spell_rid", "target_kind", "anchor_kind", "target_rid"})) {
            return std::nullopt;
        }
        const auto target = formIdentity(text(argObject, "target_rid"));
        if (!target) {
            return std::nullopt;
        }
        order.kind = Kind::Location;
        order.anchor = Anchor::Actor;
        order.targetRid = *target;
        return order;
    }

    CastSpellReceipt::MatchResult CastSpellReceipt::match(const Order& argOrder, std::string_view argOwnerRid,
        const std::vector<SpellRow>& argSpells, const std::vector<TargetRow>& argTargets) {
        // The spell and the actor have to be rows this offer published. The owner's form is not a target.
        MatchResult result;
        const SpellRow* spell = nullptr;
        for (const auto& row : argSpells) {
            if (row.rid == argOrder.spellRid) {
                if (spell) {
                    return result;
                }
                spell = &row;
            }
        }
        if (!spell) {
            result.match = Match::Spell;
            return result;
        }
        // Concentration and a target kind the spell's own delivery cannot use stay on their later paths.
        if (spell->casting != CastSpellOffer::CAST_FIRE_AND_FORGET || !deliveryFits(spell->delivery, argOrder.kind)) {
            result.match = Match::Delivery;
            return result;
        }
        result.delivery = spell->delivery;
        result.casting = spell->casting;
        result.location = argOrder.kind == Kind::Location;
        result.actorTarget = argOrder.kind == Kind::Actor;
        if (argOrder.kind == Kind::Self || argOrder.anchor == Anchor::Self) {
            result.match = Match::Ok;
            return result;
        }
        if (argOrder.targetRid.empty() || argOrder.targetRid == argOwnerRid) {
            result.match = Match::Target;
            return result;
        }
        const auto limit = argOrder.kind == Kind::Location ? CastSpellOffer::MAX_LOCATION_ACTOR_ANCHORS : argTargets.size();
        const auto count = argTargets.size() < limit ? argTargets.size() : limit;
        for (std::size_t index = 0; index < count; ++index) {
            if (argTargets[index].rid == argOrder.targetRid) {
                result.match = Match::Ok;
                result.targetIndex = static_cast<int>(index);
                return result;
            }
        }
        result.match = Match::Target;
        return result;
    }

    nlohmann::json CastSpellReceipt::selection(const Order& argOrder) {
        // The same keys the server stores on the action and requires again on the receipt.
        nlohmann::json body = {{"spell_rid", argOrder.spellRid}};
        if (argOrder.kind == Kind::Self) {
            body["target_kind"] = CastSpellOffer::TARGET_SELF;
            return body;
        }
        if (argOrder.kind == Kind::Actor) {
            body["target_kind"] = CastSpellOffer::TARGET_ACTOR;
            body["target_rid"] = argOrder.targetRid;
            return body;
        }
        body["target_kind"] = CastSpellOffer::TARGET_LOCATION;
        body["anchor_kind"] = argOrder.anchor == Anchor::Actor ? CastSpellOffer::ANCHOR_ACTOR : CastSpellOffer::ANCHOR_SELF;
        if (argOrder.anchor == Anchor::Actor) {
            body["target_rid"] = argOrder.targetRid;
        }
        return body;
    }

    CastSpellReceipt::Decision CastSpellReceipt::decide(const Evidence& argEvidence) {
        // Location never becomes applied. An actor target needs the cast and a new effect. Self needs the cast.
        // A missing witness stays unknown with dispatch_confirmed. Cancelled and expired are not chosen here.
        if (!argEvidence.dispatched) {
            return {ActionReceipts::Outcome::FAILED, REASON_FAILED};
        }
        if (argEvidence.location) {
            return {ActionReceipts::Outcome::UNKNOWN, UNKNOWN_REASON};
        }
        if (argEvidence.actorTarget) {
            if (argEvidence.castSeen && argEvidence.effectSeen) {
                return {ActionReceipts::Outcome::APPLIED, REASON_EFFECT};
            }
            return {ActionReceipts::Outcome::UNKNOWN, UNKNOWN_REASON};
        }
        if (argEvidence.castSeen) {
            return {ActionReceipts::Outcome::APPLIED, REASON_APPLIED};
        }
        return {ActionReceipts::Outcome::UNKNOWN, UNKNOWN_REASON};
    }
}
