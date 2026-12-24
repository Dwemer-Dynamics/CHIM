// Player and NPC headshots. The player has a per-playthrough picture and an optional gallery override.
// Each NPC CHIM manages gets one portrait: the first time it is loaded near the player
// without one, Phantasm renders it alone (ManualCapture::startHeadshot) and the server stores the picture as the
// NPC's portrait without a vision model. The player can ask for a new one from the CHIM menu's NPC wheel. The CHIM
// menu and the NPC editor then show the stored portrait. [Vision] AutoPortraits turns it off.

#pragma once

#include <chrono>
#include <cstddef>
#include <deque>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <unordered_map>
#include <utility>

namespace chim {
    // One queue for the whole game; see the file comment.
    class AutoPortraits {
    public:
        // At most this many NPCs wait for a headshot in one session; later ones wait for the next load.
        static constexpr std::size_t MAX_WAITING = 512;
        // A headshot that fails this many times is not tried again in the session.
        static constexpr int MAX_ATTEMPTS = 3;
        // Only an NPC this close to the player (game units) is rendered, so it is fully loaded.
        static constexpr float MAX_DISTANCE = 4096.0f;
        // How often the player update looks for the next headshot, and the pause after each one.
        static constexpr std::chrono::milliseconds CHECK_INTERVAL{1000};
        static constexpr std::chrono::seconds AUTOMATIC_PAUSE{15};
        static constexpr std::size_t BATCH_SIZE = 8;
        // A refresh the player asked for that could not start in this time (the NPC left) is dropped.
        static constexpr std::chrono::seconds REFRESH_TIMEOUT{30};

        static AutoPortraits& get();

        // True when the renderer supports headshots here, including manual refresh.
        static bool available();

        // Apply a saved MCM change without mutating the shared startup configuration.
        void setAutomatic(bool argEnabled);

        // Any thread (npc.add results arrive on the socket thread): argImageId is the portrait the server holds for
        // argRid in argSessionId, or empty, which puts the NPC on the list of headshots to take.
        void onManaged(const std::string& argRid, const std::string& argSessionId, const std::string& argImageId);

        // Game thread: argRid's portrait is replaced next, and the player is told the outcome.
        void requestRefresh(const std::string& argRid);

        // Any thread: the portrait known for argRid in the current session, or empty.
        std::string imageFor(const std::string& argRid);

        // Game thread, every player update: starts at most one headshot, at most once per CHECK_INTERVAL.
        void onPlayerUpdate();
        // Game thread only. Also invalidate on character creation or a face edit without equipment changes.
        void onFaceChanged();
        std::string playerImage() const;

    private:
        AutoPortraits() = default;

        // Starts a headshot of argRid when its actor is loaded and near; false when it could not start now.
        bool start(const std::string& argRid, bool argRefresh);

        std::mutex mutex;
        // Guarded by mutex: the session the lists belong to, the portraits known, the NPCs still without one (with
        // their failed attempts) and the refreshes the player asked for.
        std::string sessionId;
        std::unordered_map<std::string, std::string> images;
        // Resume by key so a registration or removal cannot invalidate the next batch.
        struct PendingPortrait {
            int attempts = 0;
            std::chrono::steady_clock::time_point readyAt = std::chrono::steady_clock::now() + AUTOMATIC_PAUSE;
        };
        std::map<std::string, PendingPortrait> waiting;
        std::string lastChecked;
        std::optional<bool> automatic;
        std::chrono::steady_clock::time_point nextAutomatic;
        std::deque<std::pair<std::string, std::chrono::steady_clock::time_point>> refreshes;
        // Game thread only.
        bool updatePlayer(RE::PlayerCharacter& argPlayer, bool argAutomatic);
        std::uint64_t playerEpoch = 0;
        std::uint64_t statusTicket = 0;
        std::string playerPortrait;
        std::string savedLook;
        std::string observedLook;
        bool faceChanged = false;
        bool statusKnown = false;
        bool requested = false;
        std::chrono::steady_clock::time_point checkStatus;
        std::chrono::steady_clock::time_point settled;
        bool running = false;
        std::chrono::steady_clock::time_point nextCheck;
    };
}
