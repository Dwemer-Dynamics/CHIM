// Plays at most one named idle on the NPC who is speaking an ordinary line, after that line's
// voice has started. The worker queues the game-thread task without waiting, so a gesture
// cannot hold up the start of the voice. An installed animation replacer may
// replace the clip for the requested idle.

#pragma once

#include "features/speech/ResolvedGesture.h"
#include "features/speech/SpeakerManager.h"

#include <functional>
#include <memory>
#include <mutex>
#include <string>
#include <string_view>

namespace chim {
    // One idle attempt for one speech line. The speaker's worker and the game thread share the guard.
    class NamedGesture {
    public:
        // Shared for one line. The mutex is held while the game thread decides and while the worker
        // marks the line ended, so an idle cannot start after the worker has left the line.
        struct LineGuard {
            std::mutex      mutex;
            bool            ended = false;
            bool            attempted = false;
            bool            captured = false;
            RE::ActorHandle speaker;
            std::uint64_t   captureEpoch = 0;
        };

        // Marks the line ended on every exit from the speaker's playback, including an exception.
        class LineScope {
        public:
            // argGuard is empty when this line has no gesture. The scope then does nothing.
            explicit LineScope(std::shared_ptr<LineGuard> argGuard) : guard(std::move(argGuard)) {}

            // A line that returns without the explicit call is still closed.
            ~LineScope() { end(); }

            LineScope(const LineScope&) = delete;
            LineScope& operator=(const LineScope&) = delete;

            // Worker thread: closes the line before its cleanup task is queued. Safe to call twice.
            void end() {
                if (guard) {
                    std::lock_guard lock(guard->mutex);
                    guard->ended = true;
                }
            }

            // Empty when the line must not gesture.
            const std::shared_ptr<LineGuard>& get() const { return guard; }

        private:
            std::shared_ptr<LineGuard> guard;
        };

        // Advertise only local mappings that this actor can play.
        static void offer(RE::Actor& argActor, nlohmann::json& argBody);

        // Worker thread. A guard when this line is an ordinary NPC line with a gesture, else empty.
        static std::shared_ptr<LineGuard> openLine(const SpeechLine& argLine);

        // Worker thread, after the line has begun: queues a task that records the live speaker.
        // It does not wait. A missing task interface leaves the guard uncaptured, so nothing plays.
        static void captureSpeaker(const std::shared_ptr<LineGuard>& argGuard, RE::FormID argSpeakerId, std::uint64_t argOriginEpoch);

        // Worker thread, after this line's voice has started: queues the one play attempt. argLineCurrent
        // is true while this line has not been stopped. The call does not wait.
        static void dispatch(const std::shared_ptr<LineGuard>& argGuard, ResolvedGesture argGesture, RE::FormID argSpeakerId,
            RE::FormID argListenerId, std::uint64_t argOriginEpoch, std::function<bool()> argLineCurrent, std::string argUtteranceId);

    private:
        // Game thread, under the line's guard. Plays the idle once or logs why it did not.
        static void playOnGameThread(LineGuard& argGuard, const ResolvedGesture& argGesture, RE::FormID argSpeakerId,
            RE::FormID argListenerId, std::uint64_t argOriginEpoch, const std::function<bool()>& argLineCurrent, const std::string& argUtteranceId);

        // Game thread. The reason this actor must not be given an idle, or nullptr when it may.
        static const char* actorRejection(RE::Actor* argActor);

        // Game thread. The idle named by the plugin and local id, when it is that record and its
        // animation event is the stored name. The event is never sent on its own.
        static RE::TESIdleForm* findIdle(const ResolvedGesture& argGesture);

        // Plugin file names and animation events compare without regard to case, as the engine does.
        static bool sameText(std::string_view argLeft, std::string_view argRight);
    };
}
