// Watches one Sit order while CompanionOrders holds it: the walk to the chosen seat, sitting down and
// the end of the order. It decides when the NPC is stuck, has lost its seat or should stand up again;
// CompanionOrders then changes the seat through OrderQuest. It keeps the seats that could not be
// reached so later orders skip them for a while. Game thread only.

#pragma once

#include <chrono>
#include <cstdint>
#include <optional>
#include <unordered_map>
#include <vector>

namespace chim {
    // The state of the Sit order in progress, and the seats that recently failed.
    class SeatOrder {
    public:
        // Where the NPC was sent: a piece of furniture, a ground seat CHIM placed, or the Wait fallback.
        enum class Kind : std::uint8_t { FURNITURE, GROUND, WAIT };

        // What CompanionOrders should do after a check.
        enum class Step : std::uint8_t { KEEP, RETRY, FINISH };

        // How long a seat that could not be reached is skipped by later searches.
        static constexpr auto UNREACHABLE_FOR = std::chrono::minutes(10);

        // True for a living, conscious NPC that is not in bed, going to bed or getting out of it. Sitting
        // down, seated or standing up makes no difference, nor does the furniture the game records for it.
        static bool canStart(RE::Actor& argNpc);

        // A new Sit order. argResumeFollow: the NPC was following, and follows again when it stands up.
        void begin(bool argResumeFollow);

        // A Sit order carried over from the loaded save: the same seat, game start time and seated state
        // it had when the game was saved. The walk, if it was still walking, starts again from here.
        void restore(bool argResumeFollow, float argStartHours, Kind argKind, RE::ObjectRefHandle argPoint, RE::FormID argFormId, bool argSeated,
            RE::Actor& argNpc);

        // The NPC was just sent to argPoint (alias 1) as argKind; a new attempt starts.
        void target(Kind argKind, RE::ObjectRefHandle argPoint, RE::FormID argFormId, RE::Actor& argNpc);

        // The current seat is the only one this order may use (an NPC script's sit): when it fails, the order ends.
        void pin() { onlySeat = true; }

        // True once pin() was called in this order.
        bool pinned() const { return onlySeat; }

        // One supervision step. RETRY: the current seat failed and argReason says why. FINISH: the order
        // is over (its time ran out, or the player left before the NPC got to a seat). KEEP otherwise.
        Step check(RE::Actor& argNpc, RE::PlayerCharacter& argPlayer, const char*& argReason);

        // The current seat failed for argReason: it is not tried again in this order, and when the NPC
        // could not get to it, not in the next UNREACHABLE_FOR either.
        void markFailed(const char* argReason);

        // The FormIDs a new search must skip: seats already tried in this order and recent unreachable ones.
        std::vector<RE::FormID> skipped();

        // The FormIDs of the seats that could not be reached in the last UNREACHABLE_FOR.
        std::vector<RE::FormID> recentlyUnreachable();

        Kind kind() const { return current; }

        // True once the NPC sat down on the current seat in this order, also while it stands to talk.
        bool isSeated() const { return seated; }

        // Game hours passed (the calendar) when the order began, negative when it could not be read.
        float startHours() const { return orderStartHours; }

        // Receipt proof is stricter than movement supervision: the actor has completed sitting on this target.
        bool currentlySeated(RE::Actor& argNpc) const;

        // True once the order's game time (DurationGameHours) is up. Works while the NPC is unloaded.
        bool expired() const;

        // True once the NPC sat down or fell back to Wait: from then on the order holds until its time is
        // up, also while the player is away and the NPC's cell is unloaded.
        bool holdsWithoutPlayer() const { return current == Kind::WAIT || seated; }

        // True once the NPC reached the current seat, also while it stands for a moment to talk.
        bool reachedSeat() const { return current != Kind::WAIT && seated; }

        // Where the NPC was sent last: furniture, or the marker of a ground seat or of Wait.
        RE::ObjectRefHandle seat() const { return point; }

        std::uint32_t attempts() const { return furnitureAttempts; }
        bool groundTried() const { return triedGround; }
        bool resumesFollow() const { return resumeFollow; }

    private:
        using Clock = std::chrono::steady_clock;
        // Closer than this to the seat counts as having arrived.
        static constexpr float ARRIVED_DISTANCE = 128.0f;
        // A walk must get at least this much closer to count as progress.
        static constexpr float PROGRESS_STEP = 64.0f;
        // How long an NPC standing at its seat may take to sit down.
        static constexpr auto SIT_DOWN_TIME = std::chrono::seconds(5);
        // How long a point may go without its 3D after it was chosen. A ground seat CHIM just placed
        // loads its model a few frames later, so it is not taken for a lost seat meanwhile.
        static constexpr auto LOAD_GRACE = std::chrono::seconds(5);

        Kind current = Kind::FURNITURE;
        RE::ObjectRefHandle point;
        RE::FormID pointId = 0;
        bool resumeFollow = false;
        bool onlySeat = false;
        bool seated = false;
        bool triedGround = false;
        std::uint32_t furnitureAttempts = 0;
        float bestDistance = 0.0f;
        // Game hours passed (the calendar) when the order began, negative when it could not be read.
        float orderStartHours = -1.0f;
        Clock::time_point attemptStart;
        Clock::time_point lastProgress;
        std::optional<Clock::time_point> arrivedAt;
        std::vector<RE::FormID> tried;
        std::unordered_map<RE::FormID, Clock::time_point> unreachable;
    };
}
