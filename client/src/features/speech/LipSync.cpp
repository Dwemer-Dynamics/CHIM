// Lip sync. See LipSync.h. The tables and the intensity maths follow the old plugin (xeme.h,
// segmentTextV2 and the DownloadAndPlay loop) so mouths move the same way.

#include "features\speech\LipSync.h"

#include <algorithm>
#include <cctype>
#include <unordered_map>

namespace chim {
    namespace {
        // Letters to FaceGen visemes (0 aah, 1 big aah, 2 B/M/P, 3 ch/J/sh, 4 D/S/T, 5 ee, 6 eh, 7 F/V,
        // 8 i, 10 N, 11 oh/ooh, 13 R, 14 th, 15 W, -1 closed), already combined from the old
        // phoneme and viseme tables. Two-letter phonemes are tried first.
        const std::unordered_map<std::string, int> TWO_LETTER_VISEMES = {
            {"AA", 1}, {"AE", 0}, {"AH", 0}, {"AO", 1}, {"AW", 1}, {"AY", 0}, {"CH", 3}, {"DH", 14}, {"EH", 6}, {"ER", 13}, {"EY", 6}, {"HH", 6},
            {"IH", 8}, {"IY", 5}, {"JH", 3}, {"NG", 4}, {"OW", 11}, {"OY", 11}, {"SH", 3}, {"TH", 14}, {"UH", 11}, {"UW", 11}, {"ZH", 3}};
        const std::unordered_map<char, int> ONE_LETTER_VISEMES = {
            {'A', 1}, {'B', 2}, {'D', 4}, {'E', 6}, {'F', 7}, {'G', 3}, {'I', 5}, {'K', 3}, {'L', 14}, {'M', 2}, {'N', 10}, {'O', 11}, {'P', 2},
            {'R', 13}, {'S', 4}, {'T', 4}, {'U', 11}, {'V', 7}, {'W', 15}, {'Y', 5}, {'Z', 15}, {' ', -1}, {',', -1}, {'.', -1},
            {'!', -1}, {'?', -1}, {';', -1}, {':', -1}};

        // Speech rate the old plugin tuned the ramp for: 92 characters in 5.45 seconds.
        constexpr double REFERENCE_CHARACTERS_PER_SECOND = 92.0 / 5.45;
        // The old ramp was tuned for a 1.9 ms loop; steps are scaled to the real time between frames.
        constexpr double REFERENCE_STEP_SECONDS = 0.0019;
        // Closing segment appended so the mouth shuts at the end.
        constexpr double CLOSING_SECONDS = 0.10;
        // Segments shorter than this make the whole line merge down to MERGE_TARGET_PERCENT of its segments.
        constexpr double MERGE_BELOW_SECONDS = 0.05;
        constexpr std::size_t MERGE_TARGET_PERCENT = 80;
    }

    LipSync::LipSync(const std::string& argText, double argDurationSeconds, std::vector<SilenceSpan> argSilences, Profile argProfile, float argIntensity) :
        segments(segment(argText, argDurationSeconds)), silences(std::move(argSilences)), profile(argProfile), baseIntensity(std::max(0.0f, argIntensity)) {
        // Faster speech ramps the mouth faster.
        const double rate = argDurationSeconds > 0 ? argText.size() / argDurationSeconds : REFERENCE_CHARACTERS_PER_SECOND;
        rateModifier = static_cast<float>(baseIntensity * rate / REFERENCE_CHARACTERS_PER_SECOND);
        double end = 0;
        for (const auto& item : segments) {
            end += item.duration;
            segmentEnds.push_back(end);
        }
    }

    VisemeFrame LipSync::advance(double argElapsedSeconds, double argStepSeconds) {
        // Same viseme as last frame: open further. New viseme: start again (flat) or jump to an attack
        // level (VR). A silence in the audio closes the mouth.
        const auto found = std::lower_bound(segmentEnds.begin(), segmentEnds.end(), argElapsedSeconds);
        if (found == segmentEnds.end()) {
            return {NO_VISEME, 0, 1.0f};
        }
        const auto index = static_cast<std::size_t>(found - segmentEnds.begin());
        int        viseme = segments[index].viseme;
        for (const auto& silence : silences) {
            if (argElapsedSeconds >= silence.startSeconds && argElapsedSeconds <= silence.endSeconds) {
                viseme = NO_VISEME;
                break;
            }
        }

        const float step = static_cast<float>(0.02 * (argStepSeconds / REFERENCE_STEP_SECONDS) * rateModifier);
        VisemeFrame frame;
        frame.viseme = viseme;
        if (profile == Profile::VR) {
            const float maxIntensity = std::min(vrMaxIntensity(viseme) * baseIntensity, VR_ABSOLUTE_MAX_INTENSITY);
            if (viseme == lastViseme) {
                intensity += step;
            } else {
                intensity = viseme >= 0 ? std::min(std::max(step, 0.10f * baseIntensity), maxIntensity) : 0.0f;
            }
            intensity = std::min(intensity, maxIntensity);
            frame.decay = std::min(step * 1.25f, 0.12f);
        } else {
            if (viseme == lastViseme) {
                intensity = (intensity + step) * 1.01f;
            } else {
                intensity = 0.0f;
            }
            if (intensity > 0.99f) {
                // Full opening inside one segment that followed a different viseme: the ramp is too fast
                // for this line, so it is slowed down for the rest of it.
                if (viseme >= 0 && index == lastSegment && previousSegmentViseme != viseme) {
                    rateModifier = std::max(0.01f, rateModifier - 0.01f);
                }
                intensity = 1.0f;
            }
            frame.decay = step / 2;
        }
        if (index != lastSegment) {
            previousSegmentViseme = segments[lastSegment].viseme;
            lastSegment = index;
        }
        lastViseme = viseme;
        frame.intensity = intensity;
        return frame;
    }

    void LipSync::apply(RE::BSFaceGenAnimationData& argFace, const VisemeFrame& argFrame) {
        // The face's viseme array may be shorter than expected on unusual heads; only what exists is written.
        RE::BSSpinLockGuard lock(argFace.lock);
        auto&               keys = argFace.phenomeKeyFrame;
        if (!keys.values) {
            return;
        }
        const auto count = std::min<std::uint32_t>(keys.count, VISEME_COUNT);
        for (std::uint32_t index = 0; index < count; ++index) {
            const float value = static_cast<int>(index) == argFrame.viseme ? argFrame.intensity : std::max(0.0f, keys.values[index] - argFrame.decay);
            keys.SetValue(index, value);
        }
    }

    void LipSync::reset(RE::BSFaceGenAnimationData& argFace) {
        // Sets every viseme to 0: the input written by apply, and also the dialogue and final values the engine
        // merged it into. Once the actor stops talking nothing recomputes the finals, so a viseme still open at
        // the last frame (a line ending in "!" closes no earlier) would otherwise stay on the face.
        RE::BSSpinLockGuard lock(argFace.lock);
        for (auto* keys : {&argFace.phenomeKeyFrame, &argFace.phoneme1, &argFace.phoneme3}) {
            if (!keys->values) {
                continue;
            }
            for (std::uint32_t index = 0; index < std::min<std::uint32_t>(keys->count, VISEME_COUNT); ++index) {
                keys->SetValue(index, 0.0f);
            }
        }
    }

    std::vector<LipSync::Segment> LipSync::segment(const std::string& argText, double argDuration) {
        // First pass: map letters to visemes; letters with no mapping (H, J, Q, digits...) are skipped.
        std::string text;
        for (const auto character : argText) {
            text += static_cast<char>(std::toupper(static_cast<unsigned char>(character)));
        }
        std::vector<Segment> result;
        for (std::size_t position = 0; position < text.size();) {
            if (position + 1 < text.size()) {
                if (const auto found = TWO_LETTER_VISEMES.find(text.substr(position, 2)); found != TWO_LETTER_VISEMES.end()) {
                    result.push_back({found->second, text.substr(position, 2), 0, 2});
                    position += 2;
                    continue;
                }
            }
            if (const auto found = ONE_LETTER_VISEMES.find(text[position]); found != ONE_LETTER_VISEMES.end()) {
                result.push_back({found->second, text.substr(position, 1), 0, 1});
            }
            ++position;
        }

        // Second pass: share the duration by letter count.
        int letters = 0;
        for (const auto& item : result) {
            letters += item.length;
        }
        double shortest = 1000;
        for (auto& item : result) {
            item.duration = letters ? argDuration * item.length / letters : 0;
            shortest = std::min(shortest, item.duration);
        }

        // Third pass: when segments are too short to see, merge pairs spread evenly over the line,
        // choosing in each stretch the pair with the shortest combined duration. Pauses (spaces and
        // punctuation) are never merged, so words stay apart.
        if (shortest < MERGE_BELOW_SECONDS && result.size() > 1) {
            const auto isPause = [](const Segment& argSegment) { return argSegment.viseme == NO_VISEME; };
            std::vector<std::size_t> candidates;
            for (std::size_t index = 1; index < result.size(); ++index) {
                if (!isPause(result[index - 1]) && !isPause(result[index])) {
                    candidates.push_back(index);
                }
            }
            const auto target = (result.size() * MERGE_TARGET_PERCENT + 99) / 100;
            const auto merges = std::min(result.size() - target, candidates.size());
            std::vector<bool> mergeInto(result.size(), false);
            for (std::size_t bucket = 0; bucket < merges; ++bucket) {
                const auto begin = bucket * candidates.size() / merges;
                const auto end = (bucket + 1) * candidates.size() / merges;
                auto       best = candidates[begin];
                for (auto index = begin + 1; index < end; ++index) {
                    const auto candidate = candidates[index];
                    if (result[candidate - 1].duration + result[candidate].duration < result[best - 1].duration + result[best].duration) {
                        best = candidate;
                    }
                }
                mergeInto[best] = true;
            }
            std::vector<Segment> merged;
            for (std::size_t index = 0; index < result.size(); ++index) {
                if (index > 0 && mergeInto[index]) {
                    // The merged segment keeps the second viseme and the combined duration.
                    merged.back().duration += result[index].duration;
                    merged.back().viseme = result[index].viseme;
                    merged.back().source = result[index].source;
                    merged.back().length += result[index].length;
                } else {
                    merged.push_back(result[index]);
                }
            }
            result = std::move(merged);
        }

        result.push_back({NO_VISEME, "_", CLOSING_SECONDS, 1});
        return result;
    }

    float LipSync::vrMaxIntensity(int argViseme) {
        // Per-viseme caps from the old plugin's VR tuning.
        switch (argViseme) {
            case NO_VISEME: return 0.0f;
            case 0: return 0.56f;
            case 1: return 0.68f;
            case 2: return 0.54f;
            case 3: return 0.51f;
            case 4: return 0.38f;
            case 5: return 0.36f;
            case 6: return 0.49f;
            case 7: return 0.49f;
            case 8: return 0.36f;
            case 10: return 0.29f;
            case 11: return 0.52f;
            case 13: return 0.35f;
            case 14: return 0.47f;
            case 15: return 0.54f;
            default: return 0.43f;
        }
    }
}
