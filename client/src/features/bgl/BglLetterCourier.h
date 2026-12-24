// The courier that collects the letters the player writes to Background Life NPCs. The server asks
// with "bgl.letter.collect" for every letter waiting, and repeats the call with the same request_id
// until it answers collected or failed. One trip takes all the letters it names and their fee.
//
// The courier is a copy of the vanilla courier (the actor of the "Courier" alias of Skyrim.esm's
// WICourier quest), renamed with the name the server sends. CHIM_Helpers.LetterCourierTrip places
// it out of the way behind the player, walks it up, and on arrival chim.dll takes the fee from the
// player's gold (as much of it as the player has, as the old courier did); then it walks off and
// fades away. Without that courier actor, or when the helper cannot be queued, the fee is taken at
// once with a notice and no actor. A trip is remembered by its load session and request_id, so a
// repeated call gets the first answer instead of charging twice. The design is in
// docs/design/bgl-letters.md.

#pragma once

#include "features/rpc/RpcDispatcher.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <mutex>
#include <string>
#include <vector>

namespace chim {
    // Registers and answers bgl.letter.collect, and owns the courier trips.
    class BglLetterCourier {
    public:
        static constexpr auto COLLECT_METHOD = "bgl.letter.collect";
        // Skyrim.esm's WICourier quest, whose "Courier" alias holds the vanilla courier.
        static constexpr RE::FormID COURIER_QUEST = 0x39F82;
        // Most letters one trip carries, and the longest texts a call may send.
        static constexpr std::size_t MAX_LETTERS = 20;
        static constexpr std::size_t MAX_ID = 64;
        static constexpr std::size_t MAX_NAME = 120;
        // Most gold one trip may ask, which is far above any fee the server allows.
        static constexpr std::int64_t MAX_FEE = 1'000'000;
        // Trips remembered for repeated calls; the oldest are forgotten first.
        static constexpr std::size_t REMEMBERED_TRIPS = 64;
        // How far behind the player the courier appears, outdoors and indoors, in game units.
        static constexpr float SPAWN_DISTANCE_OUTSIDE = 1500.0f;
        static constexpr float SPAWN_DISTANCE_INSIDE = 600.0f;
        // A walking trip that has not ended after this long is failed, so a helper lost to a load or
        // a stuck courier never keeps the letters waiting. The helper itself gives up after 90 seconds.
        static constexpr auto WALK_LIMIT = std::chrono::seconds(150);

        // The one instance for the process.
        static BglLetterCourier& get();

        // Registers bgl.letter.collect with RpcDispatcher. Called once from the plugin entry point.
        static void install();

        // Any thread (CHIM_Functions.letterCourierCurrent): true while argToken is a trip whose courier
        // is still walking to the player in the load being played.
        bool isWalking(const std::string& argToken);

        // Game thread (CHIM_Functions.letterCourierArrived): the courier reached the player. Takes the
        // fee into the courier's inventory and answers the trip collected. False when the trip is no
        // longer walking, so the helper sends the courier away without a word.
        bool onArrived(RE::Actor* argCourier, const std::string& argToken);

        // Any thread (CHIM_Functions.letterCourierFailed): the courier could not appear or could not reach
        // the player. The trip is failed and the server sends the letters without the fee.
        void onFailed(const std::string& argToken, const std::string& argReason);

    private:
        // One trip and its answer, kept for the calls that repeat its request_id in the same load.
        struct Trip {
            std::string sessionId;
            std::string requestId;
            // The token the Papyrus helper carries; empty for a trip with no walking courier.
            std::string token;
            std::string courierName;
            std::string state;
            std::vector<std::int64_t> letterIds;
            std::int64_t fee = 0;
            std::int64_t charged = 0;
            std::chrono::steady_clock::time_point started;
        };

        BglLetterCourier() = default;

        // params {playthrough_id, session_id, request_id, courier_name, player_name, fee, letters}:
        // answers the same scope with state pending, collected or failed and the letter_ids collected.
        // Errors: bad_params, wrong_session.
        static RpcOutcome collect(const nlohmann::json& argParams);

        // Game thread. Starts a new trip: sends the courier, or charges at once when there is none.
        // Answers pending, with nothing remembered, while the player cannot meet a courier now.
        Trip startTrip(Trip argTrip);

        // Game thread. Takes as much of argTrip's fee as the player carries, into argCourier when there
        // is one, shows the notice and marks the trip collected.
        void charge(Trip& argTrip, RE::Actor* argCourier);

        // The vanilla courier's actor base, read from the WICourier quest's "Courier" alias, or null.
        static RE::TESNPC* courierBase();

        // The trip with this session and request_id, or with this token, or nullptr. Under tripsMutex.
        Trip* findTrip(const std::string& argSessionId, const std::string& argRequestId);
        Trip* findToken(const std::string& argToken);

        // Keeps argTrip, forgetting the oldest when the list is full. Under tripsMutex.
        void remember(Trip argTrip);

        // The Papyrus helper reads trips from its own thread, so every access holds this lock.
        std::mutex tripsMutex;
        std::deque<Trip> trips;
        std::uint64_t nextToken = 1;
    };
}
