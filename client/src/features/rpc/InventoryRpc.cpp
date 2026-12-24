// actor.inventory.get. See InventoryRpc.h.

#include "features/rpc/InventoryRpc.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/ActorInventory.h"
#include "skyrim/ActorSkills.h"
#include "skyrim/QuestJournal.h"

#include <array>

namespace chim {
    void InventoryRpc::install() {
        // Inventories are engine data, so the call runs on the game thread.
        RpcDispatcher::get().add(METHOD, RpcDispatcher::Thread::Game, getInventory);
        RpcDispatcher::get().add("player.summary.get", RpcDispatcher::Thread::BoundGame, getPlayerSummary);
    }

    RpcOutcome InventoryRpc::getInventory(const nlohmann::json& argParams) {
        // The plugin form is the normal one; rid exists for references created while the game runs.
        const auto plugin = argParams.value("plugin", nlohmann::json());
        const auto refid = argParams.value("refid", nlohmann::json());
        const auto rid = argParams.value("rid", nlohmann::json());
        RE::Actor* actor = nullptr;
        if (plugin.is_string() && refid.is_string()) {
            const auto localFormId = ReferenceResolver::parseRid(refid.get<std::string>());
            if (!localFormId) {
                return RpcOutcome::failure("bad_params", "refid must be 1 to 8 hexadecimal digits.");
            }
            actor = ReferenceResolver::findActor(plugin.get<std::string>(), *localFormId);
        } else if (rid.is_string()) {
            const auto formId = ReferenceResolver::parseRid(rid.get<std::string>());
            if (!formId) {
                return RpcOutcome::failure("bad_params", "rid must be 1 to 8 hexadecimal digits.");
            }
            actor = ReferenceResolver::findActor(*formId);
        } else {
            return RpcOutcome::failure("bad_params", "plugin and refid, or rid, are required.");
        }
        if (!actor) {
            return RpcOutcome::failure("actor_not_found", "No loaded actor matches the reference.");
        }

        auto result = ActorInventory::toJson(ActorInventory::read(actor));
        result["actor"] = {{"rid", ReferenceResolver::toRid(actor->GetFormID())}, {"name", Text::from(actor->GetDisplayFullName())}};
        return RpcOutcome::success(std::move(result));
    }

    RpcOutcome InventoryRpc::getPlayerSummary(const nlohmann::json& argParams) {
        constexpr std::array FIELDS = {"playthrough_id", "session_id", "request_id"};
        if (!argParams.is_object() || argParams.size() != FIELDS.size()) {
            return RpcOutcome::failure("bad_params", "A playthrough, load session and request ID are required.");
        }
        for (const auto field : FIELDS) {
            const auto value = argParams.find(field);
            if (value == argParams.end() || !value->is_string() || !Uuid::isValid(value->get_ref<const std::string&>())) {
                return RpcOutcome::failure("bad_params", "Player summary IDs must be lowercase UUIDs.");
            }
        }

        const auto session = LoadEpoch::sessionOf(LoadEpoch::ready());
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!session || !player || !ActorCondition::onMainThread() || !player->GetParentCell()) {
            return RpcOutcome::failure("not_in_game", "No game session is ready.");
        }
        if (argParams.at("playthrough_id") != session->playthroughId || argParams.at("session_id") != session->sessionId) {
            return RpcOutcome::failure("session_mismatch", "The call names another playthrough or load session.");
        }

        nlohmann::json result = argParams;
        const auto name = Text::limit(Text::from(player->GetDisplayFullName()), 256);
        result["name"] = QuestJournal::isPlainText(name, 256) ? name : "";
        auto inventory = ActorInventory::read(player);
        const auto gold = inventory.truncated ? nlohmann::json(nullptr) : nlohmann::json(inventory.gold);
        nlohmann::json items = nlohmann::json::array();
        for (const auto& item : inventory.items) {
            const auto itemName = Text::limit(item.name, 160);
            if (!QuestJournal::isPlainText(itemName, 160)) {
                inventory.truncated = true;
                continue;
            }
            items.push_back({{"name", itemName}, {"count", item.count}, {"equipped", item.equipped}});
        }
        result["inventory"] = {{"items", std::move(items)}, {"gold", gold}, {"truncated", inventory.truncated}};

        auto stats = nlohmann::json::object();
        if (const auto level = ActorCondition::readLevel(player)) {
            stats["level"] = *level;
        }
        const auto condition = ActorCondition::read(player, true);
        const auto addMeter = [&stats](const char* argKey, const std::optional<ConditionValue>& argValue) {
            if (argValue && argValue->current >= -1000000 && argValue->current <= 1000000 && argValue->maximum <= 1000000) {
                stats[argKey] = {{"current", argValue->current}, {"maximum", argValue->maximum}};
            }
        };
        addMeter("health", condition.health);
        addMeter("stamina", condition.stamina);
        addMeter("magicka", condition.magicka);
        result["stats"] = std::move(stats);

        auto skills = nlohmann::json::array();
        if (const auto reading = ActorSkills::read(player, player->GetFormID(), true)) {
            const auto skillValue = [](const std::optional<float>& argValue) -> nlohmann::json {
                return argValue && *argValue >= -100000 && *argValue <= 100000 ? nlohmann::json(*argValue) : nlohmann::json(nullptr);
            };
            for (const auto& skill : reading->skills) {
                skills.push_back({{"name", skill.name}, {"base", skillValue(skill.base)}, {"current", skillValue(skill.current)}});
            }
        }
        result["skills"] = std::move(skills);

        if (!LoadEpoch::matches(*session)) {
            return RpcOutcome::failure("session_mismatch", "The load session changed while the player was read.");
        }
        auto outcome = RpcOutcome::success(std::move(result));
        outcome.canSend = [session = *session] { return LoadEpoch::matches(session); };
        return outcome;
    }
}
