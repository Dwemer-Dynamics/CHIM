// SpeakerManager implementation. The flow of one line (speak) replaces the old plugin's
// DownloadAndPlay: download, begin on the game thread, play, then tick until the line ends.

#include "features/connection/ServerHandshake.h"
#include "features/speech/SpeakerManager.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/references/ReferenceResolver.h"
#include "skyrim/GameTask.h"

#include "features/speech/FacialAnimation.h"
#include "features/speech/MouthBusy.h"
#include "features/plugins/ActorLocks.h"
#include "features/plugins/PluginApi.h"
#include "features/plugins/NpcOverrides.h"
#include "features/speech/NamedGesture.h"
#include "features/speech/HeadTracking.h"
#include "features/speech/VanillaVoiceMute.h"

#include "core/Config.h"
#include "skyrim/VrWrist.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"
#include "core/Text.h"
#include "features/dialogue/PlayerAttention.h"
#include "features/narrator/NarratorCheckpoint.h"
#include "features/npcs/ObjectNpcs.h"
#include "net/ApiClient.h"
#include "net/ServerSocket.h"
#include <random>
#include "skyrim/Papyrus.h"
#include "skyrim/Subtitles.h"
#include "ui/ChatView.h"
#include "skyrim/ActorCondition.h"
#include "skyrim/SpeakerEligibility.h"

#include <algorithm>
#include <cctype>
#include <format>
#include <cmath>
#include <future>
#include <system_error>
#include <thread>
#include <unordered_map>
#include <vector>

namespace chim {
    namespace {
        // Game-thread only. Cancelled chains may never receive an echo.
        std::deque<std::pair<std::string, std::string>> typedLines;

        // Ids the line already carries. SpeechLine does not keep a session id.
        std::string playbackIds(const SpeechLine& argLine) {
            const auto messageId = argLine.messageId > 0 ? std::to_string(argLine.messageId) : std::string("-");
            return std::format("message_id={} request_id={} chain_id={}", messageId, Log::shown(argLine.requestId), Log::shown(argLine.chainId));
        }

        // Expression names the server may send, mapped to the game's expression override index.
        const std::unordered_map<std::string, int> EXPRESSIONS = {
            {"DialogueAnger", 0}, {"DialogueFear", 1}, {"DialogueHappy", 2}, {"DialogueSad", 3}, {"DialogueSurprise", 4}, {"DialoguePuzzled", 5},
            {"DialogueDisgusted", 6}, {"MoodNeutral", 7}, {"MoodAnger", 8}, {"MoodFear", 9}, {"MoodHappy", 10}, {"MoodSad", 11},
            {"MoodSurprise", 12}, {"MoodPuzzled", 13}, {"MoodDisgusted", 14}, {"CombatAnger", 15}, {"CombatShout", 16}};
        // The emotion sent to DCMF when an NPC line ends, so a DCMF config lets the face go.
        constexpr auto ENDED_EMOTION = "neutral";

        // True when NPC line emotions go to DCMF ([LipSync] DCMFEmotions, DCMF loaded, not VR) instead of the
        // game's expression override.
        bool dcmfEmotions() {
            return Config::get().lipSync.dcmfEmotions && !REL::Module::IsVR() && GetModuleHandleA("DCMF.dll") != nullptr;
        }

        // The expression each NPC's face holds now, by FormID, numbered so a held release knows whether a later
        // line set or dropped the face meanwhile. Game thread only.
        std::unordered_map<RE::FormID, std::uint64_t> expressionTokens;
        std::uint64_t                                 nextExpressionToken = 0;

        // Game thread: notes that argActorId's face changed, so a release still waiting for it is called off.
        void noteExpressionChanged(RE::FormID argActorId) {
            expressionTokens[argActorId] = ++nextExpressionToken;
        }

        // Game thread: takes the expression override off argActor's face.
        void clearExpressionOverride(RE::Actor& argActor) {
            if (auto* face = argActor.GetFaceGenAnimationData()) {
                RE::BSSpinLockGuard lock(face->lock);
                face->ClearExpressionOverride();
                face->exprOverride = false;
            }
        }

        // The emotion DCMF shows on each NPC's face now, by FormID: sent when a line starts and let go with the
        // closing "neutral". The next line of a reply with the same emotion sends nothing, so the face is not
        // started over at each sentence. Each entry keeps the loaded game it was sent in, since DCMF starts over
        // with a new one. Game thread only.
        struct DcmfFace {
            std::string   emotion;
            std::uint64_t epoch = 0;
        };
        std::unordered_map<RE::FormID, DcmfFace> dcmfShown;

        // Game thread: lets argActorId's face go: the game expression override, and DCMF's emotion if one shows.
        void releaseFace(RE::FormID argActorId, RE::Actor* argActor) {
            if (const auto shown = dcmfShown.find(argActorId); shown != dcmfShown.end()) {
                const bool sameGame = shown->second.epoch == LoadEpoch::current();
                dcmfShown.erase(shown);
                if (sameGame) {
                    PluginApi::sendModEvent(PluginApi::LINE_EMOTION_EVENT, ENDED_EMOTION, 0.0f, argActorId);
                }
            }
            if (argActor) {
                clearExpressionOverride(*argActor);
            }
        }

        // Game thread: releases argActor's expression, or its DCMF emotion, after [LipSync] ExpressionHoldSeconds,
        // unless the NPC's next line changes the face first or another game is loaded. Each held release is one
        // short sleeping thread that then queues a game task; lines of one NPC play one after another, so only a
        // few wait at a time.
        void releaseExpressionLater(RE::Actor& argActor) {
            const auto actorId = argActor.GetFormID();
            const auto hold = Config::get().lipSync.expressionHoldSeconds;
            const auto* tasks = SKSE::GetTaskInterface();
            if (hold <= 0.0f || !tasks) {
                expressionTokens.erase(actorId);
                releaseFace(actorId, &argActor);
                return;
            }
            const auto token = expressionTokens[actorId];
            const auto epoch = LoadEpoch::current();
            try {
                std::thread([actorId, token, epoch, hold, tasks]() {
                    std::this_thread::sleep_for(std::chrono::duration<float>(hold));
                    GameTask::add(tasks, [actorId, token, epoch]() {
                        const auto held = expressionTokens.find(actorId);
                        if (LoadEpoch::current() != epoch || held == expressionTokens.end() || held->second != token) {
                            return;
                        }
                        expressionTokens.erase(held);
                        auto* actor = RE::TESForm::LookupByID<RE::Actor>(actorId);
                        releaseFace(actorId, actor && actor->Is3DLoaded() ? actor : nullptr);
                    });
                }).detach();
            } catch (const std::system_error& argError) {
                // Without a timer thread the face is released now rather than kept forever.
                spdlog::warn("expression_hold_failed actor={:08X} code={}", actorId, argError.code().value());
                expressionTokens.erase(actorId);
                releaseFace(actorId, &argActor);
            }
        }

        // True when beginOnGameThread sets argLine's expression on the speaker's face and the line asks for it
        // to be released when it ends. A line whose emotion goes to DCMF sets no expression; DCMF lets the face
        // go itself on the closing "neutral", so its exit transition is never cut short.
        bool releasesExpression(const SpeechLine& argLine) {
            if (!argLine.clearExpression || argLine.speakerId == SpeechLine::NARRATOR_ID || !EXPRESSIONS.contains(argLine.expression)) {
                return false;
            }
            const bool toDcmf = !argLine.emotion.empty() && argLine.speakerId != SpeechLine::PLAYER_ID && !argLine.gameLine && dcmfEmotions();
            return !toDcmf;
        }

        // While this is above 0 the engine treats the actor as talking, so it does not reset the mouth.
        constexpr float SPEAKING_VOICE_TIMER = 10.0f;
        // The longest text one private narrator cue page shows, in bytes.
        constexpr std::size_t NARRATOR_PAGE_BYTES = 160;
        // The shortest time one page of a reply with audio stays on screen.
        constexpr double NARRATOR_PAGE_MIN_SECONDS = 1.5;

        bool isPageSpace(char argCharacter) {
            return argCharacter == ' ' || argCharacter == '\n' || argCharacter == '\r' || argCharacter == '\t';
        }

        // Splits argText into cue pages of at most argLimit bytes. A page ends after the last space that fits, so
        // a word is never split unless it alone is longer than a page; then it is cut at a UTF-8 character
        // boundary. Pages carry no leading or trailing white space.
        std::vector<std::string> narratorPages(const std::string& argText, std::size_t argLimit) {
            std::vector<std::string> pages;
            std::size_t offset = 0;
            while (offset < argText.size()) {
                while (offset < argText.size() && isPageSpace(argText[offset])) {
                    ++offset;
                }
                if (offset >= argText.size()) {
                    break;
                }
                auto page = Text::limit(argText.substr(offset), argLimit);
                auto used = page.size();
                if (used == 0) {
                    break;
                }
                if (offset + used < argText.size() && !isPageSpace(argText[offset + used])) {
                    std::size_t space = page.size();
                    while (space > 0 && !isPageSpace(page[space - 1])) {
                        --space;
                    }
                    if (space > 0) {
                        used = space;
                        page.resize(space);
                    }
                }
                while (!page.empty() && isPageSpace(page.back())) {
                    page.pop_back();
                }
                if (!page.empty()) {
                    pages.push_back(std::move(page));
                }
                offset += used;
            }
            return pages;
        }

        // Public inline narration is voiced by the selected private narrator, so Recent Context names it with that
        // narrator's configured name; without one it names the NPC who owns the reply, and never a fixed label.
        std::string inlineNarrationAuthor(const SpeechLine& argLine) {
            if (const auto session = LoadEpoch::sessionOf(argLine.originEpoch)) {
                if (const auto manifest = NarratorCheckpoint::view(*session); manifest && !manifest->name.empty()) {
                    return manifest->name;
                }
            }
            if (argLine.groupActorId != 0 && argLine.groupActorId != argLine.speakerId) {
                if (auto* owner = RE::TESForm::LookupByID<RE::Actor>(argLine.groupActorId)) {
                    return Text::from(owner->GetDisplayFullName());
                }
            }
            return {};
        }

        // The actor that speaks argSpeakerId: the player stands in for the narrator.
        RE::Actor* speakerActor(RE::FormID argSpeakerId) {
            if (argSpeakerId == SpeechLine::NARRATOR_ID || argSpeakerId == SpeechLine::PLAYER_ID) {
                return RE::PlayerCharacter::GetSingleton();
            }
            return RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
        }

        constexpr RE::FormID IDLE_LUTE_START = 0x96F8D;

        // Read the live scene only on the game thread, before playback and at each speech tick. Only the player
        // ends a song: leaving the bard's cell, dying, or a new line or cancel (the stop generation). Combat does not.
        // The player is the singer in the chat's Perform mode (PlayerSong) and only needs to be alive.
        bool canPerform(RE::Actor* argActor) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return player && argActor && !argActor->IsDead() && !player->IsDead() &&
                (argActor == player || (player->GetParentCell() && player->GetParentCell() == argActor->GetParentCell()));
        }

        // True while argActor, the voice of argSpeakerId, can speak. The player and the narrator, who is
        // voiced through the player, only need to be alive; an NPC must also be conscious.
        bool ableToSpeak(RE::Actor& argActor, RE::FormID argSpeakerId) {
            const bool npc = argSpeakerId != SpeechLine::NARRATOR_ID && argSpeakerId != SpeechLine::PLAYER_ID;
            return npc ? SpeakerEligibility::conscious(argActor) : !argActor.IsDead();
        }

        // Game thread. Why an NPC line's speaker or NPC listener is busy in the game (Scene Safety), or nullptr.
        // Lines of the player and the narrator, object NPCs, the game's own lines and bard songs with their
        // introductions (which replace the bard's performance scene) are never held.
        const char* lineBusyReason(RE::FormID argSpeakerId, RE::FormID argListenerId, bool argGameLine, bool argBardSong) {
            if (argGameLine || argBardSong || argSpeakerId == SpeechLine::NARRATOR_ID || argSpeakerId == SpeechLine::PLAYER_ID) {
                return nullptr;
            }
            for (const auto actorId : {argSpeakerId, argListenerId}) {
                if (actorId == SpeechLine::NARRATOR_ID || actorId == SpeechLine::PLAYER_ID) {
                    continue;
                }
                auto* actor = RE::TESForm::LookupByID<RE::Actor>(actorId);
                if (const auto* reason = actor ? SpeakerEligibility::busyReason(*actor) : nullptr) {
                    return reason;
                }
            }
            return nullptr;
        }

        // Game thread. Speaker and listener keep their vanilla voice silent for [Audio]
        // VanillaVoiceRestoreSeconds after a line, so they do not bark between Rechat turns, and keep
        // looking at each other for [Audio] HeadTrackingReleaseSeconds, so the next line of the same
        // exchange does not turn the head again; a new line for either in that time keeps both.
        // Ids CHIM did not mute or turn (player, narrator, 0) are ignored.
        void releaseLineActors(RE::FormID argSpeakerId, RE::FormID argListenerId) {
            const auto& audio = Config::get().audio;
            VanillaVoiceMute::releaseLater(argSpeakerId, audio.vanillaVoiceRestoreSeconds);
            HeadTracking::releaseLater(argSpeakerId, audio.headTrackingReleaseSeconds);
            if (argListenerId != argSpeakerId) {
                VanillaVoiceMute::releaseLater(argListenerId, audio.vanillaVoiceRestoreSeconds);
                HeadTracking::releaseLater(argListenerId, audio.headTrackingReleaseSeconds);
            }
        }

        // Head node position, or the reference position when the head is not loaded.
        RE::NiPoint3 headPosition(RE::Actor* argActor) {
            if (auto* root = argActor->Get3D()) {
                if (auto* head = root->GetObjectByName("NPC Head [Head]")) {
                    const auto& position = head->world.translate;
                    if (std::isfinite(position.x) && std::isfinite(position.y) && std::isfinite(position.z)) {
                        return position;
                    }
                }
            }
            return argActor->GetPosition();
        }

        // Check both ways another plugin can take control of the mouth.
        bool mouthBusy(const SpeechLine& argLine) {
            return argLine.speakerId != SpeechLine::NARRATOR_ID &&
                (MouthBusy::isBusy(argLine.speakerId) || NpcOverrides::get().isBusy(argLine.speakerId));
        }

        // One short reservation per start. No scheduler lock is held during game tasks or audio work.
        class SpeechStart {
        public:
            SpeechStart() = default;
            SpeechStart(const SpeechStart&) = delete;
            SpeechStart& operator=(const SpeechStart&) = delete;

            // A failed actor check, cancellation or exception must release the slot without adding a gap.
            ~SpeechStart() {
                release();
            }

            // Let another channel start while this actor is unavailable.
            void release() {
                if (waiting || reserved) {
                    std::lock_guard lock(startMutex);
                    std::erase(waiters, this);
                    waiting = false;
                    if (reserved) {
                        starting = false;
                        reserved = false;
                    }
                }
            }

            // Vary only the duration already authorized for this handoff.
            static int overlap() {
                std::lock_guard lock(startMutex);
                return vary(std::clamp(static_cast<int>(ServerHandshake::get().conversations().overlapMs), 0, 400), false);
            }

            // Each worker can have just one candidate. Give simultaneous player speech one audio tick to register.
            bool wait(bool argPlayer, bool argEmergency, const std::function<bool()>& argCancelled) {
                if (!ConversationRegistry::enabled() || ServerHandshake::get().conversations().gap <= 0) {
                    return true;
                }
                const auto ready = Clock::now() + (argPlayer ? Clock::duration::zero() : AudioManager::AUDIO_TICK);
                {
                    std::lock_guard lock(startMutex);
                    player = argPlayer;
                    waiters.push_back(this);
                    waiting = true;
                }
                while (!argCancelled()) {
                    {
                        std::lock_guard lock(startMutex);
                        const auto now = Clock::now();
                        const auto first = std::ranges::find_if(waiters, [](const auto* entry) { return entry->player; });
                        const auto* next = first == waiters.end() ? waiters.front() : *first;
                        if (!starting && next == this && now >= ready &&
                            (now >= nextStart || (argEmergency && nextStart - now > std::chrono::seconds(1)))) {
                            std::erase(waiters, this);
                            waiting = false;
                            reserved = true;
                            starting = true;
                            return true;
                        }
                    }
                    std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
                }
                return false;
            }

            // Anchor the next gap to device admission, never to download, queueing or subtitle preparation.
            void submitted(const AudioManager& argAudio, std::uint64_t argId) {
                if (!reserved) {
                    return;
                }
                const auto deadline = Clock::now() + SpeakerManager::GAME_THREAD_TIMEOUT;
                while (argId && argAudio.appliedId() < argId && Clock::now() < deadline) {
                    std::this_thread::sleep_for(std::chrono::milliseconds(1));
                }
                std::lock_guard lock(startMutex);
                if (argId && (argAudio.playingId() == argId || argAudio.completedId() == argId)) {
                    const int gap = static_cast<int>(std::lround(ServerHandshake::get().conversations().gap * 1000));
                    nextStart = Clock::now() + std::chrono::milliseconds(vary(gap, true));
                }
                starting = false;
                reserved = false;
            }

        private:
            // Called under startMutex. Integer millisecond bounds keep overlap at or below its maximum.
            static int vary(int argDuration, bool argSymmetric) {
                const int spread = argDuration * static_cast<int>(ServerHandshake::get().conversations().variation) / 100;
                if (!spread) {
                    return argDuration;
                }
                static std::mt19937 engine(std::random_device{}());
                return std::uniform_int_distribution<int>(argDuration - spread, argDuration + (argSymmetric ? spread : 0))(engine);
            }

            using Clock = std::chrono::steady_clock;
            inline static std::mutex startMutex;
            inline static std::vector<SpeechStart*> waiters;
            inline static Clock::time_point nextStart{};
            inline static bool starting = false;
            bool player = false;
            bool waiting = false;
            bool reserved = false;
        };

        // Marks the speaker quiet again when speak() leaves, on every path, and wakes a waiting hold.
        class SpeakingScope {
        public:
            // speaking was set to true under argMutex by the caller. actor is cleared with it.
            // argForegroundCounter tracks foreground lines so background subtitles yield without taking a queue lock.
            SpeakingScope(std::mutex& argMutex, bool& argSpeaking, RE::FormID& argActor, std::condition_variable& argQuiet,
                std::atomic<int>* argForegroundCounter = nullptr) :
                mutex(argMutex), speaking(argSpeaking), actor(argActor), quiet(argQuiet), foregroundCounter(argForegroundCounter) {
                if (foregroundCounter) {
                    ++(*foregroundCounter);
                }
            }

            // Runs after the line's audio was stopped and its face handed back.
            ~SpeakingScope() {
                if (foregroundCounter) {
                    --(*foregroundCounter);
                }
                {
                    std::lock_guard lock(mutex);
                    speaking = false;
                    actor = 0;
                }
                quiet.notify_all();
            }

            SpeakingScope(const SpeakingScope&) = delete;
            SpeakingScope& operator=(const SpeakingScope&) = delete;

        private:
            std::mutex&              mutex;
            bool&                    speaking;
            RE::FormID&              actor;
            std::condition_variable& quiet;
            std::atomic<int>*        foregroundCounter = nullptr;
        };

        // Holds the actor whose line is inside speak(), including the download before sound starts.
        // Cleared when speak() returns. This is the same line the speaking window already owns.
        class PreparedSpeaker {
        public:
            // Records the actor for the whole of speak(), before sound starts, together with a new line serial, so
            // stopSpeaker() can name this one line (the narrator's actor is 0, so the serial says a line is there).
            PreparedSpeaker(std::mutex& argMutex, RE::FormID& argSlot, std::uint64_t& argLineSlot, std::uint64_t& argNextLine, RE::FormID argActor)
                : mutex(argMutex), slot(argSlot), lineSlot(argLineSlot) {
                std::lock_guard lock(mutex);
                slot = argActor;
                lineSlot = ++argNextLine;
                line = lineSlot;
            }

            // Clears that record when speak() leaves, on every path.
            ~PreparedSpeaker() {
                std::lock_guard lock(mutex);
                slot = 0;
                lineSlot = 0;
            }

            // The serial of the line this scope records.
            std::uint64_t serial() const {
                return line;
            }

            PreparedSpeaker(const PreparedSpeaker&) = delete;
            PreparedSpeaker& operator=(const PreparedSpeaker&) = delete;

        private:
            std::mutex&    mutex;
            RE::FormID&    slot;
            std::uint64_t& lineSlot;
            std::uint64_t  line = 0;
        };
    }

    // Shared by the parts of one group. The mutex only guards the outcomes; onEnded is called after it is released.
    struct SpeakerManager::GroupState {
        // Stop generation when the group was queued, written and read under SpeakerManager::mutex.
        std::uint64_t                                 generation = 0;
        // Only this group's speaker worker reads or updates the last audible part.
        std::optional<RE::FormID>                     audioSpeaker;
        std::mutex                                    mutex;
        std::vector<std::optional<SpeechOutcome>>     outcomes;
        std::vector<SpeechOutputProof>                proofs;
        std::size_t                                   remaining = 0;
        std::function<void(const SpeechGroupResult&)> onEnded;
    };

    std::size_t SpeakerManager::queueCount() {
        // Allocate workers once, but only admit work to channels allowed by the current settings.
        const auto policy = ServerHandshake::get().conversations();
        return policy.ready ? static_cast<std::size_t>(std::min(1 + policy.background, policy.voices)) : 1;
    }

    SpeakerManager& SpeakerManager::get(std::size_t argChannel) {
        // Process lifetime, so no worker is joined during DLL teardown.
        static const auto queues = [] {
            std::array<SpeakerManager*, AudioManager::MAX_CHANNELS> result{};
            for (std::size_t i = 0; i < result.size(); ++i) {
                result[i] = new SpeakerManager(i);
            }
            return result;
        }();
        return *queues.at(argChannel);
    }

    // The discretionary voice is available only once its worker has started.
    bool SpeakerManager::extraVoiceAvailable() {
        return get(AudioManager::EXTRA_VOICE).running.load() &&
            ServerHandshake::get().conversations().voices > static_cast<int>(queueCount());
    }

    // Cleanup must include a started extra worker even after a disconnect.
    std::size_t SpeakerManager::voiceSlots() {
        return get(AudioManager::EXTRA_VOICE).running.load() ? AudioManager::MAX_CHANNELS : queueCount();
    }

    bool SpeakerManager::start() {
        // AudioManager is started here, with the distance setting, so speech owns its audio setup.
        std::lock_guard lock(mutex);
        if (running) {
            return true;
        }
        const auto& audio = Config::get().audio;
        if (!AudioManager::get().start(audio.distanceScaler, Config::get().vr, static_cast<float>(ServerHandshake::get().conversations().volume) / 100.0f)) {
            return false;
        }
        try {
            worker = std::thread(&SpeakerManager::run, this);
        } catch (const std::system_error& argError) {
            spdlog::error("speech_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        // Scene workers resolve one line at a time and never need player fillers.
        if (channel != 0) {
            running = true;
            return true;
        }
        // Speech works without it: each line then downloads its own audio as it starts, as before.
        try {
            prefetcher = std::thread(&SpeakerManager::runPrefetch, this);
        } catch (const std::system_error& argError) {
            spdlog::warn("speech_prefetch_disabled reason=thread_start_failed code={}", argError.code().value());
        }
        try {
            fillerWorker = std::thread(&SpeakerManager::runFillers, this);
        } catch (const std::system_error& argError) {
            spdlog::warn("filler_voices_disabled code={}", argError.code().value());
        }
        running = true;
        return true;
    }

    // A late acknowledgement or download cannot revive a superseded turn.
    std::uint64_t SpeakerManager::cancelFiller() {
        const auto next = ++fillerGeneration;
        fillerWake.notify_one();
        return next;
    }

    // Decide once per accepted player line. No game objects are accessed on the HTTP thread.
    void SpeakerManager::offerFiller(std::uint64_t argTicket, std::chrono::steady_clock::time_point argSubmitted,
        std::uint64_t argConnection, std::uint64_t argEpoch, const std::string& argChain, RE::FormID argActor,
        std::vector<std::pair<std::string, std::string>> argClips) {
        using namespace std::chrono;
        if (argActor == SpeechLine::PLAYER_ID || argActor == SpeechLine::NARRATOR_ID || !argActor || argClips.empty()) {
            return;
        }
        std::lock_guard lock(mutex);
        if (!fillerWorker.joinable() || fillerGeneration != argTicket || readingChain != argChain || microphoneHolder) {
            return;
        }
        static std::mt19937 random(std::random_device{}());
        if (!std::bernoulli_distribution(0.5)(random)) {
            return;
        }
        std::erase_if(argClips, [this](const auto& argClip) {
            const auto& file = argClip.first;
            return file.size() != 68 || !file.ends_with(".wav") || file.find_first_not_of("0123456789abcdef") != 64 ||
                argClip.second.empty() || argClip.second.size() > 64 || argClip.second == lastFiller;
        });
        if (argClips.empty()) {
            return;
        }
        const auto& clip = argClips[std::uniform_int_distribution<std::size_t>(0, argClips.size() - 1)(random)];
        SpeechLine line;
        line.speakerId = argActor;
        line.listenerId = SpeechLine::PLAYER_ID;
        line.originEpoch = argEpoch;
        line.chainId = argChain;
        line.fillerTicket = argTicket;
        line.fillerConnection = argConnection;
        line.text = clip.second;
        line.audioPath = clip.first;
        line.hideSubtitle = true;
        fillerOffer = std::move(line);
        fillerDue = argSubmitted + milliseconds(std::uniform_int_distribution<int>(2000, 3000)(random));
        fillerWake.notify_one();
    }

    // One pending clip at most. A cache miss, slow download or busy speaker simply loses the opportunity.
    void SpeakerManager::runFillers() {
        using namespace std::chrono;
        for (;;) {
            try {
                std::unique_lock lock(mutex);
                fillerWake.wait(lock, [this]() { return fillerOffer.has_value(); });
                auto line = std::move(*fillerOffer);
                fillerOffer.reset();
                auto due = fillerDue;
                const auto cancelled = [&]() { return fillerGeneration != line.fillerTicket || readingChain != line.chainId; };
                if (cancelled()) {
                    continue;
                }
                lock.unlock();
                line.audio = download(line);
                lock.lock();
                if (!line.audio || line.audio->durationSeconds() > 3.0 || cancelled() || steady_clock::now() > due) {
                    continue;
                }
                // Count silence from the end of the player's spoken line if it played after submission.
                fillerWake.wait_until(lock, due, cancelled);
                if (processingOrdinaryLine && preparedSpeaker == SpeechLine::PLAYER_ID) {
                    fillerWake.wait_for(lock, seconds(15), [&]() { return cancelled() || !processingOrdinaryLine; });
                }
                if (playerFinished > due - seconds(2)) {
                    due = playerFinished + seconds(2);
                    fillerWake.wait_until(lock, due, cancelled);
                }
                const auto now = steady_clock::now();
                std::erase_if(fillerCooldowns, [now](const auto& argEntry) { return argEntry.second <= now; });
                if (cancelled() || now > due + milliseconds(250) || microphoneHolder || processingOrdinaryLine ||
                    preparedSpeaker || speaking || !queue.empty() || fillerCooldowns.contains(line.speakerId) ||
                    line.text == lastFiller || !isCurrent(line.originEpoch)) {
                    continue;
                }
                queue.push_back(QueuedLine{std::move(line), nullptr, nullptr});
                wakeUp.notify_one();
            } catch (const std::exception&) {
                spdlog::warn("filler_voice_skipped reason=prepare_failed");
            }
        }
    }

    bool SpeakerManager::say(SpeechLine argLine) {
        // Bounded: a flood of lines is refused and logged, never buffered without limit. While the
        // microphone is held, and for lines announced before the last hold ended, the line is
        // reported skipped so the server does not wait for it.
        if (!isCurrent(argLine.originEpoch)) {
            spdlog::info("speech_line_skipped reason=game_replaced utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return false;
        }
        bool heldBack = false;
        {
            std::unique_lock lock(mutex);
            // Both dynamic slots receive messages marked on the primary queue, even when a hold failed on one slot.
            const auto epoch = channel == AudioManager::EXTRA_VOICE ? get().microphoneEpoch() : currentMicrophoneEpoch.load();
            // A microphone hold belongs to player speech. Nearby replies keep their own chain fence.
            heldBack = !argLine.backgroundConversation &&
                (microphoneHolder != 0 || (argLine.microphoneEpoch && *argLine.microphoneEpoch != epoch));
            if (!heldBack) {
                if (argLine.silentPlayerEcho) {
                    // Post before the reply can start. Never reserve a voice or advance the line-start gap.
                    const auto* tasks = SKSE::GetTaskInterface();
                    const auto generation = stopGeneration.load();
                    const auto drop = dropGeneration.load();
                    if (!running || !tasks || pendingEchoes >= MAX_QUEUED_LINES) {
                        lock.unlock();
                        report(argLine, SpeechOutcome::SKIPPED);
                        return false;
                    }
                    ++pendingEchoes;
                    lock.unlock();
                    if (GameTask::add(tasks, [this, line = argLine, generation, drop, epoch]() {
                        --pendingEchoes;
                        std::atomic_bool shown{false};
                        if (generation != stopGeneration.load() || drop != dropGeneration.load() ||
                            epoch != microphoneEpoch() || !beginOnGameThread(line, &shown)) {
                            report(line, SpeechOutcome::SKIPPED);
                            return;
                        }
                        report(line, shown ? SpeechOutcome::TEXT_COMPLETED : SpeechOutcome::SKIPPED,
                            shown ? "subtitle_only" : "unknown", shown);
                    })) {
                        return true;
                    }
                    --pendingEchoes;
                    report(argLine, SpeechOutcome::SKIPPED);
                    return false;
                }
                if (!running || queue.size() >= MAX_QUEUED_LINES || (argLine.commentCurrent && (processingOrdinaryLine || !queue.empty()))) {
                    spdlog::warn("speech_line_refused reason={} utterance_id={} {}", running ? "queue_full" : "not_running", argLine.utteranceId,
                        playbackIds(argLine));
                    lock.unlock();
                    if (argLine.checkRechatOutput && ConversationRegistry::enabled()) {
                        report(argLine, SpeechOutcome::SKIPPED);
                    }
                    return false;
                }
                if (argLine.speakerId != SpeechLine::PLAYER_ID || preparedSpeaker || !queue.empty()) {
                    cancelFiller();
                }
                queue.push_back(QueuedLine{std::move(argLine), nullptr, nullptr});
            }
        }
        if (heldBack) {
            spdlog::info("speech_line_skipped reason=microphone_hold utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return false;
        }
        wakeUp.notify_one();
        prefetchWakeUp.notify_one();
        return true;
    }

    bool SpeakerManager::sayGroup(SpeechGroup argGroup) {
        // 1. Refuse a group with any part that is not a plain ordinary line, or with no parts or more than
        //    MAX_GROUP_PARTS, before anything is allocated per part. That refusal reports SKIPPED once,
        //    directly, with one NONE proof per part, or no proofs when the part count is out of bounds.
        // 2. Give every part the group's epochs and a report that feeds the group's single result.
        // 3. Under one lock, check the microphone and the room for every part, then queue them together
        //    with one stop generation, so a full queue never takes only the first parts.
        // A later refusal reports each part SKIPPED after the lock is released, which ends the group once.
        const auto partCount = argGroup.parts.size();
        if (!argGroup.onEnded) {
            spdlog::warn("speech_group_refused reason=no_report parts={}", partCount);
            return false;
        }
        const char* refusal = groupRefusal(argGroup);
        if (refusal) {
            spdlog::info("speech_group_refused reason={} parts={}", refusal, partCount);
            SpeechGroupResult result;
            if (partCount <= MAX_GROUP_PARTS) {
                result.partProofs.assign(partCount, SpeechOutputProof::NONE);
            }
            endGroup(argGroup.onEnded, result);
            return false;
        }
        auto state = std::make_shared<GroupState>();
        state->onEnded = std::move(argGroup.onEnded);
        state->outcomes.resize(partCount);
        state->proofs.assign(partCount, SpeechOutputProof::NONE);
        state->remaining = partCount;
        std::vector<QueuedLine> entries;
        entries.reserve(partCount);
        for (std::size_t index = 0; index < partCount; ++index) {
            auto proof = std::make_shared<std::atomic<SpeechOutputProof>>(SpeechOutputProof::NONE);
            auto line = std::move(argGroup.parts[index]);
            line.microphoneEpoch = argGroup.microphoneEpoch;
            line.originEpoch = argGroup.originEpoch;
            // The group's Rechat check is copied only after groupRefusal accepted every part. A first
            // grouped part still stops when that check fails.
            if (argGroup.rechatCheck) {
                line.checkRechatOutput = argGroup.rechatCheck;
                line.rechatActorsCurrent = argGroup.rechatActors;
                line.rechatChild = argGroup.rechatFollowUp;
                line.rechatGrouped = true;
                if (index > 0) {
                    line.rechatBetweenParts = argGroup.rechatBetweenParts;
                }
            }
            // report() prefers onPresentation, so a refused player part must not keep it.
            line.onPresentation = nullptr;
            line.onEnded = [state, index, proof](SpeechOutcome argOutcome) { recordGroupPart(state, index, argOutcome, proof->load()); };
            entries.push_back(QueuedLine{std::move(line), state, std::move(proof)});
        }
        if (!isCurrent(argGroup.originEpoch)) {
            refusal = "game_replaced";
        }
        // Narration follows the primary chain on both dynamic workers. Read it before taking the queue lock.
        std::uint64_t primaryEpoch = 0;
        if (!refusal && channel == AudioManager::EXTRA_VOICE) {
            std::lock_guard lock(get().mutex);
            if (get().readingChain != entries.front().line.chainId) {
                refusal = "turn_changed";
            }
            primaryEpoch = get().readingEpoch.load();
        }
        if (!refusal) {
            std::lock_guard lock(mutex);
            if (microphoneHolder != 0 || (argGroup.microphoneEpoch && *argGroup.microphoneEpoch !=
                (channel == AudioManager::EXTRA_VOICE ? get().microphoneEpoch() : currentMicrophoneEpoch.load()))) {
                refusal = "microphone_hold";
            } else if (!running) {
                refusal = "not_running";
            } else if (queue.size() + partCount > MAX_QUEUED_LINES) {
                refusal = "queue_full";
            } else if (channel == AudioManager::EXTRA_VOICE ? get().readingEpoch.load() != primaryEpoch :
                readingChain != entries.front().line.chainId) {
                // Grouping is decided before any Rechat callback. A group for a chain the player has
                // already left is not queued, so a late fetch cannot start it.
                refusal = "turn_changed";
            } else {
                cancelFiller();
                state->generation = stopGeneration.load();
                const auto epoch = channel == AudioManager::EXTRA_VOICE ? primaryEpoch : readingEpoch.load();
                for (auto& entry : entries) {
                    entry.line.groupTurnBound = true;
                    entry.line.groupReadingEpoch = epoch;
                    queue.push_back(std::move(entry));
                }
            }
        }
        if (refusal) {
            spdlog::info("speech_group_refused reason={} parts={}", refusal, partCount);
            for (const auto& entry : entries) {
                report(entry.line, SpeechOutcome::SKIPPED);
            }
            return false;
        }
        wakeUp.notify_one();
        prefetchWakeUp.notify_one();
        return true;
    }

    void SpeakerManager::stopAll(bool argAllChannels) {
        // Load and disconnect stop every queue. Player input also owns the extra dynamic voice.
        if (!channel && !argAllChannels && extraVoiceAvailable()) {
            get(AudioManager::EXTRA_VOICE).stopAll(false);
        }
        if (channel == 0 && argAllChannels) {
            for (std::size_t i = 1; i < voiceSlots(); ++i) {
                get(i).stopAll();
            }
        }
        cancelFiller();
        // Invalidate fetched lines and serialize the stop with the final playback check. Dropped single
        // lines stay unreported, as before; a dropped group part is reported skipped once the lock is
        // released, so its group still ends exactly once.
        std::deque<QueuedLine> dropped;
        {
            std::lock_guard lock(mutex);
            if (!argAllChannels && channel == AudioManager::EXTRA_VOICE) {
                std::deque<QueuedLine> kept;
                for (auto& entry : queue) {
                    (entry.line.backgroundConversation ? kept : dropped).push_back(std::move(entry));
                }
                queue.swap(kept);
            } else {
                dropped.swap(queue);
            }
            ++currentMicrophoneEpoch;
            if (argAllChannels || !processingBackground) {
                ++stopGeneration;
                AudioManager::get(channel).stop();
            }
        }
        for (const auto& entry : dropped) {
            if (entry.group) {
                report(entry.line, SpeechOutcome::SKIPPED);
            }
        }
    }

    void SpeakerManager::dropWaitingLines() {
        if (!channel && extraVoiceAvailable()) {
            get(AudioManager::EXTRA_VOICE).dropWaitingLines();
        }
        cancelFiller();
        // Comment lines stay: combat barks and combat comments are retired by their own witnesses. Every
        // dropped line is reported skipped, outside the lock, so nobody keeps waiting for it.
        std::deque<QueuedLine> dropped;
        {
            std::lock_guard lock(mutex);
            ++dropGeneration;
            std::deque<QueuedLine> kept;
            for (auto& entry : queue) {
                ((entry.line.commentCurrent || entry.line.backgroundConversation) ? kept : dropped).push_back(std::move(entry));
            }
            queue.swap(kept);
        }
        for (const auto& entry : dropped) {
            report(entry.line, SpeechOutcome::SKIPPED);
        }
        spdlog::info("speech_waiting_lines_dropped count={}", dropped.size());
    }

    void SpeakerManager::dropEndedRechatLines() {
        if (!channel && extraVoiceAvailable()) {
            get(AudioManager::EXTRA_VOICE).dropEndedRechatLines();
        }
        // Group parts keep their own turn rules. Every dropped line is reported skipped, outside the lock.
        std::deque<QueuedLine> dropped;
        {
            std::lock_guard lock(mutex);
            std::deque<QueuedLine> kept;
            for (auto& entry : queue) {
                const bool ended = !entry.group && entry.line.rechatTurnCurrent && !entry.line.rechatTurnCurrent();
                (ended ? dropped : kept).push_back(std::move(entry));
            }
            queue.swap(kept);
        }
        if (dropped.empty()) {
            return;
        }
        prefetchWakeUp.notify_one();
        for (const auto& entry : dropped) {
            spdlog::info("speech_line_skipped reason=rechat_ended utterance_id={} {}", entry.line.utteranceId, playbackIds(entry.line));
            report(entry.line, SpeechOutcome::SKIPPED);
        }
    }

    void SpeakerManager::stopSpeaker(RE::FormID argSpeakerId) {
        // Fan out before taking a queue lock. No queue holds a sibling lock.
        if (channel == 0) {
            for (std::size_t i = 1; i < voiceSlots(); ++i) {
                get(i).stopSpeaker(argSpeakerId);
            }
        }
        cancelFiller();
        // Waiting lines of the speaker, and the parts of a reply an NPC speaker owns, are dropped and reported skipped
        // outside the lock, so a group still ends once. Its line in speak() stops at the next check; other speakers
        // keep theirs, so no stop generation changes.
        std::deque<QueuedLine> dropped;
        {
            std::lock_guard lock(mutex);
            std::deque<QueuedLine> kept;
            for (auto& entry : queue) {
                const bool owned = entry.line.speakerId == argSpeakerId ||
                    (entry.group && argSpeakerId != SpeechLine::NARRATOR_ID && entry.line.groupActorId == argSpeakerId);
                (owned ? dropped : kept).push_back(std::move(entry));
            }
            queue.swap(kept);
            if (preparedLine != 0 && preparedSpeaker == argSpeakerId) {
                interruptedLine = preparedLine;
            }
        }
        prefetchWakeUp.notify_one();
        for (const auto& entry : dropped) {
            report(entry.line, SpeechOutcome::SKIPPED);
        }
        spdlog::info("speech_speaker_stopped speaker={:08X} dropped={}", argSpeakerId, dropped.size());
    }

    void SpeakerManager::stopObsoleteNarrator() {
        std::lock_guard lock(mutex);
        if (activeNarrator && !activeNarrator()) {
            AudioManager::get(channel).stop();
        }
    }

    // The worker publishes this witness under the same lock as its audio start.
    void SpeakerManager::stopObsoleteCompanionComment() {
        std::lock_guard lock(mutex);
        if (activeComment && !activeComment()) {
            AudioManager::get(channel).stop();
            activeComment = nullptr;
        }
    }

    // Generation is checked by its owner; this covers everything already in speech.
    bool SpeakerManager::busyForCompanionComment() {
        if (channel == 0) {
            for (std::size_t i = 1; i < voiceSlots(); ++i) {
                if (get(i).busyForCompanionComment()) {
                    return true;
                }
            }
        }
        std::lock_guard lock(mutex);
        return microphoneHolder || processingOrdinaryLine ||
            std::any_of(queue.begin(), queue.end(), [](const QueuedLine& entry) { return !entry.line.commentCurrent; });
    }

    // Withdraws queued or active book speech and grouped dialogue without stopping unrelated lines.
    void SpeakerManager::setReadingChain(const std::string& argChain) {
        std::lock_guard lock(mutex);
        readingChain = argChain;
        ++readingEpoch;
    }

    bool SpeakerManager::retainReadingChain(const std::string& argChain) {
        // A matching chain is left untouched, including the epoch a line already queued was bound to.
        std::lock_guard lock(mutex);
        return !argChain.empty() && readingChain == argChain;
    }

    bool SpeakerManager::adoptReadingChain(const std::string& argChain, const std::function<bool()>& argStill) {
        // argStill runs under the speaker lock, so it must not call back into the speaker.
        std::lock_guard lock(mutex);
        if (!argStill || !argStill()) {
            return false;
        }
        if (readingChain == argChain) {
            return true;
        }
        readingChain = argChain;
        ++readingEpoch;
        return true;
    }

    bool SpeakerManager::releaseReadingChain(const std::string& argChain) {
        // A turn that replaced this chain has already moved the epoch; clearing it again would cut that turn.
        std::lock_guard lock(mutex);
        if (readingChain != argChain) {
            return false;
        }
        readingChain.clear();
        ++readingEpoch;
        return true;
    }

    bool SpeakerManager::holdForMicrophone(std::uint64_t argTakeId, std::chrono::milliseconds argTimeout, const std::function<bool()>& argCurrent) {
        const auto deadline = std::chrono::steady_clock::now() + argTimeout;
        if (!channel && extraVoiceAvailable() &&
            !get(AudioManager::EXTRA_VOICE).holdForMicrophone(argTakeId, argTimeout, argCurrent)) {
            return false;
        }
        // 1. Take the hold: later lines are refused, queued ones skipped, the line being spoken stopped.
        // 2. Wait, on the calling worker only, for that line to end; the speaker's worker may be in a
        //    game-thread task, which keeps running because the game thread never waits here.
        // 3. Stop the audio thread's voice and wait until it reports this stop carried out, because
        //    playingId() alone can read 0 before an earlier play() was applied.
        std::deque<QueuedLine> skipped;
        bool                   workerRunning = false;
        {
            std::unique_lock lock(mutex);
            // A retired narrator take cannot clear speech that entered before this lock.
            if (argCurrent && !argCurrent()) {
                lock.unlock();
                releaseMicrophone(argTakeId);
                return false;
            }
            cancelFiller();
            microphoneHolder = argTakeId;
            AudioManager::get().setMicrophoneHeld(true);
            ++currentMicrophoneEpoch;
            std::deque<QueuedLine> kept;
            for (auto& entry : queue) {
                (entry.line.backgroundConversation ? kept : skipped).push_back(std::move(entry));
            }
            queue.swap(kept);
            if (!processingBackground) {
                ++stopGeneration;
            }
            workerRunning = running && !processingBackground;
        }
        if (!channel && Config::backgroundSubtitlesEnabled()) {
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, []() { Subtitles::clearBackground(); });
            }
        }
        for (const auto& entry : skipped) {
            report(entry.line, SpeechOutcome::SKIPPED);
        }
        // Without the worker and its audio thread nothing can be playing.
        if (!workerRunning) {
            return true;
        }

        bool quietInTime = false;
        {
            std::unique_lock lock(mutex);
            quietInTime = quiet.wait_until(lock, deadline, [this]() { return !speaking; });
        }
        auto&      player = AudioManager::get(channel);
        const auto stopId = player.stop();
        while (quietInTime && (player.appliedId() < stopId || player.playingId() != 0)) {
            if (std::chrono::steady_clock::now() >= deadline) {
                quietInTime = false;
                break;
            }
            std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
        }
        if (!quietInTime) {
            spdlog::warn("speech_hold_failed take={} reason=voice_did_not_stop", argTakeId);
            releaseMicrophone(argTakeId);
            return false;
        }
        spdlog::info("speech_hold_started take={} skipped_lines={}", argTakeId, skipped.size());
        return true;
    }

    RE::FormID SpeakerManager::audibleSpeaker(std::uint64_t argVoice) {
        std::lock_guard lock(mutex);
        return speaking && argVoice && argVoice == speakerVoice ? speakingActor : 0;
    }

    RE::FormID SpeakerManager::activeSpeaker() {
        // The speaking flag and the actor are one window. A narrator line keeps actor 0.
        std::lock_guard lock(mutex);
        if (speaking && speakingActor != 0) {
            return speakingActor;
        }
        return preparedSpeaker;
    }

    bool SpeakerManager::isSpeaking(RE::FormID argActorId) {
        // Check one queue at a time so cleanup never nests queue locks.
        for (std::size_t i = 0; i < voiceSlots(); ++i) {
            if (get(i).activeSpeaker() == argActorId) {
                return true;
            }
        }
        return false;
    }

    bool SpeakerManager::hasLineFor(RE::FormID argActorId) {
        if (channel == 0) {
            for (std::size_t i = 1; i < voiceSlots(); ++i) {
                if (get(i).hasLineFor(argActorId)) {
                    return true;
                }
            }
        }
        // The line on the worker is checked by its speaker only: a listener's turn is renewed when that
        // line begins. Queued lines are checked by speaker and listener.
        if (argActorId == 0) {
            return false;
        }
        std::lock_guard lock(mutex);
        if (preparedSpeaker == argActorId || (speaking && speakingActor == argActorId)) {
            return true;
        }
        return std::any_of(queue.begin(), queue.end(), [argActorId](const QueuedLine& argEntry) {
            return argEntry.line.speakerId == argActorId || argEntry.line.listenerId == argActorId;
        });
    }

    void SpeakerManager::releaseMicrophone(std::uint64_t argTakeId) {
        // A live limit change must not strand a take on the spare worker.
        if (!channel) {
            get(AudioManager::EXTRA_VOICE).releaseMicrophone(argTakeId);
        }
        // A new epoch here as well, so a line announced during the hold but fetched after it stays silent.
        std::lock_guard lock(mutex);
        if (argTakeId == 0 || microphoneHolder != argTakeId) {
            return;
        }
        microphoneHolder = 0;
        AudioManager::get().setMicrophoneHeld(false);
        ++currentMicrophoneEpoch;
        spdlog::info("speech_hold_ended take={}", argTakeId);
    }

    void SpeakerManager::run() {
        // A line that throws is logged and skipped; the worker keeps serving the queue. A group part is
        // spoken under the generation its group was queued with, so a stop between two parts also ends
        // the later part, even one already taken from the queue.
        while (true) {
            QueuedLine    entry;
            std::uint64_t generation;
            {
                std::unique_lock lock(mutex);
                wakeUp.wait(lock, [this]() { return !queue.empty(); });
                entry = std::move(queue.front());
                queue.pop_front();
                processingOrdinaryLine = !entry.line.commentCurrent;
                processingBackground = entry.line.backgroundConversation;
                takenDropGeneration = dropGeneration.load();
                generation = entry.group ? entry.group->generation : stopGeneration.load();
            }
            // The line after this one is now at the front, so its audio can download while this one plays.
            prefetchWakeUp.notify_one();
            const auto& line = entry.line;
            try {
                if (entry.group && generation != stopGeneration.load()) {
                    report(line, SpeechOutcome::SKIPPED);
                } else if (line.narrator) {
                    speakNarrator(line, generation);
                } else {
                    speak(line, generation, entry.group.get(), entry.proof.get(), entry.prefetch);
                }
            } catch (const std::exception& argError) {
                spdlog::error("speech_line_failed utterance_id={} error={} {}", line.utteranceId, argError.what(), playbackIds(line));
                {
                    std::lock_guard lock(mutex);
                    activeNarrator = nullptr;
                    AudioManager::get(channel).stop();
                }
                // A failed part still ends its group, never as delivered; a part already reported is ignored.
                if (entry.group) {
                    report(line, SpeechOutcome::INTERRUPTED);
                }
            }
            {
                std::lock_guard lock(mutex);
                activeComment = nullptr;
                if (line.speakerId == SpeechLine::PLAYER_ID) {
                    playerFinished = std::chrono::steady_clock::now();
                }
                processingOrdinaryLine = false;
                processingBackground = false;
                fillerWake.notify_one();
            }
        }
    }

    void SpeakerManager::runPrefetch() {
        // Only the line at the front of the queue is fetched, one at a time, so at most one line's audio waits in
        // memory. The line is marked under mutex before its download begins, so the worker never downloads it a
        // second time: it waits for this download instead. A line dropped meanwhile (stop, combat, microphone hold)
        // keeps its download to itself, and nothing of it is played. Narrator lines carry their audio already.
        const auto waitingDownload = [this]() -> QueuedLine* {
            if (queue.empty()) {
                return nullptr;
            }
            auto& front = queue.front();
            return front.prefetch || front.line.narrator || front.line.audioPath.empty() ? nullptr : &front;
        };
        while (true) {
            std::shared_ptr<AudioPrefetch> prefetch;
            SpeechLine                     line;
            {
                std::unique_lock lock(mutex);
                prefetchWakeUp.wait(lock, [&]() { return waitingDownload() != nullptr; });
                auto* entry = waitingDownload();
                entry->prefetch = std::make_shared<AudioPrefetch>();
                prefetch = entry->prefetch;
                line = entry->line;
            }
            std::shared_ptr<const WavData> wav;
            try {
                wav = download(line);
            } catch (const std::exception& argError) {
                spdlog::warn("speech_prefetch_failed utterance_id={} error={} {}", line.utteranceId, argError.what(), playbackIds(line));
            }
            {
                std::lock_guard lock(prefetch->mutex);
                prefetch->wav = std::move(wav);
                prefetch->done = true;
            }
            prefetch->finished.notify_all();
        }
    }

    // Actorless replies use the guarded HUD cue, with optional audio and cancellable text pages.
    void SpeakerManager::speakNarrator(const SpeechLine& argLine, std::uint64_t argGeneration) {
        const auto& narrator = *argLine.narrator;
        // White space alone has no page to show, so it is skipped like empty text and its audio never plays.
        const auto pages = narratorPages(argLine.text, NARRATOR_PAGE_BYTES);
        if (!narrator.current || narrator.name.empty() || pages.empty()) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        const auto current = [&]() {
            return stopGeneration.load() == argGeneration && isCurrent(argLine.originEpoch) && narrator.current();
        };
        SpeechStart narrationStart;
        if (narrator.audio && !narrationStart.wait(true, false, [&]() {
                return !current() || dropGeneration.load() != takenDropGeneration;
            })) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        bool admitted = false;
        {
            std::lock_guard lock(mutex);
            // A narrator line combat dropped before it was heard never starts; one being heard finishes.
            admitted = microphoneHolder == 0 && current() && dropGeneration.load() == takenDropGeneration &&
                (!argLine.microphoneEpoch || *argLine.microphoneEpoch ==
                    (channel == AudioManager::EXTRA_VOICE ? get().microphoneEpoch() : currentMicrophoneEpoch.load()));
            speaking = admitted;
            speakingActor = admitted ? argLine.speakerId : 0;
        }
        if (!admitted) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        SpeakingScope speakingScope(mutex, speaking, speakingActor, quiet, &activeForegroundLines);
        if (Config::backgroundSubtitlesEnabled()) {
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                GameTask::add(tasks, []() { Subtitles::clearBackground(); });
            }
        }
        std::uint64_t cue = 0;
        // Reuse the bounded existing cue rather than crop long text or introduce another UI surface.
        const auto showPage = [&](const std::string& argPage, double argSeconds) {
            ChatView::clearNarratorCue(cue);
            const auto deadline = std::chrono::steady_clock::now() + GAME_THREAD_TIMEOUT;
            const auto lifetime = deadline + std::chrono::duration_cast<std::chrono::steady_clock::duration>(
                std::chrono::duration<double>(argSeconds + 2.0));
            cue = 0;
            while (!cue && current() && std::chrono::steady_clock::now() < deadline) {
                cue = ChatView::offerNarratorCue(argLine.originEpoch, narrator.admission, lifetime);
                if (!cue) {
                    std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
                }
            }
            const auto waitFor = [&](ChatView::CueState argWaiting) {
                auto state = ChatView::narratorCueState(cue);
                while (state == argWaiting && current() && std::chrono::steady_clock::now() < deadline) {
                    std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
                    state = ChatView::narratorCueState(cue);
                }
                return state;
            };
            return waitFor(ChatView::CueState::Offered) == ChatView::CueState::Ready && current() &&
                ChatView::showNarratorCue(cue, Text::limit(narrator.name, 60) + ": " + argPage) &&
                waitFor(ChatView::CueState::Pending) == ChatView::CueState::Rendered && current();
        };
        auto& player = AudioManager::get(channel);
        bool delivered = false;
        bool audioCompleted = false;
        bool presentationFailed = false;
        // The first page the text-only loop shows: 0 to show all of the text when audio is missing or failed.
        std::size_t textFrom = 0;
        if (narrator.audio) {
            const double audioSeconds = narrator.audio->durationSeconds();
            const double seconds = audioSeconds + 2.0;
            // A long reply is paged across the audio: each page starts when the audio reaches its share of the text.
            std::size_t textBytes = 0;
            for (const auto& page : pages) {
                textBytes += page.size();
            }
            // Each page stays at least NARRATOR_PAGE_MIN_SECONDS, so short audio never flips through pages unread.
            std::vector<double> pageStarts;
            std::size_t before = 0;
            for (const auto& page : pages) {
                double start = textBytes == 0 ? 0.0 : audioSeconds * static_cast<double>(before) / static_cast<double>(textBytes);
                if (!pageStarts.empty()) {
                    start = (std::max)(start, pageStarts.back() + NARRATOR_PAGE_MIN_SECONDS);
                }
                pageStarts.push_back(start);
                before += page.size();
            }
            if (pages.empty() || !showPage(pages.front(), seconds)) {
                presentationFailed = true;
            } else {
                std::uint64_t line = 0;
                {
                    // Cancellation clears its witness before taking this same lock.
                    std::lock_guard lock(mutex);
                    if (current() && microphoneHolder == 0) {
                        ChatView::admitNarratorOutput(cue, [&]() {
                            player.setPlacement(AudioPlacement{});
                            player.setPaused(false);
                            line = player.play(narrator.audio, Config::get().audio.volume / 100.0f *
                                (Config::get().audio.headVoiceVolume / 100.0f), true);
                            activeNarrator = narrator.current;
                        });
                    }
                }
                narrationStart.submitted(player, line);
                const auto started = std::chrono::steady_clock::now();
                const auto deadline = started + std::chrono::duration<double>(seconds);
                std::size_t shown = 0;
                while (line && current() && ChatView::narratorCueState(cue) == ChatView::CueState::Rendered &&
                    std::chrono::steady_clock::now() < deadline) {
                    if (player.outputCompletedId() == line) {
                        audioCompleted = true;
                        break;
                    }
                    if (player.appliedId() >= line && player.playingId() != line && player.completedId() != line) {
                        break;
                    }
                    const double elapsed = std::chrono::duration<double>(std::chrono::steady_clock::now() - started).count();
                    if (shown + 1 < pages.size() && elapsed >= pageStarts[shown + 1]) {
                        // A page that cannot be shown leaves no rendered cue, which ends playback below.
                        ++shown;
                        showPage(pages[shown], (std::max)(seconds - elapsed, 1.0));
                        continue;
                    }
                    std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
                }
                if (!audioCompleted && line) {
                    player.stop();
                }
                presentationFailed = ChatView::narratorCueState(cue) != ChatView::CueState::Rendered;
                // Audio that ended before its last pages leaves them to the text loop, timed by their reading time.
                delivered = audioCompleted && shown + 1 >= pages.size();
                if (audioCompleted && !delivered) {
                    textFrom = shown + 1;
                }
            }
        }
        // Missing, invalid or failed audio falls back to all of the text, never to a false audio receipt.
        for (std::size_t index = textFrom; !delivered && !presentationFailed && current() && index < pages.size();) {
            const auto& page = pages[index];
            const double seconds = estimateSeconds(page);
            if (page.empty() || !showPage(page, seconds)) {
                presentationFailed = true;
                break;
            }
            bool admitted = false;
            {
                std::lock_guard lock(mutex);
                if (current() && microphoneHolder == 0) {
                    ChatView::admitNarratorOutput(cue, [&]() {
                        activeNarrator = narrator.current;
                        admitted = true;
                    });
                }
            }
            const auto deadline = std::chrono::steady_clock::now() + std::chrono::duration<double>(seconds);
            while (admitted && current() && ChatView::narratorCueState(cue) == ChatView::CueState::Rendered &&
                std::chrono::steady_clock::now() < deadline) {
                std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
            }
            if (!admitted || !current() || ChatView::narratorCueState(cue) != ChatView::CueState::Rendered) {
                presentationFailed = true;
                break;
            }
            ++index;
            delivered = index == pages.size();
        }
        {
            std::lock_guard lock(mutex);
            delivered = delivered && !presentationFailed && current();
            activeNarrator = nullptr;
        }
        ChatView::clearNarratorCue(cue);
        spdlog::info("narrator_presentation_ended delivered={} audio_completed={}", delivered, audioCompleted);
        report(argLine, delivered ? (audioCompleted ? SpeechOutcome::OUTPUT_COMPLETED : SpeechOutcome::TEXT_COMPLETED)
                                  : SpeechOutcome::INTERRUPTED);
    }

    void SpeakerManager::speak(const SpeechLine& argLine, std::uint64_t argGeneration, GroupState* argGroup,
        std::atomic<SpeechOutputProof>* argOutputProof, const std::shared_ptr<AudioPrefetch>& argPrefetch) {
        // 1. Download the audio, or take the download the prefetch thread made while the line before played
        //    (a failed download falls back to timed subtitles, as before).
        // 2. Begin on the game thread: subtitle and expression; skip the line if the speaker is gone.
        // 3. Play and tick: each tick moves the mouth and reads positions, pause and speaker state.
        // 4. End: close the mouth and stop the audio.
        // A stop or microphone hold is checked before the begin task, before BFA and play, and on every
        // tick, so a line downloaded across a stop never makes a sound.
        PreparedSpeaker prepared(mutex, preparedSpeaker, preparedLine, lineSerials, argLine.speakerId);
        const auto      lineSerial = prepared.serial();
        std::uint64_t readingOrigin = 0;
        if (argLine.readingPassage) {
            bool current = false;
            {
                std::lock_guard lock(mutex);
                current = !readingChain.empty() && argLine.chainId == readingChain;
                readingOrigin = readingEpoch.load();
            }
            if (!current) {
                report(argLine, SpeechOutcome::SKIPPED);
                return;
            }
        }
        // Only the extra dynamic voice follows the primary chain. Director channels keep their own fence.
        const auto groupEpoch = [this]() { return channel == AudioManager::EXTRA_VOICE ? get().readingEpoch.load() : readingEpoch.load(); };
        const auto groupOrigin = argLine.groupReadingEpoch;
        if ((argLine.groupTurnBound && groupEpoch() != groupOrigin) || (argLine.rechatTurnCurrent && !argLine.rechatTurnCurrent())) {
            spdlog::info("speech_line_skipped reason=turn_ended {}", playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // dropWaitingLines() ran after this line was taken. A line not yet heard is dropped with the rest.
        // One being heard is finished: the turn, exchange and scene that the cancel retired no longer end it.
        bool       heard = false;
        const auto dropped = [&]() { return !argLine.commentCurrent && !argLine.backgroundConversation && dropGeneration.load() != takenDropGeneration; };
        const auto stoppedByInput = [&]() {
            // stopSpeaker() names this line when a plugin interrupts its speaker.
            if (argLine.fillerTicket && (fillerGeneration != argLine.fillerTicket || !isCurrent(argLine.originEpoch) ||
                ServerSocket::get().connectionEpoch() != argLine.fillerConnection)) {
                return true;
            }
            if (stopGeneration.load() != argGeneration || interruptedLine.load() == lineSerial || (argLine.commentCurrent && !argLine.commentCurrent()) ||
                (argLine.journalCurrent && !argLine.journalCurrent())) {
                return true;
            }
            if (dropped()) {
                return !heard;
            }
            return (argLine.readingPassage && readingEpoch.load() != readingOrigin) ||
                (argLine.groupTurnBound && groupEpoch() != groupOrigin) ||
                (argLine.playbackCurrent && !argLine.playbackCurrent());
        };
        const auto& audio = Config::get().audio;
        // A later grouped part marks the segment between parts before the existing synchronous download.
        // The refresh after the download asks for one new sample; nothing is polled while the file loads.
        if (argLine.rechatBetweenParts) {
            argLine.rechatBetweenParts();
        }
        std::shared_ptr<const WavData> wav;
        if (argPrefetch) {
            // Already running or done: waiting for it is never slower than downloading the file again.
            std::unique_lock lock(argPrefetch->mutex);
            argPrefetch->finished.wait(lock, [&]() { return argPrefetch->done; });
            wav = argPrefetch->wav;
        } else {
            wav = download(argLine);
        }
        if (argLine.journalActorsCurrent && !argLine.journalActorsCurrent()) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        if (argLine.commentActorsCurrent && !argLine.commentActorsCurrent()) {
            spdlog::info("companion_comment_playback_refused reason=actor_recheck chain_id={}", argLine.chainId);
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        if (argLine.remainingMs && !wav && !argLine.audioPath.empty()) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        if (argLine.bardSong && !wav) {
            spdlog::warn("bard_audio_unavailable {}", playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // A plugin muted the speaker for a scene (CHIM_API.BeginOverride "mute"): the line is skipped at once.
        if (argLine.speakerId != SpeechLine::NARRATOR_ID && NpcOverrides::get().isMuted(argLine.speakerId)) {
            spdlog::info("speech_line_skipped reason=muted utterance_id={} speaker={:08X} {}", argLine.utteranceId, argLine.speakerId,
                playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // A silent player line has no audio to wait for. With Speak my lines on, the reply waits until its reading time is over.
        if (!waitForPlayerEcho(argLine, stoppedByInput)) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // A reply cannot claim the shared start while waiting for the end of its parent's line.
        if (argLine.waitForOverlap) {
            argLine.waitForOverlap(SpeechStart::overlap());
        }
        SpeechStart start;
        const bool continuation = (argGroup && argGroup->audioSpeaker == argLine.speakerId) || (!argLine.requestId.empty() &&
            previousRequest == argLine.requestId && previousSpeaker == argLine.speakerId);
        const bool priority = !argLine.backgroundConversation && !argLine.commentCurrent && !argLine.fillerTicket &&
            (channel == 0 || (channel == AudioManager::EXTRA_VOICE && !argLine.playbackCurrent));
        const auto cancelled = [&]() {
            return stoppedByInput() || !isCurrent(argLine.originEpoch) ||
                (argLine.rechatTurnCurrent && !argLine.rechatTurnCurrent());
        };
        bool trackRechat = false;
        // Nearby dialogue has no visible subtitle fallback. Never attest speech nobody could hear.
        if (argLine.backgroundConversation && !wav) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // Scene Safety: a scene or vanilla dialogue that began after the request keeps the actor until it ends.
        if (!waitForFreeScene(argLine, stoppedByInput)) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        // A plugin can claim or mute the actor during the gap. Wait for the mouth outside the start slot.
        while (true) {
            if (!waitForFreeMouth(argLine, stoppedByInput)) {
                spdlog::info("speech_line_skipped reason=mouth_busy utterance_id={} speaker={:08X} {}", argLine.utteranceId, argLine.speakerId,
                    playbackIds(argLine));
                report(argLine, SpeechOutcome::SKIPPED);
                return;
            }
            if (wav && !continuation && ConversationRegistry::enabled()) {
                if (!start.wait(priority, argLine.emergency, cancelled) ||
                    (argLine.speakerId != SpeechLine::NARRATOR_ID && NpcOverrides::get().isMuted(argLine.speakerId))) {
                    report(argLine, SpeechOutcome::SKIPPED);
                    return;
                }
                if (mouthBusy(argLine)) {
                    start.release();
                    continue;
                }
            }
            if (!argLine.checkRechatOutput) {
                break;
            }
            if (const auto tracked = argLine.checkRechatOutput()) {
                trackRechat = *tracked;
                break;
            }
            // Chat paused a nearby line. Let the player win the next start, then check the cast again.
            start.release();
            if (cancelled()) {
                report(argLine, SpeechOutcome::SKIPPED);
                return;
            }
            std::this_thread::sleep_for(std::chrono::milliseconds(150));
        }
        const bool trackScene = static_cast<bool>(argLine.playbackCurrent);
        const bool trackPresentation = static_cast<bool>(argLine.onPresentation);
        // A follow-up stops when it fails to qualify. A root, grouped or not, still plays; its exchange
        // is closed later and is not advanced.
        if (argLine.rechatChild && !trackRechat) {
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        bool        stopped = false;
        {
            std::lock_guard lock(mutex);
            // A plain Rechat line whose exchange ended while it downloaded or waited never starts.
            stopped = stoppedByInput() || (microphoneHolder && !argLine.backgroundConversation) || !isCurrent(argLine.originEpoch) ||
                (argLine.rechatTurnCurrent && !argLine.rechatTurnCurrent());
            speaking = !stopped;
            heard = !stopped;
            speakingActor = stopped ? 0 : argLine.speakerId;
        }
        if (stopped) {
            spdlog::info("speech_line_skipped reason=stopped_before_start utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }
        const bool    isForegroundLine = !argLine.backgroundConversation && !argLine.fillerTicket &&
            (channel == 0 || channel == AudioManager::EXTRA_VOICE);
        SpeakingScope speakingScope(mutex, speaking, speakingActor, quiet, isForegroundLine ? &activeForegroundLines : nullptr);
        // The task gets its own copy of the line and result, because it may run after a timeout.
        auto began = std::make_shared<std::atomic<bool>>(false);
        auto deliveryGain = std::make_shared<std::atomic<float>>(1.0f);
        auto subtitleDispatched = std::make_shared<std::atomic<bool>>(false);
        if (!runOnGameThread([this, began, deliveryGain, subtitleDispatched, line = argLine, readingOrigin, groupOrigin, groupEpoch, argGeneration]() {
                if (stopGeneration.load() == argGeneration && (!line.readingPassage || readingEpoch.load() == readingOrigin) &&
                    (!line.groupTurnBound || groupEpoch() == groupOrigin) &&
                    (!line.playbackCurrent || line.playbackCurrent()) && (!line.beforePresentation || line.beforePresentation())) {
                    // Sample live delivery on the game thread. Private narration and player playback keep their own gain.
                    if (ConversationRegistry::enabled() && line.speakerId != SpeechLine::PLAYER_ID && line.speakerId != SpeechLine::NARRATOR_ID) {
                        // The final voice can differ from the addressee after an order or a plugin retarget.
                        if (DirectorSceneRequest::reservedForScene(ReferenceResolver::toRid(line.speakerId), line.chainId)) {
                            return;
                        }
                        // A scene or vanilla dialogue can still begin between the wait and this start.
                        if (const auto* reason = lineBusyReason(line.speakerId, line.listenerId, line.gameLine, line.bardSong || line.bardPerformance)) {
                            spdlog::info("speech_dropped_busy reason={} stage=start utterance_id={} {}", reason, line.utteranceId, playbackIds(line));
                            return;
                        }
                        auto* actor = RE::TESForm::LookupByID<RE::Actor>(line.speakerId);
                        auto* player = RE::PlayerCharacter::GetSingleton();
                        if (actor && actor->IsInCombat()) {
                            *deliveryGain = 1.3f;
                        } else if (actor && (actor->IsSneaking() || (line.listenerId == SpeechLine::PLAYER_ID && player && player->IsSneaking()))) {
                            *deliveryGain = 0.5f;
                        }
                    }
                    *began = beginOnGameThread(line, subtitleDispatched.get());
                }
            })) {
            // The begin task may still run late. Game-thread tasks run in the order they were queued,
            // so this cleanup runs right after it and before any later line's begin: a subtitle it
            // showed for this abandoned line is taken off again, and nothing of a newer line is touched.
            if (const auto* tasks = SKSE::GetTaskInterface()) {
                const auto speakerId = argLine.speakerId;
                const auto listenerId = argLine.listenerId;
                const auto originEpoch = argLine.originEpoch;
                const auto gameLine = argLine.gameLine;
                const auto releaseFace = releasesExpression(argLine);
                GameTask::add(tasks, [began, subtitleDispatched, speakerId, listenerId, originEpoch, gameLine, releaseFace,
                        backgroundSubtitle = argLine.backgroundSubtitle, filler = argLine.fillerTicket != 0, handle = argLine.commentSpeaker]() {
                    if (!filler) {
                        releaseLineActors(speakerId, listenerId);
                    }
                    if (*began && ownsActor(originEpoch) && (!handle || handle.get().get() == speakerActor(speakerId))) {
                        clearSpeaker(speakerId, speakerId != SpeechLine::NARRATOR_ID, gameLine, filler, releaseFace,
                            !backgroundSubtitle || subtitleDispatched->load());
                    }
                });
            }
            spdlog::warn("speech_line_skipped reason=game_thread_timeout utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
            if (trackPresentation) {
                report(argLine, SpeechOutcome::SKIPPED, "unknown");
            } else {
                report(argLine, SpeechOutcome::SKIPPED);
            }
            return;
        }
        if (!*began) {
            spdlog::info("speech_line_skipped reason=speaker_unavailable utterance_id={} speaker={:08X} {}", argLine.utteranceId, argLine.speakerId,
                playbackIds(argLine));
            report(argLine, SpeechOutcome::SKIPPED);
            return;
        }

        // The guard closes when this line ends, including if playback returns early. Capturing the
        // speaker does not wait on the game thread.
        NamedGesture::LineScope gestureScope(argLine.fillerTicket ? nullptr : NamedGesture::openLine(argLine));
        NamedGesture::captureSpeaker(gestureScope.get(), argLine.speakerId, argLine.originEpoch);

        const bool isHeadVoice = argLine.speakerId == SpeechLine::NARRATOR_ID || argLine.speakerId == SpeechLine::PLAYER_ID;
        const bool moveMouth = argLine.speakerId != SpeechLine::NARRATOR_ID;
        float      volume = audio.volume / 100.0f * argLine.volumeBoost * deliveryGain->load();
        if (isHeadVoice) {
            volume *= audio.headVoiceVolume / 100.0f;
        }

        double duration = wav ? wav->durationSeconds() : estimateSeconds(argLine.text);
        if (!wav && argLine.speakerId == SpeechLine::PLAYER_ID) {
            duration = 2.0;
        }
        const double speakingSeconds = std::max(0.0, duration - audio.postClip);
        const auto   profile = REL::Module::IsVR() ? LipSync::Profile::VR : LipSync::Profile::FLAT;
        const auto&  lipSyncText = argLine.phonetic.empty() ? argLine.text : argLine.phonetic;
        // Without audio the mouth follows the text's reading time, the same time the subtitle stays up.
        LipSync      lipSync(lipSyncText, wav ? speakingSeconds : estimateSeconds(argLine.text),
                 wav ? wav->findSilences(audio.preClip) : std::vector<SilenceSpan>{}, profile, Config::get().lipSync.intensity);

        auto&      player = AudioManager::get(channel);
        bool       aborted = stoppedByInput();
        // Better Facial Animations, when enabled and installed (flat Skyrim only), gets a copy of the WAV
        // before playback. Our own lip sync keeps writing until BFA reports it is animating, and takes
        // over again if BFA stops early. The FacialLine is only touched in game-thread tasks.
        auto facial = std::make_shared<FacialLine>();
        const auto originEpoch = argLine.originEpoch;
        if (channel == 0 && !aborted && !argLine.fillerTicket && wav && moveMouth && profile == LipSync::Profile::FLAT && Config::get().lipSync.betterFacialAnimations) {
            const auto prepareSpeaker = argLine.speakerId;
            runOnGameThread([facial, prepareSpeaker, wav, originEpoch, utteranceId = argLine.utteranceId, handle = argLine.commentSpeaker,
                                current = argLine.commentCurrent]() {
                if (!isCurrent(originEpoch) || (current && (!current() || handle.get().get() != speakerActor(prepareSpeaker)))) {
                    return;
                }
                if (auto* actor = speakerActor(prepareSpeaker)) {
                    // The result is a BFA_ResultCode (BFA_API.h); 0 or 1 means accepted, not yet animating.
                    const auto result = FacialAnimation::prepare(*facial, actor->GetFormID(), wav->fileBytes());
                    spdlog::info("bfa_prepare utterance_id={} speaker={:08X} result={} bfa_utterance={}", utteranceId, actor->GetFormID(), result,
                        facial->utterance);
                }
            });
        }

        if (!aborted && argLine.rechatActorsCurrent) {
            if (argLine.rechatChild) {
                aborted = !argLine.rechatActorsCurrent() && !dropped();
            } else {
                argLine.rechatActorsCurrent();
            }
        }
        aborted = aborted || stoppedByInput();
        if (!aborted && argLine.commentActorsCurrent) {
            aborted = !argLine.commentActorsCurrent();
        }
        if (!aborted && argLine.journalActorsCurrent) {
            aborted = !argLine.journalActorsCurrent();
        }
        std::uint64_t lineId = 0;
        {
            std::lock_guard lock(mutex);
            aborted = aborted || stoppedByInput() || (argLine.commentCurrent &&
                std::any_of(queue.begin(), queue.end(), [](const QueuedLine& entry) { return !entry.line.commentCurrent; }));
            if (!aborted && argLine.commentCurrent) {
                activeComment = argLine.commentCurrent;
                argLine.commentStarted();
            }
            if (wav && !aborted) {
                if (argLine.fillerTicket) {
                    lastFiller = argLine.text;
                    fillerCooldowns[argLine.speakerId] = std::chrono::steady_clock::now() + std::chrono::seconds(30);
                }
                lineId = player.play(wav, volume, argLine.bardSong || trackRechat || trackScene ||
                    trackPresentation || argLine.commentCurrent || argOutputProof, argLine.backgroundConversation);
                speakerVoice = lineId;
                aborted = (argLine.bardSong || argLine.backgroundConversation) && !lineId;
            }
        }
        start.submitted(player, lineId);
        if (lineId && ConversationRegistry::enabled() && (player.playingId() == lineId || player.completedId() == lineId)) {
            if (argGroup) {
                argGroup->audioSpeaker = argLine.speakerId;
            }
            previousRequest = argLine.requestId;
            previousSpeaker = argLine.speakerId;
        }
        // Start the stock prop idle only for an audible performance. Never replace a scene or furniture idle.
        // The player's own song (Perform mode) only plays its audio, with no idle.
        std::shared_ptr<RE::ActorHandle> performer;
        if (argLine.bardSong && argLine.speakerId != SpeechLine::PLAYER_ID && lineId && !aborted) {
            performer = std::make_shared<RE::ActorHandle>();
            runOnGameThread([performer, originEpoch, id = argLine.speakerId]() {
                auto* actor = isCurrent(originEpoch) ? speakerActor(id) : nullptr;
                if (!canPerform(actor) || ActorLocks::isLocked(ActorLocks::Kind::Animation, actor->GetFormID()) || actor->IsInCombat() || !actor->Is3DLoaded() || actor->AsActorState()->IsWeaponDrawn() || actor->GetCurrentScene() ||
                    actor->AsActorState()->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal) {
                    return;
                }
                auto* process = actor->GetActorRuntimeData().currentProcess;
                auto* idle = RE::TESForm::LookupByID<RE::TESIdleForm>(IDLE_LUTE_START);
                if (process && process->high && process->middleHigh && !process->high->currentProcessIdle &&
                    idle && process->PlayIdle(actor, idle, nullptr)) {
                    *performer = actor->GetHandle();
                }
            });
        }
        spdlog::info("speech_line_started utterance_id={} speaker={:08X} audio={} duration={:.2f} {}", argLine.utteranceId, argLine.speakerId, wav != nullptr,
            duration, playbackIds(argLine));
        // The Rechat receipt goes out as the line starts, so the next turn is prepared while it plays.
        bool awaitingOutput = trackRechat && argLine.remainingMs && lineId && argLine.onRechatStarted;
        if (trackRechat && !aborted && !awaitingOutput && argLine.onRechatStarted) {
            argLine.onRechatStarted();
        }

        // Line time excludes paused stretches; it drives the mouth and the end of the line.
        const auto tick = std::chrono::microseconds(static_cast<long long>(Config::get().lipSync.resolutionMicroseconds));
        auto       state = std::make_shared<TickState>();
        auto       lastTick = std::chrono::steady_clock::now();
        double     lineSeconds = 0;
        bool       paused = false;
        // Preserve an intentional audio tail cut. At default timing the observed line gets a completion grace interval.
        const bool fullPlayback = argLine.fillerTicket || argLine.bardSong || argLine.readingPassage || argLine.commentCurrent || trackRechat || trackScene || trackPresentation || argOutputProof;
        bool textFallback = !lineId;
        double playbackSeconds = textFallback ? estimateSeconds(argLine.text) : (fullPlayback ? duration : speakingSeconds);
        // Set once the audio thread has started this line's voice. The check is inside the loop the
        // speaker already runs, so it does not wait on the game thread and it does not run twice.
        bool gestureQueued = false;
        while (!aborted && lineSeconds < playbackSeconds + TRAILING_SECONDS) {
            std::this_thread::sleep_for(tick);
            const auto now = std::chrono::steady_clock::now();
            const double step = std::chrono::duration<double>(now - lastTick).count();
            lastTick = now;

            Snapshot snapshot;
            bool     hasSnapshot = false;
            {
                std::lock_guard lock(state->mutex);
                snapshot = state->snapshot;
                hasSnapshot = state->hasSnapshot;
            }
            if (stoppedByInput() || (argLine.interruptedByReply && argLine.interruptedByReply->load()) ||
                (hasSnapshot && snapshot.speakerGone) ||
                (argLine.rechatChild && argLine.rechatActorsCurrent && !argLine.rechatActorsCurrent() && !dropped())) {
                aborted = true;
                break;
            }
            if (lineId && argLine.remainingMs && player.outputStartedId() == lineId) {
                if (awaitingOutput) {
                    awaitingOutput = false;
                    argLine.onRechatStarted();
                }
                if (!paused && player.playingId() == lineId) {
                    argLine.remainingMs->store(static_cast<int>(std::ceil(1000.0 * std::max(0.0, duration - player.elapsedSeconds()))));
                }
            }
            if (gestureScope.get() && !gestureQueued && lineId != 0 && player.playingId() == lineId) {
                gestureQueued = true;
                NamedGesture::dispatch(gestureScope.get(), *argLine.gesture, argLine.speakerId, argLine.listenerId, argLine.originEpoch,
                    [this, argGeneration]() { return stopGeneration.load() == argGeneration; }, argLine.utteranceId);
            }
            // A root, including a grouped one, only asks for a fresh sample. A false answer does not cut it.
            // Actor departure and cancellation above still do.
            if (!argLine.rechatChild && argLine.rechatActorsCurrent) {
                argLine.rechatActorsCurrent();
            }
            const bool shouldPause = audio.pauseWithMenus && hasSnapshot && snapshot.gamePaused;
            if (shouldPause != paused) {
                paused = shouldPause;
                player.setPaused(paused);
            }
            // While paused the line's time stands still and the mouth is left as it is, but the game
            // is still read, so the line resumes when the menu closes.
            VisemeFrame frame;
            if (!paused) {
                lineSeconds += step;
                const bool applied = !fullPlayback || player.appliedId() >= lineId;
                if (!textFallback && lineId && applied && player.playingId() != lineId && lineSeconds > TRAILING_SECONDS) {
                    if (player.completedId() == lineId) {
                        break;
                    }
                    if (argLine.fillerTicket || argLine.bardSong || argLine.backgroundConversation) {
                        aborted = true;
                        break;
                    }
                    // Audio backend failure is not user cancellation: keep the text readable.
                    textFallback = true;
                    lineSeconds = 0;
                    playbackSeconds = estimateSeconds(argLine.text);
                    // The text starts again, so the mouth does too, timed to the text instead of the audio.
                    lipSync = LipSync(lipSyncText, playbackSeconds, {}, profile, Config::get().lipSync.intensity);
                }
                // After the lead-in the voice follows the speaker; until then it stays where it started.
                if (lineId && hasSnapshot && lineSeconds > audio.preClip) {
                    player.setPlacement(audio.spatial && !isHeadVoice ? placementFor(snapshot) : AudioPlacement{});
                }
                frame = lipSync.advance(lineSeconds, step);
            }

            // At most one task in flight: a slow frame skips mouth updates instead of queuing them up.
            if (!state->taskPending.exchange(true)) {
                const auto* tasks = SKSE::GetTaskInterface();
                if (!tasks) {
                    state->taskPending = false;
                    continue;
                }
                const auto speakerId = argLine.speakerId;
                // A line without audio still moves the mouth, timed to its text.
                const bool writeMouth = moveMouth && !paused;
                // BFA follows the audio only, so it is not synced once the line fell back to text.
                const bool syncFacial = writeMouth && !textFallback;
                const auto audioSeconds = lineId ? player.elapsedSeconds() : lineSeconds;
                GameTask::add(tasks, [state, speakerId, writeMouth, syncFacial, frame, facial, audioSeconds, originEpoch,
                                   groupActorId = argLine.groupActorId, handle = argLine.commentSpeaker, current = argLine.commentCurrent,
                                   song = argLine.bardSong, filler = argLine.fillerTicket != 0]() {
                    // A line of a replaced game reads as a gone speaker, so the same FormID in the new
                    // game is never touched. The actor lookup waits until that load check has passed.
                    // BFA follows the audio clock; while it animates, our own mouth frames are not written.
                    auto* fillerActor = filler && isCurrent(originEpoch) ? speakerActor(speakerId) : nullptr;
                    auto* playerActor = filler ? RE::PlayerCharacter::GetSingleton() : nullptr;
                    if (!isCurrent(originEpoch) || (song && !canPerform(speakerActor(speakerId))) || (current && (!current() || handle.get().get() != speakerActor(speakerId))) ||
                        (filler && (!fillerActor || !playerActor || fillerActor->IsInCombat() || playerActor->IsInCombat()))) {
                        std::lock_guard lock(state->mutex);
                        state->snapshot = Snapshot{};
                        state->snapshot.speakerGone = true;
                        state->hasSnapshot = true;
                        state->taskPending = false;
                        return;
                    }
                    auto* groupActor = groupActorId != 0 && groupActorId != speakerId
                        ? RE::TESForm::LookupByID<RE::Actor>(groupActorId) : nullptr;
                    const bool groupActorGone = groupActorId != 0 && groupActorId != speakerId &&
                        (!groupActor || !groupActor->Is3DLoaded() || !SpeakerEligibility::conscious(*groupActor));
                    if (groupActorGone) {
                        std::lock_guard lock(state->mutex);
                        state->snapshot = Snapshot{};
                        state->snapshot.speakerGone = true;
                        state->hasSnapshot = true;
                        state->taskPending = false;
                        return;
                    }
                    if (facial->utterance != 0 && (!current || syncFacial)) {
                        // Logged once per change: BFA started, or a terminal event with its BFA_EventType and reason.
                        if (FacialAnimation::observe(*facial)) {
                            spdlog::info("bfa_event bfa_utterance={} event={} reason={}", facial->utterance, facial->event, facial->reason);
                        }
                        const auto bfaUtterance = facial->utterance;
                        const auto syncResult = FacialAnimation::sync(*facial, audioSeconds);
                        // A refused Start ends the line inside sync, so the voice plays on with our own lip sync.
                        if (facial->utterance == 0) {
                            spdlog::info("bfa_start_refused bfa_utterance={} result={}", bfaUtterance, syncResult);
                        }
                    }
                    const bool bfaAnimating = facial->startedSeen && !facial->terminalSeen;
                    const auto read = tickOnGameThread(speakerId, writeMouth && !bfaAnimating, frame, *state);
                    {
                        std::lock_guard lock(state->mutex);
                        state->snapshot = read;
                        state->hasSnapshot = true;
                    }
                    state->taskPending = false;
                });
            }
        }

        if (gestureScope.get() && !gestureQueued) {
            spdlog::info("named_gesture_skipped stage=voice reason=voice_not_started utterance_id={}", argLine.utteranceId);
        }
        // Close the line before cleanup. If an idle attempt already holds the guard, finish that attempt first.
        gestureScope.end();

        // Fade a displaced hesitation within one audio tick, never wait for the rest of the clip.
        if (argLine.fillerTicket && aborted && lineId && player.playingId() == lineId) {
            player.setVolume(volume * 0.2f);
            std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
        }
        // Withdraw book audio before a game-thread cleanup can wait on a busy frame.
        if (fullPlayback && lineId && (player.appliedId() < lineId || player.playingId() == lineId)) {
            player.stop();
        }
        // Close the mouth, hand the face back to the engine and take the line's subtitle off the screen.
        const auto speakerId = argLine.speakerId;
        const auto listenerId = argLine.listenerId;
        const auto gameLine = argLine.gameLine;
        const auto releaseFace = releasesExpression(argLine);
        const bool clearSubtitle = !argLine.backgroundSubtitle || subtitleDispatched->load();
        runOnGameThread([speakerId, listenerId, moveMouth, facial, aborted, originEpoch, gameLine, performer, releaseFace, clearSubtitle,
                            filler = argLine.fillerTicket != 0, handle = argLine.commentSpeaker]() {
            // BFA hands the face back to the engine when its utterance ends; that only ends this
            // line's own utterance, so it runs even after a load. The actor is cleaned up in the
            // same game, including while it is not ready, and left alone once another game was loaded,
            // because its FormID may now be a different actor. Tasks run in queue order, so a newer
            // line has not begun yet.
            FacialAnimation::end(*facial, !aborted);
            if (!filler) {
                releaseLineActors(speakerId, listenerId);
            }
            if (ownsActor(originEpoch) && (!handle || handle.get().get() == speakerActor(speakerId))) {
                // Never stop a replacement idle, including one started by combat or another scene.
                if (auto actor = performer ? performer->get() : nullptr; actor && actor.get() == speakerActor(speakerId) && !actor->GetCurrentScene()) {
                    auto* process = actor->GetActorRuntimeData().currentProcess;
                    auto* idle = RE::TESForm::LookupByID<RE::TESIdleForm>(IDLE_LUTE_START);
                    if (idle && process && process->high && process->middleHigh &&
                        (process->high->currentProcessIdle == idle ||
                         (!process->high->currentProcessIdle && process->middleHigh->lastIdlePlayed == idle))) {
                        process->StopCurrentIdle(actor.get(), false);
                    }
                }
                clearSpeaker(speakerId, moveMouth, gameLine, filler, releaseFace, clearSubtitle);
            }
        });
        if (!fullPlayback && lineId && player.playingId() == lineId) {
            player.stop();
        }
        if (awaitingOutput && !aborted) {
            spdlog::info("rechat_start_unconfirmed reason=no_output_start {}", playbackIds(argLine));
        }
        spdlog::info("speech_line_ended {} aborted={}", playbackIds(argLine), aborted);
        const bool outputCompleted = (trackRechat || trackScene) && !aborted && !stoppedByInput() && lineId && player.outputCompletedId() == lineId;
        auto outcome = SpeechOutcome::SPOKEN;
        if (aborted || stoppedByInput() || (argLine.bardSong && (!lineId || player.outputCompletedId() != lineId))) {
            outcome = *subtitleDispatched || (lineId && player.outputStartedId() == lineId) ? SpeechOutcome::INTERRUPTED : SpeechOutcome::SKIPPED;
        } else if ((argLine.backgroundConversation || (argLine.commentCurrent && argLine.hideSubtitle)) &&
            (!lineId || player.outputCompletedId() != lineId)) {
            outcome = SpeechOutcome::SKIPPED;
        } else if (textFallback && !*subtitleDispatched) {
            outcome = SpeechOutcome::SKIPPED;
        } else if (outputCompleted) {
            outcome = SpeechOutcome::OUTPUT_COMPLETED;
        } else if (trackScene) {
            outcome = textFallback && *subtitleDispatched ? SpeechOutcome::TEXT_COMPLETED : SpeechOutcome::SKIPPED;
        }
        // The outcome stays as it was for every listener; the proof only tells a played line from one whose time ran
        // out. Audio counts only when the device reported this line's end, text only when its subtitle was dispatched.
        if (trackRechat && argLine.rechatOutputProof && !aborted && !stoppedByInput()) {
            if (outputCompleted) {
                argLine.rechatOutputProof->store(SpeechOutputProof::AUDIO_COMPLETED);
            } else if (!argLine.backgroundConversation && textFallback && *subtitleDispatched) {
                argLine.rechatOutputProof->store(SpeechOutputProof::SUBTITLE_COMPLETED);
            }
        }
        // A group part proves its audio only by the device's report of this line's end. Text counts only
        // when there was no usable audio, or the audio failed and the timed subtitle then ran out. A
        // subtitle shown under audio that never finished does not count. A stopped part proves nothing.
        if (argOutputProof && !aborted && !stoppedByInput()) {
            if (lineId && player.outputCompletedId() == lineId) {
                argOutputProof->store(SpeechOutputProof::AUDIO_COMPLETED);
            } else if (!argLine.backgroundConversation && textFallback && *subtitleDispatched) {
                argOutputProof->store(SpeechOutputProof::SUBTITLE_COMPLETED);
            }
        }
        if (trackPresentation) {
            const char* presentation = "unknown";
            if (aborted || stoppedByInput()) {
                presentation = "interrupted";
            } else if (lineId && player.outputCompletedId() == lineId) {
                presentation = "audio_completed";
            } else if (textFallback && *subtitleDispatched) {
                presentation = "subtitle_only";
            }
            report(argLine, outcome, presentation, *subtitleDispatched);
        } else {
            report(argLine, outcome);
        }
    }

    bool SpeakerManager::waitForFreeMouth(const SpeechLine& argLine, const std::function<bool()>& argStopped) {
        // A busy-mouth mark and a plugin's "busy" override hold the line the same way.
        if (!mouthBusy(argLine)) {
            return true;
        }
        if (argLine.fillerTicket) {
            return false;
        }
        const auto seconds = std::max(0.0f, Config::get().audio.mouthBusyWaitSeconds);
        const auto deadline = std::chrono::steady_clock::now() + std::chrono::milliseconds(static_cast<std::int64_t>(seconds * 1000.0f));
        spdlog::info("speech_line_waiting reason=mouth_busy utterance_id={} speaker={:08X} wait_seconds={}", argLine.utteranceId,
            argLine.speakerId, seconds);
        while (mouthBusy(argLine)) {
            bool stopped = false;
            {
                std::lock_guard lock(mutex);
                stopped = argStopped() || microphoneHolder != 0 || !isCurrent(argLine.originEpoch);
            }
            if (stopped || std::chrono::steady_clock::now() >= deadline) {
                return false;
            }
            std::this_thread::sleep_for(MOUTH_BUSY_POLL);
        }
        return true;
    }

    bool SpeakerManager::waitForPlayerEcho(const SpeechLine& argLine, const std::function<bool()>& argStopped) {
        // Nearby conversations and the player's own lines never answer the echo. The end time is bounded by
        // estimateSeconds(), so this wait is too; it is polled so a stop or a new game ends it at once.
        if (argLine.speakerId == SpeechLine::PLAYER_ID || argLine.backgroundConversation) {
            return true;
        }
        const auto end = Subtitles::playerEchoEnd();
        if (std::chrono::steady_clock::now() >= end) {
            return true;
        }
        spdlog::info("speech_line_waiting reason=player_echo wait_ms={} utterance_id={} {}",
            std::chrono::duration_cast<std::chrono::milliseconds>(end - std::chrono::steady_clock::now()).count(), argLine.utteranceId,
            playbackIds(argLine));
        while (std::chrono::steady_clock::now() < Subtitles::playerEchoEnd()) {
            if (argStopped() || !isCurrent(argLine.originEpoch)) {
                return false;
            }
            std::this_thread::sleep_for(AudioManager::AUDIO_TICK);
        }
        return true;
    }

    bool SpeakerManager::waitForFreeScene(const SpeechLine& argLine, const std::function<bool()>& argStopped) {
        if (!Config::get().sceneSafety || argLine.gameLine || argLine.bardSong || argLine.bardPerformance ||
            argLine.speakerId == SpeechLine::PLAYER_ID || argLine.speakerId == SpeechLine::NARRATOR_ID) {
            return true;
        }
        const bool volunteered = argLine.commentCurrent || argLine.backgroundConversation || argLine.rechatChild || argLine.extraBark;
        const bool addressed = !volunteered && argLine.listenerId == SpeechLine::PLAYER_ID;
        const bool splitReply = addressed && !argLine.requestId.empty() && !argLine.fillerTicket;
        if (splitReply && std::ranges::any_of(expiredSceneReplies, [&](const ExpiredReply& argReply) {
                return argReply.epoch == argLine.originEpoch && argReply.speaker == argLine.speakerId && argReply.request == argLine.requestId;
            })) {
            spdlog::info("speech_line_skipped reason=scene_reply_expired utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
            return false;
        }

        // Keep one outstanding actor check during a game stall. Only a completed check can release the line.
        const auto limit = addressed ? ADDRESSED_SCENE_HOLD : SCENE_HOLD;
        const auto deadline = std::chrono::steady_clock::now() + limit;
        std::future<const char*> pending;
        const auto busyNow = [&]() -> const char* {
            if (!pending.valid()) {
                auto answer = std::make_shared<std::promise<const char*>>();
                pending = answer->get_future();
                if (!GameTask::add(SKSE::GetTaskInterface(), [answer, speaker = argLine.speakerId, listener = argLine.listenerId,
                        gameLine = argLine.gameLine, bard = argLine.bardSong || argLine.bardPerformance]() {
                        answer->set_value(lineBusyReason(speaker, listener, gameLine, bard));
                    })) {
                    pending = std::future<const char*>{};
                    return "game_task_rejected";
                }
            }
            const auto until = std::min(deadline, std::chrono::steady_clock::now() + MOUTH_BUSY_POLL);
            return pending.wait_until(until) == std::future_status::ready ? pending.get() : "game_thread_timeout";
        };
        const char* reason = busyNow();
        if (!reason) {
            return true;
        }
        if (argLine.fillerTicket) {
            spdlog::info("speech_dropped_busy reason={} stage=filler utterance_id={} {}", reason, argLine.utteranceId, playbackIds(argLine));
            return false;
        }
        spdlog::info("speech_held reason={} utterance_id={} speaker={:08X} wait_seconds={} {}", reason, argLine.utteranceId, argLine.speakerId,
            limit.count(), playbackIds(argLine));
        while (reason) {
            bool stopped = false;
            {
                std::lock_guard lock(mutex);
                stopped = argStopped() || microphoneHolder != 0 || !isCurrent(argLine.originEpoch);
            }
            if (stopped) {
                spdlog::info("speech_hold_cancelled utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
                return false;
            }
            if (std::chrono::steady_clock::now() >= deadline) {
                // A streamed reply can have many message IDs. Do not play its tail after losing the start.
                if (splitReply) {
                    if (expiredSceneReplies.size() >= MAX_QUEUED_LINES) {
                        expiredSceneReplies.pop_front();
                    }
                    expiredSceneReplies.push_back({argLine.originEpoch, argLine.speakerId, argLine.requestId});
                }
                spdlog::info("speech_dropped_busy reason={} stage=hold utterance_id={} {}", reason, argLine.utteranceId, playbackIds(argLine));
                return false;
            }
            if (!pending.valid()) {
                std::this_thread::sleep_for(MOUTH_BUSY_POLL);
            }
            if (std::chrono::steady_clock::now() < deadline) {
                reason = busyNow();
            }
        }
        spdlog::info("speech_hold_released utterance_id={} {}", argLine.utteranceId, playbackIds(argLine));
        return true;
    }

    bool SpeakerManager::isCurrent(std::uint64_t argOriginEpoch) {
        // Lines without a load (0) are not checked.
        return argOriginEpoch == 0 || LoadEpoch::isReady(argOriginEpoch);
    }

    bool SpeakerManager::ownsActor(std::uint64_t argOriginEpoch) {
        // Still the same loaded game, ready or only suspended; lines without a load (0) always are.
        return argOriginEpoch == 0 || LoadEpoch::current() == argOriginEpoch;
    }

    bool SpeakerManager::foregroundBusy() {
        // Lock-free foreground priority check for background subtitles on the game thread.
        return activeForegroundLines.load() > 0 || AudioManager::get().foregroundPlaying() ||
            AudioManager::get().isMicrophoneHeld() || std::chrono::steady_clock::now() < Subtitles::playerEchoEnd();
    }

    void SpeakerManager::clearSpeaker(RE::FormID argSpeakerId, bool argMoveMouth, bool argGameLine, bool argFiller, bool argClearExpression,
        bool argClearSubtitle) {
        // Takes the line's subtitle off the speaker and closes the mouth, if the speaker is still there.
        auto* actor = speakerActor(argSpeakerId);
        if (!actor) {
            if (argFiller) {
                return;
            }
            // An object NPC only shows a subtitle; once its line ends its reply no longer needs watching.
            std::string objectName;
            if (auto* object = ObjectNpcs::speaker(argSpeakerId, objectName); object && argClearSubtitle) {
                Subtitles::clear(object);
            }
            ObjectNpcs::onLineEnded(argSpeakerId);
            return;
        }
        if (!argFiller && argClearSubtitle) {
            Subtitles::clear(actor, true);
        }
        if (argSpeakerId == SpeechLine::NARRATOR_ID) {
            Subtitles::clearNarration();
        }
        // Pairs with Papyrus::fakeDialogueWith in beginOnGameThread, which only NPC lines call. It only tells
        // other mods the line stopped: the head tracking is released later by HeadTracking.
        if (argSpeakerId != SpeechLine::NARRATOR_ID && argSpeakerId != SpeechLine::PLAYER_ID && !argGameLine && !argFiller) {
            Papyrus::endDialogue(actor);
        }
        // The line's own expression, or its DCMF emotion, stays a moment after the words, where it shows best, and
        // then goes. A next line of the same reply comes within that moment and keeps the face.
        if (argClearExpression || dcmfShown.contains(actor->GetFormID())) {
            releaseExpressionLater(*actor);
        }
        if (argMoveMouth) {
            actor->GetActorRuntimeData().voiceTimer = 0.0f;
            if (auto* face = actor->GetFaceGenAnimationData()) {
                LipSync::reset(*face);
            }
        }
    }

    const char* SpeakerManager::groupRefusal(const SpeechGroup& argGroup) {
        // Only plain ordinary lines may join a group. A feature callback would run that feature's own
        // behavior (books, companion comments, combat barks, player lines, the private
        // narrator, Rechat) for a line whose single report belongs to the group. The part count is
        // decided before any part is inspected, so a huge group never runs a callback.
        if (argGroup.parts.empty() || argGroup.parts.size() > MAX_GROUP_PARTS) {
            return "part_count";
        }
        RE::FormID npcSpeaker = SpeechLine::NARRATOR_ID;
        for (const auto& part : argGroup.parts) {
            if (part.narrator) {
                return "private_narrator";
            }
            if (part.readingPassage || part.journalCurrent || part.journalActorsCurrent) {
                return "reading_passage";
            }
            if (part.commentSpeaker || part.commentCurrent || part.commentActorsCurrent || part.commentStarted) {
                return "companion_comment";
            }
            if (part.rechatChild || part.checkRechatOutput || part.rechatActorsCurrent || part.onRechatStarted ||
                part.rechatOutputProof || part.rechatGrouped || part.rechatBetweenParts || part.rechatTurnCurrent) {
                return "rechat";
            }
            if (part.onPresentation || part.speakerId == SpeechLine::PLAYER_ID) {
                return "player_line";
            }
            if (part.onEnded || part.groupTurnBound) {
                return "part_report";
            }
            if (part.chainId != argGroup.parts.front().chainId) {
                return "chain_mismatch";
            }
            if (part.text.empty()) {
                return "empty_text";
            }
            if ((part.originEpoch != 0 && part.originEpoch != argGroup.originEpoch) ||
                (part.microphoneEpoch && part.microphoneEpoch != argGroup.microphoneEpoch)) {
                return "epoch_mismatch";
            }
            // The narrator may voice any part; every other part belongs to the reply's one NPC.
            if (part.speakerId != SpeechLine::NARRATOR_ID) {
                if (npcSpeaker != SpeechLine::NARRATOR_ID && npcSpeaker != part.speakerId) {
                    return "mixed_speakers";
                }
                npcSpeaker = part.speakerId;
            }
        }
        return nullptr;
    }

    void SpeakerManager::recordGroupPart(const std::shared_ptr<GroupState>& argGroup, std::size_t argPart, SpeechOutcome argOutcome,
        SpeechOutputProof argProof) {
        // Each part counts once, so a late duplicate report changes nothing. After the last part the
        // group is complete only when every part proved its output; anything shown without that proof is
        // UNCONFIRMED. The group's report runs with no lock held.
        std::function<void(const SpeechGroupResult&)> onEnded;
        SpeechGroupResult                             result;
        {
            std::lock_guard lock(argGroup->mutex);
            if (argPart >= argGroup->outcomes.size() || argGroup->outcomes[argPart]) {
                return;
            }
            argGroup->outcomes[argPart] = argOutcome;
            argGroup->proofs[argPart] = argProof;
            if (--argGroup->remaining != 0) {
                return;
            }
            bool allProven = true;
            bool allAudio = true;
            bool anyShown = false;
            for (std::size_t index = 0; index < argGroup->proofs.size(); ++index) {
                const auto proof = argGroup->proofs[index];
                allProven = allProven && proof != SpeechOutputProof::NONE;
                allAudio = allAudio && proof == SpeechOutputProof::AUDIO_COMPLETED;
                anyShown = anyShown || proof != SpeechOutputProof::NONE || *argGroup->outcomes[index] != SpeechOutcome::SKIPPED;
            }
            if (allProven) {
                result.outcome = allAudio ? SpeechGroupOutcome::OUTPUT_COMPLETED : SpeechGroupOutcome::TEXT_COMPLETED;
            } else {
                result.outcome = anyShown ? SpeechGroupOutcome::UNCONFIRMED : SpeechGroupOutcome::SKIPPED;
            }
            result.partProofs = argGroup->proofs;
            onEnded = std::move(argGroup->onEnded);
        }
        endGroup(onEnded, result);
    }

    void SpeakerManager::endGroup(const std::function<void(const SpeechGroupResult&)>& argOnEnded, const SpeechGroupResult& argResult) {
        // A failing group report must not escape into the worker or the caller that offered the group.
        try {
            if (argOnEnded) {
                argOnEnded(argResult);
            }
        } catch (const std::exception& argError) {
            spdlog::error("speech_group_report_failed error={}", argError.what());
        }
    }

    void SpeakerManager::report(const SpeechLine& argLine, SpeechOutcome argOutcome, const char* argPresentation, bool argSubtitleDispatched) {
        // A failing callback must not stop the worker from serving the next line.
        try {
            if (argLine.onPresentation) {
                argLine.onPresentation(argPresentation ? argPresentation : "skipped", argSubtitleDispatched);
            } else if (argLine.onEnded) {
                argLine.onEnded(argOutcome);
            }
        } catch (const std::exception& argError) {
            spdlog::error("speech_line_report_failed utterance_id={} error={} {}", argLine.utteranceId, argError.what(), playbackIds(argLine));
        }
    }

    std::shared_ptr<const WavData> SpeakerManager::download(const SpeechLine& argLine) const {
        if (argLine.audio) {
            return argLine.audio;
        }
        // The path comes from the server; it is used only below /cache/audio/ on the configured API.
        if (argLine.audioPath.empty()) {
            return nullptr;
        }
        auto path = argLine.audioPath;
        path.erase(0, path.find_first_not_of('/'));
        if (path.find("..") != std::string::npos) {
            spdlog::warn("speech_audio_refused reason=path_outside_cache {}", playbackIds(argLine));
            return nullptr;
        }
        auto bytes = ApiClient::get().fetch(AUDIO_PATH_PREFIX + path);
        if (!bytes) {
            return nullptr;
        }
        std::string error;
        auto        wav = WavData::parse(std::move(*bytes), error);
        if (!wav) {
            spdlog::warn("speech_audio_invalid error={} {}", error, playbackIds(argLine));
        }
        return wav;
    }

    void SpeakerManager::showTypedLine(RE::Actor* argPlayer, const std::string& argText, const std::string& argChainId) {
        // Reuse the timed player subtitle without starting speech or issuing a receipt. The echo decides whether it holds the reply.
        if (Subtitles::show(argPlayer, argText, Subtitles::ECHO_SECONDS)) {
            if (typedLines.size() >= MAX_QUEUED_LINES) {
                typedLines.pop_front();
            }
            typedLines.emplace_back(argChainId, argText);
        }
    }

    bool SpeakerManager::beginOnGameThread(const SpeechLine& argLine, std::atomic<bool>* argSubtitleDispatched) {
        // Subtitle and expression; the actor must be loaded and alive to speak, and the line must
        // still belong to the game being played when this task runs.
        if (!isCurrent(argLine.originEpoch) || (argLine.journalCurrent && !argLine.journalCurrent())) {
            return false;
        }
        // A narration part is voiced by the player, so the reply's NPC is checked on its own.
        if (argLine.groupActorId != 0 && argLine.groupActorId != argLine.speakerId) {
            auto* owner = RE::TESForm::LookupByID<RE::Actor>(argLine.groupActorId);
            if (!owner || !owner->Is3DLoaded() || !SpeakerEligibility::conscious(*owner)) {
                return false;
            }
        }
        auto* actor = speakerActor(argLine.speakerId);
        if (argLine.fillerTicket) {
            // A hesitation only borrows the mouth. No subtitle, chat, mod event or fake dialogue.
            auto* player = RE::PlayerCharacter::GetSingleton();
            return get().fillerGeneration == argLine.fillerTicket && player && !player->IsInCombat() &&
                actor && actor->Is3DLoaded() && ableToSpeak(*actor, argLine.speakerId) && !actor->IsInCombat() &&
                actor->GetActorRuntimeData().voiceTimer <= 0.0f;
        }
        if (argLine.bardSong && !canPerform(actor)) {
            return false;
        }
        // CHIM_LineSpoken's flag for a line an NPC, object NPCs included, says to another NPC.
        const bool toNpc = argLine.speakerId != SpeechLine::NARRATOR_ID && argLine.speakerId != SpeechLine::PLAYER_ID &&
            argLine.listenerId != SpeechLine::NARRATOR_ID && argLine.listenerId != SpeechLine::PLAYER_ID &&
            argLine.listenerId != argLine.speakerId;
        // An object NPC speaks from its object, or from the player while it is held, with its name on the subtitle. It has
        // no face, vanilla voice or head to turn, so nothing else of an NPC line applies to it.
        std::string objectName;
        if (auto* object = actor ? nullptr : ObjectNpcs::speaker(argLine.speakerId, objectName)) {
            const auto& said = argLine.subtitle.empty() ? argLine.text : argLine.subtitle;
            bool shown = false;
            if (argLine.hideSubtitle) {
                if (!argLine.backgroundConversation && !argLine.backgroundSubtitle) {
                    Subtitles::clearBackground();
                }
            } else if (argLine.backgroundSubtitle) {
                shown = Config::backgroundSubtitlesEnabled() && !foregroundBusy() &&
                    Subtitles::showBackground(object, objectName + ": " + said);
            } else {
                shown = Subtitles::show(object, objectName + ": " + said);
            }
            if (argSubtitleDispatched) {
                *argSubtitleDispatched = shown;
            }
            if (!argLine.onPresentation && !argLine.gameLine) {
                ChatView::addLine(objectName, said, "npc", false, argLine.messageId > 0 ? "npc:" + std::to_string(argLine.messageId) : std::string());
            }
            const int flags = PluginApi::LINE_FLAGS_PRESENT | (shown ? PluginApi::LINE_SUBTITLE_SENT : 0) |
                (toNpc ? PluginApi::LINE_TO_NPC : 0);
            PluginApi::sendModEvent(PluginApi::LINE_SPOKEN_EVENT, said, static_cast<float>(flags), argLine.speakerId);
            return true;
        }
        if (!actor || !actor->Is3DLoaded() || !ableToSpeak(*actor, argLine.speakerId)) {
            return false;
        }
        if (argLine.commentCurrent && (!argLine.commentCurrent() || argLine.commentSpeaker.get().get() != actor)) {
            return false;
        }
        // Narration is shown on CHIM's named narration speaker, never under the player's name.
        const auto& onScreen = argLine.subtitle.empty() ? argLine.text : argLine.subtitle;
        bool        dispatched = false;
        // Preserve the echo's receipt and events. A server rewrite still gets its own presentation.
        bool typed = false;
        if (argLine.speakerId == SpeechLine::PLAYER_ID && !argLine.gameLine) {
            const auto preview = std::ranges::find_if(typedLines, [&](const auto& entry) {
                return entry.first == argLine.chainId && entry.second == onScreen;
            });
            if (preview != typedLines.end()) {
                typed = true;
                typedLines.erase(preview);
            }
        }
        // With Speak my lines on, a silent echo is shown again for its reading time and holds the reply.
        if (typed && argLine.silentPlayerEcho && !argLine.echoHoldsReply) {
            Subtitles::clearBackground();
            dispatched = true;
        } else if (argLine.hideSubtitle) {
            // A foreground line whose text is shown elsewhere still preempts lingering background subtitles.
            if (!argLine.backgroundConversation && !argLine.backgroundSubtitle) {
                Subtitles::clearBackground();
            }
        } else if (argLine.speakerId == SpeechLine::NARRATOR_ID) {
            if (!argLine.backgroundSubtitle) {
                const auto name = argLine.subtitleSpeaker.empty() ? inlineNarrationAuthor(argLine) : argLine.subtitleSpeaker;
                dispatched = Subtitles::showNarration(name, onScreen);
            }
        } else if (argLine.backgroundSubtitle) {
            if (Config::backgroundSubtitlesEnabled() && !foregroundBusy()) {
                dispatched = Subtitles::showBackground(actor, onScreen);
            }
        } else {
            const double echoSeconds = !argLine.silentPlayerEcho ? 0.0 :
                (argLine.echoHoldsReply ? estimateSeconds(onScreen) : Subtitles::ECHO_SECONDS);
            dispatched = Subtitles::show(actor, onScreen, echoSeconds, argLine.echoHoldsReply);
        }
        if (argSubtitleDispatched) {
            *argSubtitleDispatched = dispatched;
        }
        if (!typed && !argLine.onPresentation && !argLine.gameLine) {
            // Narration stays on the centered voice. Its subtitle above goes through the player actor, but the game's
            // subtitles show no speaker name, so only the Recent Context line names a speaker.
            std::string author;
            if (argLine.speakerId == SpeechLine::NARRATOR_ID) {
                author = inlineNarrationAuthor(argLine);
            } else {
                author = Text::from(actor->GetDisplayFullName());
            }
            ChatView::addLine(author, argLine.subtitle.empty() ? argLine.text : argLine.subtitle, "npc", false,
                argLine.messageId > 0 ? "npc:" + std::to_string(argLine.messageId) : std::string());
        }
        // Plugins hear every AI line as it starts (CHIM_LineSpoken); a game line is the game's own. The narrator has no sender.
        // The flags tell a plugin whether CHIM sent a subtitle and whether an NPC said the line to another NPC.
        if (!argLine.gameLine) {
            const int flags = PluginApi::LINE_FLAGS_PRESENT | (dispatched ? PluginApi::LINE_SUBTITLE_SENT : 0) |
                (toNpc ? PluginApi::LINE_TO_NPC : 0);
            PluginApi::sendModEvent(PluginApi::LINE_SPOKEN_EVENT, argLine.subtitle.empty() ? argLine.text : argLine.subtitle,
                static_cast<float>(flags), argLine.speakerId == SpeechLine::NARRATOR_ID ? 0 : actor->GetFormID());
        }

        // The vanilla voice stays silent until the line's cleanup task gives it back.
        if (argLine.speakerId != SpeechLine::NARRATOR_ID && argLine.speakerId != SpeechLine::PLAYER_ID) {
            // A game line keeps its vanilla voice untouched: muting would stop the very line being voiced.
            if (!argLine.gameLine) {
                VanillaVoiceMute::mute(actor, argLine.bardSong);
                // The NPC spoken to is silenced too, so it does not bark a vanilla line while it is addressed.
                if (argLine.listenerId != argLine.speakerId && argLine.listenerId != SpeechLine::NARRATOR_ID &&
                    argLine.listenerId != SpeechLine::PLAYER_ID) {
                    VanillaVoiceMute::mute(RE::TESForm::LookupByID<RE::Actor>(argLine.listenerId));
                }
            }
            // Every NPC line tells other mods it started. Speaker and listener turn to each other only when
            // the target changed, so a reply of several lines keeps the head still. Without a listener (0),
            // or when the NPC is its own listener, it faces the player; the player is never turned.
            auto* listener = speakerActor(argLine.listenerId);
            if (!listener || listener == actor) {
                listener = RE::PlayerCharacter::GetSingleton();
            }
            // The game is already running the dialogue of a game line.
            if (!argLine.gameLine) {
                Papyrus::fakeDialogueWith(actor, listener);
            }
            HeadTracking::lookAt(actor, listener);
            HeadTracking::lookAt(listener, actor);
            // The line's head tracking now owns both actors; a PlayerAttention hold on either is dropped.
            if (!argLine.fillerTicket && !argLine.gameLine) {
                VrWrist::answered(argLine.chainId, *actor);
            }
            PlayerAttention::lineBegan(argLine.speakerId);
            PlayerAttention::lineBegan(argLine.listenerId);
        } else if (argLine.speakerId == SpeechLine::PLAYER_ID && argLine.listenerId != SpeechLine::PLAYER_ID &&
                   argLine.listenerId != SpeechLine::NARRATOR_ID) {
            // The player's own line: the NPC it is said to faces the player while the subtitle shows.
            PlayerAttention::playerLineBegan(argLine.listenerId, argLine.originEpoch);
        }

        // Echoes have no playback cleanup to release a facial expression.
        if (argLine.silentPlayerEcho) {
            return true;
        }
        // With DCMF Emotions on, a DCMF config shows the reply's emotion and the game's expression is left alone.
        // A line without one, such as a director scene part, keeps the game's expression.
        if (!argLine.emotion.empty() && argLine.speakerId != SpeechLine::NARRATOR_ID && argLine.speakerId != SpeechLine::PLAYER_ID &&
            !argLine.gameLine && dcmfEmotions()) {
            // An expression an earlier line left on the face would fight DCMF, so it is taken off first.
            clearExpressionOverride(*actor);
            noteExpressionChanged(actor->GetFormID());
            // Only a new emotion is sent: the next sentence of the same reply keeps the face DCMF already shows.
            auto& shown = dcmfShown[actor->GetFormID()];
            if (shown.emotion != argLine.emotion || shown.epoch != LoadEpoch::current()) {
                shown = {argLine.emotion, LoadEpoch::current()};
                PluginApi::sendModEvent(PluginApi::LINE_EMOTION_EVENT, argLine.emotion, argLine.emotionIntensity, actor->GetFormID());
            }
            return true;
        }
        const auto expression = EXPRESSIONS.find(argLine.expression);
        if (argLine.speakerId != SpeechLine::NARRATOR_ID && expression != EXPRESSIONS.end()) {
            if (auto* face = actor->GetFaceGenAnimationData()) {
                RE::BSSpinLockGuard lock(face->lock);
                face->ClearExpressionOverride();
                face->SetExpressionOverride(expression->second, std::clamp(argLine.expressionStrength, 0.0f, 1.0f));
                face->exprOverride = true;
            }
            noteExpressionChanged(actor->GetFormID());
        }
        return true;
    }

    SpeakerManager::Snapshot SpeakerManager::tickOnGameThread(RE::FormID argSpeakerId, bool argMoveMouth, const VisemeFrame& argFrame, TickState& argState) {
        // Mouth frame first, then the positions the worker needs. In VR the listener is the headset
        // (camera root), because the player reference can stay behind the player's real position.
        Snapshot snapshot;
        auto*    actor = speakerActor(argSpeakerId);
        auto*    playerCharacter = RE::PlayerCharacter::GetSingleton();
        // An object NPC has no mouth: only its position is read, the object's or the player's while held.
        std::string objectName;
        auto*       object = actor ? nullptr : ObjectNpcs::speaker(argSpeakerId, objectName);
        const bool  speakerPresent = object ? object->Is3DLoaded() : actor && actor->Is3DLoaded() && ableToSpeak(*actor, argSpeakerId);
        if (!playerCharacter || !speakerPresent) {
            snapshot.speakerGone = true;
            return snapshot;
        }
        if (argMoveMouth && actor) {
            if (auto* face = actor->GetFaceGenAnimationData()) {
                actor->GetActorRuntimeData().voiceTimer = SPEAKING_VOICE_TIMER;
                LipSync::apply(*face, argFrame);
            }
        }

        const auto speaker = actor ? headPosition(actor) : object->GetPosition();
        auto       listener = playerCharacter->GetPosition();
        auto*      camera = RE::PlayerCamera::GetSingleton();
        if (REL::Module::IsVR() && camera && camera->cameraRoot) {
            const auto& hmd = camera->cameraRoot->world.translate;
            if (std::isfinite(hmd.x) && std::isfinite(hmd.y) && std::isfinite(hmd.z)) {
                listener = hmd;
            }
        }
        float heading = playerCharacter->GetAngleZ();
        if (Config::get().audio.cameraHeading && camera && camera->currentState) {
            RE::NiQuaternion rotation;
            camera->currentState->GetRotation(rotation);
            const double yaw = -std::atan2(2.0 * (rotation.w * rotation.z + rotation.x * rotation.y), 1.0 - 2.0 * (rotation.y * rotation.y + rotation.z * rotation.z));
            if (std::isfinite(yaw)) {
                heading = static_cast<float>(yaw);
            }
        }

        auto*       ui = RE::UI::GetSingleton();
        // A book summary is heard while the player keeps reading, like a line heard in an item menu.
        snapshot.gamePaused = ui && ui->GameIsPaused() && !ui->IsItemMenuOpen() && !ui->IsMenuOpen(RE::BookMenu::MENU_NAME);
        const auto& mix = Config::get().audio;
        // Resolve the speaker's cell here so the audio worker only needs a numeric factor.
        if (mix.spatial && actor != playerCharacter && mix.distanceScaler > 0.0f &&
            (mix.interiorPlaybackDropoff != 100.0f || mix.exteriorPlaybackDropoff != 100.0f)) {
            const auto* cell = actor ? actor->GetParentCell() : object->GetParentCell();
            if (cell) {
                snapshot.dropoff = (cell->IsInteriorCell() ? mix.interiorPlaybackDropoff : mix.exteriorPlaybackDropoff) / 100.0f;
            }
        }
        if (mix.spatial && mix.muffle && actor && actor != playerCharacter &&
            argSpeakerId != SpeechLine::NARRATOR_ID && argSpeakerId != SpeechLine::PLAYER_ID) {
            // Avoid a visibility query on every lip frame. Submersion takes precedence over walls.
            const auto now = std::chrono::steady_clock::now();
            if (now >= argState.nextSightCheck) {
                bool unused = false;
                argState.obstructed = !playerCharacter->HasLineOfSight(actor, unused);
                argState.nextSightCheck = now + std::chrono::milliseconds(250);
            }
            const bool submerged = playerCharacter->GetActorRuntimeData().boolFlags.all(RE::Actor::BOOL_FLAGS::kUnderwater) ||
                actor->GetActorRuntimeData().boolFlags.all(RE::Actor::BOOL_FLAGS::kUnderwater);
            snapshot.muffle = submerged ? 1.0f : (argState.obstructed ? 0.5f : 0.0f);
        }
        if (snapshot.muffle != argState.lastMuffle) {
            spdlog::info("voice_muffle speaker={:08X} amount={}", argSpeakerId, snapshot.muffle);
            argState.lastMuffle = snapshot.muffle;
        }
        snapshot.speakerX = speaker.x;
        snapshot.speakerY = speaker.y;
        snapshot.speakerZ = speaker.z;
        snapshot.listenerX = listener.x;
        snapshot.listenerY = listener.y;
        snapshot.listenerZ = listener.z;
        snapshot.heading = heading;
        return snapshot;
    }

    AudioPlacement SpeakerManager::placementFor(const Snapshot& argSnapshot) {
        // Rotate world offsets into listener space before applying the optional left/right swap.
        const float x = argSnapshot.speakerX - argSnapshot.listenerX;
        const float y = argSnapshot.speakerY - argSnapshot.listenerY;
        AudioPlacement placement;
        placement.centered = false;
        placement.muffle = argSnapshot.muffle;
        placement.x = x * std::cos(argSnapshot.heading) - y * std::sin(argSnapshot.heading);
        if (Config::get().audio.invertHeading) {
            placement.x = -placement.x;
        }
        // Heading rotation puts actors ahead on positive Y. The audio listener faces negative Y.
        placement.y = -(x * std::sin(argSnapshot.heading) + y * std::cos(argSnapshot.heading));
        placement.z = argSnapshot.speakerZ - argSnapshot.listenerZ;
        // Scale only the distance beyond the full-volume radius. Keep the direction and near voices unchanged.
        if (argSnapshot.dropoff != 1.0f) {
            const float radius = Config::get().audio.distanceScaler * AudioManager::UNITS_PER_METRE;
            const float distance = std::sqrt(x * x + y * y + placement.z * placement.z);
            if (distance > radius) {
                const float scale = (radius + (distance - radius) * argSnapshot.dropoff) / distance;
                placement.x *= scale;
                placement.y *= scale;
                placement.z *= scale;
            }
        }
        return placement;
    }

    double SpeakerManager::estimateSeconds(const std::string& argText) {
        // About 360 ms per word plus pauses for punctuation, between 0.9 and 45 seconds.
        int  words = 0;
        int  pauseMs = 0;
        int  characters = 0;
        bool inWord = false;
        for (const auto character : argText) {
            const auto letter = static_cast<unsigned char>(character);
            if ((letter & 0xC0) != 0x80) {
                ++characters;
            }
            const bool isWordCharacter = std::isalnum(letter) != 0;
            if (isWordCharacter && !inWord) {
                ++words;
            }
            inWord = isWordCharacter;
            if (letter == '.' || letter == '!' || letter == '?') {
                pauseMs += 260;
            } else if (letter == ',' || letter == ';' || letter == ':') {
                pauseMs += 120;
            } else if (letter == '\n' || letter == '\r') {
                pauseMs += 180;
            }
        }
        const int baseMs = std::max(words * 360, characters * 55);
        return std::clamp(baseMs + pauseMs + 220, 900, 45000) / 1000.0;
    }

    bool SpeakerManager::runOnGameThread(std::function<void()> argWork) {
        // The promise is shared with the task, so a task that runs after the timeout still has it.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return false;
        }
        auto done = std::make_shared<std::promise<void>>();
        auto future = done->get_future();
        GameTask::add(tasks, [done, work = std::move(argWork)]() {
            work();
            done->set_value();
        });
        return future.wait_for(GAME_THREAD_TIMEOUT) == std::future_status::ready;
    }
}
