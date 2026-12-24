// Lip sync for AI voice lines: turns the line's text into a timed list of mouth shapes (visemes)
// spread over the audio's length, then produces one mouth frame per tick. Ported from the old
// plugin's segmentTextV2 and playback loop; VR and flat differ only in the intensity profile.

#pragma once

#include "audio/WavData.h"

#include <string>
#include <vector>

namespace chim {
    // One mouth frame: viseme is set to intensity, every other viseme fades by decay. A viseme of
    // NO_VISEME only fades, which closes the mouth.
    struct VisemeFrame {
        int   viseme = -1;
        float intensity = 0;
        float decay = 0;
    };

    // Produces mouth frames for one line. advance() runs on the speech worker; apply() and reset()
    // write the actor's face and must run on the game thread.
    class LipSync {
    public:
        // VR heads are rendered closer to the player, so VR uses gentler, capped intensities.
        enum class Profile { FLAT, VR };

        static constexpr int   NO_VISEME = -1;
        static constexpr int   VISEME_COUNT = 16;
        static constexpr float VR_ABSOLUTE_MAX_INTENSITY = 0.82f;

        // Splits argText (or the line's phonetic text) into visemes lasting argDurationSeconds in total.
        // argSilences mark pauses in the audio, where the mouth closes.
        LipSync(const std::string& argText, double argDurationSeconds, std::vector<SilenceSpan> argSilences, Profile argProfile, float argIntensity);

        // Frame for argElapsedSeconds into the line; argStepSeconds is the time since the previous call.
        VisemeFrame advance(double argElapsedSeconds, double argStepSeconds);

        // Writes argFrame to argFace (game thread; takes the face lock).
        static void apply(RE::BSFaceGenAnimationData& argFace, const VisemeFrame& argFrame);

        // Closes the mouth (game thread; takes the face lock).
        static void reset(RE::BSFaceGenAnimationData& argFace);

    private:
        // A run of text mapped to one viseme.
        struct Segment {
            int         viseme = NO_VISEME;
            std::string source;
            double      duration = 0;
            int         length = 0;
        };

        // Maps the text to visemes (two-letter phonemes first), sizes them to argDuration and, when they
        // are very short, merges about one in five so the mouth does not flicker.
        static std::vector<Segment> segment(const std::string& argText, double argDuration);

        // Strongest mouth opening allowed for argViseme in the VR profile.
        static float vrMaxIntensity(int argViseme);

        std::vector<Segment>     segments;
        std::vector<double>      segmentEnds;
        std::vector<SilenceSpan> silences;
        Profile                  profile;
        float                    baseIntensity;
        // Speech-rate scaling of the intensity ramp; the flat profile lowers it when a single segment
        // reaches full opening, as the old plugin did.
        float                    rateModifier;
        int                      lastViseme = NO_VISEME;
        float                    intensity = 0;
        std::size_t              lastSegment = 0;
        int                      previousSegmentViseme = NO_VISEME;
    };
}
