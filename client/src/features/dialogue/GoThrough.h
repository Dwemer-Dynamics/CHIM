// Go through: on a direct line the plugin lists the load doors near the answering NPC (go_through_targets): house
// doors, trapdoors, cave mouths, city gates and the exits of the interior it stands in. The NPC may be offered
// go_through, and the dialogue.action names one of those references. Whatever CHIM order the NPC held ends, a
// Background Life slot walks it to the other side (BglDrive::startLocal) and keeps it there. The NPC does not need
// Background Life. The outcome is one action receipt. Nothing is saved. See docs/design/dialogue-actions.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/ActionReceipts.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Offers the ways in and out near the answering NPC on a direct line and sends it through the chosen one.
    class GoThrough {
    public:
        // Health capability and the integer flag on a direct player line.
        static constexpr auto CAPABILITY = "go_through";
        // The request list [{rid, name, distance}] naming the offered references.
        static constexpr auto TARGETS = "go_through_targets";
        // dialogue.action name and its result object {entrance_rid}.
        static constexpr auto ACTION = "go_through";
        static constexpr auto RESULT_FIELD = "go_through";
        // The answering NPC must be this close to the player for the line to offer it, in game units.
        static constexpr float CANDIDATE_RANGE = 2048.0f;
        // How far from the NPC an entrance may be, in game units. The server refuses a farther one.
        static constexpr float ENTRANCE_RANGE = 4096.0f;
        // The NPC is through once it is this close to the door on the other side, in that door's cell or worldspace.
        static constexpr float THROUGH_DISTANCE = 1024.0f;
        // The most entrances one line lists. The server refuses a longer list.
        static constexpr std::size_t MAX_TARGETS = 12;
        // How long the NPC may take to get to the other side.
        static constexpr auto WALK_LIMIT = std::chrono::seconds(90);
        // How long an NPC that does not follow the player stays on the other side, in game hours. A player follower
        // stays until another order.
        static constexpr float HOLD_HOURS = 4.0f;

        // The one GoThrough of the plugin.
        static GoThrough& get();

        // Game thread, when a direct line is sent. Fills argTargets and returns true when the line may carry the flag.
        bool offer(RE::Actor& argActor, const LoadSession& argSession, const std::string& argChainId, std::uint64_t argConnection,
            nlohmann::json& argTargets);

        // Game thread. A direct line moved on: an offer that is not this line is dropped. An NPC already walking goes on.
        void noteDirectLine(const std::string& argChainId, std::optional<std::uint64_t> argConnection);

        // Any thread. The direct line was not queued, so its offer must not accept an action.
        void withdrawOffer(const std::string& argChainId);

        // API worker. A dialogue.action whose result.go_through is exactly {entrance_rid}. argReceipt is set only
        // when that message asked for an outcome report.
        void onAction(std::int64_t argMessageId, const LoadSession& argSession, const nlohmann::json& argPayload,
            std::optional<ActionReceipt> argReceipt);

        // Game thread, from the player update. Notices the crossing, the time limits and a slot taken by another order.
        void onPlayerUpdate();

        // Game thread. The NPC died, entered bleedout or entered combat. A walk ends; a stay goes on after combat.
        void onActorLost(RE::FormID argActorId);

        // Any thread. A load or a new game drops the offer and every walk and stay.
        void clear();

    private:
        // One offered entrance: the door on the NPC's side and the door it leads to.
        struct Entrance {
            RE::FormID doorId = 0;
            RE::FormID farDoorId = 0;
            std::string rid;
            std::string name;
        };

        // The direct line that carried the flag, and the entrances it offered.
        struct Offer {
            LoadSession session;
            std::string chainId;
            std::string ownerRid;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            std::uint64_t connection = 0;
            std::vector<Entrance> entrances;
            std::optional<std::int64_t> acceptedMessageId;
        };

        // One accepted entrance, from the action message until the NPC is let go.
        struct Run {
            std::int64_t messageId = 0;
            LoadSession session;
            RE::FormID actorId = 0;
            std::uint32_t nativeHandle = 0;
            std::int64_t characterId = 0;
            Entrance entrance;
            std::optional<ActionReceipt> receipt;
            std::chrono::steady_clock::time_point deadline;
            // Set once it is on the other side: the game hour at which it is let go, or below zero for no limit.
            bool crossed = false;
            float holdUntil = -1.0f;
        };

        GoThrough() = default;

        // Game thread. The managed, living NPC not in combat, or nothing. argCharacterId 0 accepts the registered
        // character. argHandle receives the actor's native handle.
        static std::optional<std::int64_t> gate(RE::Actor& argActor, const LoadSession& argSession, std::int64_t argCharacterId,
            std::uint32_t& argHandle);

        // Game thread. True when argActor stands where argEntrance leads.
        static bool isThrough(RE::Actor& argActor, const Entrance& argEntrance);

        // Game thread. Rechecks the NPC and the entrance, then takes the slot.
        void start(Run argRun);

        // Logs the walk's outcome and posts its receipt once.
        static void finish(Run& argRun, const char* argReason);

        std::mutex mutex;
        std::string activeChain;
        std::optional<std::uint64_t> activeConnection;
        std::optional<Offer> capturedOffer;
        std::vector<Run> runs;
        std::chrono::steady_clock::time_point nextCheck;
    };
}
