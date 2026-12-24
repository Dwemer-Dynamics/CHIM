// Push-to-talk: while [Voice] PushToTalkKey is held the microphone records the player; on release the
// server turns the recording into text (POST /api/v1/speech/transcribe) and the text is sent as the
// player's line to the NPC chosen when the key went down. NPC voices stay silent from before the
// recording starts until the text is sent. See docs/design/push-to-talk.md.

#pragma once

#include "features/dialogue/DialogueRequests.h"
#include "features/narrator/NarratorDialogue.h"
#include "net/ApiClient.h"

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <string_view>
#include <thread>

namespace chim {
    // Single shared push-to-talk with one worker that records, uploads and hands back one take at a
    // time. The worker publishes a transcript for the next guarded gameplay poll.
    class PushToTalk {
    public:
        static constexpr auto TRANSCRIBE_PATH = "/api/v1/speech/transcribe";
        // Optional upload headers naming the listener and the playthrough of the take, so the server can
        // put that NPC's name in the recognizer's hint. Only these identifiers are sent, never a name.
        static constexpr auto LISTENER_RID_HEADER = "X-Chim-Listener-Rid";
        static constexpr auto PLAYTHROUGH_ID_HEADER = "X-Chim-Playthrough-Id";
        // Shorter recordings are taken for an accidental tap; the server refuses them as well.
        static constexpr auto MIN_RECORDING = std::chrono::milliseconds(300);
        // Longest wait for NPC voices to go quiet before recording; the take fails after it.
        static constexpr auto QUIET_TIMEOUT = std::chrono::seconds(4);
        // A recording whose loudest sample stays below this (about -44 dBFS) is silence; the server uses the same value.
        static constexpr int  SILENCE_PEAK = 200;
        // A stalled input loop must not retain a transcript or keep NPCs silent.
        static constexpr auto DELIVERY_TIMEOUT = std::chrono::seconds(1);

        // Returns the shared push-to-talk. It lives for the whole process and is never destroyed.
        static PushToTalk& get();

        // Worker-safe Win32 foreground check shared by the voice paths.
        static bool gameInForeground();

        // Starts the worker when [Voice] PushToTalkKey is set or argOpenMic (open mic is installed and
        // needs the worker for its takes) (kDataLoaded). Returns false when voice input stays off: no key
        // and no open mic, or the thread could not start.
        bool start(bool argOpenMic = false);
        // Handles only the explicit narrator press or the release of an originally latched narrator key.
        bool onNarratorKeyDown(bool argGesture = false);
        // A gesture owns its release until the second gesture or cancellation.
        void toggleGesture();
        bool onNarratorKeyUp();
        void cancelNarrator(std::uint64_t argAdmission, const char* argReason);

        // The key went down (a first press; key repeats arrive as held events and never get here).
        // Chooses the listener now, cancels the server's undelivered replies to the player
        // (DialogueRequests::cancelRepliesForMicrophone) and starts a new take, replacing any older one.
        void onKeyDown();

        // Records an ordinary press without reading engine state on the input thread.
        void queueKeyDown();

        // The key came up: the take being recorded is finished and transcribed.
        void onKeyUp();

        // Consumes a queued press and at most one transcript on the engine main thread.
        void onInputPoll();

        // A menu opened: ends the take when the menu pauses the game or is the dialogue, item or console menu.
        void onMenuOpened(std::string_view argMenuName);

        // Drops the take being recorded or transcribed (typed line, Cancel reply, chat opened, load,
        // focus lost, disconnect). Returns the new generation. Safe from any thread.
        std::uint64_t cancel(const char* argReason);

        // Game thread, read-only for CombatBark: true while input is blocked (inputBlocked) or a press,
        // take or transcript is in progress. Reads the take state under mutex and changes nothing.
        bool busyForCombatBark();

        // Game thread: open mic heard speech start (utterance argUtterance). Starts a take for it exactly as a
        // key press would (listener chosen now, undelivered replies cancelled, NPC voices held), except that
        // nothing is announced and the recording is the open mic utterance. Returns false, silently, when no
        // take can start (blocked input, no listener, not running).
        bool startOpenMicTake(std::uint64_t argUtterance);

        // Drops the current take only when it is an open mic take (muted, open mic stopped). Any thread.
        void cancelOpenMic(const char* argReason);

        // Any thread: true while a key-held push-to-talk take (not an open mic take) is pressed or in progress,
        // so open mic does not start another one.
        bool keyTakeActive();
        // Distinguish a held recording from a submitted take.
        bool recordingHeld();
        // Empty outside a current take. Reading the label never performs another target search.
        std::string recordingListener();

        // Any thread: true while an open mic take is in progress, from its start until its line is sent or dropped.
        bool openMicTakeActive();

        // Game thread: true when a line cannot be started now (pausing, dialogue, item or console menu, or the chat).
        static bool inputBlocked();

    private:
        friend class DialogueRequests;

        // Everything the worker needs about one press of the key.
        struct Take {
            std::uint64_t             id = 0;
            DialogueTarget            target;
            std::optional<NarratorDialogue::Turn> narrator;
            std::chrono::milliseconds maxLength{0};
            std::uint64_t             connection = 0;
            RE::FormID                cell = 0;
            // The open mic utterance this take uploads; 0 for a key-held take.
            std::uint64_t             openMic = 0;
            // Set for a take spoken to the in-game assistant: the load it was pressed in. Its text is sent as an
            // assistant turn, never to an NPC, and target stays empty.
            std::optional<LoadSession> assistant;
            bool gesture = false;
        };

        struct QueuedPress {
            std::uint64_t edge;
            std::uint64_t generation;
            std::uint64_t epoch;
            std::chrono::steady_clock::time_point expires;
        };

        struct Transcript {
            Take take;
            std::string text;
            std::chrono::steady_clock::time_point expires;
        };

        // The game thread owns the actors. The worker moves only the serialized request and publishes an ID.
        struct Targeting {
            Transcript line;
            std::vector<DialogueRequests::SpeechCandidate> candidates;
            std::string request;
            std::chrono::steady_clock::time_point deadline;
            std::stop_source stop;
            bool finished = false;
            std::string selected;
            bool ambiguous = false;
        };

        // Queues one targeting query and later consumes its accepted selection or local fallback.
        bool startTargeting(Transcript& argLine);
        void finishTargeting();
        void askForTarget(std::uint64_t argId, const std::string& argBody, std::stop_token argStop,
            std::chrono::steady_clock::time_point argDeadline);
        bool targetContextCurrent(const Take& argTake) const;

        PushToTalk() = default;

        // Worker loop: takes the waiting take and processes it, for the whole process.
        void run();

        // Worker: holds NPC voices quiet, listens, and publishes one expiring transcript.
        void process(const Take& argTake);

        // Worker: records and transcribes argTake. Returns the text to send, or nothing (the player
        // has been told why, unless the take was replaced or cancelled).
        std::optional<std::string> listen(const Take& argTake);

        // Serializes the final queue decision with cancellation. Null means the take is obsolete.
        // argPrepareBody is handed to ApiClient::post() unchanged.
        std::optional<bool> postVoice(std::uint64_t argTakeId, nlohmann::json argBody,
            ApiClient::Callback argCallback, const LoadSession& argSession, const std::string& argChainId,
            ApiClient::PrepareBody argPrepareBody = {});

        // Game thread: before an open mic take's line is sent, applies the loudness speech mode open mic chose.
        static void applyLoudness(const Take& argTake);

        // Shows "CHIM: argText" as a game notification, unless argTakeId was replaced or cancelled by then.
        void notify(const Take& argTake, const std::string& argText);

        // Optionally retire only the narrator take from one admission, or reserve a narrator press.
        std::uint64_t cancelTake(const char* argReason, std::uint64_t argAdmission, bool argReserveNarrator,
            const QueuedPress* argPress = nullptr);
        void startOrdinaryTake(const QueuedPress* argPress, bool argGesture = false);
        bool takeCurrent(const Take& argTake) const;

        // True while argTakeId is the latest take and was not cancelled (any thread).
        bool isCurrent(std::uint64_t argTakeId) const { return currentTake.load() == argTakeId; }

        std::mutex              mutex;
        std::condition_variable wakeUp;
        // Under mutex: pending work, completion, the held key's take, and the upload stop source.
        std::optional<QueuedPress> queuedPress;
        std::uint64_t           keyEdge = 0;
        std::optional<Take>     pending;
        std::optional<Transcript> transcript;
        std::optional<Targeting>  targeting;
        std::string             notice;
        std::uint64_t           heldTake = 0;
        std::uint64_t           gestureTake = 0;
        std::uint64_t           activeTake = 0;
        std::string             listenerLabel;
        // The open mic utterance of the current take, or 0 when the current take is key-held or there is none.
        std::uint64_t           openMicTake = 0;
        std::uint64_t           narratorPress = 0;
        std::uint64_t           narratorTakeAdmission = 0;
        std::stop_source        uploadStop{std::nostopstate};
        std::thread             worker;
        // Written under mutex, read anywhere.
        std::atomic<std::uint64_t> currentTake{0};
        // The take whose key was released.
        std::atomic<std::uint64_t> releasedTake{0};
        std::atomic<bool> running{false};
    };
}
