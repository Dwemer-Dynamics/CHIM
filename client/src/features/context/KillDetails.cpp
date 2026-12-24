// What brought an actor down. See KillDetails.h.

#include "features/context/KillDetails.h"

#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/references/ReferenceResolver.h"

#include <algorithm>

namespace chim {
    void KillDetails::onHit(const RE::TESHitEvent& argEvent) {
        // Hits are frequent in a fight, so nothing is looked up here; only actors hit by something are kept.
        const auto epoch = LoadEpoch::ready();
        auto*      target = argEvent.target.get();
        auto*      cause = argEvent.cause.get();
        if (epoch == 0 || !target || !cause || target == cause || !target->As<RE::Actor>()) {
            return;
        }
        const Hit hit{cause->GetFormID(), argEvent.source, epoch, std::chrono::steady_clock::now()};
        std::lock_guard lock(mutex);
        if (victims.size() >= MAX_VICTIMS && !victims.contains(target->GetFormID())) {
            std::erase_if(victims, [epoch](const auto& argEntry) {
                const auto& ring = argEntry.second;
                return std::none_of(ring.hits.begin(), ring.hits.end(),
                    [epoch](const Hit& argHit) { return recent(argHit, epoch, BLOW_WINDOW); });
            });
            if (victims.size() >= MAX_VICTIMS) {
                victims.clear();
            }
        }
        auto& ring = victims[target->GetFormID()];
        ring.hits[ring.next] = hit;
        ring.next = (ring.next + 1) % ring.hits.size();
    }

    KillReading KillDetails::read(RE::Actor& argVictim, RE::Actor& argKiller, bool argFinisher) {
        // The hits of this victim are taken out of the memory: it dies only once.
        const auto epoch = LoadEpoch::ready();
        HitRing    ring;
        {
            std::lock_guard lock(mutex);
            if (const auto found = victims.find(argVictim.GetFormID()); found != victims.end()) {
                ring = found->second;
                victims.erase(found);
            }
        }

        KillReading reading;
        reading.killer.reset(&argKiller);
        auto* player = RE::PlayerCharacter::GetSingleton();

        // The game often credits a follower's finishing blow to the player: when the newest hit just before the death
        // was a follower's, the follower is the killer.
        const Hit* newest = nullptr;
        for (const auto& hit : ring.hits) {
            if (recent(hit, epoch, ASSIST_WINDOW) && (!newest || hit.at > newest->at)) {
                newest = &hit;
            }
        }
        if (argKiller.IsPlayerRef() && newest && newest->attacker != argKiller.GetFormID()) {
            auto* attacker = ReferenceResolver::findActor(newest->attacker);
            if (attacker && attacker != &argVictim && !attacker->IsDead() && attacker->IsPlayerTeammate()) {
                reading.killer.reset(attacker);
                spdlog::info("kill_credit_follower victim={:08X} follower={:08X}", argVictim.GetFormID(), attacker->GetFormID());
            }
        }

        auto& killer = *reading.killer;
        describeBlow(ring, killer.GetFormID(), epoch, reading.details);
        // A kill move belongs to the one who made it, so a reassigned kill keeps it only when the new killer made it.
        const bool finisher = argFinisher && (reading.killer.get() == &argKiller || killer.IsInKillMove());
        if (finisher) {
            reading.details["finisher"] = true;
        }

        // A follower that falls is a loss, never a notable kill.
        if (player && !argVictim.IsPlayerRef() && !argVictim.IsPlayerTeammate()) {
            const bool party = killer.IsPlayerRef() || killer.IsPlayerTeammate();
            if (argVictim.HasKeywordString("ActorTypeDragon")) {
                reading.foe = "dragon";
            } else if (party && argVictim.GetLevel() >= player->GetLevel() + STRONGER_FOE_LEVELS) {
                reading.foe = "stronger";
            }
            reading.notable = party && !reading.foe.empty();
        }
        if (!reading.foe.empty()) {
            reading.details["foe"] = reading.foe;
        }
        return reading;
    }

    void KillDetails::describeBlow(const HitRing& argRing, RE::FormID argKiller, std::uint64_t argEpoch, nlohmann::json& argDetails) {
        // Enchantments, poisons and shields report hits of their own, so only a weapon, spell, scroll or shout counts;
        // the newest of those by the killer is the blow.
        const Hit*    best = nullptr;
        RE::TESForm*  bestForm = nullptr;
        for (const auto& hit : argRing.hits) {
            if (hit.attacker != argKiller || !recent(hit, argEpoch, BLOW_WINDOW) || (best && hit.at <= best->at)) {
                continue;
            }
            auto* form = hit.source ? RE::TESForm::LookupByID(hit.source) : nullptr;
            if (form && (form->Is(RE::FormType::Weapon) || form->Is(RE::FormType::Spell) || form->Is(RE::FormType::Scroll) ||
                            form->Is(RE::FormType::Shout))) {
                best = &hit;
                bestForm = form;
            }
        }
        if (!bestForm) {
            return;
        }
        const auto* weapon = bestForm->As<RE::TESObjectWEAP>();
        if (weapon && weapon->IsHandToHandMelee()) {
            argDetails["unarmed"] = true;
            return;
        }
        const auto name = Text::from(bestForm->GetName());
        if (name.empty()) {
            return;
        }
        argDetails[weapon ? "weapon" : "spell"] = name;
        argDetails[weapon ? "weapon_rid" : "spell_rid"] = ReferenceResolver::toRid(bestForm->GetFormID());
    }

    bool KillDetails::recent(const Hit& argHit, std::uint64_t argEpoch, std::chrono::milliseconds argWindow) {
        // An empty slot of the ring has no attacker.
        return argHit.attacker != 0 && argHit.epoch == argEpoch && std::chrono::steady_clock::now() - argHit.at <= argWindow;
    }
}
