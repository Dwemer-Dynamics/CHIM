// Scene actions keep the actor, scene and line they were admitted with. They do not replace the
// single offer a direct line records. Each executor still applies its own eligibility check, and a
// receipt is posted only when that executor already has one for this action. An action that
// advertises a handshake capability keeps the generation from that advertisement.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/DirectorScenePlayback.h"

#include <nlohmann/json.hpp>

#include <cstdint>
#include <mutex>
#include <string>
#include <unordered_map>
#include <vector>

namespace chim {
    // The actions a checked Director scene may run, bound per actor and line.
    class DirectorSceneActions {
    public:
        // One runtime permission a scene action uses instead of the direct-line offer.
        struct SceneTicket {
            std::string   sceneId;
            std::string   chainId;
            std::uint32_t lineIndex = 0;
            std::string   action;
            LoadSession   session;
            RE::FormID    actorId = 0;
            std::int64_t  characterId = 0;
            // Socket epoch captured with the scene. Handshake generations are stored on offerGeneration.
            std::uint64_t connection = 0;
            // Handshake generation read when this action was advertised. Zero for every other action.
            // Dispatch passes this stored value through.
            std::uint64_t offerGeneration = 0;
            // The plan's rent_room fee. Zero for every other action.
            std::int32_t costGold = 0;
        };

        // True when this action's executor compares the handshake generation captured with its advertised offer.
        static bool requiresOfferGeneration(const std::string& argAction);

        // Game thread. The integer flags this actor may send on the scene roster, and the action
        // names those flags allow. cast_spell is not one of them yet; a later slice has to add it.
        // argChainId is the scene chain a room capture is stored under.
        // Each advertised action that requires an offer generation records that exact value.
        // An empty offers object means the actor can still stand in the scene.
        static nlohmann::json offersFor(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId,
            std::vector<std::string>& argActions, std::unordered_map<std::string, std::uint64_t>& argOfferGenerations);

        // Any thread. Remembers the plan's actions. argConnection is the socket epoch captured with
        // the scene. Each action keeps the offer generation already stored on the plan. A later
        // prepare accepts only one of these.
        static void arm(const DirectorScenePlan& argPlan, std::int64_t argMessageId, std::uint64_t argConnection);

        // Any thread. Drops remembered actions and the tickets that let a scene action pass a chain check.
        static void disarm(const std::string& argChainId = {});

        // Playback worker. Hands one admitted action to its executor after the exact line has played.
        // True when that executor accepted the handoff. It does not wait for the action to finish.
        static bool prepare(const DirectorSceneWitness& argWitness, const DirectorSceneLine& argLine, const DirectorSceneAction& argAction);

        // Any thread. True when a scene ticket still names this actor, chain, character and load.
        // Direct-line offers are not consulted.
        static bool holds(const std::string& argChainId, std::uint64_t argConnection, RE::FormID argActorId, std::int64_t argCharacterId,
            const LoadSession& argSession);

        // Any thread. True when this exact remembered ticket is still present. A normal scene end
        // leaves it. abort, cancel and a new arm remove it. Takes only this class's mutex.
        static bool holdsExact(const SceneTicket& argTicket);

        // Called by an executor once its own eligibility check has passed, before it starts the action.
        static void remember(SceneTicket argTicket);

    private:
        struct Armed {
            SceneTicket ticket;
            std::int64_t messageId = 0;
            bool started = false;
        };

        static std::mutex mutex;
        static std::vector<Armed> armed;
        static std::vector<SceneTicket> tickets;
    };
}
