// Which loaded game the plugin is serving. Every load or new game starts a new local epoch and, once
// the game is set up, a new session: a random session_id the server echoes on every result it pushes
// for requests of that session. Work that began in one epoch carries its number and its session, and
// is dropped when the game has moved on since. The epoch counters are plain atomics and the session
// is kept under a lock: any thread may read them, only SaveState changes them, on the game thread.

#pragma once

#include <atomic>
#include <charconv>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>
#include <string_view>

namespace chim {
    class SaveState;

    // The session a piece of work belongs to: the local epoch, the session_id sent to the server and the
    // playthrough of that load. A plain copy taken when the work began; nothing changes it afterwards,
    // so it may travel with queued work and is never replaced by the session current later.
    struct LoadSession {
        std::uint64_t localEpoch = 0;
        std::string   sessionId;
        std::string   playthroughId;

        bool operator==(const LoadSession&) const = default;
    };

    // Read-only view of the local load epoch and of the session of the game being played.
    class LoadEpoch {
    public:
        // Newest local epoch; 0 before the first load or new game. Never saved or restored.
        static std::uint64_t current() { return latest.load(); }

        // The epoch of the game being played once its load was set up, else 0: nothing may reach the
        // server's timeline while this is 0.
        static std::uint64_t ready() { return readyEpoch.load(); }

        // True when argOrigin is the ready epoch, so work that began in it still belongs to the game
        // being played.
        static bool isReady(std::uint64_t argOrigin) { return argOrigin != 0 && argOrigin == readyEpoch.load(); }

        // A copy of the session of argEpoch while argEpoch is still the ready epoch; empty otherwise.
        // Never answers with whichever session is current instead.
        static std::optional<LoadSession> sessionOf(std::uint64_t argEpoch) {
            std::lock_guard lock(sessionMutex);
            if (!isReady(argEpoch) || readySession.localEpoch != argEpoch || readySession.sessionId.empty()) {
                return std::nullopt;
            }
            return readySession;
        }

        // True while argEpoch is the ready epoch and argSessionId is exactly its session_id. Both are
        // compared, so a result of an earlier load is never taken for the current one.
        static bool matches(std::uint64_t argEpoch, std::string_view argSessionId) {
            std::lock_guard lock(sessionMutex);
            return isReady(argEpoch) && readySession.localEpoch == argEpoch && !argSessionId.empty() && readySession.sessionId == argSessionId;
        }

        // matches() for a session captured earlier.
        static bool matches(const LoadSession& argSession) { return matches(argSession.localEpoch, argSession.sessionId); }

        // ready() as an opaque string for the chat page (a string, because JavaScript numbers lose
        // precision above 2^53); empty when no game is ready.
        static std::string readyToken() {
            const auto epoch = readyEpoch.load();
            return epoch == 0 ? std::string() : std::to_string(epoch);
        }

        // Reads a token made by readyToken(); 0 when it is empty or malformed.
        static std::uint64_t parseToken(std::string_view argToken) {
            std::uint64_t epoch = 0;
            const auto    result = std::from_chars(argToken.data(), argToken.data() + argToken.size(), epoch);
            return result.ec == std::errc() && result.ptr == argToken.data() + argToken.size() ? epoch : 0;
        }

    private:
        // Only SaveState publishes; see SaveState::invalidate() and SaveState::activate().
        friend class SaveState;

        static inline std::atomic<std::uint64_t> latest{0};
        static inline std::atomic<std::uint64_t> readyEpoch{0};
        // The session of the ready epoch, under sessionMutex. SaveState writes it before it publishes
        // readyEpoch and clears ready before it replaces it, so a reader never pairs an epoch with
        // another epoch's session.
        static inline std::mutex  sessionMutex;
        static inline LoadSession readySession;
    };
}
