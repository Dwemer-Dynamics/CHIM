// The player's followers as every game event reports them in party, including followers that are not loaded,
// such as one told to wait at home. A change of followers is sent to the server at once as one event.

#pragma once

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <vector>

namespace chim {
    // Remembers the followers seen recently and reports their changes. Game thread only.
    class FollowerParty {
    public:
        // The one instance, shared by party() and the player update.
        static FollowerParty& get();

        // The followers now, as [{rid}]: the loaded ones, then the remembered ones that are still followers
        // or cannot be read while unloaded. Used by ContextEvents::party().
        nlohmann::json members();

        // On every player update; looks every POLL_INTERVAL and sends one party_changed event once a change
        // of followers has settled for one look.
        void poll();

    private:
        // A follower last seen with the follower flags, by its reference FormID.
        struct Remembered {
            RE::FormID formId = 0;
            // Game days (Calendar::GetDaysPassed) when it was last seen to be a follower.
            float seenDays = 0.0f;
        };

        static constexpr auto        POLL_INTERVAL = std::chrono::seconds(2);
        // Changes seen this soon after a load are the load's followers appearing, not a recruit or a
        // dismissal; the load's own events already carry them, so they are taken silently.
        static constexpr auto        LOAD_GRACE = std::chrono::seconds(10);
        static constexpr std::size_t MAX_REMEMBERED = 16;
        // A follower whose reference cannot be read (not in memory) is forgotten after this many game days
        // without being seen. Vanilla followers left waiting give up and go home after three days.
        static constexpr float       FORGET_DAYS = 3.0f;

        // Forgets everything of an older load when the ready epoch changed. Returns false while not ready.
        bool sameLoad();

        // Brings the remembered list up to date with the loaded actors and the readable remembered ones.
        void refresh();

        // The remembered FormIDs, sorted, to compare memberships.
        std::vector<RE::FormID> membership() const;

        // Sends one player.action party_changed naming who joined and who left since argBefore.
        static void sendChange(const std::vector<RE::FormID>& argBefore, const std::vector<RE::FormID>& argAfter);

        // Only the game thread uses these.
        std::vector<Remembered>               remembered;
        // Membership at the previous look, and membership the server was last told of.
        std::vector<RE::FormID>               observed;
        std::vector<RE::FormID>               reported;
        std::chrono::steady_clock::time_point nextPoll{};
        std::chrono::steady_clock::time_point loadedAt{};
        std::uint64_t                         epoch = 0;
    };
}
