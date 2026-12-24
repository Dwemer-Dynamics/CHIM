// Subtitles. See Subtitles.h.

#include "skyrim/Subtitles.h"

#include "skyrim/PluginForms.h"

#include <atomic>
#include <vector>
#include "core/Config.h"
#include "core/LoadEpoch.h"

namespace chim {
    namespace {
        std::uint64_t timedEpoch = 0;
        std::chrono::steady_clock::time_point timedEnd{};
        // End of the player's echo, published for the speech workers. Zero when no echo is timed.
        std::atomic<std::chrono::steady_clock::rep> echoEnd{0};

        // Game thread only. Keeps the published echo end in step with the timer.
        void setTimedEnd(std::chrono::steady_clock::time_point argEnd, bool argEcho) {
            timedEnd = argEnd;
            echoEnd.store(argEcho ? argEnd.time_since_epoch().count() : 0);
        }

        // Project into the headset camera basis at speech onset, independent of body yaw.
        std::string caption(RE::TESObjectREFR* speaker, const std::string& text) {
            const auto& config = Config::get();
            if (!config.vr || !config.vrDirectional || !speaker->As<RE::Actor>() || speaker->IsPlayerRef()) {
                return text;
            }
            std::string label;
            if (const auto* name = speaker->GetDisplayFullName(); config.vrCaptionNames && name) {
                label = name;
            }
            auto* camera = RE::PlayerCamera::GetSingleton();
            if (config.vrCaptionArrows && camera && camera->cameraRoot) {
                const auto& pose = camera->cameraRoot->world;
                const auto offset = speaker->GetPosition() - pose.translate;
                const auto& r = pose.rotate.entry;
                const float right = offset.x * r[0][0] + offset.y * r[1][0];
                const float forward = offset.x * r[0][1] + offset.y * r[1][1];
                if (forward < -std::abs(right)) {
                    label = "[Behind] " + label;
                } else if (std::abs(right) > forward) {
                    label = right < 0 ? "< " + label : label + " >";
                }
            }
            return label.empty() ? text : label + "\n" + text;
        }

        // CHIM.esp's narration speaker, CHIM_NarrationSpeaker (plugin/build_speaker_records.py).
        constexpr RE::FormID NARRATION_SPEAKER_LOCAL_ID = 0x8B3;

        // The speaker placed for the line on screen. Game thread only. The handle is trusted only while it still
        // resolves to the same FormID with the speaker's base, so a reference of another loaded game is never touched.
        RE::ObjectRefHandle narrationSpeaker;
        RE::FormID          narrationSpeakerId = 0;

        RE::BGSTalkingActivator* narrationSpeakerBase() {
            auto* data = RE::TESDataHandler::GetSingleton();
            auto* form = data ? PluginForms::lookup(*data, NARRATION_SPEAKER_LOCAL_ID, "CHIM.esp") : nullptr;
            return form ? form->As<RE::BGSTalkingActivator>() : nullptr;
        }

        RE::TESObjectREFR* placedNarrationSpeaker(const RE::BGSTalkingActivator* argBase) {
            const auto reference = narrationSpeaker.get();
            if (!reference || reference->GetFormID() != narrationSpeakerId || reference->GetBaseObject() != argBase) {
                return nullptr;
            }
            return reference.get();
        }
    }

    bool Subtitles::show(RE::TESObjectREFR* argSpeaker, const std::string& argText, double argEchoSeconds, bool argHoldReplies) {
        auto* manager = RE::SubtitleManager::GetSingleton();
        if (!manager || !argSpeaker || argText.empty()) {
            return false;
        }
        // A player echo shares the preview timer. A new player line replaces either one.
        if (argSpeaker->IsPlayerRef()) {
            if (argEchoSeconds > 0.0) {
                timedEpoch = LoadEpoch::ready();
                const auto reading = std::chrono::duration_cast<std::chrono::steady_clock::duration>(std::chrono::duration<double>(argEchoSeconds));
                setTimedEnd(std::chrono::steady_clock::now() + reading, argHoldReplies);
            } else if (timedEnd != std::chrono::steady_clock::time_point{}) {
                setTimedEnd({}, false);
                timedEpoch = 0;
            }
        }
        RE::SubtitleInfo subtitle;
        subtitle.speaker = argSpeaker->GetHandle();
        subtitle.pad04 = AI_SUBTITLE_MARK;
        const auto line = caption(argSpeaker, argText);
        subtitle.subtitle = line.c_str();
        subtitle.targetDistance = 10.0f;
        subtitle.forceDisplay = true;

        RE::BSSpinLockGuard lock(manager->lock);
        auto& entries = manager->subtitles;
        auto oldest = entries.end();
        int count = 0;
        for (auto it = entries.begin(); it != entries.end(); ++it) {
            if (it->pad04 != AI_SUBTITLE_MARK) {
                continue;
            }
            if (it->speaker == subtitle.speaker) {
                *it = subtitle;
                return true;
            }
            if (++count == 1) {
                oldest = it;
            }
        }
        if (Config::get().vr && count >= Config::get().vrCaptionLimit && oldest != entries.end()) {
            entries.erase(oldest);
        }
        manager->subtitles.push_back(subtitle);
        return true;
    }

    void Subtitles::requestPreview() {
        timedEpoch = LoadEpoch::ready();
        setTimedEnd({}, false);
    }

    std::chrono::steady_clock::time_point Subtitles::playerEchoEnd() {
        return std::chrono::steady_clock::time_point(std::chrono::steady_clock::duration(echoEnd.load()));
    }

    void Subtitles::pollTimedSubtitles() {
        if (!timedEpoch) {
            return;
        }
        auto* ui = RE::UI::GetSingleton();
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (LoadEpoch::ready() != timedEpoch || !player) {
            timedEpoch = 0;
            setTimedEnd({}, false);
        } else if (ui && !ui->GameIsPaused()) {
            const auto now = std::chrono::steady_clock::now();
            if (timedEnd == std::chrono::steady_clock::time_point{}) {
                show(player, Config::get().vrDirectional ? "< CHIM\nSubtitle preview" : "CHIM subtitle preview");
                setTimedEnd(now + std::chrono::seconds(4), false);
            } else if (now >= timedEnd) {
                clear(player);
                setTimedEnd({}, false);
                timedEpoch = 0;
            }
        }
    }

    bool Subtitles::showNarration(const std::string& argName, const std::string& argText) {
        auto* player = RE::PlayerCharacter::GetSingleton();
        if (!player) {
            return false;
        }
        auto* base = narrationSpeakerBase();
        if (!base || !player->GetParentCell()) {
            return show(player, argText);
        }
        auto* speaker = placedNarrationSpeaker(base);
        if (speaker) {
            speaker->MoveTo(player);
        } else {
            const auto placed = player->PlaceObjectAtMe(base, false);
            if (!placed) {
                spdlog::warn("narration_speaker_not_placed reason=place_failed");
                return show(player, argText);
            }
            speaker = placed.get();
            narrationSpeaker = speaker->GetHandle();
            narrationSpeakerId = speaker->GetFormID();
        }
        speaker->SetDisplayName(RE::BSFixedString(argName.empty() ? std::string(base->GetName()) : argName), true);
        return show(speaker, argText);
    }

    void Subtitles::clearNarration() {
        // The speaker is deleted after each line, so a save holds none unless it was made mid-line.
        auto* base = narrationSpeakerBase();
        auto* speaker = base ? placedNarrationSpeaker(base) : nullptr;
        narrationSpeaker = {};
        narrationSpeakerId = 0;
        if (!speaker) {
            return;
        }
        clear(speaker);
        speaker->Disable();
        speaker->SetDelete(true);
    }

    void Subtitles::clear(RE::TESObjectREFR* argSpeaker, bool argKeepTimed) {
        // Cleanup of an older voiced line must not erase the player's new timed caption.
        if (argKeepTimed && timedEpoch && argSpeaker && argSpeaker->IsPlayerRef()) {
            return;
        }
        // Only entries carrying the AI mark for this speaker are dropped; the rest are kept in order.
        auto* manager = RE::SubtitleManager::GetSingleton();
        if (!manager || !argSpeaker) {
            return;
        }
        // Retire the HUD line only when the collection is empty.
        const auto speaker = argSpeaker->GetHandle();
        bool       nothingLeft = false;
        {
            RE::BSSpinLockGuard          lock(manager->lock);
            std::vector<RE::SubtitleInfo> kept;
            for (const auto& subtitle : manager->subtitles) {
                if (subtitle.pad04 != AI_SUBTITLE_MARK || subtitle.speaker != speaker) {
                    kept.push_back(subtitle);
                }
            }
            if (kept.size() == manager->subtitles.size()) {
                return;
            }
            manager->subtitles.clear();
            for (const auto& subtitle : kept) {
                manager->subtitles.push_back(subtitle);
            }
            nothingLeft = kept.empty();
        }
        if (nothingLeft) {
            manager->KillSubtitles();
        }
    }
}
