// What the player's followers learn of the quest journal. Each objective the player sees shown, completed or
// failed is sent as a quest.objective_displayed context event with the journal's own wording, and the journal's
// quests, tracked ones first and marked active, are sent as quest.journal whenever they, their tracking or the
// followers present change. Both name only the
// followers near the player in "party"; the server gives the text to nobody else, and keeps it on the
// timeline, so a load of an earlier save removes it. Quest comments are a separate owner
// (QuestObjectiveComments) and neither waits for the other.
//
// The journal's log entries (its prose) are not read: their offset is not verified in game (QuestMilestones).

#pragma once

#include "features/quests/ObjectiveTransition.h"
#include "features/quests/QuestCommentQueue.h"

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <string>
#include <vector>

namespace chim {
    // Static owner, like the other features fed by GameEvents.
    class QuestMemory {
    public:
        static constexpr auto OBJECTIVE_EVENT = "quest.objective_displayed";
        static constexpr auto JOURNAL_EVENT = "quest.journal";
        // How often the followers and the journal are looked at; followers must be the same twice in a row.
        static constexpr auto JOURNAL_POLL = std::chrono::seconds(5);
        // Readings of an unreadable journal before waiting for the next change.
        static constexpr int MAX_JOURNAL_FAILURES = 3;
        // Changes waiting for their task at most; a burst beyond it is dropped and logged.
        static constexpr std::size_t MAX_PENDING = 32;
        // The most followers the server accepts in one event.
        static constexpr std::size_t MAX_FOLLOWERS = 32;
        // Objectives remembered as already sent in this load.
        static constexpr std::size_t MAX_SENT = 1024;

        // From the GameEvents sink, inside the engine's callback, from any thread. Copies the quest FormID and
        // objective index of a change the player could notice and queues one game task for it.
        static void onObjectiveChanged(const RE::ObjectiveState::Event& argEvent);

        // Any thread: the journal quests or their tracking may have changed (journal menu closed, quest stage set).
        static void markJournalStale();

        // Game thread, from the player update. Every JOURNAL_POLL it compares the followers near the player
        // and, after a change of them or of the journal, sends the journal quests when they differ from what
        // was last sent.
        static void onPlayerUpdate(RE::PlayerCharacter& argPlayer);

    private:
        // One noticed change, as plain numbers with the load and the moment it happened in.
        struct Change {
            std::uint64_t epoch = 0;
            RE::FormID questFormId = 0;
            std::uint16_t objectiveIndex = 0;
            QuestCommentQueue::State state = QuestCommentQueue::State::DISPLAYED;
            std::int64_t gametm = 0;
        };

        // Game thread, from the queued task: reports every waiting change of the ready load, oldest first.
        static void drain();

        // Game thread: resolves argChange again and sends it with the journal's wording, once per objective
        // instance and outcome in a load. Nothing is sent without a follower to learn it.
        static void report(const Change& argChange);

        // Game thread: sends the journal quests as argFollowers hold them, when that differs from the last
        // reading sent in this load. No followers sends an empty reading, so nobody keeps an old one.
        static void sendJournal(RE::PlayerCharacter& argPlayer, const std::vector<std::string>& argFollowers);

        // Game thread: the rids of the player's followers that are alive, loaded and within [Context]
        // ListenDistance of the player, in a fixed order.
        static std::vector<std::string> followersNear(RE::PlayerCharacter& argPlayer);
    };
}
