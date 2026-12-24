// Private narrator turns: typed and spoken input, replies and targets.
#pragma once

#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorCheckpoint.h"

#include <chrono>
#include <functional>
#include <nlohmann/json.hpp>
#include <optional>
#include <string>
#include <vector>

namespace chim {
    class NarratorDialogue {
    public:
        static constexpr auto TRANSCRIBE_PATH = "/api/v1/narrator/transcribe";
        // The shipped default narrator. The server refuses to retire it, so the plugin never offers to.
        static constexpr auto DEFAULT_NARRATOR_ID = "6e617272-6174-4f72-8d65-6661756c7401";
        // The chat's line target for the whole chorus, in place of an entry/definition pair.
        static constexpr auto GROUP_TARGET = "group";
        // The entry a turn speaks with, frozen when the turn begins: the selected narrator, or another narrator
        // the player talks to without selecting it (addressed). Replies and history are checked against this, never the selection. group marks a line to
        // the whole chorus: the entry stays empty until the server's route names the member it is for, which may
        // be the selected narrator, and a guest of that chain may be the selected narrator too. chosen marks an
        // automatic comment or book item of the selected narrator sent with speaker_choice: the answer may name
        // another ordinary member of the chorus, who then speaks, while the selection stays as it was.
        struct Addressee {
            std::string narratorId;
            std::string definitionId;
            bool addressed = false;
            bool group = false;
            bool chosen = false;
        };
        // Local playback permission travels with the input, including through push-to-talk transcription.
        struct Turn {
            NarratorCheckpoint::Operation checkpoint;
            std::uint64_t admission;
            Addressee addressee;
        };
        using VoiceCommit = std::function<bool(const std::function<bool()>&)>;
        // LoadReady is the one resolve SaveState's ready handler starts for a load; ChatRetry is a later
        // retry from the chat. Only a LoadReady restore of a saved checkpoint may arm a welcome.
        enum class LoadOrigin { ChatRetry, LoadReady };
        // An armed welcome begins within this long of the restore, or never.
        static constexpr auto WELCOME_WINDOW = std::chrono::seconds(60);
        // A requested book reading, or its next item, begins within this long of being armed, or never.
        static constexpr auto BOOK_WINDOW = std::chrono::seconds(120);

        // Resolves the exact co-save token after the ordinary save synchronization is queued.
        static void onLoad(const LoadSession& argSession, LoadOrigin argOrigin = LoadOrigin::ChatRetry);
        // API worker: this session's save/created or save/loaded returned 200. Authored sync waits for it.
        static void onSaveServerReady(const LoadSession& argSession);
        // Game thread, from the socket connection observer: asks for authored edits once this link's health
        // answer and the restored parent both allow it. A failed attempt is retried later, not held on the queue.
        static void onServerConnected();
        // Game thread, from the player update: sends an authored sync that has become due. It returns at once
        // when none is waiting, and never blocks the shared request queue.
        static void pollAuthoredSync();
        // Game thread, from the player update: begins the armed welcome once the closed game world is safe
        // and no other narrator or speech work is running; retires it when expired or superseded.
        static void pollWelcome();
        // Game thread, with the book menu showing argRid, a book this load already recorded: freezes the
        // selected ordinary narrator, its definition, the applied parent and the current admission, and arms
        // one reading request. It starts, or resumes a reading the applied checkpoint reports as waiting, only
        // once every menu has closed under that same admission. Returns false when nothing was armed, with the
        // reason (no narrator, no player update hook, no admission, narrator busy) shown as a short game notice.
        static bool requestBook(const LoadSession& argSession, const std::string& argRid);
        // The selected narrator's claim on the plain chat key in the book menu, frozen at the press from the
        // applied checkpoint of session: the entry, its approved definition and the checkpoint token as parent.
        struct BookSummaryClaim {
            LoadSession session;
            std::string narratorId;
            std::string definitionId;
            std::string parent;
        };
        // Game thread: the claim when argSession's applied checkpoint selects an ordinary narrator whose approved
        // definition has books_only_narrator exactly true; empty when nothing is selected, the switch is absent,
        // false or malformed, so the press keeps the NPC summary. Only reads; the book's capture is not consulted.
        static std::optional<BookSummaryClaim> claimBookSummary(const LoadSession& argSession);
        // Game thread, with the book menu showing argRid and argRecorded true only when the server recorded that
        // read in argClaim's load. Consumes the claim: whatever happens, the press never reaches an NPC. Arms one
        // private summary of that exact book, under the frozen narrator, definition, parent and raw admission,
        // which starts only once every menu has closed, as a book reading does. A missing capture, admission or
        // narrator, a changed checkpoint, or a narrator reply or book item already waiting refuses it with a
        // narrator status and leaves that other work running. Returns false when nothing was armed.
        static bool requestBookSummary(const BookSummaryClaim& argClaim, const std::string& argRid, bool argRecorded);
        // Game thread: true when argSession's applied checkpoint selects a narrator, the one a Smart Wait is told by. Only reads.
        static bool hasSelectedNarrator(const LoadSession& argSession);
        // Game thread, right after a finished Smart Wait's time.skip was queued with argWaitRequestId: arms the selected
        // narrator's private account of that wait (narrator/checkpoint generate with smart_wait {request_id}, the same
        // UUID as operation_id). It starts once every menu has closed, within BOOK_WINDOW. Returns false, telling the
        // player, when no narrator is selected or other narrator work is already waiting.
        static bool requestSmartWait(const LoadSession& argSession, const std::string& argWaitRequestId);
        // Any thread: drops an armed book request or continuation, logging argReason. A pending reply or
        // playback is left to the checkpoint's own cancellation.
        static void retireBook(const char* argReason);
        // Game thread, from the player update: begins the armed book item once the closed game world is safe
        // under its frozen admission and nothing else began since; retires it when expired or superseded.
        static void pollBook();
        // Any thread: a narrator reply is still being generated.
        static bool hasPendingReply();
        // Any thread: as hasPendingReply, except that the pending reply of the quest comment occurrence argChain
        // does not count. The quest comment's NPC reservation asks this, under the same lock, so its own optional
        // narrator reply never retires the NPC line of the same occurrence, while any other narrator reply does.
        static bool hasPendingReplyOtherThan(const std::string& argChain);
        // Any thread: how many manual narrator turns, book requests and cancels have begun. Automatic work keeps
        // the count it saw when it was decided and is retired once the count moves on.
        static std::uint64_t manualWorkCount();

        // One idle occurrence the narrator did not take, offered to the NPC owner. sessionId of session and
        // occurrenceId name it on the wire; the NPC request must use both unchanged.
        struct IdleCandidate {
            LoadSession session;
            std::string occurrenceId;
        };
        // Game thread, from the player update, with argQuiet the caller's judgement that the world is idle (no
        // speech, combat, attack, sneak, scene or dialogue). The narrator adds its own checks: no menu, chat
        // focus or voice take, nothing speaking and no reply, welcome, book item or trigger line waiting. After a
        // full quiet interval of the ready load, one occurrence rolls the selected narrator's bored chance once.
        // A hit posts the line through the pending reply with trigger {"kind":"bored","occurrence_id"} equal to
        // its operation_id and returns empty; any later refusal or failure ends that occurrence. Returns the
        // occurrence for at most one NPC only when the narrator is disabled, ineligible or the roll missed.
        // argWorldBlocker names the world check that failed (empty when argQuiet); when no idle moment came for
        // five minutes, an idle_wait log line says how long each check held the quiet interval back.
        static std::optional<IdleCandidate> pollIdle(bool argQuiet, std::string_view argWorldBlocker = {});
        // Game thread, for a confirmed conversation turn of argSession numbered argSequence from 1, which the
        // caller has already validated; argRechat says the ordinary rechat could continue there. Every turn
        // offered here counts towards the random cooldown; unoffered turns do not. Rolls the selected narrator's
        // random chance only on an open rechat turn, and returns true only when the line actually claimed the pending reply and was posted with
        // trigger {"kind":"random","occurrence_id"} equal to its operation_id. False leaves the ordinary rechat
        // to continue.
        static bool tryRandom(const LoadSession& argSession, std::uint64_t argSequence, bool argRechat);
        // Game thread: asks the selected narrator for the waiting plugin turn argTurnId (plugin.turn's turn id):
        // a generate with trigger {"kind":"plugin","occurrence_id":argTurnId}, a new operation_id and the current
        // scene, only while the narrator is quiet. argAnswer hears the server's answer on the API worker: its status,
        // and the skip reason of a 200 skip. Returns true only when the generate was posted.
        static bool requestPluginTurn(const LoadSession& argSession, const std::string& argTurnId,
            std::function<void(int, const std::string&)> argAnswer);
        // What became of the random line tryRandom took for turn argSequence of argSession. Pending while it is
        // generated or played; Resume once it was delivered, refused, failed or timed out, so the paused rechat
        // may continue if its turn is still current; Drop when manual narrator work, a cancel or a new load
        // retired it, or the line is unknown, so the paused rechat ends. Any thread; it never touches game state.
        enum class RandomSettlement { Pending, Resume, Drop };
        // Any thread: argSession is the ready load and its selected narrator has the random trigger switched on
        // with a chance above 0, so a rechat follow-up should wait for its turn's proof and be offered to tryRandom.
        // It only reads the applied selection; tryRandom still makes every check before anything is posted.
        static bool randomArmed(const LoadSession& argSession);
        static RandomSettlement randomSettlement(const LoadSession& argSession, std::uint64_t argSequence);

        // What sendQuest did with one quest comment: Wait while the narrator or the world is not quiet; Sent once
        // its single request is queued; Skipped when nothing was or ever will be sent for it.
        enum class QuestSend { Wait, Sent, Skipped };
        // Game thread, from the player update, with argQuiet the caller's judgement that the world is idle.
        // argBody is the whole dialogue.quest_comment request except "candidates" and "narrator"; its chain_id is
        // the occurrence. argCandidates (at most MAX_QUEST_COMMENT_CANDIDATES) is the one offered NPC set: it is
        // reserved with DialogueRequests::reserveQuestComment before the post and sent unchanged; a refused
        // reservation sends nothing. An occurrence of another load, or one manual narrator work followed since
        // argManualSeen, is skipped. Once quiet, a selected ordinary narrator with quest_comment_enabled exactly
        // true is frozen with its definition, applied parent and admission, and the pending reply is claimed under
        // the occurrence; otherwise "narrator" is null and only an NPC may be chosen. Nothing is sent when neither
        // could speak. The request posts once, and is withdrawn if any narrator turn or manual work follows first.
        // A validated NPC acceptance confirms its reserved pair and drops this occurrence's narrator claim; any
        // other NPC acceptance drops the claim, releases the reservation and asks the server to cancel. A narrator
        // reply plays only after the reservation was released while still current and unchosen; every other answer
        // releases the claim and the reservation, shows nothing and is never retried.
        static QuestSend sendQuest(const LoadSession& argSession, std::uint64_t argManualSeen, bool argQuiet,
            const std::vector<QuestCommentCandidate>& argCandidates, nlohmann::json argBody);

        static void onMessageAvailable(const nlohmann::json& argFrame);
        // Cancels argSession's pending reply, armed book item and playback. While the connection reports
        // narrator_cancel, the dropped generate is also cancelled on the server, best-effort, with argReason logged.
        static void cancel(const LoadSession& argSession, const char* argReason = "cancel");
        // Any thread: drops a pending reply nobody asked for (welcome, random, bored or quest line).
        static void dropPendingAutomatic(const char* argReason);
        // Game thread, after a player cell event: a change of place (an interior cell, or an exterior's
        // worldspace) cancels a pending private reply, with its generate.
        static void onPlayerCellChanged();
        // Empty while the player update hook runs; otherwise the one line the chat shows in the Private narrator
        // panel, since every automatic narrator feature starts from that update.
        static std::string automaticProblem();
        // The configured name of the entry the player now addresses, the selected narrator or another narrator
        // talked to privately; empty while an NPC is the target. Any thread.
        static std::string targetName(const LoadSession& argSession);
        // Game thread: drops the narrator target when the entry it names is no longer in the applied manifest,
        // such as a retired narrator or a selection that became null, so nothing is sent to an entry that is gone.
        static void dropMissingTarget(const LoadSession& argSession);

        // The chat target is opt-in; choosing an NPC leaves the saved narrator selection intact. A non-empty
        // argObject addresses that entry instead of the selected narrator: another narrator, which stays unselected. argGroup with no object addresses the whole chorus. Changing any of
        // them cancels the turn. The target lasts for this load only.
        static void setTarget(const LoadSession& argSession, bool argNarrator, std::string argObject = {}, bool argGroup = false);
        static bool isTarget(const LoadSession& argSession);
        // The whole chorus is the target, and the connection still reports narrator_group.
        static bool targetGroup(const LoadSession& argSession);
        // The addressed unselected narrator, or empty while the selected narrator or an NPC is the
        // target. An entry that has since become the selected narrator reads as empty.
        static std::string targetObject(const LoadSession& argSession);
        // Read the addressed entry's saved transcript without advancing the persistent checkpoint.
        static bool refreshObjectHistory(const LoadSession& argSession, const std::string& argObject, std::string_view argExpectedParent);
        static std::string status(const LoadSession& argSession);
        static std::optional<Turn> begin(const LoadSession& argSession, std::string_view argExpectedTarget = {});
        static std::optional<Turn> beginVoice(const LoadSession& argSession, std::uint64_t argAdmission);
        static bool voiceCurrent(const Turn& argTurn);
        static void voiceStatus(const Turn& argTurn, std::uint64_t argTake, std::string_view argText);
        static void retireVoiceStatus(std::uint64_t argTake);
        static bool sendLine(Turn argTurn, std::string argText);
        static bool sendVoice(Turn argTurn, std::string argText, VoiceCommit argCommit);
        static bool requestCommentary(Turn argTurn);
        // Updates only the selected narrator of the checkpoint the player saw.
        static bool updateProfile(const LoadSession& argSession, std::string_view argParent, std::string_view argTarget);
        static bool edit(const LoadSession& argSession, std::string argNarrator, nlohmann::json argSettings, std::string_view argExpectedParent);
        // argDone, when set, hears once on the API worker whether the selection was applied; never when this returns false.
        static bool select(const LoadSession& argSession, std::string argNarrator, std::string_view argExpectedParent,
            std::function<void(bool)> argDone = {});
        // Retires one entry through the checkpoint route ({"action":"retire", ..., "narrator_id"}), only while the
        // connection reports narrator_retire and never for DEFAULT_NARRATOR_ID. Answered like select and edit, with a
        // child manifest that leaves the entry out. False when nothing was sent.
        static bool retire(const LoadSession& argSession, std::string argNarrator, std::string_view argExpectedParent);

    private:
        static std::optional<Turn> beginTurn(const LoadSession& argSession, std::string_view argExpectedTarget, std::uint64_t argAdmission, bool argVoice);
        static bool sendInput(Turn argTurn, std::string argText, VoiceCommit argCommit);
    };
}
