// The equipped gear of the NPC a direct player line is addressed to, sent with that line as
// dialogue_target_equipment. The NPC is the one the line was already routed to, named by its exact RID;
// no name, roster or other actor is ever used to choose it. Items are read with NearbyEquippedItems and
// sent as it returns them ({name, base_rid, base_plugin}), with no slot or body coverage added.
//
// A server that does not know the field would keep it, so it is read and sent only while the current
// connection's health answer carries server.capabilities.dialogue_target_equipment as exactly JSON true
// (ServerHandshake::dialogueTargetEquipmentGeneration). That generation, the load and the line's own
// stamps (owner RID, session, chain, gamets, gametm) are kept with the queued request and checked again
// on the API worker right before it is written; any change removes only this field, and the line is
// still sent. No engine pointer is kept and no item is logged.
#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    // Builds and guards the dialogue_target_equipment field of one direct dialogue.request.
    class DialogueTargetEquipment {
    public:
        // The request field and the size bound of its compact JSON. This bound is this field's own: the
        // server allows 16384 bytes of its encoding, which may double the text, so half of that minus a
        // margin always fits. It equals nearby_equipped_items' bound by that same reasoning, not by sharing
        // it, so either may change alone. Rows that do not fit are left out whole. Plugin names longer
        // than a file name are left out too.
        static constexpr auto FIELD = "dialogue_target_equipment";
        static constexpr std::size_t MAX_JSON_BYTES = 8000;
        static constexpr std::size_t MAX_PLUGIN_BYTES = 255;

        // The line a sample belongs to, copied when the line is built and kept with the queued request.
        // ownerRid is the RID the line is routed to; generation is the capability answer read for it.
        struct Turn {
            LoadSession   session;
            std::string   ownerRid;
            std::string   chainId;
            std::int64_t  gamets = 0;
            std::int64_t  gametm = 0;
            std::uint64_t generation = 0;
        };

        // Game thread: reads the equipped items of argListener, the actor the direct line in argBody is
        // routed to, and adds FIELD to argBody. argListenerRef must be that actor's form and the line's
        // listener_rid, and argSession, argChainId, argGamets and argGametm the stamps already in argBody.
        // Returns the turn the pre-send check needs, or nothing when the field was not added: no
        // capability, another thread, the player as target, a changed load or actor, a line that does not
        // match, or no item.
        // argListener is borrowed for this call only.
        static std::optional<Turn> attach(nlohmann::json& argBody, RE::Actor* argListener, RE::FormID argListenerRef,
            const LoadSession& argSession, const std::string& argChainId, std::int64_t argGamets, std::int64_t argGametm);

        // API worker, right before argBody is written: removes FIELD unless the capability generation,
        // the load and every stamp of argTurn still hold for argBody. Never touches game objects and
        // never throws on an unexpected body, so the rest of the line is always sent.
        static void prepare(nlohmann::json& argBody, const Turn& argTurn);

    private:
        // True when argBody is still the original direct player line argTurn was captured for: the same
        // request type, player speaker, routing to a non-player owner, input mode, playthrough and stamps.
        static bool belongsTo(const nlohmann::json& argBody, const Turn& argTurn);

        // True when argObject is an object whose session_id, chain_id, gamets and gametm are argTurn's.
        static bool stampsMatch(const nlohmann::json& argObject, const Turn& argTurn);
    };
}
