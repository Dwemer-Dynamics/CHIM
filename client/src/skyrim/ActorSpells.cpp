// Enumerates Skyrim's effective spells without changing the actor or retaining engine pointers.
#include "skyrim/ActorSpells.h"

#include "skyrim/ActorCondition.h"
#include <cstring>
#include <optional>
#include <unordered_set>

namespace chim {
    namespace {
        constexpr std::size_t SCAN_LIMIT = 1024;
        constexpr std::size_t SPELL_LIMIT = 128;
        constexpr std::size_t NAME_BYTES = 160;

        // Names one engine delivery. Anything else, including the total sentinel, stays unnamed.
        std::optional<SpellDeliverySupport> namedDelivery(RE::MagicSystem::Delivery argDelivery) {
            using Delivery = RE::MagicSystem::Delivery;
            switch (argDelivery) {
            case Delivery::kSelf:
                return SpellDeliverySupport::Self;
            case Delivery::kTouch:
                return SpellDeliverySupport::Touch;
            case Delivery::kAimed:
                return SpellDeliverySupport::Aimed;
            case Delivery::kTargetActor:
                return SpellDeliverySupport::TargetActor;
            case Delivery::kTargetLocation:
                return SpellDeliverySupport::TargetLocation;
            default:
                return std::nullopt;
            }
        }

        // Records how this spell is cast. A gap here does not remove the spell from the prompt list.
        // SpellItem::GetDelivery is the one cast delivery. Effect deliveries are stored beside it.
        // A mix stays unsupported: the SDK names no other mode those effects can safely share.
        // Concentration is still recorded. This reader does not decide constant-effect spells.
        void readCastSupport(RE::SpellItem& argSpell, LearnedSpell& argRow) {
            // The prompt list is unchanged. These fields sit beside the form, the name, and the plugin.
            const auto casting = argSpell.GetCastingType();
            if (casting == RE::MagicSystem::CastingType::kFireAndForget) {
                argRow.casting = SpellCastingSupport::FireAndForget;
            } else if (casting == RE::MagicSystem::CastingType::kConcentration) {
                argRow.casting = SpellCastingSupport::Concentration;
            }
            const auto header = namedDelivery(argSpell.GetDelivery());
            if (header) {
                argRow.delivery = *header;
            }
            std::uint8_t bits = 0;
            bool effectsNamed = !argSpell.effects.empty();
            for (const auto* effect : argSpell.effects) {
                if (!effect || !effect->baseEffect) {
                    effectsNamed = false;
                    continue;
                }
                const auto named = namedDelivery(effect->baseEffect->data.delivery);
                if (!named) {
                    effectsNamed = false;
                    continue;
                }
                bits = static_cast<std::uint8_t>(bits | SpellSupport::bit(*named));
            }
            if (effectsNamed) {
                argRow.effectDeliveries = bits;
            }
            argRow.hostile = argSpell.IsHostile();
            argRow.supportKnown = argRow.casting != SpellCastingSupport::Unknown && header.has_value() && effectsNamed &&
                SpellSupport::effectsMatchSpell(bits, *header);
        }

        class OrdinarySpellVisitor final : public RE::Actor::ForEachSpellVisitor {
        public:
            // Skyrim visits the added, resolved base and race lists. Count every callback toward
            // the scan limit, then keep only castable ordinary spells with distinct runtime IDs.
            RE::BSContainer::ForEachResult Visit(RE::SpellItem* argSpell) override {
                using Result = RE::BSContainer::ForEachResult;
                if (++scanned > SCAN_LIMIT) {
                    reading.complete = false;
                    return Result::kStop;
                }
                if (!argSpell) {
                    reading.complete = false;
                    return Result::kContinue;
                }
                if (argSpell->GetSpellType() != RE::MagicSystem::SpellType::kSpell ||
                    argSpell->GetCastingType() == RE::MagicSystem::CastingType::kConstantEffect) {
                    return Result::kContinue;
                }
                const auto id = argSpell->GetFormID();
                if (id == 0) {
                    reading.complete = false;
                    return Result::kContinue;
                }
                if (!seen.insert(id).second) {
                    return Result::kContinue;
                }
                const auto* name = argSpell->GetName();
                const auto length = name ? strnlen(name, NAME_BYTES + 1) : 0;
                if (length == 0 || length > NAME_BYTES || std::string_view(name, length) == "<Missing Name>") {
                    reading.complete = false;
                    return Result::kContinue;
                }
                if (reading.spells.size() == SPELL_LIMIT) {
                    reading.complete = false;
                    return Result::kStop;
                }
                // The original file is only a description hint. A spell with no file still has its name.
                const auto* file = argSpell->GetFile(0);
                const bool skyrimOrigin = file && _stricmp(file->GetFilename().data(), "Skyrim.esm") == 0;
                LearnedSpell row;
                row.formId = id;
                row.name = std::string(name, length);
                row.plugin = skyrimOrigin ? "Skyrim.esm" : "";
                readCastSupport(*argSpell, row);
                reading.spells.push_back(std::move(row));
                return Result::kContinue;
            }

            ActorSpellReading reading;

        private:
            std::size_t scanned = 0;
            std::unordered_set<RE::FormID> seen;
        };
    }

    std::optional<ActorSpellReading> ActorSpells::read(RE::Actor* argActor) {
        // The visitor ABI and stop semantics have been checked on AE 1.6.1170. Leave spell
        // knowledge unknown on other runtimes and when the game can no longer service the actor.
        if (REL::Module::get().version() != REL::Version{1, 6, 1170, 0}) {
            return std::nullopt;
        }
        if (!ActorCondition::onMainThread() || !argActor || argActor->IsPlayerRef() ||
            argActor->IsDeleted() || argActor->IsDisabled() || argActor->IsDead() || !argActor->Is3DLoaded() ||
            !argActor->GetActorRuntimeData().currentProcess) {
            return std::nullopt;
        }
        const auto* base = argActor->GetActorBase();
        const auto* race = argActor->GetRace();
        if (!base || !race) {
            return std::nullopt;
        }
        OrdinarySpellVisitor visitor;
        // Leveled spell entries have not been qualified for completeness by the native probe.
        visitor.reading.complete = (!base->actorEffects || base->actorEffects->numlevSpells == 0) &&
            (!race->actorEffects || race->actorEffects->numlevSpells == 0);
        argActor->VisitSpells(visitor);
        return std::move(visitor.reading);
    }
}
