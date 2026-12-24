// Reads the addressed NPC's equipped items for a direct player line and removes them again before
// sending when that line, its load or the server's capability answer has changed. See
// DialogueTargetEquipment.h.
#include "features/dialogue/DialogueTargetEquipment.h"

#include "features/connection/ServerHandshake.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/NearbyEquippedItems.h"

#include <string_view>

namespace chim {
    namespace {
        // The player's FormID: the only speaker of a direct player line, and never its addressed NPC.
        constexpr RE::FormID PLAYER_FORM_ID = 0x14;

        // True when argObject holds argKey with exactly argExpected. Never throws, whatever argObject is.
        bool hasValue(const nlohmann::json& argObject, const char* argKey, const nlohmann::json& argExpected) {
            if (!argObject.is_object()) {
                return false;
            }
            const auto found = argObject.find(argKey);
            return found != argObject.end() && *found == argExpected;
        }

        // Size of argValue as compact JSON, as the request is written.
        std::size_t compactSize(const nlohmann::json& argValue) {
            return argValue.dump().size();
        }
    }

    std::optional<DialogueTargetEquipment::Turn> DialogueTargetEquipment::attach(nlohmann::json& argBody, RE::Actor* argListener,
        RE::FormID argListenerRef, const LoadSession& argSession, const std::string& argChainId, std::int64_t argGamets,
        std::int64_t argGametm) {
        // Nothing is read unless the current server has confirmed the field, on the game thread, in the
        // load the line was made for, for the very actor the line is routed to. The player is never sampled.
        if (argListenerRef == 0 || argListenerRef == PLAYER_FORM_ID) {
            return std::nullopt;
        }
        const auto generation = ServerHandshake::get().dialogueTargetEquipmentGeneration();
        if (!generation || !ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || !argListener ||
            argListener->GetFormID() != argListenerRef ||
            RE::TESForm::LookupByID<RE::Actor>(argListenerRef) != argListener) {
            return std::nullopt;
        }
        Turn turn{argSession, ReferenceResolver::toRid(argListenerRef), argChainId, argGamets, argGametm, *generation};
        if (!belongsTo(argBody, turn)) {
            spdlog::info("dialogue_target_equipment_dropped reason=request_mismatch");
            return std::nullopt;
        }

        const auto reading = NearbyEquippedItems::read(argListener, argListenerRef);

        // The read is kept only if the thread, load, actor and capability answer are still the same.
        if (!ActorCondition::onMainThread() || !LoadEpoch::matches(argSession) || argListener->GetFormID() != argListenerRef ||
            ServerHandshake::get().dialogueTargetEquipmentGeneration() != generation) {
            spdlog::info("dialogue_target_equipment_dropped reason=changed_during_read");
            return std::nullopt;
        }
        if (!reading || reading->empty()) {
            return std::nullopt;
        }
        nlohmann::json field = {{"owner_rid", turn.ownerRid}, {"session_id", argSession.sessionId}, {"chain_id", argChainId},
            {"gamets", argGamets}, {"gametm", argGametm}, {"items", nlohmann::json::array()}};
        auto& items = field["items"];
        std::size_t bytes = 0;
        try {
            // The stamps are generated text, but a stamp that is not valid UTF-8 drops the field, not the line.
            bytes = compactSize(field);
        } catch (const nlohmann::json::type_error&) {
            spdlog::info("dialogue_target_equipment_dropped reason=stamp_not_encodable");
            return std::nullopt;
        }
        if (bytes > MAX_JSON_BYTES) {
            return std::nullopt;
        }
        for (const auto& item : *reading) {
            if (item.plugin.size() > MAX_PLUGIN_BYTES) {
                continue;
            }
            nlohmann::json entry = {{"name", item.name}, {"base_rid", ReferenceResolver::toRid(item.baseId)}, {"base_plugin", item.plugin}};
            std::size_t entryBytes = 0;
            try {
                // The strict dump refuses game text that is not valid UTF-8; such an item cannot be named.
                entryBytes = compactSize(entry) + (items.empty() ? 0 : 1);
            } catch (const nlohmann::json::type_error&) {
                continue;
            }
            if (bytes + entryBytes > MAX_JSON_BYTES) {
                continue;
            }
            bytes += entryBytes;
            items.push_back(std::move(entry));
        }
        // An empty sample is left out, so absence never reads as wearing nothing.
        if (items.empty()) {
            return std::nullopt;
        }
        argBody[FIELD] = std::move(field);
        return turn;
    }

    void DialogueTargetEquipment::prepare(nlohmann::json& argBody, const Turn& argTurn) {
        // Only this field is removed; the line itself always goes out. The checks are ordered so the
        // log names the first reason found.
        if (!argBody.is_object() || !argBody.contains(FIELD)) {
            return;
        }
        const char* reason = nullptr;
        if (ServerHandshake::get().dialogueTargetEquipmentGeneration() != argTurn.generation) {
            reason = "server_capability_changed";
        } else if (!LoadEpoch::matches(argTurn.session)) {
            reason = "load_changed";
        } else if (!belongsTo(argBody, argTurn)) {
            reason = "request_changed";
        } else {
            const auto& field = argBody[FIELD];
            const auto items = field.is_object() ? field.find("items") : field.end();
            if (!hasValue(field, "owner_rid", argTurn.ownerRid) || !stampsMatch(field, argTurn) || items == field.end() ||
                !items->is_array() || items->empty()) {
                reason = "field_changed";
            }
        }
        if (reason) {
            argBody.erase(FIELD);
            spdlog::info("dialogue_target_equipment_dropped reason={}", reason);
        }
    }

    bool DialogueTargetEquipment::belongsTo(const nlohmann::json& argBody, const Turn& argTurn) {
        // An original typed or spoken line of the player routed directly to argTurn.ownerRid, never the
        // player, in argTurn's load and turn.
        const auto playerRid = ReferenceResolver::toRid(PLAYER_FORM_ID);
        if (!hasValue(argBody, "type", "dialogue.request") || !hasValue(argBody, "playthrough_id", argTurn.session.playthroughId) ||
            !stampsMatch(argBody, argTurn) || argTurn.ownerRid.empty() || argTurn.ownerRid == playerRid) {
            return false;
        }
        const auto routing = argBody.find("routing");
        const auto dialogue = argBody.find("dialogue");
        if (routing == argBody.end() || dialogue == argBody.end() || !hasValue(*routing, "target_mode", "direct") ||
            !hasValue(*routing, "listener_rid", argTurn.ownerRid) || !hasValue(*dialogue, "speaker_rid", playerRid)) {
            return false;
        }
        return hasValue(*dialogue, "input_mode", "standard") || hasValue(*dialogue, "input_mode", "voice");
    }

    bool DialogueTargetEquipment::stampsMatch(const nlohmann::json& argObject, const Turn& argTurn) {
        // An empty session or chain never matches, so a line without stamps cannot carry the field.
        return !argTurn.session.sessionId.empty() && !argTurn.chainId.empty() &&
               hasValue(argObject, "session_id", argTurn.session.sessionId) && hasValue(argObject, "chain_id", argTurn.chainId) &&
               hasValue(argObject, "gamets", argTurn.gamets) && hasValue(argObject, "gametm", argTurn.gametm);
    }
}
