// Turns the NPC that will answer the player toward the player as soon as the server names it (the
// responder_rid of the 202 answer to a dialogue request) and again when the player's line begins, so
// the NPC does not look away while the player's subtitle shows and the reply is generated. The head is
// turned and released through HeadTracking. Once the NPC speaks, its own lines keep the look-at and
// release it after they end. If it never speaks, its head tracking is cleared after HOLD.

#pragma once

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <thread>

namespace chim {
    // At most one NPC is held at a time: a new player line moves the hold to its responder.
    class PlayerAttention {
    public:
        // How long the NPC keeps looking at the player when no line of its own begins.
        static constexpr auto HOLD = std::chrono::seconds(30);

        // Any thread. Queues a game-thread task that turns argActorId to the player, for the load
        // argEpoch only. The player, a missing, unloaded or dead actor is left alone.
        static void request(RE::FormID argActorId, std::uint64_t argEpoch);

        // Game thread. The player's line to argListenerId began: turns it to the player again and
        // restarts its hold, so the subtitle never shows while the NPC looks elsewhere.
        static void playerLineBegan(RE::FormID argListenerId, std::uint64_t argEpoch);

        // Game thread. argActorId speaks or is spoken to in an NPC line, whose own head tracking now
        // owns it: the hold is dropped without clearing anything.
        static void lineBegan(RE::FormID argActorId);

        // Game thread. argActorId ended the conversation: its hold is dropped and the head turn CHIM gave it
        // is released now, whether the hold or one of its own lines turned it.
        static void release(RE::FormID argActorId);

    private:
        using Clock = std::chrono::steady_clock;

        // Game thread: turns argActorId to the player and holds it, clearing an older held NPC first.
        static void begin(RE::FormID argActorId, std::uint64_t argEpoch);

        // Game thread: clears the head tracking of the hold argTicket if it is still the current one.
        static void expire(std::uint64_t argTicket);

        // Timer thread: queues expire on the game thread when the hold's time passes. It never
        // touches game objects.
        static void runTimer();

        static inline std::mutex              mutex;
        static inline std::condition_variable timerWake;
        // The held NPC, 0 when none, the load it belongs to, and when its hold ends.
        static inline RE::FormID        heldActor = 0;
        static inline std::uint64_t     heldEpoch = 0;
        static inline std::uint64_t     heldTicket = 0;
        static inline Clock::time_point heldUntil{};
        // Counts holds, so a late expire task never clears a newer one.
        static inline std::uint64_t nextTicket = 0;
        // Started on the first hold. Heap allocated and never deleted, like VanillaVoiceMute's timer,
        // so no destructor joins it at process exit.
        static inline std::thread* timer = nullptr;
    };
}
