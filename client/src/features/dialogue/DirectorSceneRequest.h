// Sends one multi-actor Director scene and admits the checked plan into DirectorScenePlayback.
// One-actor Director instructions and scene notes stay on their own routes. Each spoken line is
// requested on its own after the plan is admitted, and the next line is not requested until that
// line has been handed to the speaker.

#pragma once

#include "core/LoadEpoch.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // The scene route used when the player has selected a group and this connection advertises it.
    class DirectorSceneRequest {
    public:
        static constexpr auto REQUEST_PATH = "/api/v1/dialogue/director-scene";
        static constexpr auto LINE_PATH = "/api/v1/dialogue/director-scene/line";
        static constexpr auto REQUEST_TYPE = "dialogue.director.scene";
        static constexpr auto LINE_TYPE = "dialogue.director.scene.line";
        static constexpr auto PLAN_SCHEMA = "chim.director_scene.plan.v1";
        static constexpr std::size_t MAX_ACTORS = 6;
        static constexpr std::size_t MIN_ACTORS = 2;

        // Installs the playback callbacks. Call once after the playback worker has started.
        static void install();
        static void startMultichat();

        // Game thread. True when this connection's director_scene capability is current and the
        // player has explicitly selected at least two eligible group members.
        static bool eligible(const LoadSession& argSession);

        // Game thread. Queues the scene request for argText. False when nothing was queued.
        static bool send(const std::string& argText, const LoadSession& argSession);

        // One NPC of an automatic scene the server offered for a director moment, frozen on the game thread.
        struct MomentActor {
            RE::FormID    formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string   rid;
            std::int64_t  characterId = 0;
        };

        // A plugin can refer to its stored direction and actors by moment ID.
        static bool sendMoment(const std::string& argMomentId, const std::vector<MomentActor>& argRoster, const LoadSession& argSession);
        // Includes pending explicit and plugin requests.
        static bool channelReserved(std::size_t argChannel);
        // Only the exact chain that reserved this actor can present its voice.
        static bool reservedForScene(const std::string& argRid, const std::string& argExceptChain = {});

        // API worker. The fetched dialogue.director.scene payload for argMessageId.
        static void onPlan(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload);

        // API worker. A queued dialogue.director.scene.line payload, when the line was not in the POST answer.
        static void onLine(std::int64_t argMessageId, std::uint64_t argOriginEpoch, const nlohmann::json& argPayload);

        // Any thread. Drops a scene request that has not been admitted and unblocks a line wait.
        static void cancel();

        // True when a second Director instruction should preserve the existing cast.
        static bool hasConcurrentScene();
        static void yieldSharedQueue();
        // Free the slot after the last completed turn.
        static void finish(const std::string& argChainId);
        // Retire only the failed scene on both peers.
        static void abort(const std::string& argChainId, bool argNotifyServer = true);

        // One actor frozen on the roster for follow_actor or inspect. followConnection is set for follow_actor.
        struct FrozenTarget {
            RE::FormID    formId = 0;
            std::uint32_t nativeHandle = 0;
            std::string   rid;
            std::string   name;
            bool          player = false;
            bool          dead = false;
            int           distance = 0;
            std::uint64_t followConnection = 0;
        };

        // Any thread. The roster row this scene captured for argAction and argTargetRid.
        // Inspect also requires argTargetName. Nothing once the scene is gone or the row was not sent.
        static std::optional<FrozenTarget> frozenTarget(const std::string& argChainId, RE::FormID argActorId, const std::string& argAction,
            const std::string& argTargetRid, const std::string& argTargetName);
    };
}
