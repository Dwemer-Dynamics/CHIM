// Plays one admitted Director scene. Actor checks hop to the game thread. Speech callbacks and
// action preparation run on this controller's worker. The worker does not call game APIs itself.

#include "features/dialogue/DirectorScenePlayback.h"
#include "skyrim/GameTask.h"

#include "core/AgentRegistry.h"
#include "core/Config.h"
#include "features/dialogue/ConversationRegistry.h"
#include "features/dialogue/DialogueRequests.h"
#include "features/dialogue/DirectorSceneRequest.h"
#include "features/references/ReferenceResolver.h"
#include "net/ServerSocket.h"
#include "skyrim/ActorCondition.h"

#include <spdlog/spdlog.h>

#include <algorithm>
#include <chrono>
#include <future>
#include <string_view>
#include <system_error>
#include <utility>

namespace chim {
    namespace {
        constexpr auto PREPARATION_TIMEOUT = std::chrono::seconds(15);
        constexpr auto LINE_TIMEOUT = std::chrono::minutes(3);

        // True for an id this controller can store and compare. Letters, digits, '_' and '-' only.
        bool token(std::string_view argText) {
            if (argText.empty() || argText.size() > DirectorScenePlayback::MAX_TOKEN_BYTES) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool digit = character >= '0' && character <= '9';
                const bool upper = character >= 'A' && character <= 'Z';
                const bool lower = character >= 'a' && character <= 'z';
                if (!digit && !upper && !lower && character != '_' && character != '-') {
                    return false;
                }
            }
            return true;
        }

        // A cache file name, or empty when the line is text only. Slashes and parent segments are refused.
        bool audioName(std::string_view argText) {
            if (argText.empty()) {
                return true;
            }
            if (argText.size() > DirectorScenePlayback::MAX_AUDIO_BYTES || argText.find("..") != std::string_view::npos) {
                return false;
            }
            for (const unsigned char character : argText) {
                const bool digit = character >= '0' && character <= '9';
                const bool upper = character >= 'A' && character <= 'Z';
                const bool lower = character >= 'a' && character <= 'z';
                if (!digit && !upper && !lower && character != '_' && character != '-' && character != '.') {
                    return false;
                }
            }
            return true;
        }

        // Spoken text with no control characters, within the scene line bound.
        bool spoken(std::string_view argText) {
            if (argText.empty() || argText.size() > DirectorScenePlayback::MAX_TEXT_BYTES) {
                return false;
            }
            return std::ranges::none_of(argText, [](unsigned char argCharacter) { return argCharacter < 0x20; });
        }

        // The same captured identity, including the handle that tells a reused form from the actor we saw.
        bool sameActor(const DirectorSceneActor& argLeft, const DirectorSceneActor& argRight) {
            return argLeft.formId == argRight.formId && argLeft.nativeHandle == argRight.nativeHandle && argLeft.rid == argRight.rid &&
                argLeft.characterId == argRight.characterId;
        }

        // Form, rid and character id agree with each other. The live actor is checked separately.
        const char* actorShape(const DirectorSceneActor& argActor, bool argPlayerAllowed) {
            if (argActor.formId == 0 || argActor.nativeHandle == 0 || argActor.rid != ReferenceResolver::toRid(argActor.formId)) {
                return "actor";
            }
            const bool player = argActor.formId == SpeechLine::PLAYER_ID;
            if (player) {
                return argPlayerAllowed && argActor.characterId == 0 ? nullptr : "actor";
            }
            return argActor.characterId > 0 ? nullptr : "actor";
        }

        // Game thread. The captured NPC is still that actor and still the registered character.
        bool liveNpc(const DirectorSceneActor& argActor) {
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActor.formId);
            if (!actor || actor->GetFormID() != argActor.formId || actor->GetHandle().native_handle() != argActor.nativeHandle ||
                actor->IsPlayerRef() || actor->IsDeleted() || actor->IsDisabled() || actor->IsDead() || !actor->Is3DLoaded() ||
                !actor->GetParentCell() || !actor->GetActorRuntimeData().currentProcess) {
                return false;
            }
            const auto agent = AgentRegistry::get().find(argActor.rid);
            return agent && agent->rid == argActor.rid && agent->characterId == argActor.characterId && agent->actorHandle == argActor.nativeHandle;
        }

        // Game thread. The captured player is still the player of this load.
        bool livePlayer(const DirectorSceneActor& argActor) {
            auto* player = RE::PlayerCharacter::GetSingleton();
            return player && argActor.formId == SpeechLine::PLAYER_ID && player->GetFormID() == SpeechLine::PLAYER_ID &&
                player->GetHandle().native_handle() == argActor.nativeHandle && !player->IsDeleted() && !player->IsDisabled() &&
                player->Is3DLoaded() && !player->IsDead();
        }

        // A single ordinary line counts as delivered when the speaker reports it played or its text finished.
        // Interrupted and skipped output does not.
        bool delivered(SpeechOutcome argOutcome) {
            return argOutcome == SpeechOutcome::OUTPUT_COMPLETED || argOutcome == SpeechOutcome::TEXT_COMPLETED;
        }

        // Names a speech outcome for the scene log.
        const char* outcomeName(SpeechOutcome argOutcome) {
            switch (argOutcome) {
                case SpeechOutcome::SPOKEN: return "spoken";
                case SpeechOutcome::OUTPUT_COMPLETED: return "output_completed";
                case SpeechOutcome::TEXT_COMPLETED: return "text_completed";
                case SpeechOutcome::INTERRUPTED: return "interrupted";
                case SpeechOutcome::SKIPPED: return "skipped";
            }
            return "unknown";
        }

        // Stable integer so the speech callback can publish its outcome without a second lock.
        int outcomeCode(SpeechOutcome argOutcome) {
            switch (argOutcome) {
                case SpeechOutcome::SPOKEN: return 1;
                case SpeechOutcome::OUTPUT_COMPLETED: return 2;
                case SpeechOutcome::TEXT_COMPLETED: return 3;
                case SpeechOutcome::INTERRUPTED: return 4;
                case SpeechOutcome::SKIPPED: return 5;
            }
            return 4;
        }

        // Reads the integer published by the speech callback. An unknown code is not a delivery.
        std::optional<SpeechOutcome> outcomeFrom(int argCode) {
            switch (argCode) {
                case 1: return SpeechOutcome::SPOKEN;
                case 2: return SpeechOutcome::OUTPUT_COMPLETED;
                case 3: return SpeechOutcome::TEXT_COMPLETED;
                case 4: return SpeechOutcome::INTERRUPTED;
                case 5: return SpeechOutcome::SKIPPED;
                default: return std::nullopt;
            }
        }

        // Donor command channels are not typed actions. A plan that carries one is refused.
        bool commandChannel(std::string_view argName) {
            return argName == "command" || argName == "rolecommand" || argName == "approvedcommand" || argName == "directorconfirm";
        }
    }

    DirectorScenePlayback& DirectorScenePlayback::get(std::size_t argChannel) {
        // Each controller owns an independent turn sequence and cancellation generation.
        static const auto controllers = [] {
            std::array<DirectorScenePlayback*, AudioManager::MAX_CHANNELS> result{};
            for (std::size_t i = 0; i < result.size(); ++i) {
                result[i] = new DirectorScenePlayback(i);
            }
            return result;
        }();
        return *controllers.at(argChannel);
    }

    bool DirectorScenePlayback::start() {
        // One worker serves every later scene. A failed thread leaves admission closed.
        std::lock_guard lock(mutex);
        if (running) {
            return true;
        }
        try {
            worker = std::thread(&DirectorScenePlayback::run, this);
        } catch (const std::system_error& argError) {
            spdlog::error("director_scene_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        running = true;
        return true;
    }

    void DirectorScenePlayback::setActionDispatch(DirectorSceneActionDispatch argDispatch) {
        // Copied into a scene at admit, so replacing it does not retarget a scene already playing.
        std::lock_guard lock(mutex);
        dispatch = std::move(argDispatch);
    }

    void DirectorScenePlayback::setLineCompletion(DirectorSceneLineCompletion argComplete) {
        // Copied into a scene at admit, so a later resolver does not retarget a scene already playing.
        std::lock_guard lock(mutex);
        lineCompletion = std::move(argComplete);
    }

    std::uint64_t DirectorScenePlayback::dialogueFence() const {
        // The same generation invalidate() advances. Callers compare it with the value they captured.
        return inputFence.load();
    }

    bool DirectorScenePlayback::still(std::uint64_t argGeneration, std::uint64_t argInputFence, const LoadSession& argSession,
        std::uint64_t argConnection) const {
        // Generation covers a newer scene. The input fence covers cancel, new dialogue and disconnect even
        // when they arrive before the plan is published. The load epoch and the socket cover a load and a
        // reconnect. The epoch check is atomic because speech may call this while it holds its own lock.
        return generation.load() == argGeneration && inputFence.load() == argInputFence && argConnection != 0 &&
            ServerSocket::get().connectionEpoch() == argConnection && LoadEpoch::isReady(argSession.localEpoch);
    }

    const char* DirectorScenePlayback::refusal(const DirectorScenePlan& argPlan) {
        // The plan is one ordered script: contiguous line numbers, captured actors, and a bounded action list.
        if (!token(argPlan.sceneId) || !token(argPlan.chainId)) {
            return "identity";
        }
        if (argPlan.session.localEpoch == 0 || !token(argPlan.session.sessionId) || !token(argPlan.session.playthroughId)) {
            return "load";
        }
        if (argPlan.connectionEpoch == 0) {
            return "connection";
        }
        if (argPlan.lines.empty() || argPlan.lines.size() > MAX_LINES) {
            return "line_count";
        }
        std::vector<DirectorSceneActor> cast;
        std::vector<std::string> utterances;
        std::size_t actions = 0;
        std::uint32_t nextIndex = 1;
        for (const auto& line : argPlan.lines) {
            if (line.index != nextIndex) {
                return "line_index";
            }
            ++nextIndex;
            if (actorShape(line.speaker, false) || actorShape(line.listener, true) || sameActor(line.speaker, line.listener)) {
                return "actor";
            }
            const auto remember = [&cast](const DirectorSceneActor& argActor) {
                if (argActor.formId == SpeechLine::PLAYER_ID) {
                    return true;
                }
                for (const auto& known : cast) {
                    if (known.formId == argActor.formId) {
                        return sameActor(known, argActor);
                    }
                }
                if (cast.size() >= MAX_SPEAKERS) {
                    return false;
                }
                cast.push_back(argActor);
                return true;
            };
            if (!remember(line.speaker) || !remember(line.listener)) {
                return "cast";
            }
            if (line.parts.empty() || line.parts.size() > SpeakerManager::MAX_GROUP_PARTS) {
                return "part_count";
            }
            bool actorSpeaks = false;
            for (const auto& part : line.parts) {
                if (!spoken(part.text) || (!part.subtitle.empty() && !spoken(part.subtitle)) || !audioName(part.audioPath)) {
                    return "speech";
                }
                if (!part.expression.empty() && !token(part.expression)) {
                    return "speech";
                }
                if (!token(part.utteranceId) || std::ranges::find(utterances, part.utteranceId) != utterances.end()) {
                    return "utterance";
                }
                utterances.push_back(part.utteranceId);
                actorSpeaks = actorSpeaks || !part.narration;
            }
            if (!actorSpeaks) {
                return "narration_only";
            }
            for (const auto& action : line.actions) {
                if (!token(action.name) || commandChannel(action.name) || !sameActor(action.actor, line.speaker) || !action.payload.is_object() ||
                    action.payload.is_array()) {
                    return "action";
                }
                try {
                    if (action.payload.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace).size() > MAX_ACTION_BYTES) {
                        return "action";
                    }
                } catch (const std::exception&) {
                    return "action";
                }
            }
            actions += line.actions.size();
            if (actions > MAX_ACTIONS) {
                return "action_count";
            }
        }
        return nullptr;
    }

    bool DirectorScenePlayback::onGameThread(const std::function<bool()>& argWork) {
        // The caller may already be the game thread. Waiting for a task from that thread would deadlock.
        if (ActorCondition::onMainThread()) {
            try {
                return argWork();
            } catch (const std::exception& argError) {
                spdlog::error("director_scene_actor_check_failed error={}", argError.what());
                return false;
            }
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("director_scene_actor_check_failed reason=no_task_interface");
            return false;
        }
        auto done = std::make_shared<std::promise<bool>>();
        auto future = done->get_future();
        try {
            GameTask::add(tasks, [done, argWork]() {
                bool passed = false;
                try {
                    passed = ActorCondition::onMainThread() && argWork();
                } catch (const std::exception& argError) {
                    spdlog::error("director_scene_actor_check_failed error={}", argError.what());
                }
                try {
                    done->set_value(passed);
                } catch (const std::future_error& argError) {
                    spdlog::error("director_scene_actor_check_failed error={}", argError.what());
                }
            });
        } catch (const std::exception& argError) {
            spdlog::error("director_scene_actor_check_failed error={}", argError.what());
            return false;
        }
        if (future.wait_for(SpeakerManager::GAME_THREAD_TIMEOUT) != std::future_status::ready) {
            spdlog::warn("director_scene_actor_check_failed reason=game_thread_timeout");
            return false;
        }
        return future.get();
    }

    bool DirectorScenePlayback::actorsPresent(const DirectorScenePlan& argPlan, std::vector<std::string>* argHearers) const {
        // One task checks every distinct identity. A missing actor refuses the whole check.
        std::vector<DirectorSceneActor> actors;
        for (const auto& line : argPlan.lines) {
            for (const auto& actor : {line.speaker, line.listener}) {
                const bool known = std::ranges::any_of(actors, [&actor](const DirectorSceneActor& argKnown) {
                    return argKnown.formId == actor.formId && argKnown.nativeHandle == actor.nativeHandle;
                });
                if (!known) {
                    actors.push_back(actor);
                }
            }
        }
        // The game task can outlive a timed-out caller. Publish only a completed snapshot.
        auto hearers = argHearers ? std::make_shared<std::vector<std::string>>() : nullptr;
        const bool valid = onGameThread([actors = std::move(actors), background = ConversationRegistry::enabled(), hearers]() {
            for (const auto& actor : actors) {
                bool present = actor.formId == SpeechLine::PLAYER_ID ? livePlayer(actor) : liveNpc(actor);
                if (present && background && actor.formId != SpeechLine::PLAYER_ID) {
                    const auto* player = RE::PlayerCharacter::GetSingleton();
                    auto* npc = RE::TESForm::LookupByID<RE::Actor>(actor.formId);
                    const float range = std::min(Config::get().listenDistance, DialogueRequests::MAX_LISTENER_DISTANCE);
                    present = player && npc && ConversationRegistry::samePlace(*npc) &&
                        npc->GetPosition().GetDistance(player->GetPosition()) <= range;
                }
                if (!present) {
                    spdlog::info("director_scene_refused reason=actor_absent form={:08X}", actor.formId);
                    return false;
                }
            }
            if (hearers && !actors.empty()) {
                const auto* speaker = RE::TESForm::LookupByID<RE::Actor>(actors.front().formId);
                auto* processes = RE::ProcessLists::GetSingleton();
                if (!speaker || !processes) {
                    return false;
                }
                const float range = std::min(Config::get().listenDistance, DialogueRequests::MAX_LISTENER_DISTANCE);
                if (actors.size() > 1 && actors[1].formId != SpeechLine::PLAYER_ID) {
                    const auto* listener = RE::TESForm::LookupByID<RE::Actor>(actors[1].formId);
                    if (!listener || !(listener->GetPosition().GetDistance(speaker->GetPosition()) <= range)) {
                        return false;
                    }
                }
                std::size_t checked = 0;
                for (const auto& handle : processes->highActorHandles) {
                    if (++checked > 48) {
                        break;
                    }
                    const auto actor = handle.get();
                    if (!actor || actor->IsPlayerRef() || actor->IsDead() || actor->IsDisabled() || actor->IsDeleted() ||
                        !actor->Is3DLoaded() || !ConversationRegistry::samePlace(*actor) ||
                        !(actor->GetPosition().GetDistance(speaker->GetPosition()) <= range)) {
                        continue;
                    }
                    const auto rid = ReferenceResolver::toRid(actor->GetFormID());
                    const auto agent = AgentRegistry::get().find(rid);
                    if (agent && agent->active && agent->state == Agent::State::MANAGED && agent->actorHandle == handle.native_handle()) {
                        hearers->push_back(rid);
                    }
                }
            }
            return true;
        });
        if (valid && hearers) {
            *argHearers = std::move(*hearers);
        }
        return valid;
    }

    bool DirectorScenePlayback::admit(DirectorScenePlan argPlan, std::uint64_t argInputFence) {
        // Validate and see the actors before the plan can replace a scene that is already playing.
        if (const char* reason = refusal(argPlan)) {
            spdlog::info("director_scene_refused reason={}", reason);
            return false;
        }
        if (inputFence.load() != argInputFence || !LoadEpoch::matches(argPlan.session) ||
            argPlan.connectionEpoch != ServerSocket::get().connectionEpoch()) {
            spdlog::info("director_scene_refused reason=witness");
            return false;
        }
        if (!actorsPresent(argPlan)) {
            return false;
        }
        std::size_t actions = 0;
        for (const auto& line : argPlan.lines) {
            actions += line.actions.size();
        }
        const auto sceneId = argPlan.sceneId;
        const auto chainId = argPlan.chainId;
        const auto lineCount = argPlan.lines.size();
        const auto key = argPlan.session.sessionId + " " + argPlan.sceneId;
        std::uint64_t admittedGeneration = 0;
        {
            std::lock_guard lock(mutex);
            if (!running) {
                spdlog::warn("director_scene_refused reason=not_running scene={}", sceneId);
                return false;
            }
            if (std::ranges::find(accepted, key) != accepted.end()) {
                spdlog::info("director_scene_refused reason=duplicate scene={}", sceneId);
                return false;
            }
            if (actions > 0 && !dispatch) {
                spdlog::info("director_scene_refused reason=no_action_dispatch scene={}", sceneId);
                return false;
            }
            if (inputFence.load() != argInputFence || !LoadEpoch::matches(argPlan.session) ||
                argPlan.connectionEpoch != ServerSocket::get().connectionEpoch()) {
                spdlog::info("director_scene_refused reason=witness scene={}", sceneId);
                return false;
            }
            Run run;
            run.plan = std::move(argPlan);
            run.dispatch = dispatch;
            run.completeLine = lineCompletion;
            run.inputFence = argInputFence;
            run.generation = generation.load() + 1;
            generation.store(run.generation);
            admittedGeneration = run.generation;
            pending = std::move(run);
            accepted.push_back(key);
            if (accepted.size() > MAX_REMEMBERED_SCENES) {
                accepted.pop_front();
            }
        }
        {
            std::lock_guard lock(fenceMutex);
            fence.notify_all();
        }
        wake.notify_one();
        spdlog::info("director_scene_admitted scene={} chain={} lines={} actions={} generation={}", sceneId, chainId, lineCount, actions,
            admittedGeneration);
        return true;
    }

    void DirectorScenePlayback::invalidate(const char* argReason) {
        // The fence always moves, so an admission still checking actors cannot publish afterwards.
        // Generation moves only while a scene is waiting or playing; idle dialogue does not log.
        if (channel == 0) {
            for (std::size_t i = 1; i < SpeakerManager::queueCount(); ++i) {
                get(i).invalidate(argReason);
            }
        }
        inputFence.fetch_add(1);
        bool active = false;
        {
            std::lock_guard lock(mutex);
            active = pending.has_value() || playing;
            if (active) {
                generation.store(generation.load() + 1);
            }
        }
        {
            std::lock_guard lock(fenceMutex);
            fence.notify_all();
        }
        if (active) {
            spdlog::info("director_scene_invalidated reason={}", argReason ? argReason : "unspecified");
        }
    }

    void DirectorScenePlayback::run() {
        // One plan at a time. A plan whose generation was replaced while it waited is not spoken.
        while (true) {
            Run run;
            {
                std::unique_lock lock(mutex);
                wake.wait(lock, [this]() { return pending.has_value(); });
                run = std::move(*pending);
                pending.reset();
                if (run.generation != generation.load()) {
                    spdlog::info("director_scene_stopped reason=replaced scene={}", run.plan.sceneId);
                    continue;
                }
                playing = true;
            }
            try {
                play(std::move(run));
            } catch (const std::exception& argError) {
                spdlog::error("director_scene_failed error={}", argError.what());
            }
            {
                std::lock_guard lock(mutex);
                playing = false;
            }
        }
    }

    void DirectorScenePlayback::play(Run argRun) {
        // Releases a reading chain this scene adopted, including when a later line fails.
        struct ChainGuard {
            std::size_t channel;
            std::string chain;
            bool        owned = false;
            bool        completed = false;
            ~ChainGuard() {
                // A newer turn that already replaced the chain is left alone.
                if (owned) {
                    SpeakerManager::get(channel).releaseReadingChain(chain);
                }
                if (!completed) {
                    DirectorSceneRequest::abort(chain);
                }
            }
        } chain{channel, argRun.plan.chainId};
        const auto sceneId = argRun.plan.sceneId;
        const auto session = argRun.plan.session;
        const auto connection = argRun.plan.connectionEpoch;
        for (const auto& line : argRun.plan.lines) {
            if (!still(argRun.generation, argRun.inputFence, session, connection)) {
                spdlog::info("director_scene_stopped reason=fence scene={} line={}", sceneId, line.index);
                return;
            }
            DirectorScenePlan currentLine;
            currentLine.lines.push_back(line);
            if (!actorsPresent(currentLine)) {
                spdlog::info("director_scene_stopped reason=actor_absent scene={} line={}", sceneId, line.index);
                return;
            }
            if (!still(argRun.generation, argRun.inputFence, session, connection)) {
                spdlog::info("director_scene_stopped reason=fence scene={} line={}", sceneId, line.index);
                return;
            }
            auto receipt = std::make_shared<DirectorSceneWitness>();
            const auto outcome = speakLine(argRun, line, chain.owned, receipt);
            if (!outcome || !delivered(*outcome) || (ConversationRegistry::enabled() && *outcome != SpeechOutcome::OUTPUT_COMPLETED) ||
                !still(argRun.generation, argRun.inputFence, session, connection)) {
                spdlog::info("director_scene_stopped reason={} scene={} line={} outcome={}", outcome ? "speech" : "speech_unfinished", sceneId,
                    line.index, outcome ? outcomeName(*outcome) : "none");
                return;
            }
            auto spokenLine = line;
            if (argRun.completeLine) {
                auto& witness = *receipt;
                witness.sceneId = sceneId;
                witness.chainId = argRun.plan.chainId;
                witness.session = session;
                witness.connectionEpoch = connection;
                witness.playbackGeneration = argRun.generation;
                witness.lineIndex = line.index;
                if (!argRun.completeLine(witness, spokenLine) || !still(argRun.generation, argRun.inputFence, session, connection)) {
                    spdlog::info("director_scene_stopped reason=line_request scene={} line={}", sceneId, line.index);
                    return;
                }
            }
            for (const auto& action : spokenLine.actions) {
                if (!still(argRun.generation, argRun.inputFence, session, connection)) {
                    spdlog::info("director_scene_stopped reason=fence scene={} line={} action={}", sceneId, line.index, action.name);
                    return;
                }
                if (!prepareAction(argRun, spokenLine, action)) {
                    return;
                }
            }
        }
        if (still(argRun.generation, argRun.inputFence, session, connection)) {
            chain.completed = true;
            DirectorSceneRequest::finish(argRun.plan.chainId);
            spdlog::info("director_scene_finished scene={} lines={}", sceneId, argRun.plan.lines.size());
        } else {
            spdlog::info("director_scene_stopped reason=fence scene={}", sceneId);
        }
    }

    std::optional<SpeechOutcome> DirectorScenePlayback::speakLine(const Run& argRun, const DirectorSceneLine& argLine, bool& argOwnsChain,
            const std::shared_ptr<DirectorSceneWitness>& argWitness) {
        // One part uses say(). More than one part is one grouped reply, so a stop covers every part.
        const auto microphone = SpeakerManager::get(channel).microphoneEpoch();
        const auto witness = [this, generation = argRun.generation, input = argRun.inputFence, session = argRun.plan.session,
                                 connection = argRun.plan.connectionEpoch]() {
            return still(generation, input, session, connection);
        };
        auto code = std::make_shared<std::atomic<int>>(-1);
        const auto publish = [code, this](SpeechOutcome argOutcome) {
            int waiting = -1;
            if (code->compare_exchange_strong(waiting, outcomeCode(argOutcome))) {
                std::lock_guard lock(fenceMutex);
                fence.notify_all();
            }
        };
        const auto makePart = [&](const DirectorSceneSpeechPart& argPart) {
            SpeechLine speech;
            speech.speakerId = argPart.narration ? SpeechLine::NARRATOR_ID : argLine.speaker.formId;
            speech.listenerId = argLine.listener.formId;
            if (argPart.narration) {
                speech.groupActorId = argLine.speaker.formId;
            } else if (argLine.listener.formId != SpeechLine::PLAYER_ID && argLine.listener.formId != argLine.speaker.formId) {
                speech.groupActorId = argLine.listener.formId;
            }
            speech.text = argPart.text;
            // Background scenes show native subtitles only when Background Subtitles is enabled, never for narration parts.
            speech.hideSubtitle = channel != 0 && argPart.narration;
            speech.backgroundSubtitle = channel != 0 && !argPart.narration;
            speech.subtitle = argPart.subtitle.empty() ? argPart.text : argPart.subtitle;
            speech.audioPath = argPart.audioPath;
            speech.expression = argPart.expression;
            speech.utteranceId = argPart.utteranceId;
            speech.chainId = argRun.plan.chainId;
            speech.originEpoch = argRun.plan.session.localEpoch;
            speech.microphoneEpoch = microphone;
            speech.playbackCurrent = witness;
            if (ConversationRegistry::enabled()) {
                speech.beforePresentation = [this, line = argLine, argWitness]() {
                    DirectorScenePlan current;
                    current.lines.push_back(line);
                    return actorsPresent(current, &argWitness->hearers);
                };
            }
            return speech;
        };
        bool queued = false;
        if (argLine.parts.size() == 1) {
            auto speech = makePart(argLine.parts.front());
            speech.onEnded = publish;
            queued = SpeakerManager::get(channel).say(std::move(speech));
        } else {
            if (!SpeakerManager::get(channel).adoptReadingChain(argRun.plan.chainId, witness)) {
                spdlog::info("director_scene_stopped reason=chain scene={} line={}", argRun.plan.sceneId, argLine.index);
                return std::nullopt;
            }
            argOwnsChain = true;
            SpeechGroup group;
            group.originEpoch = argRun.plan.session.localEpoch;
            group.microphoneEpoch = microphone;
            group.parts.reserve(argLine.parts.size());
            for (const auto& part : argLine.parts) {
                group.parts.push_back(makePart(part));
            }
            group.onEnded = [publish](const SpeechGroupResult& argResult) {
                SpeechOutcome outcome = SpeechOutcome::INTERRUPTED;
                if (argResult.outcome == SpeechGroupOutcome::OUTPUT_COMPLETED) {
                    outcome = SpeechOutcome::OUTPUT_COMPLETED;
                } else if (argResult.outcome == SpeechGroupOutcome::TEXT_COMPLETED) {
                    outcome = SpeechOutcome::TEXT_COMPLETED;
                } else if (argResult.outcome == SpeechGroupOutcome::SKIPPED) {
                    outcome = SpeechOutcome::SKIPPED;
                }
                spdlog::info("director_scene_group_ended outcome={}", outcomeName(outcome));
                publish(outcome);
            };
            queued = SpeakerManager::get(channel).sayGroup(std::move(group));
        }
        if (code->load() < 0 && !queued) {
            spdlog::info("director_scene_stopped reason=speech_refused scene={} line={}", argRun.plan.sceneId, argLine.index);
            return std::nullopt;
        }
        {
            std::unique_lock lock(fenceMutex);
            const bool ready = fence.wait_for(lock, LINE_TIMEOUT, [&code, &witness]() { return code->load() >= 0 || !witness(); });
            if (!ready && code->load() < 0) {
                spdlog::warn("director_scene_stopped reason=line_timeout scene={} line={}", argRun.plan.sceneId, argLine.index);
                lock.unlock();
                invalidate("line_timeout");
                return std::nullopt;
            }
        }
        if (!witness()) {
            const auto outcome = outcomeFrom(code->load());
            spdlog::info("director_scene_stopped reason=fence scene={} line={} outcome={}", argRun.plan.sceneId, argLine.index,
                outcome ? outcomeName(*outcome) : "pending");
            return outcome ? outcome : std::optional<SpeechOutcome>(SpeechOutcome::INTERRUPTED);
        }
        return outcomeFrom(code->load());
    }

    bool DirectorScenePlayback::prepareAction(const Run& argRun, const DirectorSceneLine& argLine, const DirectorSceneAction& argAction) {
        // The preparer returns as soon as it has scheduled the action. This wait is only for that signal.
        if (!argRun.dispatch) {
            spdlog::info("director_scene_stopped reason=no_action_dispatch scene={} line={}", argRun.plan.sceneId, argLine.index);
            return false;
        }
        auto prepared = std::make_shared<std::atomic<int>>(-1);
        DirectorSceneWitness witness;
        witness.sceneId = argRun.plan.sceneId;
        witness.chainId = argRun.plan.chainId;
        witness.session = argRun.plan.session;
        witness.connectionEpoch = argRun.plan.connectionEpoch;
        witness.playbackGeneration = argRun.generation;
        witness.lineIndex = argLine.index;
        try {
            argRun.dispatch(witness, argLine, argAction, [prepared, this](bool argPrepared) mutable {
                int waiting = -1;
                if (prepared->compare_exchange_strong(waiting, argPrepared ? 1 : 0)) {
                    std::lock_guard lock(fenceMutex);
                    fence.notify_all();
                }
            });
        } catch (const std::exception& argError) {
            spdlog::error("director_scene_action_failed scene={} line={} action={} error={}", argRun.plan.sceneId, argLine.index, argAction.name,
                argError.what());
            return false;
        }
        {
            std::unique_lock lock(fenceMutex);
            fence.wait_for(lock, PREPARATION_TIMEOUT, [&prepared, this, &argRun]() {
                return prepared->load() >= 0 || !still(argRun.generation, argRun.inputFence, argRun.plan.session, argRun.plan.connectionEpoch);
            });
        }
        if (!still(argRun.generation, argRun.inputFence, argRun.plan.session, argRun.plan.connectionEpoch)) {
            spdlog::info("director_scene_stopped reason=fence scene={} line={} action={}", argRun.plan.sceneId, argLine.index, argAction.name);
            return false;
        }
        const int outcome = prepared->load();
        if (outcome < 0) {
            spdlog::warn("director_scene_stopped reason=action_timeout scene={} line={} action={}", argRun.plan.sceneId, argLine.index, argAction.name);
            return false;
        }
        if (outcome == 0) {
            // An executor refusal settles preparation. The remaining scripted turns still belong to this scene.
            spdlog::info("director_scene_action_refused scene={} line={} action={}", argRun.plan.sceneId, argLine.index, argAction.name);
            return true;
        }
        spdlog::info("director_scene_action_prepared scene={} line={} action={}", argRun.plan.sceneId, argLine.index, argAction.name);
        return true;
    }
}
