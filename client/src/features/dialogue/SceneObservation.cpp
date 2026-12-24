// Scene readings added to requests that ask an NPC to speak. See SceneObservation.h.

#include "features/dialogue/SceneObservation.h"

#include "core/Text.h"
#include "features/connection/ServerHandshake.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorActivity.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/ActorFactions.h"
#include "skyrim/PlayerGrab.h"
#include "skyrim/VisibleGear.h"

#include <algorithm>
#include <format>

namespace chim {
    namespace {
        constexpr std::size_t MAX_RACE_BYTES = 40;

        // The reading as the server's state object; only what was seen is written.
        nlohmann::json stateJson(const ActorActivityReading& argReading) {
            nlohmann::json state = nlohmann::json::object();
            if (argReading.sleeping) {
                state["posture"] = "sleeping";
            } else if (argReading.sitting) {
                state["posture"] = "sitting";
            }
            const std::pair<const char*, bool> flags[] = {{"sneaking", argReading.sneaking}, {"weapon_drawn", argReading.weaponDrawn},
                {"in_combat", argReading.inCombat}, {"restrained", argReading.restrained}, {"unconscious", argReading.unconscious},
                {"bleeding_out", argReading.bleedingOut}, {"in_scene", argReading.inScene}};
            for (const auto& [name, set] : flags) {
                if (set) {
                    state[name] = true;
                }
            }
            if (!argReading.furniture.empty()) {
                state["furniture"] = argReading.furniture;
            }
            if (!argReading.combatTarget.empty()) {
                state["combat_target"] = argReading.combatTarget;
            }
            return state;
        }

        // Keeps the argLimit nearest rows; rows without a distance count as farthest.
        void keepNearest(nlohmann::json& argRows, std::size_t argLimit) {
            std::stable_sort(argRows.begin(), argRows.end(), [](const nlohmann::json& argLeft, const nlohmann::json& argRight) {
                return argLeft.value("distance", 1.0e9) < argRight.value("distance", 1.0e9);
            });
            while (argRows.size() > argLimit) {
                argRows.erase(argRows.size() - 1);
            }
        }
    }

    bool SceneObservation::wanted() {
        return ServerHandshake::get().sceneObservationGeneration().has_value() && ActorCondition::onMainThread();
    }

    nlohmann::json SceneObservation::forLine(RE::Actor* argSpeaker) {
        if (!wanted()) {
            return nullptr;
        }
        nlohmann::json scene = nlohmann::json::object();
        if (auto row = speaker(argSpeaker, false); !row.is_null()) {
            scene["speakers"] = nlohmann::json::array({std::move(row)});
        }
        if (auto look = player(); !look.is_null()) {
            scene["player"] = std::move(look);
        }
        return scene.empty() ? nlohmann::json(nullptr) : scene;
    }

    nlohmann::json SceneObservation::forUnpromptedLine(const std::vector<RE::Actor*>& argSpeakers) {
        if (!wanted()) {
            return nullptr;
        }
        nlohmann::json speakers = nlohmann::json::array();
        for (auto* actor : argSpeakers) {
            if (speakers.size() >= MAX_SPEAKERS) {
                break;
            }
            if (auto row = speaker(actor, true); !row.is_null()) {
                speakers.push_back(std::move(row));
            }
        }
        nlohmann::json scene = {{"location", DialogueRequests::location()}, {"actors", actors()}};
        if (!speakers.empty()) {
            scene["speakers"] = std::move(speakers);
        }
        if (auto look = player(); !look.is_null()) {
            scene["player"] = std::move(look);
        }
        return scene;
    }

    void SceneObservation::markActor(nlohmann::json& argRow, RE::Actor* argActor, RE::Actor* argPlayer) {
        if (!wanted()) {
            return;
        }
        const auto reading = ActorActivity::read(argActor);
        if (!reading) {
            return;
        }
        if (reading->inScene) {
            argRow["busy"] = true;
        }
        if (reading->restrained) {
            argRow["restrained"] = true;
        }
        if (reading->unconscious || reading->bleedingOut) {
            argRow["unconscious"] = true;
        }
        if (reading->sleeping) {
            argRow["sleeping"] = true;
        }
        if (argPlayer && argActor->IsHostileToActor(argPlayer)) {
            argRow["hostile"] = true;
        }
    }

    nlohmann::json SceneObservation::speaker(RE::Actor* argActor, bool argWithBody) {
        const auto reading = ActorActivity::read(argActor);
        if (!reading || argActor->IsPlayerRef()) {
            return nullptr;
        }
        const auto rid = ReferenceResolver::toRid(argActor->GetFormID());
        nlohmann::json row = {{"rid", rid}};
        if (auto state = stateJson(*reading); !state.empty()) {
            row["state"] = std::move(state);
        }
        // Every faction the speaker is in now, as "<game file>:<local id>", so plugin offer rules can test membership.
        // Run-time factions have no owning game file and are left out.
        nlohmann::json factions = nlohmann::json::array();
        for (const auto& membership : ActorFactions::readAll(*argActor)) {
            if (factions.size() >= MAX_FACTIONS) {
                break;
            }
            const auto plugin = ReferenceResolver::owningPlugin(membership.formId);
            if (!plugin.empty()) {
                factions.push_back(std::format("{}:{:08X}", plugin, ReferenceResolver::localFormId(membership.formId)));
            }
        }
        if (!factions.empty()) {
            row["factions"] = std::move(factions);
        }
        if (argWithBody) {
            if (auto items = equipped(argActor); !items.empty()) {
                row["equipped"] = std::move(items);
            }
            const auto condition = ActorCondition::read(argActor, true);
            const std::pair<const char*, const std::optional<ConditionValue>&> values[] = {
                {"health", condition.health}, {"stamina", condition.stamina}, {"magicka", condition.magicka}};
            for (const auto& [name, value] : values) {
                if (value) {
                    row["condition"][name] = {{"current", value->current}, {"max", value->maximum}};
                }
            }
        }
        // A row with only its rid says nothing.
        return row.size() == 1 ? nlohmann::json(nullptr) : row;
    }

    nlohmann::json SceneObservation::player() {
        auto* actor = RE::PlayerCharacter::GetSingleton();
        if (!actor || !actor->Is3DLoaded()) {
            return nullptr;
        }
        nlohmann::json look = nlohmann::json::object();
        // The current race, so a werewolf or vampire lord reads as one while transformed.
        if (const auto* race = actor->GetRace(); race && race->GetName() && *race->GetName()) {
            look["race"] = Text::limit(Text::from(race->GetName()), MAX_RACE_BYTES);
        }
        if (const auto* base = actor->GetActorBase()) {
            look["sex"] = base->GetSex() == RE::SEX::kFemale ? "female" : "male";
        }
        // A physical hold is independent of equipment and of permission to transfer the object.
        if (const auto grabbed = PlayerGrab::items()) {
            auto& hands = look["grabbed"] = nlohmann::json::object();
            for (const auto& item : *grabbed) {
                hands[item.hand] = item.name;
            }
        }
        if (auto items = equipped(actor); !items.empty()) {
            look["equipped"] = std::move(items);
        }
        if (const auto reading = ActorActivity::read(actor)) {
            if (reading->weaponDrawn) {
                look["weapon_drawn"] = true;
            }
            if (reading->sneaking) {
                look["sneaking"] = true;
            }
            if (reading->inCombat) {
                look["in_combat"] = true;
            }
        }
        return look.empty() ? nlohmann::json(nullptr) : look;
    }

    nlohmann::json SceneObservation::equipped(RE::Actor* argActor) {
        nlohmann::json items = nlohmann::json::array();
        for (auto& item : VisibleGear::read(argActor)) {
            items.push_back({{"name", std::move(item.name)}, {"slot", item.slot}});
        }
        return items;
    }

    nlohmann::json SceneObservation::actors() {
        // The same scan a direct line makes, so both describe the scene the same way, then trimmed.
        auto scan = DialogueRequests::actorsAround(nullptr, 0, true);
        keepNearest(scan["present"], MAX_PRESENT);
        auto& companions = scan["companions"];
        while (companions.size() > MAX_COMPANIONS) {
            companions.erase(companions.size() - 1);
        }
        return scan;
    }
}
