// One already confirmed carriage or ferry fare. The later controller confirms the price and finishes
// the closing reply, then asks this class to dispatch. Confirmation, speech, menus and fee configuration
// stay there. This class freezes the driver, the destination marker and the Gold001 stacks, and
// queues one CHIM_Helpers.HireCarriageTravel(driver, destination, token). The helper must call
// CHIM_Functions.beginHireCarriageTravel and, only when that returns true, Game.FastTravel once.
// Ferry uses that same helper and the same one-trip gate. This file never calls Game.FastTravel.
// Gold is taken at most once, and only after a FastTravelEnd in the same save proves the arrival.
// A fare below 1 gold is refused. One trip is open at a time. Nothing is written to the save.
// There is no deposit, refund or second charge.

#pragma once

#include "core/LoadEpoch.h"
#include "features/trading/CarriageDestinations.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <functional>
#include <memory>
#include <mutex>
#include <string>

namespace chim {
    // Which confirmed ride this fare is. CARRIAGE is the default and keeps the stock trip.
    enum class RideKind : std::uint8_t { CARRIAGE, FERRY };

    // The fare the controller has already confirmed. Handles are the exact actor and, when dispatch
    // resolves the destination, the marker the carriage or ferry reader returns for destination.
    struct ConfirmedFare {
        LoadSession session;
        // CARRIAGE unless the controller confirmed a ferry. The trip freezes this value.
        RideKind kind = RideKind::CARRIAGE;
        // The negotiated connection generation captured with the confirmation.
        std::uint64_t connection = 0;
        RE::ObjectRefHandle driver;
        RE::FormID driverId = 0;
        std::uint32_t driverNative = 0;
        // Exact English name the ride's resolver accepts, such as "Shor's Stone" or "Giant's Tooth".
        std::string destination;
        // Gold to take after a proven arrival. Below 1 is refused, including a zero fare.
        std::int32_t costGold = 0;
        CarriageDestinations::Destination marker;
    };

    // Queues one helper trip and settles it. Independent of the confirmation UI.
    class CarriageTravel {
    public:
        // APPLIED is the proven arrival and one exact takeGold. UNPAID is a proven arrival whose gold
        // was not taken. UNKNOWN did not prove the arrival, or could not prove the gold result.
        enum class Result : std::uint8_t { APPLIED, UNPAID, REFUSED, CANCELLED, UNKNOWN };

        // Called once on the game thread when the trip settles. It may run before dispatch returns.
        using Completion = std::function<void(Result)>;

        // How long the helper and the travel end may take. A trip still open after this does not pay.
        static constexpr auto PROOF_WAIT = std::chrono::seconds(90);
        // The player must start farther than this from the marker and finish no farther than this.
        static constexpr float ARRIVAL_RADIUS = 1024.0f;
        // Largest same-world move a proven arrival may show. Larger or non-finite moves do not pay.
        static constexpr float MAX_TRANSITION = 600000.0f;
        // Slack so a marker-side landing is not refused for floating-point error.
        static constexpr float MOVE_SLACK = 16.0f;
        // Game hours the calendar may advance across the trip. A backward clock is not an arrival.
        static constexpr float MAX_HOUR_ADVANCE = 48.0f;
        // Travel duration and the calendar delta can differ by normal time spent settling a load.
        static constexpr float HOUR_MATCH = 0.25f;

        // The one trip record. It is not saved.
        static CarriageTravel& get();

        // Game thread. Freezes argFare and queues the helper. False means the helper was not queued
        // and argCompletion is not called. True means argCompletion will run once.
        bool dispatch(const ConfirmedFare& argFare, Completion argCompletion);

        // Any thread. Stops a trip that has not been authorized, and forbids payment after it has.
        // argReason is only the log text.
        void cancel(const char* argReason);

        // Any thread. Last check before the helper's one Game.FastTravel. True only once,
        // for this token, driver, marker and save, while that ride's quest is idle. A same-world trip
        // must still be outside the marker. The Giant's Tooth ferry may instead be leaving Tamriel.
        // Off the game thread only the state checks and the FormIDs are compared; dispatch() read the rest on the
        // game thread just before it queued the helper.
        bool beginHireCarriageTravel(RE::Actor* argDriver, RE::TESObjectREFR* argDestination, const std::string& argToken);

        // Records that the authorized helper reached its one travel call. Arrival is still observed separately.
        // An unqualified call is not recorded here; Papyrus queues one proof hop, and this still does not take gold.
        void noteHireCarriageTravel(RE::Actor* argDriver, RE::TESObjectREFR* argDestination, const std::string& argToken);

        // Records the travel-end duration. A same-world trip needs a positive duration. The approved
        // Giant's Tooth crossing may record zero hours. The player update proves arrival after loading.
        void onFastTravelEnd(float argHours);

        // Records a loading screen after an authorized cross-world departure.
        void onLoadingMenuOpened();

        // Any thread. The save is ending. Drops the open trip and does not take gold.
        void onGameEnding();

        // Any thread. The server link dropped. Payment is not taken for this connection's trip.
        void onDisconnected();

        // Game thread. Settles an arrival once the destination world is ready or expires the trip.
        void onPlayerUpdate();

    private:
        struct Trip;

        // The empty record. The open trip is created only by dispatch.
        CarriageTravel();

        // Releases the open trip. The save is not touched.
        ~CarriageTravel();

        CarriageTravel(const CarriageTravel&) = delete;

        CarriageTravel& operator=(const CarriageTravel&) = delete;

        // Ends argToken when its deadline has passed. The callback runs outside the lock.
        void expire(const std::string& argToken);

        // Validates an observed travel end against the exact marker and current player position.
        void settleArrival(const Trip& argTrip);

        // Proves the one approved world change: Giant's Tooth, reached from Tamriel, after the load.
        // Origin coordinates are not compared with the destination world.
        void settleCrossWorld(const Trip& argTrip);

        // Claims the sole right to settle argToken. False when another path already claimed it.
        bool claim(const std::string& argToken);

        // Game thread. One takeGold of the frozen snapshots, or a result that took nothing.
        Result pay(const Trip& argTrip);

        // Invokes argCompletion once, on the game thread.
        static void deliver(Completion argCompletion, Result argResult);

        // Drops argToken and delivers argResult. A second call for the same trip does nothing.
        void finish(const std::string& argToken, Result argResult);

        std::mutex mutex;
        std::unique_ptr<Trip> trip;
        std::atomic_bool open{false};
        std::atomic_bool dispatching{false};
    };
}
