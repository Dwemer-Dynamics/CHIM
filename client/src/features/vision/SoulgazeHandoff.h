// Starts Soulgaze or a capture for CHIM Chat once the chat has closed and the game runs again. The chat
// pauses the game while it has the keyboard, and that pause lifts only on a later frame, so the start
// waits, checking on the game thread, until the game runs with no CHIM window or game menu in front.

#pragma once

#include "core/LoadEpoch.h"
#include "features/vision/ManualCapture.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <optional>

namespace chim {
    // The NPC chosen to answer a line; see features/dialogue/DialogueRequests.h.
    struct DialogueTarget;

    // Static, game thread only except for the ticket the waiting thread reads.
    class SoulgazeHandoff {
    public:
        // How often, and for how long, a handoff waits for the chat's pause and focus to lift.
        static constexpr std::chrono::milliseconds SETTLE_INTERVAL{50};
        static constexpr std::chrono::milliseconds SETTLE_TIMEOUT{2000};
        // A capture starts only when two checks at least this far apart on the clock both found the game
        // running without the chat. Checks run one after another in one frame are closer than this. It
        // lowers the chance of capturing the closing chat; it does not prove a frame without it was drawn.
        static constexpr std::chrono::milliseconds SETTLE_SEPARATION{30};

        // CHIM Chat noted argListener with its actor pinned when it opened and has already closed itself.
        // Captures only for that very actor in the game argSession, while the game window is in the
        // foreground. It replaces any handoff still waiting, and ends when the chat opens again after
        // argChatOpening or its page argChatPage is replaced. Without argCapture it describes the scene;
        // with it, it stores the look of the place (argListener may then be null and is not compared) or
        // the portrait of argListener (ManualCapture).
        static void start(const LoadSession& argSession, const DialogueTarget* argListener, std::uint64_t argChatOpening,
            std::uint64_t argChatPage, std::optional<ManualCapture::Subject> argCapture = std::nullopt);

        // A load or a new game ends a handoff still waiting.
        static void onGameEnding() { ticket.fetch_add(1); }

    private:
        // One check of a handoff (game thread). Waits while the game is paused, a view has focus or the
        // game window is in the background; ends on a newer handoff, a load, a reopened chat, a game menu
        // or another CHIM window, a changed target, or the deadline. argClearSince is the time of the
        // first check in a row that found the game running.
        static void settle(std::uint64_t argTicket, const LoadSession& argSession, const DialogueTarget* argListener,
            std::uint64_t argChatOpening, std::uint64_t argChatPage, std::chrono::steady_clock::time_point argDeadline,
            std::optional<std::chrono::steady_clock::time_point>& argClearSince);

        // Changes with every handoff and every way one ends, so checks still queued do nothing.
        static inline std::atomic<std::uint64_t> ticket{0};
        // What the live handoff does once the game runs again; only one handoff is ever live.
        static inline std::optional<ManualCapture::Subject> capture;
    };
}
