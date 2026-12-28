// Game-thread idle for one ordinary NPC line. See NamedGesture.h.

#include "features/speech/NamedGesture.h"
#include "skyrim/PluginForms.h"
#include "skyrim/GameTask.h"

#include "core/LoadEpoch.h"
#include "features/plugins/ActorLocks.h"
#include "features/references/ReferenceResolver.h"

#include <Windows.h>
#include <algorithm>
#include <filesystem>
#include <fstream>
#include <map>
#include <vector>

namespace chim {
    namespace {
        using Mappings = std::map<std::string, std::string>;
        constexpr std::string_view PREFIX = "<!--CHIM ";

        // Parses one generated Animation Injector XML patch file into argResult without exceeding 128 clips.
        void readPatchFile(const std::filesystem::path& argFile, Mappings& argResult) {
            std::error_code error;
            if (!std::filesystem::is_regular_file(argFile, error) || error ||
                std::filesystem::file_size(argFile, error) > 131072 || error) {
                return;
            }
            std::ifstream file(argFile);
            Mappings fileEntries;
            std::string line;
            while (std::getline(file, line)) {
                if (!line.empty() && line.back() == '\r') {
                    line.pop_back();
                }
                if (!line.starts_with(PREFIX)) {
                    continue;
                }
                if (!line.ends_with("-->") || argResult.size() + fileEntries.size() >= 128) {
                    return;
                }
                const auto row = nlohmann::json::parse(line.begin() + PREFIX.size(), line.end() - 3, nullptr, false);
                if (!row.is_array() || row.size() != 3 || !row[0].is_string() || !row[1].is_string() || !row[2].is_string()) {
                    return;
                }
                const auto& token = row[0].get_ref<const std::string&>();
                const auto& clip = row[2].get_ref<const std::string&>();
                if (token.size() != 32 || token.find_first_not_of("0123456789abcdef") != std::string::npos ||
                    !clip.starts_with("Animations\\") || !clip.ends_with(".hkx") || clip.find("..") != std::string::npos ||
                    clip.find_first_of(":/") != std::string::npos || clip.find('\0') != std::string::npos) {
                    return;
                }
                if (std::filesystem::is_regular_file("Data/Meshes/Actors/Character/" + clip, error)) {
                    fileEntries.emplace(token, row[1].get<std::string>());
                }
            }
            if (file.eof()) {
                for (auto& [token, gender] : fileEntries) {
                    if (argResult.size() >= 128) {
                        break;
                    }
                    argResult.emplace(token, std::move(gender));
                }
            }
        }

        // Generated XML patches carry one local index entry per clip. Read once per game process across all XML files.
        const Mappings& installedMappings() {
            static const Mappings mappings = []() -> Mappings {
                constexpr auto PATCH_DIR = "Data/SKSE/Plugins/AnimationInjector/CHIMGestures";
                std::error_code error;
                if (REL::Module::IsVR() || !GetModuleHandleA("AnimationInjector.dll") ||
                    !std::filesystem::is_directory(PATCH_DIR, error) || error) {
                    return {};
                }
                std::vector<std::filesystem::path> xmlFiles;
                for (std::filesystem::directory_iterator entry(PATCH_DIR, std::filesystem::directory_options::skip_permission_denied, error);
                     !error && entry != std::filesystem::directory_iterator(); entry.increment(error)) {
                    auto ext = entry->path().extension().string();
                    std::transform(ext.begin(), ext.end(), ext.begin(), [](unsigned char argChar) {
                        return static_cast<char>(argChar >= 'A' && argChar <= 'Z' ? argChar - 'A' + 'a' : argChar);
                    });
                    if (ext == ".xml") {
                        xmlFiles.push_back(entry->path());
                    }
                }
                std::sort(xmlFiles.begin(), xmlFiles.end());
                Mappings result;
                for (const auto& xmlFile : xmlFiles) {
                    readPatchFile(xmlFile, result);
                }
                return result;
            }();
            return mappings;
        }

        // Unknown actor sex qualifies only for unrestricted clips.
        std::string_view actorGender(RE::Actor& argActor) {
            const auto* base = argActor.GetActorBase();
            if (!base) {
                return "unknown";
            }
            switch (base->GetSex()) {
                case RE::SEX::kFemale:
                    return "female";
                case RE::SEX::kMale:
                    return "male";
                default:
                    return "unknown";
            }
        }

        // True when the line is the kind of speech a gesture is allowed to accompany.
        bool ordinarySpeech(const SpeechLine& argLine) {
            if (!argLine.gesture || argLine.originEpoch == 0 || argLine.narrator) {
                return false;
            }
            if (argLine.speakerId == SpeechLine::NARRATOR_ID || argLine.speakerId == SpeechLine::PLAYER_ID) {
                return false;
            }
            if (argLine.readingPassage || argLine.journalCurrent || argLine.journalActorsCurrent || argLine.onPresentation) {
                return false;
            }
            if (argLine.commentCurrent || argLine.commentActorsCurrent || argLine.commentStarted) {
                return false;
            }
            if (argLine.rechatChild || argLine.checkRechatOutput || argLine.rechatActorsCurrent || argLine.onRechatStarted ||
                argLine.rechatGrouped || argLine.rechatBetweenParts || argLine.rechatOutputProof) {
                return false;
            }
            if (argLine.groupTurnBound || argLine.groupActorId != 0 || argLine.groupReadingEpoch != 0) {
                return false;
            }
            return true;
        }
    }

    void NamedGesture::offer(RE::Actor& argActor, nlohmann::json& argBody) {
        // The server can choose a clip only from this speaker's current set.
        const auto gender = actorGender(argActor);
        auto tokens = nlohmann::json::array();
        for (const auto& [token, restriction] : installedMappings()) {
            if (restriction == "any" || restriction == gender) {
                tokens.push_back(token);
            }
        }
        if (!tokens.empty()) {
            argBody["custom_gestures"] = {{"gender", gender}, {"tokens", std::move(tokens)}};
        }
    }

    std::shared_ptr<NamedGesture::LineGuard> NamedGesture::openLine(const SpeechLine& argLine) {
        // The gesture was accepted earlier. The line's own flags are checked again here, because a
        // bark, comment, book or grouped part must not inherit one.
        if (!ordinarySpeech(argLine)) {
            return nullptr;
        }
        return std::make_shared<LineGuard>();
    }

    void NamedGesture::captureSpeaker(const std::shared_ptr<LineGuard>& argGuard, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch) {
        // Records the actor this line began with. A later play compares that handle with a fresh lookup.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!argGuard || !tasks) {
            return;
        }
        GameTask::add(tasks, [argGuard, argSpeakerId, argOriginEpoch]() {
            std::lock_guard lock(argGuard->mutex);
            auto* actor = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
            if (argGuard->ended || argGuard->attempted || !actor || LoadEpoch::current() != argOriginEpoch || !LoadEpoch::isReady(argOriginEpoch)) {
                return;
            }
            argGuard->speaker = actor->GetHandle();
            argGuard->captureEpoch = argOriginEpoch;
            argGuard->captured = static_cast<bool>(argGuard->speaker);
        });
    }

    void NamedGesture::dispatch(const std::shared_ptr<LineGuard>& argGuard, ResolvedGesture argGesture, RE::FormID argSpeakerId,
        RE::FormID argListenerId, std::uint64_t argOriginEpoch, std::function<bool()> argLineCurrent, std::string argUtteranceId) {
        // One task, queued after the voice has started, and not waited on. Speech continues either way.
        const auto* tasks = SKSE::GetTaskInterface();
        if (!argGuard || !tasks) {
            spdlog::info("named_gesture_skipped stage=dispatch reason=no_task_interface utterance_id={}", argUtteranceId);
            return;
        }
        GameTask::add(tasks, [argGuard, gesture = std::move(argGesture), argSpeakerId, argListenerId, argOriginEpoch,
                           current = std::move(argLineCurrent), utteranceId = std::move(argUtteranceId)]() {
            std::lock_guard lock(argGuard->mutex);
            playOnGameThread(*argGuard, gesture, argSpeakerId, argListenerId, argOriginEpoch, current, utteranceId);
        });
    }

    void NamedGesture::playOnGameThread(LineGuard& argGuard, const ResolvedGesture& argGesture, RE::FormID argSpeakerId,
        RE::FormID argListenerId, std::uint64_t argOriginEpoch, const std::function<bool()>& argLineCurrent, const std::string& argUtteranceId) {
        // One attempt. A stop, a new load, a different actor or a failed idle check leaves the voice running.
        const auto skip = [&](const char* argReason) {
            spdlog::info("named_gesture_skipped stage=game_thread reason={} utterance_id={} speaker={:08X} cue={} variant={}", argReason,
                argUtteranceId, argSpeakerId, argGesture.cue, argGesture.variant);
        };
        if (argGuard.attempted) {
            return skip("already_attempted");
        }
        argGuard.attempted = true;
        if (argGuard.ended || !argLineCurrent || !argLineCurrent()) {
            return skip("line_not_current");
        }
        if (LoadEpoch::current() != argOriginEpoch || !LoadEpoch::isReady(argOriginEpoch) || argGuard.captureEpoch != argOriginEpoch) {
            return skip("load_changed");
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argSpeakerId);
        const auto captured = argGuard.speaker.get();
        if (!argGuard.captured || !actor || captured.get() != actor || actor->GetFormID() != argSpeakerId) {
            return skip("speaker_changed");
        }
        if (const char* reason = actorRejection(actor)) {
            return skip(reason);
        }
        RE::TESObjectREFR* target = RE::PlayerCharacter::GetSingleton();
        if (argListenerId != SpeechLine::NARRATOR_ID && argListenerId != SpeechLine::PLAYER_ID && argListenerId != argSpeakerId) {
            auto* listener = RE::TESForm::LookupByID<RE::Actor>(argListenerId);
            if (!listener || !listener->Is3DLoaded() || listener->IsDead() || listener->IsDisabled()) {
                return skip("listener_unavailable");
            }
            target = listener;
        }
        if (!target) {
            return skip("no_target");
        }
        if (!argGesture.customToken.empty()) {
            const auto& mappings = installedMappings();
            const auto entry = mappings.find(argGesture.customToken);
            if (entry == mappings.end() || (entry->second != "any" && entry->second != actorGender(*actor)) || argGuard.ended || !argLineCurrent()) {
                return skip("custom_unavailable");
            }
            const bool sent = actor->NotifyAnimationGraph(RE::BSFixedString("CHIM_" + entry->first));
            spdlog::info("custom_gesture_dispatched utterance_id={} speaker={:08X} cue={} token={} sent={}",
                argUtteranceId, argSpeakerId, argGesture.cue, entry->first, sent);
            return;
        }
        auto* idle = findIdle(argGesture);
        if (!idle) {
            return skip("idle_rejected");
        }
        const bool canUse = actor->CanUseIdle(idle);
        const bool conditionsPass = idle->CheckConditions(actor, target, true);
        if (!canUse || !conditionsPass) {
            return skip("idle_conditions");
        }
        if (argGuard.ended || !argLineCurrent()) {
            return skip("line_not_current");
        }
        auto* process = actor->GetActorRuntimeData().currentProcess;
        if (!process || !process->middleHigh || !process->high) {
            return skip("no_ai");
        }
        const bool played = process->PlayIdle(actor, idle, target);
        spdlog::info("named_gesture_dispatched utterance_id={} speaker={:08X} cue={} variant={} plugin={} local_id={:08X} play_idle={}",
            argUtteranceId, argSpeakerId, argGesture.cue, argGesture.variant, argGesture.plugin, argGesture.localFormId, played);
    }

    const char* NamedGesture::actorRejection(RE::Actor* argActor) {
        // The actor must be the live NPC, in the world, with AI, and not already in an action that
        // an idle would cut across. Combat and a drawn weapon are included.
        auto* process = argActor->GetActorRuntimeData().currentProcess;
        const auto* state = argActor->AsActorState();
        if (argActor->IsPlayerRef()) {
            return "player";
        }
        if (ActorLocks::isLocked(ActorLocks::Kind::Animation, argActor->GetFormID())) {
            return "animation_busy";
        }
        if (!argActor->Is3DLoaded() || argActor->IsDead() || argActor->IsDisabled() || argActor->IsDeleted()) {
            return "not_in_world";
        }
        if (!process || !process->middleHigh || !process->high || !argActor->IsAIEnabled()) {
            return "no_ai";
        }
        if (argActor->IsInCombat()) {
            return "combat";
        }
        if (argActor->GetOccupiedFurniture() || (state && state->GetSitSleepState() != RE::SIT_SLEEP_STATE::kNormal)) {
            return "furniture";
        }
        if (argActor->IsOnMount() || argActor->IsBeingRidden()) {
            return "mount";
        }
        if (argActor->GetCurrentScene()) {
            return "scene";
        }
        if (argActor->IsInKillMove() || argActor->IsInRagdollState() || argActor->IsInMidair()) {
            return "not_idle";
        }
        if (state && (state->IsWeaponDrawn() || state->IsBleedingOut() || state->IsUnconscious() || state->IsSwimming())) {
            return "not_idle";
        }
        return nullptr;
    }

    RE::TESIdleForm* NamedGesture::findIdle(const ResolvedGesture& argGesture) {
        // Call on the game's main thread. The named plugin must be loaded, and a light plugin may
        // only own a local id up to 0xFFF. The typed lookup may still return a winning override of
        // that record; the form's own local id and owning plugin must match, without regard to case.
        // The event is compared and then discarded; PlayIdle is the only call that can start an animation.
        auto* data = RE::TESDataHandler::GetSingleton();
        if (!data) {
            return nullptr;
        }
        const auto* file = data->LookupModByName(argGesture.plugin);
        if (!file || file->GetCompileIndex() == 0xFF) {
            return nullptr;
        }
        if (file->IsLight() && argGesture.localFormId > 0xFFF) {
            return nullptr;
        }
        auto* idle = PluginForms::lookup<RE::TESIdleForm>(*data, argGesture.localFormId, argGesture.plugin);
        if (!idle || idle->IsDeleted()) {
            return nullptr;
        }
        const auto formId = idle->GetFormID();
        if (ReferenceResolver::localFormId(formId) != argGesture.localFormId ||
            !sameText(ReferenceResolver::owningPlugin(formId), argGesture.plugin)) {
            return nullptr;
        }
        const char* event = idle->animEventName.c_str();
        if (!event || !sameText(event, argGesture.eventName)) {
            return nullptr;
        }
        return idle;
    }

    bool NamedGesture::sameText(std::string_view argLeft, std::string_view argRight) {
        // Case-insensitive, and only when both sides are the same length.
        return argLeft.size() == argRight.size() && _strnicmp(argLeft.data(), argRight.data(), argLeft.size()) == 0;
    }
}
