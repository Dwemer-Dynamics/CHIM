// The NPC schedule task slot on the game side: ten quests of CHIM.esp, separate from the companion
// order slots and the Background Life slots. Alias 0 holds one placed NPC and carries Travel and
// Stay. Alias 1 holds one persistent marker. The mode global selects which package may run. The
// slot has one owner at a time, the operation token and load session of the apply that filled it.
// A timed Stay is complete only after the NPC was seen at the marker on the Stay package before
// until_gamets and was still there, without a break, when that time arrived. One later look, or a
// clock jump across the deadline, is not completion. The result is kept on the ended token. The
// player update ends a Stay whose time has passed without a server call. Travel expires locally even if the
// server disconnects. Scheduled Stay switches packages here on the game clock. A scheduled Travel
// nobody can watch is finished by the server's arrive call, which moves the NPC to its marker only
// while neither is near the player, as Background Life does; its Stay is then watched where it stands. The
// records are qualified at data load; until then every task call answers schedule_unavailable and
// nothing in the quest is started. Everything runs on the game thread. See docs/design/npc-schedule.md.

#pragma once

#include "core/LoadEpoch.h"
#include "features/rpc/RpcDispatcher.h"
#include "skyrim/QuestAliasHelpers.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <optional>
#include <string>

namespace chim {
    // Owns the schedule task slot and answers schedule.task.apply, status, release and arrive.
    class ScheduleTask {
    public:
        static constexpr auto APPLY_METHOD = "schedule.task.apply";
        static constexpr auto STATUS_METHOD = "schedule.task.status";
        static constexpr auto RELEASE_METHOD = "schedule.task.release";
        static constexpr auto ARRIVE_METHOD = "schedule.task.arrive";
        static constexpr auto PLUGIN = "CHIM.esp";
        // Local IDs in CHIM.esp, after the last order Sleep package (0x879): mode, quest, Travel, Stay.
        static constexpr RE::FormID FIRST_ID = 0x87A;
        // The longest operation token a call may carry.
        static constexpr std::size_t TOKEN_MAX = 128;
        // How close to its marker, in game units, a loaded NPC must be seen to count as arrived from Travel.
        static constexpr float ARRIVAL_DISTANCE = 256.0f;
        // The maximum distance for an observed Stay sample, equal to the sandbox package radius.
        static constexpr float STAY_RADIUS = 512.0f;
        // The longest gamets gap that still counts as one continuous look: about seventeen game
        // seconds. The next player update fits. A wait or sleep that jumps the clock does not.
        static constexpr std::int64_t STAY_CONTINUITY_GAMETS = 2000;
        // The longest timed Stay, two game days at SaveState's 10,000,000 gamets per day.
        static constexpr std::int64_t STAY_LIMIT_GAMETS = 20'000'000;
        // The most ended tokens remembered per session, and the shortest time each is kept.
        static constexpr std::size_t RETIRED_MAX = 32;
        static constexpr std::chrono::minutes RETRY_WINDOW{10};

        // The value of the mode global.
        enum class Mode : std::uint8_t { NONE = 0, TRAVEL = 1, STAY = 2 };

        // The one instance for the process.
        static ScheduleTask& get();

        // Registers the four game calls as bound tasks. Called once from the plugin entry point.
        // A call queued on a connection that has since been replaced is skipped before the slot is
        // read or written.
        static void installRpc();

        // kDataLoaded, game thread, once: checks the slot's records and the alias helpers. True when
        // the slot can be used; otherwise every call answers schedule_unavailable.
        bool install();

        // Game thread: Background Life must yield to an active schedule.
        bool controls(RE::FormID argActor) const;

        // Game thread, kNewGame and kPostLoadGame: the owner and ended tokens of the old session are
        // dropped. When argLoaded, the mode is turned off at once and any fill a save kept is cleared
        // before the slot takes a new owner. After a failed load nothing in the game is touched.
        void onGameStarted(bool argLoaded);

        // Game thread: true when argQuest is the schedule quest, so companion orders do not count
        // its alias as another system's.
        bool ownsQuest(const RE::TESQuest* argQuest) const;

        // Game thread, from a companion order that was admitted: empties the slot when it holds
        // argActor and gives the NPC back to its own AI. argReason is logged. True when it held it.
        bool releaseFor(RE::Actor& argActor, const char* argReason);

        // Game thread, from the existing player update. Ends a Stay whose time has passed, and drops
        // an actor a direct order or another quest has taken, without waiting for a server call.
        // Returns at once when the slot is idle. A failed load does not change the quest.
        void onPlayerUpdate();

    private:
        // The apply call that filled the slot: its token, load session, NPC, marker and timed Stay.
        struct Owner {
            std::string token;
            LoadSession session;
            RE::ObjectRefHandle actor;
            RE::FormID actorId = 0;
            RE::ObjectRefHandle target;
            RE::FormID targetId = 0;
            Mode mode = Mode::TRAVEL;
            std::int64_t untilGamets = 0;
            // The first sample must be close to apply time. Later samples cannot restart a broken Stay.
            std::int64_t appliedGamets = 0;
            std::int64_t lastCheckedGamets = 0;
            std::optional<std::int64_t> lastStayGamets;
            bool scheduled = false;
            std::optional<std::int64_t> stayAt;
            std::optional<std::int64_t> arrival;
            bool stayInterrupted = false;
            // Completion is latched when uninterrupted observations cross the deadline.
            bool stayComplete = false;
            // The arrive call moved the NPC to the marker; while it stays unloaded its Stay is watched by position.
            bool offscreen = false;
        };

        // How an owner's task ended: released by its token, preempted by the game or a companion
        // order, or ended by the plugin when a Stay's time passed.
        enum class Disposition : std::uint8_t { RELEASED, PREEMPTED, EXPIRED };

        // A token whose task ended in this session, and when, so a late apply retry cannot revive it.
        // stayComplete is the judgement made as it ended. Later looks do not change it.
        struct Retired {
            std::string token;
            Disposition disposition = Disposition::RELEASED;
            std::string reason;
            std::chrono::steady_clock::time_point endedAt;
            bool stayComplete = false;
            std::optional<std::int64_t> arrival;
            RE::FormID actorId;
            RE::FormID targetId;
        };

        // What settle() found: the slot can be used, its quest is still starting, a clear failed, or
        // no world has loaded since the last failed load.
        enum class Readiness : std::uint8_t { READY, STARTING, BLOCKED, NOT_LOADED };

        // Game thread. params: playthrough_id, session_id, operation_token, actor, target, mode and
        // until_gamets. Fills the slot, or answers unchanged for the same call again.
        static RpcOutcome apply(const nlohmann::json& argParams);

        // Game thread. params: playthrough_id, session_id, operation_token. Answers the observed state.
        // A Stay is stayed only from the latched result of a continuous at-target watch.
        static RpcOutcome status(const nlohmann::json& argParams);

        // Game thread. params: playthrough_id, session_id, operation_token. Empties the slot only when
        // the token owns it.
        static RpcOutcome release(const nlohmann::json& argParams);

        // Game thread. params: playthrough_id, session_id, operation_token. Moves the NPC of a scheduled
        // Travel to its marker while neither is near the player. A Visit then ends as arrived; a Stay
        // whose activity has started switches to the Stay package.
        static RpcOutcome arrive(const nlohmann::json& argParams);

        // Checks the slot's records and keeps them when they are exactly the generated layout.
        bool qualify(const RE::TESFile& argFile, std::size_t argIndex);
        static constexpr std::size_t SLOT_COUNT = 10;
        static ScheduleTask* slots();
        static ScheduleTask& forToken(const std::string& argToken);
        void resetSlot(bool argLoaded);
        void updateSlot();
        bool releaseActor(RE::Actor& argActor, const char* argReason);

        // Starts the quest once per world; true while it runs and its aliases can be used.
        bool ensureRunning();

        // The reference alias argId holds now, or an empty handle.
        RE::ObjectRefHandle binding(std::uint32_t argId) const;

        // Drops an owner whose load session is no longer the ready one, then clears a saved fill.
        Readiness settle();

        // Mode off, both aliases emptied, the NPC's AI asked to choose again. True when both aliases
        // were seen empty afterwards.
        bool clear(const char* argReason);

        // Remembers the owner's token as ended, including whether its Stay was proved, then clears the slot.
        bool retire(Disposition argDisposition, const char* argReason);

        // Game thread. Reads the current owner once: a broken actor, a direct order or another quest
        // ends it, and a Stay whose time has passed is ended here. A Stay is marked complete only
        // when an earlier at-target sample of its package is still true across a short gap.
        void serviceOwner();

        // Forgets ended tokens older than RETRY_WINDOW; true when one more can then be remembered.
        bool hasRetiredRoom();

        // The ended entry for argToken in this session, or nullptr.
        const Retired* retiredEntry(const std::string& argToken) const;

        // The wire name of argDisposition: "released", "preempted" or "expired".
        static const char* nameOf(Disposition argDisposition);

        // "stayed" when the ended token's Stay was proved, otherwise the disposition name.
        static const char* stateOf(const Retired& argEnded);

        // The wire name of argMode: "travel" or "stay".
        static const char* nameOf(Mode argMode);

        RE::TESGlobal* mode = nullptr;
        RE::TESQuest* quest = nullptr;
        RE::BGSRefAlias* actorAlias = nullptr;
        RE::BGSRefAlias* targetAlias = nullptr;
        RE::TESPackage* travel = nullptr;
        RE::TESPackage* stay = nullptr;
        QuestAliasHelpers::Helpers helpers{};
        // Game thread only.
        std::optional<Owner> owner;
        // Ended tokens of this session, oldest first; never more than RETIRED_MAX.
        std::deque<Retired> retired;
        bool available = false;
        bool startRequested = false;
        // A world loaded or began since the last failed load; until then nothing in the game is changed.
        bool worldLoaded = false;
        // A new world began; a fill its save kept is cleared, once the quest runs, before any apply.
        bool scrubPending = false;
        // A clear could not be confirmed; nothing is applied until the next world.
        bool blocked = false;
    };
}
