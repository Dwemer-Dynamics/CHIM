// Voice export: sends one voice sample for every voice type in the load order to the server, which
// keeps it as a WAV file so TTS providers that clone voices from a sample (PocketTTS/audio.cpp) can
// speak with the game's own voices. Migrated from the previous CHIM plugin's sendAllVoices
// (Plugin/Papyrus.cpp), and started from the Utilities window.
// As the previous plugin did when an NPC was registered, it also sends the sample of each newly
// registered NPC's voice type by itself: the bundled one, or else the voice type's best genuine line,
// found among its loose and archived lines (VoiceArchiveIndex) and ranked by length, text and
// emotion. A voice type without one waits for a genuine line heard in game. Those uploads replace
// only a worse automatic sample on the server, never one from the export or TTS Studio.

#pragma once

#include "features/voices/VoiceArchiveIndex.h"

#include <nlohmann/json.hpp>

#include <atomic>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace chim {
    // Single shared export. Every public method runs on the game thread; the folder scan runs on a
    // short-lived thread of its own and the uploads on the ApiClient worker, and both hand their
    // results back to the game thread, so the export's state is only ever touched there.
    class VoiceExport {
    public:
        static constexpr auto UPLOAD_PATH = "/api/v1/tts/voice-sample";
        // Initialize CHIM's voice step: the game's voice type list, answered with those that have no sample yet.
        static constexpr auto VOICE_TYPES_PATH = "/api/v1/tts/voice-types";
        // The server refuses larger files; Skyrim's longest voice lines are far below it.
        static constexpr std::size_t MAX_SAMPLE_BYTES = 4194304;
        // The longest transcript the server keeps with a sample.
        static constexpr std::size_t MAX_REFERENCE_TEXT_BYTES = 2000;
        // Score of a bundled sample: chosen by hand, so no automatic line replaces it.
        static constexpr float       BUNDLED_SCORE = 100.0f;
        // Lines shorter than this make poor samples; longer than MAX_LINE_SECONDS the server cuts them (at 15 s).
        static constexpr float       MIN_LINE_SECONDS = 3.0f;
        static constexpr float       MAX_LINE_SECONDS = 14.5f;
        // Length assumed for a heard line before its file is read.
        static constexpr float       UNKNOWN_LINE_SECONDS = 6.0f;
        static constexpr std::size_t MIN_LINE_WORDS = 5;
        // A response acted with more than this percent of a non-neutral emotion counts as emotional.
        static constexpr int         STRONG_EMOTION_PERCENT = 50;
        // The longest lines of a voice type whose text is read, and how many per game-thread task (one, so no frame reads more than one line).
        static constexpr std::size_t MAX_RANKED_LINES = 24;
        static constexpr std::size_t RANK_BATCH = 1;
        // A line sent without its text read scores below any genuine line, so a heard one replaces it.
        static constexpr float       UNRANKED_SCORE_FACTOR = 0.25f;

        // What the Utilities window shows. Counts cover the current or last export.
        struct Progress {
            bool        running = false;
            // Voice types with a sample to send.
            std::size_t total = 0;
            std::size_t stored = 0;
            std::size_t failed = 0;
            // Voice types for which no sample was found (their dialogue is only in archives).
            std::size_t missing = 0;
            std::string message;
        };

        // Called on the game thread each time the progress changes.
        using ProgressHandler = std::function<void(const Progress&)>;

        // Returns the shared export.
        static VoiceExport& get();

        // Sets who hears about progress (the Utilities window). Call once, before start().
        void setProgressHandler(ProgressHandler argHandler);

        // Starts an export unless one is running. Returns false, and reports why, when it cannot start.
        void start();

        // Initialize CHIM's voice step: sends the voice type list, then exports only the voice types the
        // server has no sample for, and sends the list again as complete when every upload was stored.
        void startMissing();

        // Stops sending after the sample that is on its way; samples already stored stay on the server.
        void stop();

        // Returns the latest progress, such as for a window that just opened.
        const Progress& getProgress() const { return progress; }

        // Any thread: NPC argActorId of voice type argVoiceId (its key, as npc.add sends it) was
        // registered. The first time a voice type is seen its sample is sent; the actor is used to read
        // the text of the voice type's lines.
        void sendForNpc(const std::string& argVoiceId, RE::FormID argActorId);
        // Game thread only. An already uploaded sample may need warming again after a service restart.
        void warmListener(const std::string& argVoiceId, std::int64_t argCharacterId);

        // Any thread: argSpeakerId began dialogue line argInfoId. When the speaker's voice type is
        // waiting for a sample, the line's own voice file is sent as one.
        void onTopicBegin(RE::FormID argSpeakerId, RE::FormID argInfoId);

    private:
        // A voice type and the game file that will be sent as its sample.
        struct Candidate {
            std::string voiceId;
            // Below Data/, as the game's file system names it: Sound\Voice\Skyrim.esm\FemaleNord\x.fuz
            std::string resourcePath;
        };

        // A voice type still to be matched with a loose file, found on the game thread.
        struct VoiceTypeFolder {
            std::string voiceId;
            std::string pluginName;
            std::string editorId;
        };

        // What a voice line says and how, for ranking it as a sample.
        struct LineFacts {
            std::string text;
            bool        strongEmotion = false;
            // From a combat, detection, crime or breathing topic.
            bool        bark = false;
        };

        // One NPC voice sample to send: a known file, or a voice type whose lines are still to be ranked.
        struct NpcSample {
            Candidate                candidate;
            VoiceTypeFolder          folder;
            // An actor of the voice type, to read its lines' text with.
            RE::FormID               actorId = 0;
            std::optional<LineFacts> facts;
            // Sent as auto_score; 0 for a heard line, scored once its length is read.
            float                    score = 0.0f;
        };

        // One voice type's longest lines, ranked a few per game-thread task.
        struct Ranking {
            std::string              voiceId;
            RE::FormID               actorId = 0;
            std::vector<VoiceLine>   lines;
            std::size_t              next = 0;
            std::optional<NpcSample> best;
            float                    bestScore = -1.0f;
        };

        VoiceExport() = default;

        // Game thread: lists the voice types and starts the export; argMissingOnly asks the server first (startMissing).
        void begin(bool argMissingOnly);

        // Game thread: searches the loose voice folders on a thread of its own, then starts the uploads.
        void scan(std::vector<Candidate> argCandidates, std::vector<VoiceTypeFolder> argFolders);

        // Game thread: the server answered the voice type list with the voice types it has no sample for
        // (nothing when the answer was unusable); only those are exported.
        void onMissingListed(std::uint64_t argRunId, std::vector<Candidate> argCandidates, std::vector<VoiceTypeFolder> argFolders,
            std::optional<std::set<std::string>> argMissing);

        // The voice type list request; argFinal marks the voice step complete for this load order.
        nlohmann::json voiceTypesBody(bool argFinal) const;

        // Game thread: lists the loaded voice types, takes the bundled sample where there is one,
        // and leaves the others to the folder scan.
        void collectVoiceTypes(std::vector<Candidate>& argCandidates, std::vector<VoiceTypeFolder>& argFolders) const;

        // Any thread: returns the largest .fuz, .xwm or .wav below Data/Sound/Voice/<plugin>/<editor ID>
        // for each voice type, as a resource path; voice types without loose files are left out.
        static std::vector<Candidate> findLooseSamples(const std::vector<VoiceTypeFolder>& argFolders);

        // Any thread: the largest voice file of one voice type's folder, or nothing when it has none.
        static std::optional<Candidate> findLargestFile(const VoiceTypeFolder& argFolder);

        // Game thread: the folder scan finished; the uploads begin.
        void onCandidatesReady(std::uint64_t argRunId, std::vector<Candidate> argCandidates, std::size_t argMissing);

        // Game thread: reads the next sample and queues its upload, or ends the export when none is left.
        void sendNext();

        // Game thread: one upload finished; counts it and continues with the next sample.
        void onUploaded(std::uint64_t argRunId, const std::string& argVoiceId, int argStatus, bool argConnected, const std::string& argError);

        // Game thread: marks the export finished, tells the window and shows a notification.
        void finish(const std::string& argMessage);

        // Game thread: passes the progress to the handler.
        void report();

        // Game thread: starts the next NPC sample unless one is on its way. The folder search and the
        // upload each run on a short thread of their own, so the game never waits for either.
        void sendNextNpcSample();

        // Game thread: reads the sample file and uploads it with its score; the server keeps a better sample.
        void uploadNpcSample(NpcSample argSample);

        // Game thread: ranks the next few lines of argRanking, then sends the best one.
        void rankNextLines(std::shared_ptr<Ranking> argRanking);

        // How good a line is as a voice sample (longer, calm, full sentences score higher), or below 0
        // for one not worth sending. argSeconds is 0 when the length is not known yet.
        static float scoreLine(float argSeconds, const LineFacts& argFacts);

        // What response argResponse says and how, read from its topic's kind and the response itself.
        static LineFacts factsOf(const RE::DialogueResponse& argResponse, const RE::TESTopic* argTopic);

        // Game thread: the facts of response argResponse (from 1) of argInfo as argActor says it, or nothing.
        static std::optional<LineFacts> readLine(RE::Actor* argActor, RE::TESTopicInfo* argInfo, std::size_t argResponse);

        // The line form ID (inside its plugin) and response number in a voice file name
        // ("..._000C88ED_1.fuz"), or nothing for a name the game would not build.
        static std::optional<std::pair<RE::FormID, std::size_t>> parseLineName(const std::string& argPath);

        // Game thread: one NPC sample upload finished; a failed one may be tried again later.
        void onNpcUploaded(const std::string& argVoiceId, int argStatus, const std::string& argType, const std::string& argError);

        // Game thread: captures the voice file of the line argInfoId said by argSpeakerId, when its voice type waits for a sample.
        void captureFromLine(RE::FormID argSpeakerId, RE::FormID argInfoId);

        ProgressHandler       onProgress;
        Progress              progress;
        std::deque<Candidate> queue;
        // Changes with every start and stop, so late results of an older export are ignored.
        std::uint64_t         runId = 0;
        bool                  stopRequested = false;
        // True while the running export is startMissing()'s, and the voice type keys it sent.
        bool                  missingOnly = false;
        std::vector<std::string> voiceIds;

        // NPC samples, game thread only. A voice type is in npcVoicesHandled once it has been sent,
        // kept or queued this game; one without a genuine line waits in npcVoicesWaiting for a heard one.
        std::set<std::string>  npcVoicesHandled;
        std::set<std::string>  npcVoicesWaiting;
        std::deque<NpcSample>  npcQueue;
        bool                   npcBusy = false;
        std::string            listenerVoice;
        std::int64_t           listenerCharacter = 0;
        // The worker also releases this flag when the game rejects its completion task.
        std::atomic_bool       warming = false;
        bool                   retryWarm = false;
        // Read from any thread so heard lines cost nothing while no voice type waits.
        std::atomic_bool       anyVoiceWaiting = false;
    };
}
