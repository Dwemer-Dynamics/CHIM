// VanillaVoiceMute implementation. See VanillaVoiceMute.h.

#include "features/speech/VanillaVoiceMute.h"
#include "skyrim/PluginForms.h"
#include "skyrim/SpeakerEligibility.h"
#include "skyrim/GameTask.h"

#include <algorithm>
#include <vector>

namespace chim {
    void VanillaVoiceMute::mute(RE::Actor* argActor, bool argOverrideScene) {
        // 1. Remember the base's own voice type the first time one of its actors is muted.
        // 2. Swap in the silent voice, then stop a vanilla line the actor already started, because
        //    the swap only keeps the engine from picking new lines.
        if (!argActor || argActor->IsPlayerRef()) {
            return;
        }
        // Scene Safety: a scene or vanilla dialogue owns this voice; silencing it would cut the game's own lines.
        if (const auto* reason = argOverrideScene ? nullptr : SpeakerEligibility::busyReason(*argActor)) {
            spdlog::debug("vanilla_voice_mute_skipped actor={:08X} reason={}", argActor->GetFormID(), reason);
            return;
        }
        auto* base = argActor->GetActorBase();
        auto* silent = silentVoice();
        if (!base || !silent) {
            return;
        }
        {
            std::lock_guard lock(mutex);
            pending.erase(argActor->GetFormID());
            holds.erase(argActor->GetFormID());
            if (argOverrideScene) {
                sceneOverrides.insert(argActor->GetFormID());
            }
            if (!actors.emplace(argActor->GetFormID(), base->GetFormID()).second) {
                return;
            }
            auto& muted = bases[base->GetFormID()];
            if (muted.speakers++ == 0) {
                muted.originalVoiceId = base->voiceType ? base->voiceType->GetFormID() : 0;
                base->voiceType = silent;
            }
        }
        argActor->StopCurrentDialogue();
        spdlog::debug("vanilla_voice_muted actor={:08X} base={:08X}", argActor->GetFormID(), base->GetFormID());
    }

    void VanillaVoiceMute::unmute(RE::FormID argActorId) {
        // The base keeps the silent voice while another muted actor still shares it.
        RE::FormID baseId = 0;
        RE::FormID voiceId = 0;
        {
            std::lock_guard lock(mutex);
            pending.erase(argActorId);
            holds.erase(argActorId);
            sceneOverrides.erase(argActorId);
            const auto actor = actors.find(argActorId);
            if (actor == actors.end()) {
                return;
            }
            baseId = actor->second;
            actors.erase(actor);
            const auto muted = bases.find(baseId);
            if (muted == bases.end() || --muted->second.speakers > 0) {
                return;
            }
            voiceId = muted->second.originalVoiceId;
            bases.erase(muted);
        }
        restoreBase(baseId, voiceId);
        spdlog::debug("vanilla_voice_restored actor={:08X} base={:08X}", argActorId, baseId);
    }

    void VanillaVoiceMute::restoreAll(const char* argReason) {
        // Taken out of the maps under the lock, restored after it.
        std::unordered_map<RE::FormID, MutedBase> restored;
        {
            std::lock_guard lock(mutex);
            restored.swap(bases);
            actors.clear();
            pending.clear();
            holds.clear();
            sceneOverrides.clear();
        }
        for (const auto& [baseId, muted] : restored) {
            restoreBase(baseId, muted.originalVoiceId);
        }
        if (!restored.empty()) {
            spdlog::info("vanilla_voice_restored_all count={} reason={}", restored.size(), argReason);
        }
    }

    void VanillaVoiceMute::releaseLater(RE::FormID argActorId, float argSeconds) {
        // 1. Without a delay the voice comes back now, unless a hold is running. 2. Otherwise the actor
        //    waits in pending, never for less than its hold; the timer thread is started on first use and
        //    woken for the new time.
        bool held = false;
        {
            std::lock_guard lock(mutex);
            held = holds.contains(argActorId);
        }
        if (argSeconds <= 0.0f && !held) {
            unmute(argActorId);
            return;
        }
        bool timerStarted = true;
        {
            std::lock_guard lock(mutex);
            if (!actors.contains(argActorId)) {
                return;
            }
            if (!timer) {
                try {
                    timer = new std::thread(&VanillaVoiceMute::runTimer);
                } catch (const std::system_error& argError) {
                    spdlog::error("vanilla_voice_timer_failed code={}", argError.code().value());
                    timerStarted = false;
                }
            }
            if (timerStarted) {
                auto due = Clock::now() + std::chrono::duration_cast<Clock::duration>(std::chrono::duration<float>(std::max(argSeconds, 0.0f)));
                if (const auto until = holds.find(argActorId); until != holds.end()) {
                    due = std::max(due, until->second);
                }
                pending[argActorId] = due;
            }
        }
        if (!timerStarted) {
            // Without the timer the voice must not stay silent: it comes back now.
            unmute(argActorId);
            return;
        }
        timerWake.notify_all();
    }

    void VanillaVoiceMute::hold(RE::Actor* argActor, float argSeconds) {
        // mute() ends an earlier hold, so the new one is recorded after it and then timed like a release.
        if (!argActor || argActor->IsPlayerRef()) {
            return;
        }
        mute(argActor);
        const auto actorId = argActor->GetFormID();
        {
            std::lock_guard lock(mutex);
            if (!actors.contains(actorId)) {
                return;
            }
            holds[actorId] = Clock::now() + std::chrono::duration_cast<Clock::duration>(std::chrono::duration<float>(argSeconds));
        }
        releaseLater(actorId, argSeconds);
    }

    bool VanillaVoiceMute::endHold(RE::FormID argActorId) {
        // The pending release stays; unmute() or the next releaseLater replaces it.
        std::lock_guard lock(mutex);
        return holds.erase(argActorId) > 0;
    }

    void VanillaVoiceMute::runTimer() {
        // Sleeps until the earliest release time, then hands the work to the game thread once; a
        // queued task that has not run yet is checked again after RELEASE_TASK_RETRY.
        std::unique_lock lock(mutex);
        while (true) {
            if (pending.empty()) {
                timerWake.wait(lock, []() { return !pending.empty(); });
                continue;
            }
            auto earliest = Clock::time_point::max();
            for (const auto& [actorId, due] : pending) {
                earliest = std::min(earliest, due);
            }
            if (Clock::now() < earliest) {
                timerWake.wait_until(lock, earliest);
                continue;
            }
            if (releaseQueued) {
                timerWake.wait_for(lock, RELEASE_TASK_RETRY);
                continue;
            }
            const auto* tasks = SKSE::GetTaskInterface();
            if (!tasks) {
                timerWake.wait_for(lock, RELEASE_TASK_RETRY);
                continue;
            }
            releaseQueued = true;
            GameTask::add(tasks, []() { releaseDue(); });
        }
    }

    void VanillaVoiceMute::releaseDue() {
        // Due actors are taken out under the lock; their voice is restored after it. Head tracking is
        // released on its own timer (HeadTracking).
        std::vector<RE::FormID> due;
        {
            std::lock_guard lock(mutex);
            releaseQueued = false;
            const auto now = Clock::now();
            for (auto entry = pending.begin(); entry != pending.end();) {
                if (entry->second <= now) {
                    due.push_back(entry->first);
                    holds.erase(entry->first);
                    entry = pending.erase(entry);
                } else {
                    ++entry;
                }
            }
        }
        timerWake.notify_all();
        for (const auto actorId : due) {
            unmute(actorId);
            spdlog::debug("vanilla_voice_restored_after_idle actor={:08X}", actorId);
        }
    }

    void VanillaVoiceMute::onTopicInfoBegin(RE::TESObjectREFR* argSpeaker) {
        // A line that was already queued when the voice was swapped can still begin; it is cut here.
        // The event is sent from inside the engine's own dialogue code, often on an actor-update job
        // thread, which keeps using the line after the event returns. Stopping it there freed data
        // the engine still read (crash in an NPC's idle line), so the stop is queued on the main
        // thread, and the actor is looked up again by FormID when the task runs.
        if (!argSpeaker) {
            return;
        }
        const auto speakerId = argSpeaker->GetFormID();
        {
            std::lock_guard lock(mutex);
            if (!actors.contains(speakerId)) {
                return;
            }
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            return;
        }
        spdlog::debug("vanilla_line_stop_queued actor={:08X}", speakerId);
        GameTask::add(tasks, [speakerId]() { stopLine(speakerId); });
    }

    void VanillaVoiceMute::stopLine(RE::FormID argActorId) {
        // Main thread: the actor may have been unmuted or unloaded since the line began.
        bool overrideScene = false;
        {
            std::lock_guard lock(mutex);
            if (!actors.contains(argActorId)) {
                return;
            }
            overrideScene = sceneOverrides.contains(argActorId);
        }
        auto* actor = RE::TESForm::LookupByID<RE::Actor>(argActorId);
        if (!actor || !actor->Is3DLoaded()) {
            return;
        }
        // Scene Safety: the game started a scene or vanilla dialogue line after the mute. It keeps the line,
        // and the voice comes back for the lines after it.
        if (const auto* reason = overrideScene ? nullptr : SpeakerEligibility::busyReason(*actor)) {
            unmute(argActorId);
            spdlog::info("vanilla_line_kept actor={:08X} reason={}", argActorId, reason);
            return;
        }
        actor->StopCurrentDialogue();
        spdlog::debug("vanilla_line_stopped actor={:08X}", argActorId);
    }

    RE::BGSVoiceType* VanillaVoiceMute::originalVoice(const RE::TESNPC* argBase) {
        // Registration must send the NPC's real voice even when it reads the NPC mid-line.
        if (!argBase) {
            return nullptr;
        }
        {
            std::lock_guard lock(mutex);
            if (const auto muted = bases.find(argBase->GetFormID()); muted != bases.end()) {
                return muted->second.originalVoiceId ? RE::TESForm::LookupByID<RE::BGSVoiceType>(muted->second.originalVoiceId) : nullptr;
            }
        }
        return argBase->voiceType;
    }

    bool VanillaVoiceMute::isSilentVoice(const RE::BGSVoiceType* argVoice) {
        // Compared by pointer: there is a single form.
        return argVoice && argVoice == silentVoice();
    }

    void VanillaVoiceMute::write(SKSE::SerializationInterface& argInterface) {
        // Nothing is written while no NPC is muted; an older plugin skips the record type.
        std::vector<SavedBase> saved;
        {
            std::lock_guard lock(mutex);
            for (const auto& [baseId, muted] : bases) {
                saved.push_back({baseId, muted.originalVoiceId});
            }
        }
        if (saved.empty()) {
            return;
        }
        const auto count = static_cast<std::uint32_t>(saved.size());
        if (!argInterface.OpenRecord(RECORD_TYPE, RECORD_VERSION) || !argInterface.WriteRecordData(&count, sizeof(count)) ||
            !argInterface.WriteRecordData(saved.data(), static_cast<std::uint32_t>(saved.size() * sizeof(SavedBase)))) {
            spdlog::error("vanilla_voice_write_failed count={}", count);
            return;
        }
        spdlog::info("vanilla_voice_saved_muted count={}", count);
    }

    void VanillaVoiceMute::read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength) {
        // FormIDs are resolved against the loaded save's plugin order. A base or voice whose plugin
        // is gone is skipped; restoreBase only changes a base that still has the silent voice.
        std::uint32_t count = 0;
        if (argVersion != RECORD_VERSION || argLength < sizeof(count) || argInterface.ReadRecordData(&count, sizeof(count)) != sizeof(count) ||
            argLength != sizeof(count) + count * sizeof(SavedBase)) {
            spdlog::warn("vanilla_voice_record_skipped version={} length={}", argVersion, argLength);
            return;
        }
        for (std::uint32_t index = 0; index < count; ++index) {
            SavedBase entry;
            if (argInterface.ReadRecordData(&entry, sizeof(entry)) != sizeof(entry)) {
                spdlog::error("vanilla_voice_read_failed index={}", index);
                return;
            }
            RE::FormID baseId = 0;
            RE::FormID voiceId = 0;
            if (!argInterface.ResolveFormID(entry.baseId, baseId)) {
                continue;
            }
            if (entry.originalVoiceId != 0 && !argInterface.ResolveFormID(entry.originalVoiceId, voiceId)) {
                continue;
            }
            restoreBase(baseId, voiceId);
        }
        spdlog::info("vanilla_voice_loaded_muted count={}", count);
    }

    RE::BGSVoiceType* VanillaVoiceMute::silentVoice() {
        // Looked up on first use, after the data files loaded. Missing CHIM.esp leaves voices alone.
        static RE::BGSVoiceType* voice = []() -> RE::BGSVoiceType* {
            auto* dataHandler = RE::TESDataHandler::GetSingleton();
            auto* found = dataHandler ? PluginForms::lookup<RE::BGSVoiceType>(*dataHandler, SILENT_VOICE_LOCAL_ID, PLUGIN_FILE) : nullptr;
            if (!found) {
                spdlog::warn("vanilla_voice_mute_disabled reason=silent_voice_missing plugin={}", PLUGIN_FILE);
            }
            return found;
        }();
        return voice;
    }

    void VanillaVoiceMute::restoreBase(RE::FormID argBaseId, RE::FormID argVoiceId) {
        // The voice is only put back on a base that still has the silent one.
        auto* base = RE::TESForm::LookupByID<RE::TESNPC>(argBaseId);
        if (!base || !isSilentVoice(base->voiceType)) {
            return;
        }
        base->voiceType = argVoiceId ? RE::TESForm::LookupByID<RE::BGSVoiceType>(argVoiceId) : nullptr;
    }
}
