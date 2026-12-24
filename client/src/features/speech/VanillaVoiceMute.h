// Silences an NPC's vanilla voice while it speaks an AI line, so a greeting or bark does not play
// over the generated audio. The NPC's base gets CHIM_SilentVoiceType from CHIM.esp, a voice type
// with no audio that no vanilla line is written for, and gets its own voice type back a few seconds
// after the line ends ([Audio] VanillaVoiceRestoreSeconds). Every change is undone before another game loads or starts, and the co-save lists the bases
// that were silent when the game was saved, so a save made mid-line never keeps a silent NPC.

#pragma once

#include <chrono>
#include <condition_variable>
#include <cstdint>
#include <mutex>
#include <thread>
#include <unordered_map>
#include <unordered_set>

namespace chim {
    // Game thread only, except originalVoice, which may be read from any thread.
    class VanillaVoiceMute {
    public:
        static constexpr std::uint32_t RECORD_TYPE = 'VMUT';
        static constexpr std::uint32_t RECORD_VERSION = 1;
        static constexpr auto          PLUGIN_FILE = "CHIM.esp";
        // Local FormID of CHIM_SilentVoiceType in CHIM.esp.
        static constexpr RE::FormID    SILENT_VOICE_LOCAL_ID = 0x801;

        // Silences argActor's vanilla voice and stops a vanilla line it is saying. Repeated calls for
        // the same actor change nothing, except that a pending releaseLater is called off: the actor
        // takes part in another line. The player and actors without a base are left alone. With Scene
        // Safety an actor in a game scene or vanilla dialogue is left alone too, unless argOverrideScene
        // (a bard song the player asked for, which replaces the bard's own performance scene).
        static void mute(RE::Actor* argActor, bool argOverrideScene = false);

        // Gives argActorId's base its voice type back once no muted actor shares that base.
        static void unmute(RE::FormID argActorId);

        // Silences argActor while a reply to it is awaited, for at most argSeconds: until then a
        // releaseLater from an earlier line cannot give the voice back. A line that mutes the actor
        // again ends the hold, and the usual rules apply from there.
        static void hold(RE::Actor* argActor, float argSeconds);

        // Ends a hold no line has taken over. True when there was one; the caller then decides whether
        // the voice comes back now.
        static bool endHold(RE::FormID argActorId);

        // Game thread. Gives argActorId its voice back after argSeconds unless it is muted again first.
        // With argSeconds <= 0 the voice comes back at once. An actor that is not muted is left alone.
        static void releaseLater(RE::FormID argActorId, float argSeconds);

        // Gives every muted base its voice type back: before a load or a new game.
        static void restoreAll(const char* argReason);

        // A vanilla line began: queues a stop on the main thread when its speaker is muted
        // (TESTopicInfoEvent begin). Any thread; it never changes the line inside the event.
        static void onTopicInfoBegin(RE::TESObjectREFR* argSpeaker);

        // argBase's own voice type: the one saved here while it is muted, otherwise its current one.
        static RE::BGSVoiceType* originalVoice(const RE::TESNPC* argBase);

        // True for CHIM_SilentVoiceType.
        static bool isSilentVoice(const RE::BGSVoiceType* argVoice);

        // Co-save: writes the bases muted at save time with their own voice types.
        static void write(SKSE::SerializationInterface& argInterface);

        // Co-save: gives the listed bases their voice types back when the save stored them silent.
        static void read(SKSE::SerializationInterface& argInterface, std::uint32_t argVersion, std::uint32_t argLength);

    private:
        // One muted base: its own voice type and how many muted actors share it.
        struct MutedBase {
            RE::FormID originalVoiceId = 0;
            int        speakers = 0;
        };

        // One entry of the co-save record.
        struct SavedBase {
            RE::FormID baseId = 0;
            RE::FormID originalVoiceId = 0;
        };

        // CHIM_SilentVoiceType, or nullptr when CHIM.esp is not loaded (looked up once).
        static RE::BGSVoiceType* silentVoice();

        // Sets argBaseId's voice back to argVoiceId, only while the base still has the silent voice:
        // a run-time FormID may belong to another base by now.
        static void restoreBase(RE::FormID argBaseId, RE::FormID argVoiceId);

        using Clock = std::chrono::steady_clock;
        // Longest wait before the timer checks again on a queued release task that has not run yet,
        // for example during a loading screen.
        static constexpr auto RELEASE_TASK_RETRY = std::chrono::seconds(1);

        // Main thread task of onTopicInfoBegin: stops argActorId's current line if it is still muted.
        static void stopLine(RE::FormID argActorId);

        // Game thread: gives back the voices whose releaseLater time has passed.
        static void releaseDue();

        // Release timer thread: queues releaseDue on the game thread when a release time passes. It
        // never touches game objects.
        static void runTimer();

        // Bases and actors are kept by FormID, never by pointer: run-time bases are freed on load.
        static inline std::mutex                                 mutex;
        static inline std::unordered_map<RE::FormID, MutedBase>  bases;
        static inline std::unordered_map<RE::FormID, RE::FormID> actors;  // actor FormID -> base FormID
        // Muted actors whose scene lines are still stopped (mute with argOverrideScene). Bounded by actors.
        static inline std::unordered_set<RE::FormID> sceneOverrides;
        // Muted actors waiting for releaseLater, with the time their voice comes back. Bounded by actors.
        static inline std::unordered_map<RE::FormID, Clock::time_point> pending;
        // Actors muted by hold(), with the earliest time a releaseLater may give the voice back.
        static inline std::unordered_map<RE::FormID, Clock::time_point> holds;
        static inline std::condition_variable timerWake;
        static inline bool releaseQueued = false;
        // Started on the first releaseLater. Heap allocated and never deleted, like the speaker's worker,
        // so no destructor joins it at process exit.
        static inline std::thread* timer = nullptr;
    };
}
