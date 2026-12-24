// Turns a quest objective the player saw shown, completed or failed into one prepared quest comment: the
// canonical quest (plugin and local FormID), the objective index, the journal instance, the outcome, the load
// it belongs to and the live registered NPCs near the player who may comment, followers or not. One prepared
// comment waits for a quiet world and is then posted once as dialogue.quest_comment through the narrator lane
// (NarratorDialogue::sendQuest); the server decides who speaks, if anyone. The quest.objective_displayed
// observation is a separate event this owner neither sends nor waits for.
//
// The nearby NPCs prepared with the change are offered unchanged: sendQuest reserves exactly that set in the
// dialogue owner's comment slot before posting, and the NPC the server picks speaks through that slot.
//
// Status: the event's thread, the journal write order and the instance identity were not yet observed in the game
// (see the quest objective trace runbook); every step refuses rather than guesses where they differ.

#pragma once

#include "core/LoadEpoch.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/quests/ObjectiveTransition.h"
#include "features/quests/QuestCommentQueue.h"

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    // Static owner, like the other features fed by GameEvents; its shared state is the queue, one armed comment
    // and two atomics.
    class QuestObjectiveComments {
    public:
        // NPCs offered as possible speakers at most; the server's QuestCommentSpeaker and the comment slot accept no more.
        static constexpr std::size_t MAX_CANDIDATES = DialogueRequests::MAX_QUEST_COMMENT_CANDIDATES;
        // Actors looked at for candidates at most, as for the idle NPC comment.
        static constexpr std::size_t MAX_ACTORS_SCANNED = 128;
        // The largest character_id the server accepts for an offered NPC (a signed 32-bit database key).
        static constexpr std::int64_t MAX_CHARACTER_ID = 2147483647;
        // A prepared comment is posted within this long of its change, or never.
        static constexpr auto SEND_WINDOW = std::chrono::seconds(60);

        // One NPC that may comment: its rid and the character_id the server registered it with this session. The
        // dialogue owner's type, so the offered list is reserved as it was prepared.
        using Candidate = QuestCommentCandidate;

        // One comment ready for the server: everything is a copy, so it may travel to any thread. occurrence is
        // the chain_id minted once for this change; gamets (game time) and gametm (PC clock tie-breaker) were read when
        // it was prepared.
        struct Prepared {
            LoadSession session;
            QuestCommentQueue::Key key;
            std::vector<Candidate> candidates;
            std::uint64_t manualSeen = 0;
            std::string occurrence;
            std::int64_t gamets = 0;
            std::int64_t gametm = 0;
        };

        // True on the runtime whose journal layout the plugin reads (QuestJournal::supported()). Elsewhere the
        // event is not subscribed at all.
        static bool supported();

        // From the GameEvents sink, inside the engine's callback. Classifies the change with ObjectiveTransition
        // and, for one the player could notice, copies its quest FormID and objective index while the event's
        // pointer is valid, queues them for the ready load and asks for one game-thread task. When the engine
        // sends the event from another thread, those two numbers are handed to one GameTask that records them.
        static void onObjectiveChanged(const RE::ObjectiveState::Event& argEvent);

        // Any thread: drops every queued change and the armed comment and forgets which objectives were prepared,
        // logging argReason. Called before a load or a new game; a later event of the old load is also refused by
        // its epoch. A comment already posted is the narrator lane's to retire.
        static void cancel(const char* argReason);

        // Game thread, from the player update, with argQuiet the caller's judgement that the world is idle. Offers
        // the armed comment to NarratorDialogue::sendQuest until it is sent or refused; it expires after
        // SEND_WINDOW. Returns at once when nothing is armed.
        static void poll(bool argQuiet);

        // The dialogue.quest_comment body of argPrepared without "candidates" and "narrator", which sendQuest adds
        // from the set it reserved and the narrator it froze.
        static nlohmann::json requestOf(const Prepared& argPrepared);

    private:
        // Game thread: queues one noticed change of argEpoch and asks for the drain task. Called directly from
        // the event on the game thread, or once from the task the event queued from another thread.
        static void record(std::uint64_t argEpoch, RE::FormID argQuestFormId, std::uint32_t argObjectiveIndex,
            ObjectiveTransition::Kind argKind);

        // Game thread, from the queued task: prepares every change still current and hands it on.
        static void drain();

        // Game thread: argObservation resolved again from its numbers into a prepared comment, or nothing with
        // the reason logged when its load, quest, objective, journal instance or identity no longer holds.
        static std::optional<Prepared> prepare(const QuestCommentQueue::Observation& argObservation);

        // Game thread: the registered NPCs of argSession near the player who may comment now, nearest first.
        static std::vector<Candidate> candidates(const LoadSession& argSession);

        // Game thread, after preparation: arms argPrepared for poll unless another comment is armed within its
        // window, in which case the newer one is refused, never the older one replaced.
        static void hand(Prepared argPrepared);
    };
}
