// Silent game line voice: finding lines without a voice file, the menu prefetch and the playback.
// See SilentLineVoice.h for the flow.

#include "features/speech/SilentLineVoice.h"
#include "features/references/ReferenceResolver.h"
#include "features/speech/SpeakerManager.h"
#include "features/speech/VanillaVoiceMute.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "core/Text.h"
#include "core/Uuid.h"
#include "net/ApiClient.h"

#include <condition_variable>
#include <format>
#include <optional>
#include <thread>
#include <unordered_map>

namespace chim {
    namespace {
        constexpr auto PREFETCH_PATH = "/api/v1/npc-voice/silent-prefetch";
        constexpr auto LINE_PATH = "/api/v1/npc-voice/silent-line";
        constexpr auto CANCEL_PATH = "/api/v1/npc-voice/silent-cancel";
        // The menu fills its list a moment after it opens and after each NPC line ends.
        constexpr auto LIST_SETTLE = std::chrono::milliseconds(350);
        // How often a line the server is still making is asked for again.
        constexpr auto LINE_RETRY = std::chrono::milliseconds(200);
        // Longest wait for the server's first answer about a line, whatever the cold wait.
        constexpr auto FIRST_ANSWER_WAIT = std::chrono::milliseconds(800);
        // A line that began again within this time is the same line (the event may come once per response).
        constexpr auto SAME_LINE_WINDOW = std::chrono::seconds(30);
        // While the server said the feature is off, a line asks again at most this often.
        constexpr auto OFF_RECHECK = std::chrono::seconds(60);
        // Voice file lookups remembered, by path; the cache is emptied when it grows past this.
        constexpr std::size_t MAX_CACHED_PATHS = 4096;

        // A server answer delivered to a waiting worker thread.
        struct PendingAnswer {
            std::mutex              mutex;
            std::condition_variable ready;
            bool                    done = false;
            ApiResponse             response;
        };

        // Posts argBody and waits for the answer until argDeadline. Nothing when it was not sent or not answered.
        std::optional<ApiResponse> postAndWait(const char* argPath, nlohmann::json argBody, std::uint64_t argEpoch,
            std::chrono::steady_clock::time_point argDeadline) {
            auto       pending = std::make_shared<PendingAnswer>();
            const bool queued = ApiClient::get().post(argPath, std::move(argBody), [pending](const ApiResponse& argResponse) {
                std::lock_guard lock(pending->mutex);
                pending->response = argResponse;
                pending->done = true;
                pending->ready.notify_all();
            }, argEpoch);
            if (!queued) {
                return std::nullopt;
            }
            std::unique_lock lock(pending->mutex);
            pending->ready.wait_until(lock, argDeadline, [&pending]() { return pending->done; });
            if (!pending->done) {
                return std::nullopt;
            }
            return pending->response;
        }

        // Voice file lookups by path; game thread only.
        std::unordered_map<std::string, bool> voiceFiles;

        // True when a file exists at argPath, loose or in an archive (the game's own file system). Game thread.
        bool resourceExists(const std::string& argPath) {
            if (const auto found = voiceFiles.find(argPath); found != voiceFiles.end()) {
                return found->second;
            }
            RE::BSResourceNiBinaryStream stream(argPath);
            const bool exists = stream.good() && stream.stream;
            if (voiceFiles.size() >= MAX_CACHED_PATHS) {
                voiceFiles.clear();
            }
            voiceFiles.emplace(argPath, exists);
            return exists;
        }

        // True when the game has a voice for argResponse: a sound descriptor, or a .fuz, .xwm or .wav file at the
        // path it built for the speaker's voice type. An empty path is not proof of silence (the game may not have
        // built it yet), so the line counts as voiced and is left alone: a voiced line must never be said twice.
        bool hasVoice(const RE::DialogueResponse& argResponse) {
            if (argResponse.voiceSound) {
                return true;
            }
            std::string path = argResponse.voice.c_str() ? argResponse.voice.c_str() : "";
            if (path.empty()) {
                return true;
            }
            std::ranges::replace(path, '/', '\\');
            if (path.size() > 5 && _strnicmp(path.c_str(), "data\\", 5) == 0) {
                path.erase(0, 5);
            }
            const auto slash = path.find_last_of('\\');
            const auto dot = path.find_last_of('.');
            const auto base = dot != std::string::npos && (slash == std::string::npos || dot > slash) ? path.substr(0, dot) : path;
            return std::ranges::any_of(std::array{".fuz", ".xwm", ".wav"}, [&base](const char* argExtension) { return resourceExists(base + argExtension); });
        }

        // The texts of the silent responses of a list, from argFrom (or the first) onward. Game thread.
        std::vector<std::string> silentTexts(RE::BSSimpleList<RE::DialogueResponse*>& argResponses, RE::BSSimpleList<RE::DialogueResponse*>::Node* argFrom) {
            std::vector<std::string> texts;
            const auto*              first = argFrom ? argFrom->item : nullptr;
            bool                     reached = first == nullptr;
            for (const auto* response : argResponses) {
                if (response && response == first) {
                    reached = true;
                }
                if (!reached || !response) {
                    continue;
                }
                const auto text = Text::limit(Text::from(response->text.c_str()), SilentLineVoice::MAX_LINE_BYTES);
                if (!text.empty() && !hasVoice(*response)) {
                    texts.push_back(text);
                }
            }
            return texts;
        }
    }

    SilentLineVoice& SilentLineVoice::get() {
        // Function-local static: created on first use, never destroyed (SKSE never unloads plugins).
        static SilentLineVoice* instance = new SilentLineVoice();
        return *instance;
    }

    void SilentLineVoice::onMenuOpened() {
        // A new conversation gets its own chain; the server prepares lines per chain.
        {
            std::lock_guard lock(mutex);
            chainId = Uuid::random();
            menuEpoch = LoadEpoch::ready();
            ++menuGeneration;
            lastPrefetch.clear();
        }
        scheduleScan(LIST_SETTLE);
    }

    void SilentLineVoice::onMenuClosed() {
        // The server stops preparing replies of this conversation. A reply already playing finishes:
        // the game may still be saying it after the menu closed.
        std::string   closedChain;
        std::uint64_t closedEpoch = 0;
        {
            std::lock_guard lock(mutex);
            closedChain = std::exchange(chainId, std::string());
            closedEpoch = std::exchange(menuEpoch, 0);
            ++menuGeneration;
            lastPrefetch.clear();
        }
        const auto session = LoadEpoch::sessionOf(closedEpoch);
        if (closedChain.empty() || !session) {
            return;
        }
        ApiClient::get().post(CANCEL_PATH, {{"session_id", session->sessionId}, {"chain_id", closedChain}}, nullptr, closedEpoch);
    }

    void SilentLineVoice::onTopicInfo(RE::FormID argSpeakerId, RE::FormID argInfoId, bool argEnded) {
        // A line that began is looked at on the game thread. After a line ended the menu may show new choices.
        if (argEnded) {
            bool open = false;
            {
                std::lock_guard lock(mutex);
                open = !chainId.empty();
            }
            if (open) {
                scheduleScan(LIST_SETTLE);
            }
            return;
        }
        if (argSpeakerId == 0 || argSpeakerId == SpeechLine::PLAYER_ID || argInfoId == 0) {
            return;
        }
        GameTask::add(SKSE::GetTaskInterface(), [argSpeakerId, argInfoId]() { get().begin(argSpeakerId, argInfoId); });
    }

    void SilentLineVoice::onSkipText() {
        stopActive(true, "skip");
    }

    void SilentLineVoice::onLoadStarted() {
        stopActive(false, "load");
        std::lock_guard lock(mutex);
        chainId.clear();
        menuEpoch = 0;
        ++menuGeneration;
        lastPrefetch.clear();
    }

    bool SilentLineVoice::holdsNextChoice() const {
        std::lock_guard lock(mutex);
        return settings.enabled && settings.holdNextChoice && menuLinesPlaying.load() > 0;
    }

    void SilentLineVoice::scheduleScan(std::chrono::milliseconds argDelay) {
        // A short timer thread, then a game-thread task; a menu closed or replaced meanwhile sends nothing.
        std::uint64_t generation = 0;
        {
            std::lock_guard lock(mutex);
            generation = menuGeneration;
        }
        std::thread([this, generation, argDelay]() {
            std::this_thread::sleep_for(argDelay);
            GameTask::add(SKSE::GetTaskInterface(), [this, generation]() {
                {
                    std::lock_guard lock(mutex);
                    if (generation != menuGeneration) {
                        return;
                    }
                }
                scanMenu();
            });
        }).detach();
    }

    void SilentLineVoice::scanMenu() {
        // The NPC replies of the visible choices, in menu order; only the silent ones are sent.
        {
            std::lock_guard lock(mutex);
            if (settings.known && !settings.enabled && std::chrono::steady_clock::now() - settingsReadAt < OFF_RECHECK) {
                return;
            }
        }
        auto* topics = RE::MenuTopicManager::GetSingleton();
        const auto speaker = topics ? topics->speaker.get() : nullptr;
        if (!topics || !topics->dialogueList || !speaker || speaker->IsPlayerRef()) {
            return;
        }
        const auto rid = ReferenceResolver::toRid(speaker->GetFormID());
        auto       lines = nlohmann::json::array();
        std::string joined;
        for (auto* dialogue : *topics->dialogueList) {
            if (!dialogue) {
                continue;
            }
            for (auto& text : silentTexts(dialogue->responses, nullptr)) {
                if (lines.size() >= MAX_LINES) {
                    break;
                }
                joined += text + '\n';
                lines.push_back({{"speaker_rid", rid}, {"text", std::move(text)}});
            }
        }
        if (lines.empty()) {
            return;
        }
        std::string   chain;
        std::uint64_t epoch = 0;
        std::uint64_t generation = 0;
        {
            std::lock_guard lock(mutex);
            if (chainId.empty() || joined == lastPrefetch) {
                return;
            }
            chain = chainId;
            epoch = menuEpoch;
            generation = menuGeneration;
        }
        const auto session = LoadEpoch::sessionOf(epoch);
        if (!session) {
            return;
        }
        nlohmann::json body = {{"type", "npc_voice.silent_prefetch"}, {"session_id", session->sessionId}, {"chain_id", chain}, {"lines", lines}};
        const auto     count = lines.size();
        ApiClient::get().post(PREFETCH_PATH, std::move(body), [this, generation, joined, count](const ApiResponse& argResponse) {
            if (argResponse.status != 202 || !argResponse.body.is_object()) {
                spdlog::info("silent_voice_prefetch_refused status={} error={}", argResponse.status, argResponse.error);
                return;
            }
            storeSettings(argResponse.body);
            std::lock_guard lock(mutex);
            if (generation == menuGeneration) {
                lastPrefetch = joined;
            }
            spdlog::debug("silent_voice_prefetch_answered lines={} enabled={}", count, settings.enabled);
        }, epoch);
    }

    void SilentLineVoice::begin(RE::FormID argSpeakerId, RE::FormID argInfoId) {
        // Game thread. Collects the silent responses of the line that began and starts voicing them.
        const auto now = std::chrono::steady_clock::now();
        Settings   known;
        std::string chain;
        {
            std::lock_guard lock(mutex);
            known = settings;
            chain = chainId;
            if (known.known && !known.enabled && now - settingsReadAt < OFF_RECHECK) {
                return;
            }
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
        auto* info = RE::TESForm::LookupByID<RE::TESTopicInfo>(argInfoId);
        if (!actor || !info || actor->IsPlayerRef() || !actor->Is3DLoaded() || actor->IsDead()) {
            return;
        }
        // An NPC CHIM is speaking for, or about to, keeps its AI line; its game line was muted anyway.
        const auto* base = actor->GetActorBase();
        if ((base && VanillaVoiceMute::isSilentVoice(base->voiceType)) || SpeakerManager::get().hasLineFor(argSpeakerId)) {
            return;
        }

        // In the dialogue menu the game's own entry holds the responses, from the one being said onward.
        std::vector<std::string> texts;
        bool                     menu = false;
        auto*                    topics = RE::MenuTopicManager::GetSingleton();
        const auto               menuSpeaker = topics ? topics->speaker.get() : nullptr;
        if (topics && menuSpeaker && menuSpeaker->GetFormID() == argSpeakerId && topics->currentTopicInfo == info) {
            auto* dialogue = topics->selectedResponseNode && topics->selectedResponseNode->item ? topics->selectedResponseNode->item
                                                                                               : topics->lastSelectedDialogue;
            if (dialogue && dialogue->parentTopicInfo == info) {
                menu = true;
                texts = silentTexts(dialogue->responses, dialogue->currentResponse);
            }
        }
        if (!menu) {
            // Outside the menu only with the scenes scope, or before the server was asked at all.
            if (known.known && !known.scenes) {
                return;
            }
            auto* topic = info->parentTopic;
            if (!topic) {
                return;
            }
            // The game's own line item gives the responses and the voice paths built for this speaker.
            auto* item = new RE::DialogueItem(topic->ownerQuest, topic, info, actor);
            item->IncRef();
            texts = silentTexts(item->responses, nullptr);
            if (item->DecRef() == 0) {
                delete item;
            }
        }
        if (texts.empty()) {
            return;
        }

        auto alive = std::make_shared<std::atomic_bool>(true);
        {
            std::lock_guard lock(mutex);
            // The same line again (the event may come per response) is already being voiced.
            for (const auto& entry : active) {
                if (entry.speakerId == argSpeakerId && entry.infoId == argInfoId && entry.alive->load() && now - entry.began < SAME_LINE_WINDOW) {
                    return;
                }
            }
            // A newer line of the same speaker stops the older one; finished entries are dropped.
            std::erase_if(active, [&](const Active& argEntry) {
                if (argEntry.speakerId == argSpeakerId) {
                    argEntry.alive->store(false);
                }
                return !argEntry.alive->load() || now - argEntry.began > SAME_LINE_WINDOW;
            });
            active.push_back({argSpeakerId, argInfoId, menu, now, alive});
        }
        const auto epoch = LoadEpoch::ready();
        const auto listener = menu ? SpeechLine::PLAYER_ID : RE::FormID{0};
        std::thread([this, argSpeakerId, listener, texts = std::move(texts), menu, epoch, chain, alive]() mutable {
            voice(argSpeakerId, listener, std::move(texts), menu, epoch, std::move(chain), std::move(alive));
        }).detach();
    }

    void SilentLineVoice::voice(RE::FormID argSpeakerId, RE::FormID argListenerId, std::vector<std::string> argTexts, bool argMenu,
        std::uint64_t argEpoch, std::string argChain, std::shared_ptr<std::atomic_bool> argAlive) {
        // Worker thread. Each response in order: ask until ready or the cold wait ran out, then queue it.
        const auto session = LoadEpoch::sessionOf(argEpoch);
        if (!session) {
            return;
        }
        const auto rid = ReferenceResolver::toRid(argSpeakerId);
        const auto began = std::chrono::steady_clock::now();
        int        coldWaitMs = 1500;
        {
            std::lock_guard lock(mutex);
            if (settings.known) {
                coldWaitMs = settings.coldWaitMs;
            }
        }
        std::size_t index = 0;
        for (const auto& text : argTexts) {
            if (!argAlive->load()) {
                return;
            }
            const auto start = std::chrono::steady_clock::now();
            // The first response may wait the cold wait from the line's start; later ones get it from their turn.
            const auto coldDeadline = std::max(began, start) + std::chrono::milliseconds(coldWaitMs);
            const auto answerDeadline = std::max(coldDeadline, start + FIRST_ANSWER_WAIT);
            bool       asked = false;
            std::optional<nlohmann::json> ready;
            while (argAlive->load()) {
                const auto response = postAndWait(LINE_PATH, {{"session_id", session->sessionId}, {"speaker_rid", rid}, {"text", text}}, argEpoch,
                    answerDeadline);
                if (!response || response->status != 200 || !response->body.is_object()) {
                    spdlog::info("silent_voice_line_unvoiced reason=no_answer status={}", response ? response->status : 0);
                    return;
                }
                storeSettings(response->body);
                const auto& answer = response->body;
                if (!answer.value("enabled", false)) {
                    return;
                }
                if (!argMenu && answer.value("scope", std::string()) != "menu_and_scenes") {
                    return;
                }
                const auto state = answer.value("state", std::string());
                if (state == "ready") {
                    ready = answer;
                    break;
                }
                if (state == "skipped") {
                    spdlog::info("silent_voice_line_unvoiced reason={}", answer.value("reason", std::string("skipped")));
                    return;
                }
                // A line nobody prepared (a scene, or a reply the menu list did not show) is asked for once.
                if (state == "missing" && !asked) {
                    asked = true;
                    const auto chain = argChain.empty() ? Uuid::random() : argChain;
                    ApiClient::get().post(PREFETCH_PATH, {{"type", "npc_voice.silent_prefetch"}, {"session_id", session->sessionId}, {"chain_id", chain},
                        {"lines", nlohmann::json::array({{{"speaker_rid", rid}, {"text", text}}})}}, nullptr, argEpoch);
                } else if (state != "queued" && state != "missing") {
                    return;
                }
                if (std::chrono::steady_clock::now() + LINE_RETRY >= coldDeadline) {
                    spdlog::info("silent_voice_line_unvoiced reason=not_ready state={}", state);
                    return;
                }
                std::this_thread::sleep_for(LINE_RETRY);
            }
            if (!ready || !argAlive->load()) {
                return;
            }

            // The NPC says it in its own voice. The game shows the line's subtitle, and keeps saying the line itself.
            SpeechLine line;
            line.speakerId = argSpeakerId;
            line.listenerId = argListenerId;
            line.text = ready->value("text", text);
            line.audioPath = ready->value("audio_file", std::string());
            line.hideSubtitle = true;
            line.gameLine = true;
            line.originEpoch = argEpoch;
            line.utteranceId = std::format("silent-voice-{:08X}-{}", argSpeakerId, index++);
            line.playbackCurrent = [argAlive]() { return argAlive->load(); };
            // Counted once, whether the line ends or is refused.
            auto counted = std::make_shared<std::atomic_bool>(argMenu);
            if (argMenu) {
                ++menuLinesPlaying;
                line.onEnded = [this, counted](SpeechOutcome) {
                    if (counted->exchange(false)) {
                        --menuLinesPlaying;
                    }
                };
            }
            if (line.audioPath.empty() || !SpeakerManager::get().say(std::move(line))) {
                if (counted->exchange(false)) {
                    --menuLinesPlaying;
                }
                spdlog::info("silent_voice_line_unvoiced reason=not_queued");
                return;
            }
            spdlog::info("silent_voice_line_queued speaker={:08X} menu={} duration_ms={}", argSpeakerId, argMenu, ready->value("duration_ms", 0));
        }
    }

    void SilentLineVoice::storeSettings(const nlohmann::json& argAnswer) {
        // Any thread. Every answer carries the server's settings; a value of the wrong type keeps the default.
        Settings received;
        received.known = true;
        received.enabled = argAnswer.value("enabled", false);
        received.scenes = argAnswer.value("scope", std::string()) == "menu_and_scenes";
        received.coldWaitMs = std::clamp(argAnswer.value("cold_wait_ms", 1500), 0, 5000);
        received.holdNextChoice = argAnswer.value("hold_next_choice", true);
        std::lock_guard lock(mutex);
        settings = received;
        settingsReadAt = std::chrono::steady_clock::now();
    }

    void SilentLineVoice::stopActive(bool argMenuOnly, const char* argReason) {
        // Each stopped line ends at SpeakerManager's next witness check; its onEnded lowers the menu count.
        std::lock_guard lock(mutex);
        std::size_t stopped = 0;
        for (const auto& entry : active) {
            if ((!argMenuOnly || entry.menu) && entry.alive->exchange(false)) {
                ++stopped;
            }
        }
        std::erase_if(active, [](const Active& argEntry) { return !argEntry.alive->load(); });
        if (stopped > 0) {
            spdlog::info("silent_voice_stopped reason={} lines={}", argReason, stopped);
        }
    }
}
