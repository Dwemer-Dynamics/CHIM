// Owns the CHIM quest checkpoint: for every AI quest the server runs, the step the plugin last
// accepted and the action and event that moved it there. It is plain plugin data that the server
// reads and advances through game calls (QuestProgressRpc); it never touches Skyrim quests, forms or
// the journal. The table is kept in its own versioned co-save record, so loading a save returns every
// quest to the step it had when that save was made.

#pragma once

#include "core/LoadEpoch.h"

#include <cstddef>
#include <cstdint>
#include <map>
#include <mutex>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Single shared checkpoint with static state, like the other co-save checkpoints. Every member is
    // guarded by one mutex, so the game calls and the SKSE save, load and revert callbacks stay
    // consistent even if they ever run at the same time. SKSE reads and writes never hold the lock.
    class QuestProgress {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'QPRG';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        // At most this many quests are stored. A new quest past the limit is refused; no stored quest is
        // ever dropped to make room, because that would silently reset its progress.
        static constexpr std::size_t MAX_QUESTS = 512;
        // A quest has steps 0 to 31; current_step 32 means its last step was applied.
        static constexpr std::uint32_t FINAL_STEP = 32;
        static constexpr std::uint32_t MAX_REVISION = 2'147'483'647;
        // Event IDs are the server's database bigint, so they never exceed the signed 64-bit maximum.
        static constexpr std::uint64_t MAX_EVENT_ID = 9'223'372'036'854'775'807ULL;
        // One read names 1 to this many different quests.
        static constexpr std::size_t MAX_READ_QUESTS = 32;

        enum class Failure { None, Unavailable, SessionMismatch, RevisionMismatch, CapacityFull };
        enum class Outcome { Applied, AlreadyApplied, Refused };

        // One validated advance call. Its IDs are lowercase UUIDs and its numbers are within bounds.
        struct AdvanceRequest {
            std::string   questId;
            std::uint32_t revision = 0;
            std::uint32_t expectedStep = 0;
            std::string   actionId;
            std::uint64_t eventId = 0;
        };

        // One quest of a read: a lowercase UUID and a revision within bounds.
        struct ReadQuest {
            std::string   questId;
            std::uint32_t revision = 0;
        };

        // The progress of one quest. Both are 0 for a quest that has never advanced.
        struct QuestReport {
            std::uint32_t currentStep = 0;
            std::uint64_t lastEventId = 0;
        };

        // The answer to a read: a failure, or the newest event applied to any quest of the checkpoint
        // and one report per requested quest, in request order.
        struct ReadAnswer {
            Failure                  failure = Failure::None;
            std::uint64_t            lastConsumedEventId = 0;
            std::vector<QuestReport> quests;
        };

        // The answer to an advance: a failure, or the quest's progress after the call.
        // currentStep and lastEventId are 0 for a quest that has never advanced.
        struct Answer {
            Failure       failure = Failure::None;
            Outcome       outcome = Outcome::Refused;
            std::uint32_t currentStep = 0;
            std::uint64_t lastEventId = 0;
        };

        // Reports the progress of every quest in argQuests from one view of the checkpoint while
        // argSession is the load it is bound to. argQuests holds 1 to MAX_READ_QUESTS different quests;
        // one stored with another revision fails the whole read. Reading never creates a quest.
        static ReadAnswer read(const LoadSession& argSession, const std::vector<ReadQuest>& argQuests);

        // Moves the quest forward by exactly one step when argRequest expects its current step and
        // brings an event newer than every event already applied to any quest. A repeat of the last applied action with the same payload is answered
        // already_applied without changing anything.
        static Answer advance(const LoadSession& argSession, const AdvanceRequest& argRequest);

    private:
        friend class SaveState;

        // Missing: no record was loaded (new game or an older save), which is an empty table.
        // Present: a valid record was loaded or a quest has advanced. Invalid: a bad record was loaded;
        // every call is refused until the next game starts or loads, and saving keeps it invalid.
        enum class State { Missing, Present, Invalid };

        struct Quest {
            std::uint32_t revision = 0;
            std::uint32_t currentStep = 0;
            std::string   lastActionId;
            std::uint64_t lastEventId = 0;
        };

        using QuestTable = std::map<std::string, Quest>;

        struct Snapshot {
            State      state = State::Missing;
            QuestTable quests;
        };

        // Record values written for its state field.
        static constexpr std::uint32_t SAVED_PRESENT = 1;
        static constexpr std::uint32_t SAVED_INVALID = 2;
        // Bytes of one saved quest: quest ID, revision, current step, action ID and event ID.
        static constexpr std::size_t SAVED_QUEST_BYTES = 36 + 4 + 4 + 36 + 8;
        static constexpr std::size_t SAVED_HEADER_BYTES = 4 + 4;

        // SaveState::install: the checkpoint only serves calls when its progress can be saved.
        static void enableSerialization();

        // SaveState::invalidate: the load being played ends. The table stays until revert.
        static void invalidate();

        // New game and revert: an empty, unbound table before the next co-save is read.
        static void reset();

        // SaveState::activate: serves calls for exactly argSession from now on.
        static void bind(const LoadSession& argSession);

        // Caller holds mutex. Finds the session failure for argSession, or Failure::None.
        static Failure checkSession(const LoadSession& argSession);

        // Caller holds mutex. The newest event applied to any stored quest, or 0. Derived from the table
        // rather than stored, so the co-save record keeps its format.
        static std::uint64_t newestEventId();

        // One copy taken under the lock before the co-save is written.
        static Snapshot snapshot();

        // Writes argSaved as one record. An empty valid table writes nothing; an invalid one writes a
        // record that reads back as invalid.
        static void write(SKSE::SerializationInterface& argInterface, const Snapshot& argSaved);

        // Reads one record completely and checks every field before publishing it. A record of another
        // version, a wrong length, a bad field, a repeated quest or a second record makes the table invalid.
        // A record whose read overlapped the end of its load is dropped, so it never reaches the next one.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

        // Reads the quests of a record whose header was valid; empty when any of them is malformed.
        static std::optional<QuestTable> readQuests(SKSE::SerializationInterface& argInterface, std::uint32_t argCount);

        static inline std::mutex                 mutex;
        static inline bool                       serializationAvailable = false;
        static inline std::optional<LoadSession> session;
        // Moves whenever a load ends or the table is reset, so a co-save read that began before can
        // tell it no longer belongs to the table, even before the next load is bound.
        static inline std::uint64_t              generation = 0;
        static inline State                      state = State::Missing;
        static inline QuestTable                 quests;
    };
}
