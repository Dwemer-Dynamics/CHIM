// Game calls for Background Life conversations between NPCs. "bgl.nearby.get" lists the people near a
// roster NPC, so the server can let it talk to one of them: the same interior cell, or the same
// worldspace within a radius outdoors. It reads every actor the game keeps a process for, the low and
// middle process lists included, so it also works far from the player, where Background Life acts.
// "bgl.npc.register" registers one of those people with CHIM the usual way (npc.add), at any distance,
// so the conversation can reach its memories. "bgl.actor.find" finds actors by display name anywhere in the
// game, so the server can ask for the position of someone it knows only by name (Background Life's find).
// Game thread only. The design is in docs/design/bgl-conversations.md.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <cstddef>

namespace chim {
    // Registers and answers bgl.nearby.get and bgl.npc.register.
    class BglNearbyRpc {
    public:
        static constexpr auto NEARBY_METHOD = "bgl.nearby.get";
        static constexpr auto REGISTER_METHOD = "bgl.npc.register";
        static constexpr auto FIND_METHOD = "bgl.actor.find";
        // Actors one bgl.actor.find answer lists when the call names no limit, and the most it may ask for.
        static constexpr std::size_t DEFAULT_FIND_LIMIT = 5;
        static constexpr std::size_t MAX_FIND_LIMIT = 20;
        // Longest name bgl.actor.find accepts.
        static constexpr std::size_t MAX_FIND_NAME = 255;
        // Radius outdoors, in game units, when the call names none, and the largest one accepted.
        static constexpr float DEFAULT_RADIUS = 4800.0f;
        static constexpr float MAX_RADIUS = 16384.0f;
        // People one answer lists when the call names no limit, and the most it may ask for.
        static constexpr std::size_t DEFAULT_LIMIT = 20;
        static constexpr std::size_t MAX_LIMIT = 40;
        // Actors read at most from all the process lists together, so a crowded world stays cheap.
        static constexpr std::size_t MAX_ACTORS_SCANNED = 2048;

        // Registers both methods with RpcDispatcher. Called once from the plugin entry point.
        static void install();

    private:
        // params {actor, radius?, limit?}: answers where the actor is and the people near it, nearest
        // first. Errors: bad_params, actor_not_found, no_cell.
        static RpcOutcome getNearby(const nlohmann::json& argParams);

        // params {name, limit?}: the actor references whose display name equals argName, ignoring ASCII case and
        // outer spaces, loaded ones first, then by FormID. Errors: bad_params.
        static RpcOutcome findActors(const nlohmann::json& argParams);

        // params {actor}: queues npc.add for the actor when CHIM manages that kind of actor. Answers
        // {queued, reason?}. Errors: bad_params, actor_not_found.
        static RpcOutcome registerNpc(const nlohmann::json& argParams);
    };
}
