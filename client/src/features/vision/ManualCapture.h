// The chat's Soulgaze menu actions that store a look instead of describing a scene: Capture Visual
// Description (the player's current location) and Update Targeted NPC Portrait (the NPC the chat would
// talk to). One frame of the game window is sent to the server's vision/describe route in its manual
// mode; the server describes it, keeps the short text for later replies and never sends it back. The
// frame stays in memory and is never written to disk. The player is told the outcome in a notification.
// It also renders the automatic NPC headshots (see AutoPortraits.h), which are stored without a vision model.

#pragma once

#include <atomic>
#include <cstdint>
#include <functional>
#include <string>
#include <mutex>
#include <stop_token>
#include <string>

namespace chim {
    struct DialogueTarget;

    class ManualCapture {
    public:
        // X-Chim-Vision-Mode of the request; the server checks it before anything else.
        static constexpr auto VISION_MODE = "manual";

        // What one capture stores.
        enum class Subject : std::uint8_t {
            Place,
            Portrait,
        };

        static ManualCapture& get();
        // Check the optional still API independently of live UI textures.
        static bool hasActorRenderer();

        // Game thread, once the chat has closed and the game runs again. Place stores the look of the
        // player's current location; Portrait stores the look of argNpc, the NPC noted with its actor
        // pinned when the chat opened, which must still be that actor and be in view. Refusals are told
        // to the player and nothing is captured.
        void start(Subject argSubject, const DialogueTarget* argNpc);
        // Stops a capture or upload in flight; its result is dropped. Safe from any thread.
        void cancel();
        // Any menu opened: a frame being captured could show it, so it is dropped. Safe from any thread.
        void onMenuOpened();
        // True while a frame is being captured or uploaded. Safe from any thread.
        bool isBusy() const { return busy.load(); }

        // Mode of a headshot request: stored as the NPC's portrait without being described.
        static constexpr auto HEADSHOT_MODE = "portrait";
        // Game thread, once a headshot ended: the gallery image now linked as the NPC's portrait, empty when none
        // was stored; argStored is true only for a newly stored picture (not one the server kept).
        using HeadshotDone = std::function<void(const std::string& argImageId, bool argStored)>;
        // A player signature selects the playthrough portrait route. Other actors and items use the NPC route.
        // Game thread: render one model with Phantasm. With argRefresh the
        // server replaces a linked portrait; otherwise it keeps it. Returns false and never calls argDone when nothing
        // started: no Phantasm, another capture running, Soulgaze blocked here or no game ready.
        bool startHeadshot(RE::TESObjectREFR& argSubject, bool argRefresh, HeadshotDone argDone, const std::string& argPlayerSignature = {});

    private:
        ManualCapture() = default;

        // Game thread: tells the player what the server answered for one capture.
        static void report(Subject argSubject, const std::string& argName, int argStatus, const std::string& argType, const std::string& argReason);

        std::atomic_bool busy{false};
        std::mutex       stopMutex;
        std::stop_source stop{std::nostopstate};
    };
}
