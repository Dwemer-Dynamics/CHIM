// A picture of what an NPC sees, described by the server for that NPC's later replies (chim NpcPerception::describeView).
// Taken after a fresh perception scan of an NPC asked for a reply, only as the server's perception_image policy
// allows (GET /api/v1/vision/policy):
//   shared  the player's own frame, when the camera is near the NPC's eyes and faces the same way;
//   blink   the camera moves to the NPC's eyes in free-camera mode for one frame, then comes back (experimental).
// The scan's tags are projected into the frame and sent as marks, so the description names what is where. One picture
// at a time, never while Soulgaze, a manual capture or a menu holds the screen, and at most once per COOLDOWN per NPC.
// The frame stays in memory and goes to the server once; it is never written to disk here.
#pragma once

#include "skyrim/PerceptionScan.h"

#include <atomic>
#include <chrono>
#include <cstdint>
#include <mutex>
#include <string>
#include <unordered_map>

namespace chim {
    class PerceptionView {
    public:
        static constexpr auto  COOLDOWN = std::chrono::seconds(90);
        static constexpr auto  POLICY_REFRESH = std::chrono::minutes(10);
        static constexpr float SHARED_DISTANCE = 400.0f;
        static constexpr float SHARED_DEGREES = 35.0f;

        static PerceptionView& get();

        // Game thread, right after a fresh scan of argNpc for a reply: takes a picture when the policy and the scene allow.
        void afterScan(RE::Actor* argNpc, const PerceptionReading& argReading);
        // True while a picture is being taken or sent. Safe from any thread.
        bool isBusy() const { return busy.load(); }

    private:
        PerceptionView() = default;

        void refreshPolicy();
        bool cooledDown(std::uint32_t argNpc, std::chrono::steady_clock::time_point argNow);
        // Game thread: the marks of argReading's tags as they project into the current camera picture.
        static nlohmann::json marksFor(const PerceptionReading& argReading);
        // Game thread: captures one frame now on a worker and posts it; argRestore runs on the game thread afterwards.
        void captureAndSend(RE::Actor* argNpc, const PerceptionReading& argReading, std::function<void()> argRestore);
        void blink(RE::Actor* argNpc, const PerceptionReading& argReading);

        std::atomic_bool busy{false};
        std::mutex       mutex;
        std::string      mode = "off";
        std::chrono::steady_clock::time_point policyAt{};
        bool             policyPending = false;
        std::unordered_map<std::uint32_t, std::chrono::steady_clock::time_point> lastTaken;
    };
}
