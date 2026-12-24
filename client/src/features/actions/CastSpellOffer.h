// Known-spell offer data. Plain values only: no game objects, no request, and no cast.
// The dialogue request still sends listener_spells on its own. CastSpellCapture copies this
// object onto a direct line as cast_spell_offer. This class does not read the game or cast.
//
// Donor paths kept for that later cast, and not called here:
//   donor-commands-pinned.cpp CastSpell branch, the command text "CastSpell"
//   AIAgentAIMind.CastSpellOnTarget, CastConcentrationSpell, and CastConstantSpell
//   donor-aimind-pinned.psc those three functions
// Constant-effect spells are absent from the ActorSpells reading. This offer does not decide that gap.
// A target-location choice names a reference anchor. It does not decide where the spell lands.
// A later cast must pass typed Actor and Spell forms. It must not repeat the donor's FormID 0 cast,
// the caster-position fallback, or the display-name lookup.
// Concentration stays on the spell reading. This offer does not turn it into a choice.

#pragma once

#include "core/SpellSupport.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <type_traits>
#include <vector>

namespace chim {
    // Builds the bounded offer and the self, actor, and location choices for one known spell.
    class CastSpellOffer {
    public:
        // The player's reference, the same form the server stores.
        static constexpr std::string_view PLAYER_RID = "00000014";
        // Nearby actors are measured from the caster. 1024 is the same limit FollowActor uses.
        static constexpr float ACTOR_RANGE = 1024.0f;
        static constexpr std::size_t MAX_SPELLS = 128;
        // Actor rows in the offer, the player included. A longer list is cut so it is never over 32.
        // Touch, aimed, and target-actor can name every one of these rows.
        static constexpr std::size_t MAX_ACTOR_TARGETS = 32;
        // A two-step choice lists at most 32 options. The number is fixed; it is not a machine size.
        static constexpr std::size_t MAX_TARGET_CHOICES = 32;
        // Location uses one option for the caster. The other 31 options are actor anchors.
        // The 32nd published actor stays in the offer for a direct actor spell.
        static constexpr std::size_t MAX_LOCATION_ACTOR_ANCHORS = 31;
        static constexpr std::size_t MAX_NAME_BYTES = 160;
        // The same byte bound the server uses for the spell prompt list.
        static constexpr std::size_t MAX_BYTES = 24 * 1024;

        static_assert(MAX_TARGET_CHOICES == 32, "two-step choices stay at the fixed 32-option limit");
        static_assert(MAX_ACTOR_TARGETS == MAX_TARGET_CHOICES, "a direct actor spell can still name every published actor");
        static_assert(MAX_LOCATION_ACTOR_ANCHORS + 1 == MAX_TARGET_CHOICES, "location self plus actor anchors stay within 32 options");

        static constexpr std::string_view CAST_FIRE_AND_FORGET = "fire_and_forget";
        static constexpr std::string_view CAST_CONCENTRATION = "concentration";
        static constexpr std::string_view DELIVERY_SELF = "self";
        static constexpr std::string_view DELIVERY_TOUCH = "touch";
        static constexpr std::string_view DELIVERY_AIMED = "aimed";
        static constexpr std::string_view DELIVERY_TARGET_ACTOR = "target_actor";
        static constexpr std::string_view DELIVERY_TARGET_LOCATION = "target_location";
        static constexpr std::string_view TARGET_SELF = "self";
        static constexpr std::string_view TARGET_ACTOR = "actor";
        static constexpr std::string_view TARGET_LOCATION = "location";
        static constexpr std::string_view ANCHOR_SELF = "self";
        static constexpr std::string_view ANCHOR_ACTOR = "actor";

        // The load the offer was read in. local epoch stays on the plugin and is not a field.
        struct Session {
            std::string ownerRid;
            std::string sessionId;
            std::string playthroughId;
            std::string chainId;
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
        };

        // One spell the reader already classified. rid is the form. name is only a label.
        // delivery is the spell's own delivery. effectDeliveries describes the effects.
        // supported is the reader's classification. A known concentration spell is not a choice.
        struct Spell {
            std::string rid;
            std::string name;
            std::string plugin;
            SpellCastingSupport casting = SpellCastingSupport::Unknown;
            std::optional<SpellDeliverySupport> delivery;
            std::uint8_t effectDeliveries = 0;
            bool hostile = false;
            bool supported = false;
        };

        // One actor in range. Self is not an actor row. A location choice names one of these, or self.
        struct ActorTarget {
            std::string rid;
            std::string name;
            bool player = false;
            float distance = 0.0f;
        };

        // One choice for a spell. A location choice always has an anchor. It is never a missing actor.
        // The anchor names a reference. It is not a free point in the world.
        struct TargetCandidate {
            enum class Kind { Self, Actor, Location };
            enum class Anchor { Self, Actor };

            Kind kind = Kind::Self;
            std::optional<Anchor> anchor;
            std::string targetRid;
            std::string name;
            bool player = false;
            float distance = 0.0f;
        };

        // One spell row that the offer object actually lists. The name is a label, not the identity.
        struct PublishedSpell {
            std::string rid;
            std::string name;
            std::optional<std::string> plugin;
            std::string casting;
            std::string delivery;
            bool hostile = false;
        };

        // One actor row that the offer object actually lists. distance is the whole number sent.
        struct PublishedActor {
            std::string rid;
            std::string name;
            bool player = false;
            int distance = 0;
        };

        // The offer that build() kept. wire() is that object. spells() and actors() are its rows, in order.
        // A spell or actor left out of the object is not in these lists.
        // Only CastSpellOffer can create one. A caller can read the rows and cannot add a row or change the object.
        class Frozen {
        public:
            // Copy keeps the rows build() already validated.
            Frozen(const Frozen&) = default;

            // Move keeps the rows build() already validated.
            Frozen(Frozen&&) = default;

            // Copy assignment replaces this offer with another validated offer.
            Frozen& operator=(const Frozen&) = default;

            // Move assignment replaces this offer with another validated offer.
            Frozen& operator=(Frozen&&) = default;

            // The offer object build() wrote. This view cannot change it.
            const nlohmann::json& wire() const {
                return offer;
            }

            // The owner form build() kept.
            const std::string& ownerRid() const {
                return owner;
            }

            // Spell rows build() kept, in the same order as the offer object.
            const std::vector<PublishedSpell>& spells() const {
                return keptSpells;
            }

            // Actor rows build() kept, in the same order as the offer object.
            const std::vector<PublishedActor>& actors() const {
                return keptActors;
            }

        private:
            friend class CastSpellOffer;

            // An empty offer starts only inside build(). Callers cannot default-construct one.
            Frozen() = default;

            nlohmann::json offer;
            std::string owner;
            std::vector<PublishedSpell> keptSpells;
            std::vector<PublishedActor> keptActors;
        };

        // The frozen offer, or nothing when the session, owner, or clock is not usable.
        // Targets are written before spells, so a long spell list cannot take their bytes.
        // A spell or actor that cannot be published is left out and complete is false.
        // The same form listed twice with the same fields is kept once.
        // Two different listings for one form are both left out, and complete is false.
        // A known concentration spell is left out and does not by itself clear complete.
        // Hostile spells stay listed; who they may target is not decided here.
        static std::optional<Frozen> build(const Session& argSession, const std::vector<Spell>& argSpells,
            const std::vector<ActorTarget>& argTargets, bool argSpellsComplete);

        // Choices for one fire-and-forget spell that this offer lists, from that spell's own delivery.
        // Self is only self. Touch, aimed, and target-actor each name a published actor.
        // Target-location is an anchor at self, then an anchor at the first 31 published actors.
        // A spell or actor that was trimmed, dropped, conflicted, or invalid has no choice.
        static std::vector<TargetCandidate> candidates(const Frozen& argOffer, const Spell& argSpell);

        // The result for one choice this offer can name. Nothing is cast.
        // self has no target_rid. actor has target_rid. location has anchor_kind, and target_rid
        // only when the anchor is an actor. The ids are the published forms.
        // Nothing when the spell or the actor was not published, when the target is the owner,
        // or when only the display name matches.
        static std::optional<nlohmann::json> selection(const Frozen& argOffer, const Spell& argSpell,
            const TargetCandidate& argTarget);
    };

    static_assert(!std::is_aggregate_v<CastSpellOffer::Frozen>, "callers cannot build an offer by listing its fields");
    static_assert(!std::is_default_constructible_v<CastSpellOffer::Frozen>, "callers cannot default-construct an offer");
    static_assert(!std::is_constructible_v<CastSpellOffer::Frozen, nlohmann::json, std::string, std::vector<CastSpellOffer::PublishedSpell>,
                      std::vector<CastSpellOffer::PublishedActor>>,
        "callers cannot construct an offer from a separate object and rows");
    static_assert(std::is_copy_constructible_v<CastSpellOffer::Frozen> && std::is_move_constructible_v<CastSpellOffer::Frozen>,
        "a built offer can still be copied and moved");
    static_assert(std::is_copy_assignable_v<CastSpellOffer::Frozen> && std::is_move_assignable_v<CastSpellOffer::Frozen>,
        "a built offer can still be copy-assigned and move-assigned");
}
