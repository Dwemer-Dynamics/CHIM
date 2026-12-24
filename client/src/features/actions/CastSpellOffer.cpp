// Known-spell offer object. See CastSpellOffer.h.
#include "features/actions/CastSpellOffer.h"

#include "core/Uuid.h"

#include <array>
#include <cmath>
#include <optional>
#include <utility>

namespace chim {
    namespace {
        constexpr std::string_view ZERO_RID = "00000000";
        constexpr std::array<std::string_view, SpellSupport::DELIVERY_COUNT> DELIVERY_KEYS = {CastSpellOffer::DELIVERY_SELF,
            CastSpellOffer::DELIVERY_TOUCH, CastSpellOffer::DELIVERY_AIMED, CastSpellOffer::DELIVERY_TARGET_ACTOR,
            CastSpellOffer::DELIVERY_TARGET_LOCATION};

        enum class ChoiceMode { Self, Actor, Location };

        struct PreparedActor {
            CastSpellOffer::PublishedActor row;
            bool conflicted = false;
        };

        // Actors that survive the form checks, plus whether any input row was left out.
        struct ListedActors {
            std::vector<CastSpellOffer::PublishedActor> rows;
            bool omitted = false;
        };

        // Eight hex digits, written in uppercase. Zero is not a form. Shorter text is not a form.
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

        // The session the server already knows: two ids, the line, the owner form, and the game clock.
        bool currentSession(const CastSpellOffer::Session& argSession) {
            return formIdentity(argSession.ownerRid).has_value() && Uuid::isValid(argSession.sessionId) &&
                Uuid::isValid(argSession.playthroughId) && Uuid::isValid(argSession.chainId) && argSession.gamets >= 0 &&
                argSession.gametm >= 0;
        }

        // The offer spelling of a casting kind. Empty when this plugin does not name it.
        std::string_view castingKey(SpellCastingSupport argCasting) {
            switch (argCasting) {
            case SpellCastingSupport::FireAndForget:
                return CastSpellOffer::CAST_FIRE_AND_FORGET;
            case SpellCastingSupport::Concentration:
                return CastSpellOffer::CAST_CONCENTRATION;
            case SpellCastingSupport::Unknown:
                return {};
            }
            return {};
        }

        // The offer spelling of the spell's own delivery.
        std::string_view deliveryKey(SpellDeliverySupport argDelivery) {
            const auto index = static_cast<std::size_t>(argDelivery);
            if (index >= DELIVERY_KEYS.size()) {
                return {};
            }
            return DELIVERY_KEYS[index];
        }

        // Self needs no other actor. Touch, aimed, and target-actor name an actor.
        // Target-location names an anchor. The anchor is a reference, not a point.
        std::optional<ChoiceMode> choiceMode(SpellDeliverySupport argDelivery) {
            switch (argDelivery) {
            case SpellDeliverySupport::Self:
                return ChoiceMode::Self;
            case SpellDeliverySupport::Touch:
            case SpellDeliverySupport::Aimed:
            case SpellDeliverySupport::TargetActor:
                return ChoiceMode::Actor;
            case SpellDeliverySupport::TargetLocation:
                return ChoiceMode::Location;
            }
            return std::nullopt;
        }

        // The next UTF-8 code, or nothing when the bytes are not one character.
        // A truncated sequence, an overlong form, or a surrogate is not a character.
        std::optional<std::uint32_t> utf8Code(std::string_view argText, std::size_t& argIndex) {
            // Continuation bytes have to follow the lead. A short sequence stops the name.
            if (argIndex >= argText.size()) {
                return std::nullopt;
            }
            const auto lead = static_cast<unsigned char>(argText[argIndex]);
            if (lead <= 0x7F) {
                ++argIndex;
                return lead;
            }
            std::size_t width = 0;
            std::uint32_t code = 0;
            std::uint32_t minimum = 0;
            if ((lead & 0xE0) == 0xC0) {
                width = 2;
                code = lead & 0x1F;
                minimum = 0x80;
            } else if ((lead & 0xF0) == 0xE0) {
                width = 3;
                code = lead & 0x0F;
                minimum = 0x800;
            } else if ((lead & 0xF8) == 0xF0) {
                width = 4;
                code = lead & 0x07;
                minimum = 0x10000;
            } else {
                return std::nullopt;
            }
            if (argIndex + width > argText.size()) {
                return std::nullopt;
            }
            for (std::size_t offset = 1; offset < width; ++offset) {
                const auto next = static_cast<unsigned char>(argText[argIndex + offset]);
                if ((next & 0xC0) != 0x80) {
                    return std::nullopt;
                }
                code = (code << 6) | (next & 0x3F);
            }
            argIndex += width;
            if (code < minimum || code > 0x10FFFF || (code >= 0xD800 && code <= 0xDFFF)) {
                return std::nullopt;
            }
            return code;
        }

        // A space the server would fold, other than one ordinary space between words.
        bool foldedSpace(std::uint32_t argCode) {
            return argCode == 0xA0 || argCode == 0x1680 || (argCode >= 0x2000 && argCode <= 0x200A) || argCode == 0x2028 ||
                argCode == 0x2029 || argCode == 0x202F || argCode == 0x205F || argCode == 0x3000;
        }

        // Text the server can keep unchanged: no controls, no double spaces, and no surrounding space.
        bool offerText(std::string_view argText) {
            if (argText.empty() || argText.size() > CastSpellOffer::MAX_NAME_BYTES) {
                return false;
            }
            bool previousSpace = false;
            bool any = false;
            for (std::size_t index = 0; index < argText.size();) {
                const auto code = utf8Code(argText, index);
                if (!code) {
                    return false;
                }
                if (*code <= 0x1F || (*code >= 0x7F && *code <= 0x9F) || foldedSpace(*code)) {
                    return false;
                }
                const bool space = *code == 0x20;
                if (space && (!any || previousSpace)) {
                    return false;
                }
                previousSpace = space;
                any = true;
            }
            return any && !previousSpace;
        }

        // Empty stays off the offer. Only the Skyrim master spelling used by the spell prompt is kept.
        bool knownPlugin(const std::string& argPlugin, std::optional<std::string>& argStored) {
            argStored.reset();
            if (argPlugin.empty()) {
                return true;
            }
            if (argPlugin == "Skyrim.esm") {
                argStored = argPlugin;
                return true;
            }
            return false;
        }

        // True when the player flag belongs to the player form, and only to that form.
        bool playerAgrees(bool argPlayer, std::string_view argRid) {
            return argPlayer == (argRid == CastSpellOffer::PLAYER_RID);
        }

        // The range is judged on the measured distance. The sent value is the nearest whole number.
        std::optional<int> wholeDistance(float argDistance) {
            if (!std::isfinite(argDistance) || argDistance < 0.0f || argDistance > CastSpellOffer::ACTOR_RANGE) {
                return std::nullopt;
            }
            const auto rounded = std::lround(static_cast<double>(argDistance));
            if (rounded < 0 || rounded > static_cast<long>(CastSpellOffer::ACTOR_RANGE)) {
                return std::nullopt;
            }
            return static_cast<int>(rounded);
        }

        // Compact size. Broken text is replaced so measuring one row cannot abandon the offer.
        std::size_t packedSize(const nlohmann::json& argJson) {
            return argJson.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size();
        }

        // Fields for a spell whose form, text, plugin, and effect layout can be named.
        std::optional<CastSpellOffer::PublishedSpell> described(const CastSpellOffer::Spell& argSpell) {
            const auto key = castingKey(argSpell.casting);
            if (!argSpell.supported || !argSpell.delivery || key.empty() ||
                !SpellSupport::effectsMatchSpell(argSpell.effectDeliveries, *argSpell.delivery)) {
                return std::nullopt;
            }
            const auto mode = choiceMode(*argSpell.delivery);
            const auto rid = formIdentity(argSpell.rid);
            const auto delivery = deliveryKey(*argSpell.delivery);
            std::optional<std::string> plugin;
            if (!mode || !rid || delivery.empty() || !offerText(argSpell.name) || !knownPlugin(argSpell.plugin, plugin)) {
                return std::nullopt;
            }
            CastSpellOffer::PublishedSpell row;
            row.rid = *rid;
            row.name = argSpell.name;
            row.plugin = std::move(plugin);
            row.casting = std::string(key);
            row.delivery = std::string(delivery);
            row.hostile = argSpell.hostile;
            return row;
        }

        // True when the two listings would send the same spell fields.
        bool sameSpell(const CastSpellOffer::PublishedSpell& argLeft, const CastSpellOffer::PublishedSpell& argRight) {
            return argLeft.name == argRight.name && argLeft.plugin == argRight.plugin && argLeft.casting == argRight.casting &&
                argLeft.delivery == argRight.delivery && argLeft.hostile == argRight.hostile;
        }

        // True when the two listings would send the same actor fields.
        bool sameActor(const CastSpellOffer::PublishedActor& argLeft, const CastSpellOffer::PublishedActor& argRight) {
            return argLeft.name == argRight.name && argLeft.player == argRight.player && argLeft.distance == argRight.distance;
        }

        // One actor row, or nothing when the form, flag, name, or distance cannot be published.
        std::optional<CastSpellOffer::PublishedActor> actorRow(const CastSpellOffer::ActorTarget& argTarget, std::string_view argOwner) {
            const auto rid = formIdentity(argTarget.rid);
            const auto distance = wholeDistance(argTarget.distance);
            if (!rid || *rid == argOwner || !distance || !playerAgrees(argTarget.player, *rid) || !offerText(argTarget.name)) {
                return std::nullopt;
            }
            return CastSpellOffer::PublishedActor{*rid, argTarget.name, argTarget.player, *distance};
        }

        // Keeps one listing per form. A form with two different listings is left out of the result.
        // The owner form is not an actor. Past 32 rows, the rest are omitted and are not choices.
        ListedActors listedActors(const std::vector<CastSpellOffer::ActorTarget>& argTargets, std::string_view argOwnerRid) {
            // A second identical listing does not add a row and does not mark the form conflicted.
            const auto owner = formIdentity(argOwnerRid).value_or("");
            ListedActors listed;
            std::vector<PreparedActor> prepared;
            for (const auto& target : argTargets) {
                auto row = actorRow(target, owner);
                if (!row) {
                    listed.omitted = true;
                    continue;
                }
                PreparedActor* prior = nullptr;
                for (auto& existing : prepared) {
                    if (existing.row.rid == row->rid) {
                        prior = &existing;
                        break;
                    }
                }
                if (!prior) {
                    prepared.push_back(PreparedActor{std::move(*row), false});
                    continue;
                }
                if (!sameActor(prior->row, *row)) {
                    prior->conflicted = true;
                    listed.omitted = true;
                }
            }
            for (const auto& item : prepared) {
                if (item.conflicted) {
                    continue;
                }
                if (listed.rows.size() == CastSpellOffer::MAX_ACTOR_TARGETS) {
                    listed.omitted = true;
                    break;
                }
                listed.rows.push_back(item.row);
            }
            return listed;
        }

        // The spell object for one kept listing.
        nlohmann::json spellJson(const CastSpellOffer::PublishedSpell& argRow) {
            nlohmann::json entry = {{"rid", argRow.rid}, {"name", argRow.name}, {"casting", argRow.casting},
                {"delivery", argRow.delivery}, {"hostile", argRow.hostile}};
            if (argRow.plugin) {
                entry["plugin"] = *argRow.plugin;
            }
            return entry;
        }

        // One actor choice, using the whole distance the offer sends.
        CastSpellOffer::TargetCandidate actorChoice(const CastSpellOffer::PublishedActor& argActor) {
            CastSpellOffer::TargetCandidate choice;
            choice.kind = CastSpellOffer::TargetCandidate::Kind::Actor;
            choice.targetRid = argActor.rid;
            choice.name = argActor.name;
            choice.player = argActor.player;
            choice.distance = static_cast<float>(argActor.distance);
            return choice;
        }

        // One location anchor. Self has no target form. An actor anchor names that actor.
        CastSpellOffer::TargetCandidate locationChoice(const CastSpellOffer::PublishedActor* argActor) {
            CastSpellOffer::TargetCandidate choice;
            choice.kind = CastSpellOffer::TargetCandidate::Kind::Location;
            if (!argActor) {
                choice.anchor = CastSpellOffer::TargetCandidate::Anchor::Self;
                return choice;
            }
            choice.anchor = CastSpellOffer::TargetCandidate::Anchor::Actor;
            choice.targetRid = argActor->rid;
            choice.name = argActor->name;
            choice.player = argActor->player;
            choice.distance = static_cast<float>(argActor->distance);
            return choice;
        }

        // The published spell whose form and fields match argSpell. The display name is not enough.
        const CastSpellOffer::PublishedSpell* publishedSpell(const CastSpellOffer::Frozen& argOffer, const CastSpellOffer::Spell& argSpell) {
            const auto row = described(argSpell);
            if (!row || row->casting != CastSpellOffer::CAST_FIRE_AND_FORGET) {
                return nullptr;
            }
            for (const auto& kept : argOffer.spells()) {
                if (kept.rid == row->rid && sameSpell(kept, *row)) {
                    return &kept;
                }
            }
            return nullptr;
        }

        // True when kind, anchor, form, name, player flag, and distance all match.
        bool sameChoice(const CastSpellOffer::TargetCandidate& argLeft, const CastSpellOffer::TargetCandidate& argRight) {
            return argLeft.kind == argRight.kind && argLeft.anchor == argRight.anchor && argLeft.targetRid == argRight.targetRid &&
                argLeft.name == argRight.name && argLeft.player == argRight.player && argLeft.distance == argRight.distance;
        }

        // How a published delivery string chooses a target. Empty when this offer does not name it.
        std::optional<ChoiceMode> publishedMode(std::string_view argDelivery) {
            if (argDelivery == CastSpellOffer::DELIVERY_SELF) {
                return ChoiceMode::Self;
            }
            if (argDelivery == CastSpellOffer::DELIVERY_TOUCH || argDelivery == CastSpellOffer::DELIVERY_AIMED ||
                argDelivery == CastSpellOffer::DELIVERY_TARGET_ACTOR) {
                return ChoiceMode::Actor;
            }
            if (argDelivery == CastSpellOffer::DELIVERY_TARGET_LOCATION) {
                return ChoiceMode::Location;
            }
            return std::nullopt;
        }
    }

    std::optional<CastSpellOffer::Frozen> CastSpellOffer::build(const Session& argSession, const std::vector<Spell>& argSpells,
        const std::vector<ActorTarget>& argTargets, bool argSpellsComplete) {
        // An offer that is not tied to this load is not an offer.
        // Actor rows are copied into the object before spells, and only those copied rows are kept.
        const auto owner = formIdentity(argSession.ownerRid);
        if (!owner || !currentSession(argSession)) {
            return std::nullopt;
        }
        bool complete = argSpellsComplete;
        std::vector<PublishedSpell> spellRows;
        std::vector<char> spellConflicted;
        for (const auto& spell : argSpells) {
            auto row = described(spell);
            if (!row) {
                complete = false;
                continue;
            }
            if (row->casting == CAST_CONCENTRATION) {
                continue;
            }
            std::size_t prior = spellRows.size();
            bool found = false;
            for (std::size_t index = 0; index < spellRows.size(); ++index) {
                if (spellRows[index].rid == row->rid) {
                    prior = index;
                    found = true;
                    break;
                }
            }
            if (!found) {
                spellRows.push_back(std::move(*row));
                spellConflicted.push_back(0);
                continue;
            }
            if (!sameSpell(spellRows[prior], *row)) {
                spellConflicted[prior] = 1;
                complete = false;
            }
        }

        const auto actors = listedActors(argTargets, *owner);
        if (actors.omitted) {
            complete = false;
        }

        Frozen frozen;
        frozen.owner = *owner;
        frozen.offer = {{"owner_rid", *owner}, {"session_id", argSession.sessionId}, {"playthrough_id", argSession.playthroughId},
            {"chain_id", argSession.chainId}, {"gamets", argSession.gamets}, {"gametm", argSession.gametm}, {"complete", false},
            {"spells", nlohmann::json::array()}, {"targets", nlohmann::json::array()}};
        auto bytes = packedSize(frozen.offer);
        auto& targets = frozen.offer["targets"];
        for (const auto& actor : actors.rows) {
            nlohmann::json entry = {{"rid", actor.rid}, {"name", actor.name}, {"player", actor.player}, {"distance", actor.distance}};
            const auto entryBytes = packedSize(entry) + (targets.empty() ? 0 : 1);
            if (bytes + entryBytes > MAX_BYTES) {
                complete = false;
                break;
            }
            bytes += entryBytes;
            targets.push_back(std::move(entry));
            frozen.keptActors.push_back(actor);
        }

        auto& spells = frozen.offer["spells"];
        for (std::size_t index = 0; index < spellRows.size(); ++index) {
            if (spellConflicted[index] != 0) {
                continue;
            }
            auto entry = spellJson(spellRows[index]);
            const auto entryBytes = packedSize(entry) + (spells.empty() ? 0 : 1);
            if (spells.size() >= MAX_SPELLS || bytes + entryBytes > MAX_BYTES) {
                complete = false;
                break;
            }
            bytes += entryBytes;
            spells.push_back(std::move(entry));
            frozen.keptSpells.push_back(spellRows[index]);
        }
        frozen.offer["complete"] = complete;
        return frozen;
    }

    std::vector<CastSpellOffer::TargetCandidate> CastSpellOffer::candidates(const Frozen& argOffer, const Spell& argSpell) {
        // Choices come only from the rows this offer kept.
        // Location adds the caster to the first 31 actors. A direct spell names every kept actor.
        std::vector<TargetCandidate> choices;
        const auto* kept = publishedSpell(argOffer, argSpell);
        if (!kept) {
            return choices;
        }
        const auto mode = publishedMode(kept->delivery);
        if (!mode) {
            return choices;
        }
        if (*mode == ChoiceMode::Self) {
            TargetCandidate choice;
            choice.kind = TargetCandidate::Kind::Self;
            choices.push_back(std::move(choice));
            return choices;
        }
        if (*mode == ChoiceMode::Actor) {
            for (const auto& actor : argOffer.actors()) {
                choices.push_back(actorChoice(actor));
            }
            return choices;
        }
        choices.push_back(locationChoice(nullptr));
        const auto anchorCount = argOffer.actors().size() < MAX_LOCATION_ACTOR_ANCHORS ? argOffer.actors().size() : MAX_LOCATION_ACTOR_ANCHORS;
        for (std::size_t index = 0; index < anchorCount; ++index) {
            choices.push_back(locationChoice(&argOffer.actors()[index]));
        }
        return choices;
    }

    std::optional<nlohmann::json> CastSpellOffer::selection(const Frozen& argOffer, const Spell& argSpell, const TargetCandidate& argTarget) {
        // The result names a form this offer published. A missing spell or actor has no result.
        // A matching display name is not that form, and the owner is not an actor target.
        TargetCandidate requested = argTarget;
        if (!requested.targetRid.empty()) {
            const auto rid = formIdentity(requested.targetRid);
            if (!rid || *rid == argOffer.ownerRid()) {
                return std::nullopt;
            }
            requested.targetRid = *rid;
        }
        const auto* kept = publishedSpell(argOffer, argSpell);
        if (!kept) {
            return std::nullopt;
        }
        std::optional<TargetCandidate> match;
        const auto choices = candidates(argOffer, argSpell);
        for (const auto& choice : choices) {
            if (sameChoice(choice, requested)) {
                match = choice;
                break;
            }
        }
        if (!match) {
            return std::nullopt;
        }
        nlohmann::json result = {{"spell_rid", kept->rid}};
        switch (match->kind) {
        case TargetCandidate::Kind::Self:
            result["target_kind"] = TARGET_SELF;
            return result;
        case TargetCandidate::Kind::Actor:
            result["target_kind"] = TARGET_ACTOR;
            result["target_rid"] = match->targetRid;
            return result;
        case TargetCandidate::Kind::Location:
            result["target_kind"] = TARGET_LOCATION;
            if (!match->anchor) {
                return std::nullopt;
            }
            if (*match->anchor == TargetCandidate::Anchor::Self) {
                result["anchor_kind"] = ANCHOR_SELF;
                return result;
            }
            result["anchor_kind"] = ANCHOR_ACTOR;
            result["target_rid"] = match->targetRid;
            return result;
        }
        return std::nullopt;
    }
}
