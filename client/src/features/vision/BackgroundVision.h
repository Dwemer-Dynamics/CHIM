// Captures a frame now and then while the player stands idle, so the server can describe what an NPC
// or the place looks like and keep that text for later replies. A place the player arrives at is
// captured a few seconds after arrival, before any NPC, without waiting for the player to stand idle.
// Off unless chim.ini has [Vision] Background=1 and the server's policy allows it. The interface is
// hidden while the frame is taken. The frame stays in memory, is sent to the server once and is never
// written to disk. A follower's proven change of worn equipment is also
// reported, so the server stops using a look that no longer matches; every frame carries the time it
// was taken, so the server can tell a frame of the old look from one of the new.

#pragma once

#include "core/LoadEpoch.h"
#include "net/ApiClient.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <deque>
#include <mutex>
#include <stop_token>
#include <string>
#include <unordered_set>
#include <vector>

namespace chim {
    class BackgroundVision {
    public:
        // How often the game thread looks whether a frame may be taken.
        static constexpr auto CHECK_INTERVAL = std::chrono::seconds(5);
        // The player must have stood still, without turning, for this long.
        static constexpr auto IDLE_TIME = std::chrono::seconds(10);
        // No frame this soon after the player entered another cell: the scene is still settling.
        static constexpr auto CELL_SETTLE_TIME = std::chrono::seconds(10);
        // A place the player arrived at is captured this long after the arrival and the last cell change.
        static constexpr auto ARRIVAL_SETTLE_TIME = std::chrono::seconds(4);
        // The server's policy is asked again after this long.
        static constexpr auto POLICY_MAX_AGE = std::chrono::minutes(10);
        // Wait after a frame could not be captured or the server was busy.
        static constexpr auto SHORT_RETRY = std::chrono::seconds(30);
        // Wait after the server could not be reached or does not know the route.
        static constexpr auto LONG_RETRY = std::chrono::minutes(10);
        // An NPC is described only from this close, in game units (about 70 per metre).
        static constexpr float NPC_SUBJECT_DISTANCE = 600.0f;
        // NPCs farther than this are not listed as in view.
        static constexpr float VIEW_DISTANCE = 4096.0f;
        // The most NPCs in view a frame lists; the server accepts no more.
        static constexpr std::size_t MAX_VISIBLE = 8;

        static BackgroundVision& get();

        // Starts the worker that queues the periodic check. Does nothing unless [Vision] Background is
        // on, so with the default settings no thread runs and no frame is ever taken. Called once.
        void start();
        // Stops a capture or upload in flight; its result is dropped. Safe from any thread.
        void cancel();
        // Any menu opened: a frame being captured could show it, so it is dropped. Safe from any thread,
        // as some menus open on a UI thread.
        void onMenuOpened();
        // The player entered another cell. Safe from any thread.
        void onPlayerCellChanged();
        // The player entered argLocation (0 for no location). The place is captured soon after, once per
        // session, unless the server already has a fresh look of it. Safe from any thread.
        void onPlayerLocationChanged(RE::FormID argLocation);
        // ItemEvents proved that argPartner's worn equipment changed in a follower exchange whose
        // equipment facts it passed to ContextEvents, closed at argObservedTm (ContextEvents::currentGametm) in the load
        // argReadyEpoch. Tells the server, so the follower's described look is skipped in that load
        // until a frame taken afterwards is stored. Asks for no frame and changes no limit. Sends
        // nothing unless [Vision] Background is on and argReadyEpoch is still the ready load.
        // Engine thread; reads only plain values.
        void onPartnerEquipmentChanged(RE::FormID argPartner, std::uint64_t argReadyEpoch, std::int64_t argObservedTm);

    private:
        using Clock = std::chrono::steady_clock;

        // What the server allows; enabled is false until an answer says otherwise.
        struct Policy {
            bool                 enabled = false;
            std::chrono::seconds interval{120};
            std::size_t          callsPerHour = 0;
            std::size_t          subjectsPerSession = 0;
        };

        // The subject of one frame and the NPCs in view, as plain values for the worker.
        struct Subject {
            bool                     isNpc = false;
            RE::FormID               formId = 0;
            std::vector<std::string> visibleRids;
        };

        // What the server said about one frame, read on the worker.
        struct Outcome {
            // The server answered about this subject, so it is not tried again this session.
            bool                 settled = false;
            // The server sent the frame to a provider, so it counts against the limits.
            bool                 counted = false;
            std::chrono::seconds wait{0};
            std::string          result;
        };

        BackgroundVision() = default;

        // The periodic check (game thread): follows the session, refreshes the policy and, when every
        // rule allows it, starts one capture.
        void check();
        // Forgets what belonged to the previous game session and adopts argSession.
        void adoptSession(const LoadSession& argSession);
        // Asks the server what it allows; the answer is stored on the game thread.
        void requestPolicy();
        // Stores a policy answer, or switches off when the server has none.
        void applyPolicy(const ApiResponse& argResponse);
        // Updates how long the player has stood still without turning.
        void trackStillness(Clock::time_point argNow);
        // True when nothing but gameplay is on screen, no fade or cutscene holds the player's controls,
        // and the player and camera are idle, so a frame may be taken. For an arrival the player may be
        // moving; only ARRIVAL_SETTLE_TIME since the arrival and the last cell change is needed.
        bool sceneIsQuiet(Clock::time_point argNow, bool argArrival) const;
        // Picks the NPC or place to describe, with the registered NPCs in view; formId 0 when none.
        // argPlaceFirst prefers the current place over a new NPC close by.
        Subject chooseSubject(bool argPlaceFirst) const;
        // Captures and uploads one frame on its own thread, then reports back to the game thread.
        // argMenusSeen is menuOpenings as read before the scene was judged quiet; a menu opened since
        // then drops the frame before it is captured or sent.
        void startCapture(const LoadSession& argSession, Subject argSubject, std::uint64_t argMenusSeen);
        // Reads the server's answer into what the capturer does next. Worker thread; no game access.
        static Outcome readAnswer(const ApiResponse& argResponse);
        // Applies the outcome of one frame (game thread).
        void finish(const LoadSession& argSession, const Subject& argSubject, const Outcome& argOutcome);

        // Any thread. busy is set together with stop under stopMutex when a capture starts; it is
        // cleared on the game thread when the capture's result arrives.
        std::atomic_bool           checkQueued{false};
        std::atomic_bool           busy{false};
        std::atomic<std::int64_t>  cellChangedAtMs{0};
        // The place the player last arrived at and when; 0 once it is done this session or left.
        std::atomic<RE::FormID>    arrivalLocation{0};
        std::atomic<std::int64_t>  arrivedAtMs{0};
        // How many menus have opened; onMenuOpened counts every one, whether or not a capture runs.
        std::atomic<std::uint64_t> menuOpenings{0};
        std::mutex                 stopMutex;
        std::stop_source           stop{std::nostopstate};
        // The PrismaUI interface, set once in start() before the worker exists; null without PrismaUI.
        // A plain pointer, so the SDK header stays out of this one.
        void*                      prisma = nullptr;

        // Game thread only.
        LoadSession                      session;
        Policy                           policy;
        bool                             policyPending = false;
        Clock::time_point                policyAskedAt{};
        Clock::time_point                nextAllowedAt{};
        // The wait the last answer asked for, without the interval; an arrival waits only for this.
        Clock::time_point                retryAt{};
        Clock::time_point                stillSince{};
        RE::NiPoint3                     lastPosition;
        float                            lastHeading = 0.0f;
        float                            lastPitch = 0.0f;
        RE::NiPoint3                     lastCameraPosition;
        RE::NiMatrix3                    lastCameraRotation;
        std::deque<Clock::time_point>    countedAt;
        std::size_t                      countedThisSession = 0;
        std::unordered_set<RE::FormID>   settledNpcs;
        std::unordered_set<RE::FormID>   settledLocations;
    };
}
