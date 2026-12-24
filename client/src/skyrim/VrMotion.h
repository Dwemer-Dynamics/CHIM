#pragma once

#include <algorithm>
#include <cmath>

namespace chim {
    // Local pose samples only. A gesture needs two deliberate excursions and two returns.
    class VrMotion {
    public:
        enum class Signal { NONE, NOD, SHAKE, WAVE };

        struct Pose {
            float pitch;
            float yaw;
            float x;
            float y;
            float z;
            float handX = 0;
            int hand = 0;
        };

        // Angles are degrees, distances are metres and time is monotonic seconds.
        Signal sample(const Pose& pose, double now, bool allowHead) {
            if (!std::isfinite(pose.pitch + pose.yaw + pose.x + pose.y + pose.z + pose.handX)) {
                *this = {};
                return Signal::NONE;
            }
            if (!started || now <= last || now - last > 0.15 || pose.hand != origin.hand ||
                (steps && now - start > 2.4) || std::hypot(pose.x - origin.x, pose.y - origin.y, pose.z - origin.z) > 0.14f) {
                reset(pose, now);
                return Signal::NONE;
            }
            last = now;
            const float pitch = pose.pitch - origin.pitch;
            const float yaw = std::remainder(pose.yaw - origin.yaw, 360.0f);
            const float lateral = pose.handX - origin.handX;
            const bool wave = pose.hand != 0;
            if (!steps && now - start < 0.18) {
                if (std::abs(pitch) > 4 || std::abs(yaw) > 4 || (wave && std::abs(lateral) > 0.04f)) {
                    reset(pose, now);
                }
                return Signal::NONE;
            }
            if (signal == Signal::NONE) {
                if (wave && std::abs(lateral) >= 0.16f) {
                    signal = Signal::WAVE;
                } else if (!wave && allowHead && pitch <= -13) {
                    signal = Signal::NOD;
                } else if (!wave && allowHead && std::abs(yaw) >= 16) {
                    signal = Signal::SHAKE;
                } else {
                    return Signal::NONE;
                }
                start = now;
                sign = (wave ? lateral : signal == Signal::NOD ? pitch : yaw) < 0 ? -1 : 1;
            }
            const bool nod = signal == Signal::NOD;
            const float displacement = sign * (wave ? lateral : nod ? pitch : yaw);
            const float threshold = wave ? 0.16f : nod ? 13.0f : 16.0f;
            if ((!wave && !allowHead) || (signal != Signal::SHAKE && std::abs(yaw) > 9) ||
                (!nod && std::abs(pitch) > 9) || std::abs(displacement) > threshold * 2.7f) {
                reset(pose, now);
                return Signal::NONE;
            }
            const bool returning = steps % 2 != 0;
            if (returning ? displacement > threshold * 0.25f : displacement < threshold) {
                return Signal::NONE;
            }
            if (steps && (now - edge < 0.10 || now - edge > 0.65)) {
                reset(pose, now);
                return Signal::NONE;
            }
            edge = now;
            if (++steps < 4) {
                return Signal::NONE;
            }
            const auto result = signal;
            reset(pose, now);
            return result;
        }

    private:
        void reset(const Pose& pose, double now) {
            origin = pose;
            started = true;
            start = last = now;
            steps = 0;
            signal = Signal::NONE;
        }

        Pose origin{};
        bool started = false;
        double start = 0;
        double last = 0;
        double edge = 0;
        int steps = 0;
        int sign = 1;
        Signal signal = Signal::NONE;
    };
}
