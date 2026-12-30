// Makes NPCs speak the server's AI lines: downloads the line's audio, plays it through
// AudioManager at the speaker's position, shows the subtitle, applies the expression and moves
// the mouth (LipSync). Lines are spoken one at a time, in the order they arrive.

#pragma once

#include "audio/AudioManager.h"
#include "audio/WavData.h"
#include "features/speech/LipSync.h"
#include "features/speech/ResolvedGesture.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <mutex>
#include <optional>
#include <string>
#include <thread>
#include <vector>
#include <utility>
#include <unordered_map>

namespace chim {
    // How a line ended, reported to SpeechLine::onEnded.
    enum class SpeechOutcome { SPOKEN, OUTPUT_COMPLETED, TEXT_COMPLETED, INTERRUPTED, SKIPPED };

    // What a tracked Rechat line proved it delivered, apart from its outcome: SPOKEN alone can mean its time ran
    // out without either. NONE until the line ends with its audio played to the end (AUDIO_COMPLETED) or, without
    // usable audio, with its subtitle shown for the whole reading time (SUBTITLE_COMPLETED).
    enum class SpeechOutputProof { NONE, AUDIO_COMPLETED, SUBTITLE_COMPLETED };

    struct NarratorPresentation {
        std::string name;
        std::shared_ptr<const WavData> audio;
        std::uint64_t admission;
        std::function<bool()> current;
    };

    // One line to speak, as the server describes it.
    struct SpeechLine {
        // Reference that speaks: an NPC, PLAYER_ID for the player, or NARRATOR_ID for the narrator.
        RE::FormID  speakerId = NARRATOR_ID;
        RE::FormID  listenerId = 0;
        // When set to another actor, the line also ends if that actor is gone. A narration part keeps
        // the NPC who owns the reply here so their departure stops the part while the narrator speaks.
        RE::FormID  groupActorId = 0;
        std::string text;
        // Text shown on screen; empty shows text.
        std::string subtitle;
        // Name a NARRATOR_ID line's subtitle is said by; empty uses the narrator's name.
        std::string subtitleSpeaker;
        // True for a line whose words are already on screen, such as a dialogue-menu choice (MenuVoice):
        // no subtitle is shown for it.
        bool hideSubtitle = false;
        // True for a background-channel line whose subtitle is shown only with [Dialogue] BackgroundSubtitles
        // enabled, when no foreground line is speaking and the speaker is within subtitle range.
        bool backgroundSubtitle = false;
        // A filler is disposable audio, never a dialogue result or a game subtitle.
        std::uint64_t fillerTicket = 0;
        std::uint64_t fillerConnection = 0;
        // True for a game dialogue line CHIM only gives a voice to (SilentLineVoice): the game is already saying it,
        // so the NPC's vanilla voice is not muted (muting stops the line being said), no fake dialogue is started
        // and the line is not added to the chat. Head tracking, lip sync and the expression still apply.
        bool gameLine = false;
        // Latin-alphabet version of text for lip sync, for languages written in other scripts.
        std::string phonetic;
        // Audio path under ApiUrl + /cache/audio/ (from dialogue.response); empty for a text-only line.
        std::string audioPath;
        // Audio already in memory, such as the assistant's answer; used instead of audioPath when set.
        std::shared_ptr<const WavData> audio;
        // A reading passage keeps its own chain/epoch checks, including when delivered as text.
        bool readingPassage = false;
        // A sung performance must have real audio and stops when the scene becomes unsafe.
        bool bardSong = false;
        // The performer's introduction to a song. Like the song, it replaces the bard's vanilla scene.
        bool bardPerformance = false;
        std::function<bool()> journalCurrent;
        std::function<bool()> journalActorsCurrent;
        // A companion comment keeps an independent encounter witness for audio or text delivery.
        RE::ActorHandle commentSpeaker;
        std::function<bool()> commentCurrent;
        std::function<bool()> commentActorsCurrent;
        std::function<void()> commentStarted;
        // Follow-up lines are suppressed if their exact actors cannot be checked before playback.
        bool rechatChild = false;
        // Stays true when a nearby turn borrows the shared overlap voice.
        bool backgroundConversation = false;
        // True tracks the line. A paused nearby turn returns no value and releases its start slot.
        std::function<std::optional<bool>()> checkRechatOutput;
        std::function<bool()> rechatActorsCurrent;
        // Called on the speaker's worker thread once a tracked Rechat line starts, with or without audio.
        std::function<void()> onRechatStarted;
        // Set before onEnded when a tracked Rechat line proved its output; only lines that ask for it get one.
        std::shared_ptr<std::atomic<SpeechOutputProof>> rechatOutputProof;
        // Plain Rechat lines only: false once the exchange the line was queued for has ended. Checked before the
        // line starts, so a line not yet started is skipped and one already playing finishes. It must not take a lock.
        std::function<bool()> rechatTurnCurrent;
        // Copied by sayGroup for a grouped Rechat segment after the parts pass groupRefusal. A caller
        // that sets it is refused. A grouped first part stops when its check fails; a plain root line does not.
        bool rechatGrouped = false;
        // Copied onto later parts only. Called on the speaker thread immediately before that part's download
        // so the active segment can be marked between parts. A caller that sets it is refused.
        std::function<void()> rechatBetweenParts;
        // Copied by sayGroup from the reading-chain epoch so a later turn stops this part. A caller that
        // sets it is refused. Plain lines are not bound.
        bool groupTurnBound = false;
        std::uint64_t groupReadingEpoch = 0;
        // Expression name such as DialogueHappy or MoodSad; empty keeps the face as it is.
        std::string expression;
        // Strength of the expression override, from 0 to 1: the server's speech.expression.strength, or
        // DEFAULT_EXPRESSION_STRENGTH when the server sent none.
        float       expressionStrength = DEFAULT_EXPRESSION_STRENGTH;
        // True when the expression belongs to this line only and the face is released when the line ends
        // (speech.expression.clear_on_end). False keeps the expression on the face, as before.
        bool        clearExpression = false;
        // The reply's own emotion word in lower case ("angry", or an NPC's custom word) and its strength
        // from 0 to 1 (weak 0.33, medium 0.66, strong 1, or the server's resolved value). Sent to DCMF
        // when DCMF Emotions is on; empty sends nothing.
        std::string emotion;
        float       emotionIntensity = 0.0f;
        // Named idle for an ordinary NPC line. Empty unless the reply carried a gesture that passed
        // the checks. The speaker plays it only after this line's voice has started.
        std::optional<ResolvedGesture> gesture;
        std::string utteranceId;
        // Server request and conversation this line answers (dialogue.result origin_request_id, chain_id).
        std::string requestId;
        std::string chainId;
        // Queued message the line came from (GET /api/v1/messages/{id}); 0 when it did not come from one.
        std::int64_t messageId = 0;
        // Extra loudness for the line, such as 1.3 for shouting.
        float       volumeBoost = 1.0f;
        bool        extraBark = false;
        // Wait for an authorized overlap window before competing for a voice start.
        std::function<void(int)> waitForOverlap;
        bool emergency = false;
        // SpeakerManager::microphoneEpoch() when the line's message was announced. A line announced
        // before or during a microphone hold is skipped, even when it is fetched after the hold.
        std::optional<std::uint64_t> microphoneEpoch;
        // LoadEpoch the line belongs to; 0 for a line not tied to a load. A line of a replaced game
        // never starts, and its game-thread work never touches an actor of the new game.
        std::uint64_t originEpoch = 0;
        // Called on the speaker's worker thread when the line ends (played, stopped part way, or never
        // played). Optional; must not touch game objects.
        std::function<void(SpeechOutcome)> onEnded;
        // Optional witness checked on the speaker thread before and during playback. Empty leaves the
        // line under the usual stop rules. When it returns false the line is skipped or interrupted.
        // It must not touch game objects or take a lock the caller holds across say() or sayGroup().
        std::function<bool()> playbackCurrent;
        // Game thread, after download and mouth waits, just before the actor starts the line.
        std::function<bool()> beforePresentation;
        // Remaining audible time for a dynamic reply, updated from actual device progress.
        std::shared_ptr<std::atomic<int>> remainingMs;
        std::shared_ptr<std::atomic_bool> interruptedByReply;
        // A text-only player echo has no playback slot or voice start time.
        bool silentPlayerEcho = false;
        // Speak my lines is on (result.speak_player_lines): the silent echo stays for its reading time and NPC lines wait for it.
        bool echoHoldsReply = false;
        // Reports only observed presentation on marked player lines.
        std::function<void(const char*, bool)> onPresentation;

        // Separate playback path with no actor, mouth, face or subtitle manager.
        std::optional<NarratorPresentation> narrator;

        static constexpr RE::FormID PLAYER_ID = 0x14;
        static constexpr RE::FormID NARRATOR_ID = 0;
        // Expression strength used when the server gives none.
        static constexpr float DEFAULT_EXPRESSION_STRENGTH = 0.9f;
    };

    // How a whole group of lines ended, reported once to SpeechGroup::onEnded.
    // OUTPUT_COMPLETED: every part played its audio to the end. TEXT_COMPLETED: every part was delivered,
    // at least one by its subtitle staying up for the part's whole time. UNCONFIRMED: something may have been
    // seen or heard, but at least one part was not proven delivered, so the group must not count as heard.
    // SKIPPED: no part showed or played anything.
    enum class SpeechGroupOutcome { OUTPUT_COMPLETED, TEXT_COMPLETED, UNCONFIRMED, SKIPPED };

    // The single report of a group: the overall outcome and what each part, in order, proved it delivered.
    struct SpeechGroupResult {
        SpeechGroupOutcome             outcome = SpeechGroupOutcome::SKIPPED;
        std::vector<SpeechOutputProof> partProofs;
    };

    // Ordinary lines of one reply that are queued together and spoken in order, such as a narrator part
    // followed by the NPC's own words. Each part is an ordinary SpeechLine whose speaker is NARRATOR_ID, for
    // the centered narrator voice, or the reply's one NPC. The group owns the single report. Books, comments,
    // combat barks, the player and the private narrator are refused. Rechat callbacks
    // stay off the parts; sayGroup copies the group's own check onto them after they are accepted.
    struct SpeechGroup {
        std::vector<SpeechLine> parts;
        // Shared by every part, as on SpeechLine; a part that sets a different value is refused.
        std::optional<std::uint64_t> microphoneEpoch;
        std::uint64_t                originEpoch = 0;
        // Optional Rechat start/refresh and actor check for the whole group. Copied onto the parts only
        // after groupRefusal. rechatFollowUp is true when this segment is not the root line.
        std::function<bool()> rechatCheck;
        std::function<bool()> rechatActors;
        // Called on later parts, immediately before their download, once the segment is already active.
        std::function<void()> rechatBetweenParts;
        bool rechatFollowUp = false;
        // Called exactly once for every group offered to sayGroup, on whichever thread ended it (a
        // refusal reports on the caller's thread). Must not touch game objects.
        std::function<void(const SpeechGroupResult&)> onEnded;
    };

    // Single shared speaker with its own worker thread. The worker never touches game objects: it
    // reads them through SKSE tasks, which also write the mouth frames.
    class SpeakerManager {
    public:
        static constexpr std::size_t MAX_QUEUED_LINES = 32;
        // Most parts one SpeechGroup may hold.
        static constexpr std::size_t MAX_GROUP_PARTS = 8;
        static constexpr auto        AUDIO_PATH_PREFIX = "/cache/audio/";
        // Longest wait for a game-thread task (loading screens can hold tasks back).
        static constexpr auto        GAME_THREAD_TIMEOUT = std::chrono::seconds(3);
        // Silence after the line's end before the next line starts, as the old plugin did.
        static constexpr double      TRAILING_SECONDS = 0.10;
        // How often a line waiting for a busy mouth checks it again.
        static constexpr auto        MOUTH_BUSY_POLL = std::chrono::milliseconds(250);
        // Scene Safety: how long a line waits for an NPC busy in a game scene or vanilla dialogue before it is
        // dropped. A reply to the player waits longer than a line an NPC started on its own.
        static constexpr auto        SCENE_HOLD = std::chrono::seconds(10);
        static constexpr auto        ADDRESSED_SCENE_HOLD = std::chrono::seconds(60);

        // Game thread only. Remember successful previews until the corresponding server echo arrives.
        static void showTypedLine(RE::Actor* argPlayer, const std::string& argText, const std::string& argChainId);

        // Returns the shared speaker. It lives for the whole process and is never destroyed.
        static SpeakerManager& get(std::size_t argChannel = 0);
        // The foreground queue is always available. Extra queues are reserved for independent NPC casts.
        static std::size_t queueCount();
        // One spare voice can finish the preceding turn while its reply begins.
        static bool extraVoiceAvailable();
        static std::size_t voiceSlots();

        // Starts the worker and the audio prefetch thread. Returns false, and logs why, when the worker cannot be
        // created; without the prefetch thread each line downloads its own audio as it starts.
        bool start();

        // Queues argLine (any thread). Returns false when the queue is full or the worker is not running.
        bool say(SpeechLine argLine);

        // Invalidate any pending or audible hesitation and reserve a fresh turn number.
        std::uint64_t cancelFiller();
        // Prepare at most one cached clip on the independent download thread.
        void offerFiller(std::uint64_t argTicket, std::chrono::steady_clock::time_point argSubmitted,
            std::uint64_t argConnection, std::uint64_t argEpoch, const std::string& argChain, RE::FormID argActor,
            std::vector<std::pair<std::string, std::string>> argClips);

        // Queues every part of argGroup at once, or none of them (any thread). The parts share one stop:
        // stopAll() or a microphone hold ends the part playing and skips the rest, so nothing plays after
        // it. Returns false when the group is refused; its onEnded is still called once, with SKIPPED, so
        // the caller must not report the refusal again. Its partProofs hold one NONE per part, or are empty
        // when the group has no parts or more than MAX_GROUP_PARTS, so an oversized group costs nothing per
        // part. A group without onEnded is refused unreported.
        bool sayGroup(SpeechGroup argGroup);

        // Drops every queued line and ends the one being spoken (any thread).
        void stopAll(bool argAllChannels = true);

        // Combat began (any thread): the line being heard is finished, every other line waiting or still
        // being prepared is reported skipped. Companion comment and combat bark lines are left alone.
        void dropWaitingLines();

        // A plugin interrupted argSpeakerId (an NPC, or NARRATOR_ID for narration lines; any thread): its waiting lines
        // are dropped and reported skipped, and its line being prepared or spoken stops. Other speakers are left alone.
        void stopSpeaker(RE::FormID argSpeakerId);

        // Stops a narrator line after its feature witness was invalidated.
        void stopObsoleteNarrator();

        // Only an invalidated comment owned by the current speech worker can be stopped here.
        void stopObsoleteCompanionComment();

        // Includes download and queued work, while excluding the comment itself.
        bool busyForCompanionComment();

        // Any thread, after a Rechat exchange ended: every queued plain line whose rechatTurnCurrent now returns false
        // is removed and reported skipped. Its prefetched audio is discarded with it. Lines already playing finish.
        void dropEndedRechatLines();

        // A new player turn withdraws passages and grouped dialogue of the previous chain, including
        // ones still downloading. Plain lines already queued are left to finish; plain Rechat lines are
        // withdrawn by dropEndedRechatLines() when their exchange ends.
        void setReadingChain(const std::string& argChain);

        // Any thread. True when argChain is already the chain being read. The chain and its epoch stay
        // as they are, so a guard line already queued on it is not cut. A different chain is not changed.
        bool retainReadingChain(const std::string& argChain);

        // Any thread. Publishes argChain when argStill returns true under the speaker lock. The same
        // chain is left in place without a new epoch. A false argStill changes nothing.
        bool adoptReadingChain(const std::string& argChain, const std::function<bool()>& argStill);

        // Any thread. Clears the reading chain only while it is still argChain, so a newer turn stays.
        bool releaseReadingChain(const std::string& argChain);

        // Push-to-talk: keeps every voice line silent while argTakeId records and is transcribed.
        // Queued lines and lines offered during the hold are reported SKIPPED, never replayed later.
        // Waits until the line being spoken has ended and the audio thread has carried out the stop,
        // up to argTimeout. Blocks, so call it from a worker thread: the speaker's own worker waits on
        // game-thread tasks. Returns false, with the hold released, when the voice did not stop in
        // time. A hold by a newer take replaces an older one.
        bool holdForMicrophone(std::uint64_t argTakeId, std::chrono::milliseconds argTimeout, const std::function<bool()>& argCurrent = {});

        // Ends the hold of argTakeId (any thread). Ignored when another take holds it now.
        void releaseMicrophone(std::uint64_t argTakeId);

        // Any thread. The actor whose line is being prepared or spoken, or 0 when none is.
        // The narrator's window returns 0. This reads the existing speak() line. It is not a new speech state.
        RE::FormID activeSpeaker();
        // Includes a speaker preparing to play on any channel.
        static bool isSpeaking(RE::FormID argActorId);

        // Name only the owner of the exact playing voice, never the next prepared line.
        RE::FormID audibleSpeaker(std::uint64_t argVoice);

        // Any thread. True while a line that argActorId speaks or is spoken to waits in the queue, or while
        // argActorId's own line is being prepared or spoken. HeadTracking asks before it releases an NPC.
        bool hasLineFor(RE::FormID argActorId);

        // Changes on explicit stops and when a microphone hold starts or ends.
        std::uint64_t microphoneEpoch() const { return currentMicrophoneEpoch.load(); }

        // Any thread. The value stopAll() and holdForMicrophone() increment before they stop a line.
        // releaseMicrophone() and setReadingChain() do not change it. A skipped or failed line does not either.
        std::uint64_t currentStopGeneration() const { return stopGeneration.load(); }

    private:
        // Only set while actorless playback has been admitted under mutex.
        std::function<bool()> activeNarrator;
        std::function<bool()> activeComment;
        bool processingOrdinaryLine = false;
        // Guarded by mutex from dequeue to completion, including a borrowed overlap voice.
        bool processingBackground = false;

        // What the game thread reports on each tick about the speaker and the listener.
        struct Snapshot {
            bool  speakerGone = false;
            bool  gamePaused = false;
            float muffle = 0.0f;
            float dropoff = 1.0f;
            float speakerX = 0, speakerY = 0, speakerZ = 0;
            float listenerX = 0, listenerY = 0, listenerZ = 0;
            float heading = 0;
        };

        // State shared between the worker and its game-thread tasks. Held by shared_ptr, so a task
        // that runs after the line ended still writes to valid memory.
        struct TickState {
            std::mutex        mutex;
            Snapshot          snapshot;
            // Only the game-thread task touches this line's visibility cache.
            std::chrono::steady_clock::time_point nextSightCheck{};
            bool obstructed = false;
            float lastMuffle = 0.0f;
            bool              hasSnapshot = false;
            std::atomic<bool> taskPending{false};
        };

        // The parts of one SpeechGroup collecting their outcomes; defined in the source file.
        struct GroupState;

        // A line's audio downloaded by the prefetch thread while the line before it plays. done is set once the
        // download ended; wav is then the audio, or nullptr when the download failed, as download() returns it.
        struct AudioPrefetch {
            std::mutex                     mutex;
            std::condition_variable        finished;
            bool                           done = false;
            std::shared_ptr<const WavData> wav;
        };

        // One queued line. A group part also holds its group and the place its proof is written. prefetch is set,
        // under mutex, once the prefetch thread has started downloading the line's audio.
        struct QueuedLine {
            SpeechLine                                       line;
            std::shared_ptr<GroupState>                      group;
            std::shared_ptr<std::atomic<SpeechOutputProof>> proof;
            std::shared_ptr<AudioPrefetch>                   prefetch;
        };

        explicit SpeakerManager(std::size_t argChannel) : channel(argChannel) {}
        const std::size_t channel;

        // Owned by this queue's worker. Adjacent segments can belong to one streamed reply.
        std::string previousRequest;
        RE::FormID previousSpeaker = 0;

        // Worker-owned, bounded like the queue. A late subtitle must not restart an expired scene wait.
        struct ExpiredReply {
            std::uint64_t epoch;
            RE::FormID    speaker;
            std::string   request;
        };
        std::deque<ExpiredReply> expiredSceneReplies;

        // Worker loop: takes the next line and speaks it, for the whole process.
        void run();

        // Prefetch loop: downloads the audio of the line that plays next while the worker is busy, for the whole process.
        void runPrefetch();

        // Speaks one line from start to end (worker thread). A group part passes argOutputProof, which is
        // set before the line's report when its audio or subtitle proved delivered. argPrefetch, when set, holds
        // the line's audio download that the prefetch thread already started.
        void speak(const SpeechLine& argLine, std::uint64_t argGeneration, GroupState* argGroup, std::atomic<SpeechOutputProof>* argOutputProof,
            const std::shared_ptr<AudioPrefetch>& argPrefetch);
        void speakNarrator(const SpeechLine& argLine, std::uint64_t argGeneration);

        // Returns why argGroup may not be queued, or nullptr when every part is an ordinary line.
        static const char* groupRefusal(const SpeechGroup& argGroup);

        // Calls argOnEnded with argResult, when set, logging a failing report instead of throwing.
        static void endGroup(const std::function<void(const SpeechGroupResult&)>& argOnEnded, const SpeechGroupResult& argResult);

        // Notes how one part of argGroup ended and, after its last part, reports the group once.
        static void recordGroupPart(const std::shared_ptr<GroupState>& argGroup, std::size_t argPart, SpeechOutcome argOutcome,
            SpeechOutputProof argProof);

        // Speaker thread. Waits while another mod marks argLine's speaker mouth-busy (MouthBusy or a busy override), up to
        // [Audio] MouthBusyWaitSeconds. False when the mouth is still busy then, or argStopped, a microphone
        // hold or a new load ends the wait first. The narrator never waits.
        bool waitForFreeMouth(const SpeechLine& argLine, const std::function<bool()>& argStopped);

        // Speaker thread. Waits until the player's silent echo subtitle has been on screen for its reading time, so the
        // reply does not replace it early. False when argStopped, a microphone hold or a new load ends the wait first.
        bool waitForPlayerEcho(const SpeechLine& argLine, const std::function<bool()>& argStopped);

        // Speaker thread. Scene Safety: waits while argLine's NPC speaker or NPC listener is in a game scene or in
        // vanilla dialogue with the player, up to SCENE_HOLD (ADDRESSED_SCENE_HOLD for a reply to the player).
        // False when the actor is still busy then, or argStopped, a microphone hold or a new load ends the wait.
        bool waitForFreeScene(const SpeechLine& argLine, const std::function<bool()>& argStopped);

        // True while argOriginEpoch (SpeechLine::originEpoch) is still the game being played.
        static bool isCurrent(std::uint64_t argOriginEpoch);

        // True while argOriginEpoch is still the loaded game, even while its readiness is suspended:
        // the line may then still clean up its own speaker. Read on the game thread.
        static bool ownsActor(std::uint64_t argOriginEpoch);

        // Game thread: removes the line's subtitle (when argClearSubtitle is true) and, when argMoveMouth, closes
        // the speaker's mouth. argGameLine: a game line (SpeechLine::gameLine) started no fake dialogue, so none is
        // ended. argClearExpression: the line set an expression that belongs to it alone, so the face is released.
        static void clearSpeaker(RE::FormID argSpeakerId, bool argMoveMouth, bool argGameLine = false, bool argFiller = false,
            bool argClearExpression = false, bool argClearSubtitle = true);

        // Any thread: true while a foreground line, foreground audio, player echo or microphone hold owns subtitle priority.
        static bool foregroundBusy();

        // Calls argLine.onEnded with argOutcome, when set.
        static void report(const SpeechLine& argLine, SpeechOutcome argOutcome, const char* argPresentation = nullptr, bool argSubtitleDispatched = false);

        // Downloads and parses the line's WAV, or returns nullptr for a text-only or failed line.
        std::shared_ptr<const WavData> download(const SpeechLine& argLine) const;

        // Game thread: shows the subtitle and applies the expression. Returns false when the speaker is
        // not loaded or is dead, so the line is skipped.
        static bool beginOnGameThread(const SpeechLine& argLine, std::atomic<bool>* argSubtitleDispatched);

        // Game thread: writes argFrame to the speaker's face (when argMoveMouth) and reads a snapshot.
        static Snapshot tickOnGameThread(RE::FormID argSpeakerId, bool argMoveMouth, const VisemeFrame& argFrame, TickState& argState);

        // Speaker position relative to the listener, turned by the listener's heading.
        static AudioPlacement placementFor(const Snapshot& argSnapshot);

        // Reading time for a line without audio, from its words and punctuation (old plugin's estimate).
        static double estimateSeconds(const std::string& argText);

        // Runs argWork on the game thread and waits for it, up to GAME_THREAD_TIMEOUT. Returns false on
        // timeout or when SKSE has no task interface.
        static bool runOnGameThread(std::function<void()> argWork);

        std::mutex              mutex;
        std::condition_variable wakeUp;
        std::deque<QueuedLine>  queue;
        std::thread             worker;
        // A single replaceable offer, protected by mutex. The speaker never waits for this download.
        void runFillers();
        std::thread fillerWorker;
        std::condition_variable fillerWake;
        std::atomic<std::uint64_t> fillerGeneration{1};
        std::optional<SpeechLine> fillerOffer;
        std::chrono::steady_clock::time_point fillerDue{};
        std::chrono::steady_clock::time_point playerFinished{};
        std::string lastFiller;
        std::unordered_map<RE::FormID, std::chrono::steady_clock::time_point> fillerCooldowns;
        // Woken when the line at the front of the queue may have changed: a line was queued or the worker took one.
        std::condition_variable prefetchWakeUp;
        std::thread             prefetcher;
        std::atomic<std::size_t> pendingEchoes{0};
        std::atomic_bool        running{false};
        // Incremented by stopAll() and holdForMicrophone(); the line being spoken stops when it changes.
        std::atomic<std::uint64_t> stopGeneration{0};
        // Incremented by dropWaitingLines(). takenDropGeneration is its value when the worker took the
        // current line; it is written under mutex by the worker and read only on the worker.
        std::atomic<std::uint64_t> dropGeneration{0};
        std::uint64_t              takenDropGeneration = 0;
        // The chain is read under mutex. The epoch also fences a passage already on the worker.
        std::string readingChain;
        std::atomic<std::uint64_t> readingEpoch{0};
        // Under mutex: true from the moment a line may make sound until it has ended, signalled on quiet.
        bool                    speaking = false;
        // Under mutex with speaking. The actor of that window. 0 for the narrator and when the window is empty.
        RE::FormID              speakingActor = 0;
        std::uint64_t           speakerVoice = 0;
        // Under mutex. Set for the whole of speak(), including the download before sound starts.
        RE::FormID              preparedSpeaker = 0;
        // Under mutex. The serial of the line in speak(), 0 when none; lineSerials hands out the next one.
        std::uint64_t           preparedLine = 0;
        std::uint64_t           lineSerials = 0;
        // The serial stopSpeaker() interrupted; the line with that serial stops at its next check.
        std::atomic<std::uint64_t> interruptedLine{0};
        std::condition_variable quiet;
        // Under mutex: the take that holds the microphone, 0 when none.
        std::uint64_t           microphoneHolder = 0;
        // Written under mutex, read by microphoneEpoch() without it.
        std::atomic<std::uint64_t> currentMicrophoneEpoch{0};
        // Foreground lines currently inside their speaking window across all channels.
        static inline std::atomic<int> activeForegroundLines{0};
    };
}
