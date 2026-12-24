// The chat's Smart Wait: the player describes what happens while they wait, the chat closes and the game's own
// Wait menu opens. The description waits here for that wait. When the wait ends uninterrupted, ActionEvents puts it
// on the wait's time.skip as smart_wait {"text"}, only for a server that reports smart_wait, where the server keeps
// it private, and then asks the selected private narrator to tell the player what happened during that wait
// (NarratorDialogue::requestSmartWait). The server gives that account, never the description itself, to the NPCs
// who were nearby. A wait that is cut short or too short, a sleep, another load, a lost capability, closing the
// Wait menu without waiting, or a menu that did not open within ARM_TIMEOUT drops it, and the player is told (a
// load says nothing).

#pragma once

#include "core/LoadEpoch.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <optional>
#include <string>

namespace chim {
    // Holds one pending Smart Wait scene. Every method runs on the game's main thread.
    class SmartWait {
    public:
        // The longest description, in UTF-8 bytes, as the server accepts it.
        static constexpr std::size_t MAX_TEXT_BYTES = 500;
        // How long after the chat closes the Wait menu may take to open; once it is open there is no limit.
        static constexpr std::chrono::seconds ARM_TIMEOUT{60};
        // How often, and for how long, the Wait menu waits for the chat to give the game back.
        static constexpr std::chrono::milliseconds SETTLE_INTERVAL{50};
        static constexpr std::chrono::milliseconds SETTLE_TIMEOUT{2000};

        // Why Smart Wait cannot be offered right now, or "" when it can: the server, no player update hook, no game or private narrator,
        // combat or a mount.
        static std::string problem();

        // argText as one line (runs of white space become one space), or nothing when it is empty, too long
        // or holds control characters.
        static std::optional<std::string> normalized(const std::string& argText);

        // Keeps argText for the next wait of argSession and, once the game runs again after the chat closed,
        // opens the Wait menu. Returns false, keeping nothing, when argText or the game state is refused.
        static bool begin(const LoadSession& argSession, const std::string& argText, std::string& argProblem);

        // The player began waiting: a scene whose menu opened, or still in time, is bound to this wait; an expired one
        // is dropped and the player is told.
        static void onWaitStarted();

        // The Sleep/Wait menu opened (argOpening) or closed. Closing it before any wait began drops the scene, and
        // the player is told.
        static void onSleepWaitMenu(bool argOpening);

        // A taken scene and the capability connection that admitted it, checked again right before the send.
        struct Taken {
            std::string   text;
            std::uint64_t generation = 0;
        };

        // The scene of the finished wait that began in argEpoch, taken once, when the capability that admitted
        // it is still current; nothing otherwise. Called while the wait's time.skip is built.
        static std::optional<Taken> takeForWait(std::uint64_t argEpoch);

        // Drops a scene no wait took (a wait that was cut short or too short, a sleep, or a load) and tells
        // the player when argNotify.
        static void cancel(const char* argReason, bool argNotify);

    private:
        struct Pending {
            bool                                  active = false;
            bool                                  waiting = false;
            // The Sleep/Wait menu opened since the scene was armed.
            bool                                  menuSeen = false;
            LoadSession                           session;
            std::string                           text;
            std::uint64_t                         generation = 0;
            std::chrono::steady_clock::time_point armedAt;
        };

        // Looks again, on the game thread, whether the chat gave the game back; then opens the Wait menu once.
        static void settle(std::uint64_t argTicket, std::chrono::steady_clock::time_point argDeadline);

        static inline Pending pending;
        // Changed by every begin and cancel, so a settle check of an earlier scene does nothing.
        static inline std::atomic<std::uint64_t> ticket{0};
    };
}
