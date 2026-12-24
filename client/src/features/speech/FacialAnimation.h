// Optional mouth animation for AI voice lines through the Better Facial Animations (BFA)
// provider API (BFA_API.h, the unmodified provider header). Copied from the previous CHIM
// implementation (unstable). SpeakerManager keeps owning the audio; this only hands BFA a copy
// of the line's WAV and follows the audio clock. It never writes face data itself: when BFA is
// absent, declines or fails, SpeakerManager's own lip sync keeps moving the mouth.

#pragma once

#include <cstdint>
#include <string_view>

namespace chim {
    // One line handed to BFA, held by SpeakerManager for the line being spoken (game thread only).
    // A zero utterance means nothing is held and there is nothing to end.
    struct FacialLine {
        std::uint64_t utterance = 0;
        std::uint64_t handle = 0;
        std::uint32_t actor = 0;
        bool          clockStarted = false;  // Start was called; later clock updates use Seek
        bool          startedSeen = false;   // BFA's kStarted event was observed
        bool          terminalSeen = false;  // a terminal event retired the handle
        std::uint32_t event = 0;             // the last observed BFA_EventType
        std::uint32_t reason = 0;            // its reason (a BFA_StopReason or BFA_ResultCode)
    };

    // Game-thread entry points around the BFA C API. The interface is discovered
    // and its event listener registered once, on the first eligible line. Events
    // arrive on BFA's own thread: the listener only copies an event that matches
    // the one watched line (utterance, segment 0, actor and handle) and returns,
    // so a late event of an ended line never affects a newer one. No method throws.
    class FacialAnimation {
    public:
        // BFA_kResultUnavailable, repeated here so callers do not need the C header.
        static constexpr std::uint32_t RESULT_UNAVAILABLE = 7;

        // Game thread, after the fences passed and the actor resolved, just before Play().
        // Hands BFA a copy of argAudio for argActor as segment 0 of a new utterance; BFA
        // copies the bytes before returning, so the caller may free them at once. Returns
        // the BFA result; argLine holds the line only when the intake was accepted (OK or
        // pending, which is not animation proof). A rejected intake is ended here.
        static std::uint32_t prepare(FacialLine& argLine, std::uint32_t argActor, std::string_view argAudio) noexcept;

        // Game thread, while the audio is observed playing: the first call starts BFA's clock
        // at argOffsetSeconds, later calls seek it there. A refused or throwing Start ends the
        // line, so the voice plays on without animation. Skipped once the handle was retired.
        // Returns the BFA result, or RESULT_UNAVAILABLE when nothing was called.
        static std::uint32_t sync(FacialLine& argLine, double argOffsetSeconds) noexcept;

        // Game thread: copies any newly observed kStarted or terminal event of this line
        // into argLine. True when something changed, so the caller can log it once.
        static bool observe(FacialLine& argLine) noexcept;

        // Game thread: stops the line and ends its utterance once (completed or aborted),
        // so BFA hands the face back. Later events of the line are ignored. No effect when
        // nothing is held; it never touches another line.
        static void end(FacialLine& argLine, bool argCompleted) noexcept;
    };
}
