// Gives items a description, once each, so NPCs can talk about any item, modded ones included. Two triggers ask the
// server whether it still needs a description of an item's base form (POST /api/v1/vision/item): the player keeping
// the crosshair on a loose item for a moment, and, slowly in the background, the items the player and nearby NPCs
// carry or wear. Both run only outside combat, menus and dialogue. The game's own item text goes along when the item
// has some, and the server keeps it at once. When the server wants a picture, Phantasm draws the item alone on a
// transparent ground, the still is blended onto CHIM's star field and sent once to vision/describe (mode item); the
// server queues it and a worker describes the look later. Without Phantasm, or on VR, only the game's text is sent,
// and an item with neither is never asked about. Each item is asked about once per game start, one at a time; the
// server decides everything else (vision.items.enabled, its hourly limit and retry time).
// While a still draws (about half a second) Phantasm keeps an item-menu carrier open and the game refuses to save, so
// background stills are spaced out and capped per game start.

#pragma once

#include <nlohmann/json.hpp>

#include <chrono>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <string>
#include <unordered_set>

namespace PHANTASM_API {
    struct Still;
}

namespace chim {
    // One shared instance; every method runs on the game thread, and answers from workers return as game tasks.
    class ItemDescriptions {
    public:
        // How often the player update looks at the crosshair.
        static constexpr std::chrono::milliseconds CHECK_INTERVAL{750};
        // The same item must be under the crosshair at this many checks in a row before it is asked about.
        static constexpr int DWELL_CHECKS = 2;
        // Pause after each item, and after a failure that gives no time of its own.
        static constexpr std::chrono::seconds PAUSE_AFTER{5};
        static constexpr std::chrono::seconds FAILURE_PAUSE{60};
        // An item still unanswered after this long is given up, and its late answers are dropped.
        static constexpr std::chrono::seconds GIVE_UP_AFTER{90};
        // Items asked about in one game start; past this, nothing more is asked until the next start.
        static constexpr std::size_t MAX_ASKED = 4096;
        // Size of the still in pixels; the server's vision connector gets it as a JPEG.
        static constexpr unsigned STILL_SIZE = 512;
        // The longest item name and game text sent, in bytes; the server keeps 128 and 4,000 characters.
        static constexpr std::size_t MAX_NAME_BYTES = 128;
        static constexpr std::size_t MAX_GAME_TEXT_BYTES = 4000;
        // Background items: how often carried and worn items are listed again, how many wait at most, and the radius
        // in game units and the number of nearby NPCs whose items are listed.
        static constexpr std::chrono::seconds SCAN_INTERVAL{60};
        static constexpr std::size_t MAX_WAITING = 32;
        static constexpr float SCAN_RADIUS = 1500.0f;
        static constexpr std::size_t MAX_SCANNED_ACTORS = 8;
        // Items one holder adds to a scan, so a full inventory never keeps nearby NPCs' items from being asked about.
        static constexpr std::size_t MAX_PER_HOLDER = 4;
        // Background items: the shortest time between two asks, the pause after one that drew a still, and the most
        // stills drawn in one game start.
        static constexpr std::chrono::seconds BACKGROUND_INTERVAL{5};
        static constexpr std::chrono::seconds BACKGROUND_STILL_PAUSE{60};
        static constexpr int MAX_BACKGROUND_STILLS = 30;

        static ItemDescriptions& get();

        // Game thread, every player update: at most once per CHECK_INTERVAL, asks about an item that stayed under the
        // crosshair, or else, now and then, about one item the player or a nearby NPC carries or wears.
        void onPlayerUpdate();

    private:
        using Clock = std::chrono::steady_clock;

        ItemDescriptions() = default;

        // Game thread: sends the question about argBase with its game text, if any, and whether a still can be drawn.
        // False when nothing was sent.
        bool ask(RE::TESBoundObject& argBase, bool argStills, bool argBackground);
        // Game thread: lists the carried and worn items of the player and nearby NPCs not yet asked about.
        void scanCarried();
        // Game thread: the server's answer to job argJob; draws the still when it is wanted.
        void onAnswer(std::uint64_t argJob, int argStatus, const nlohmann::json& argBody);
        // Game thread: asks Phantasm for the still of the wanted item.
        void drawStill(std::uint64_t argJob, const std::string& argPlugin, const std::string& argBaseid);
        // Game thread, Phantasm's callback; the pixels live only for this call.
        static void onStill(const PHANTASM_API::Still* argStill, void* argUser);
        // Game thread: job argJob ended; the next item may be asked about after argWait.
        void finish(std::uint64_t argJob, std::chrono::seconds argWait);

        // The item being asked about: job counts up so a late answer of an earlier one is dropped.
        std::uint64_t job = 0;
        bool busy = false;
        Clock::time_point busySince;
        RE::FormID base = 0;
        bool background = false;
        std::string plugin;
        std::string baseid;
        std::uint32_t stillRequest = 0;

        Clock::time_point nextCheck;
        Clock::time_point resumeAt;
        // The item under the crosshair at the last checks, and at how many checks in a row.
        RE::FormID watched = 0;
        int watchedChecks = 0;
        // Bases already asked about in this game start.
        std::unordered_set<RE::FormID> asked;
        // Background items: carried or worn bases still to ask about, when the next list and the next ask are due,
        // and the stills drawn for them in this game start.
        std::deque<RE::FormID> waiting;
        Clock::time_point nextScan;
        Clock::time_point nextBackground;
        int backgroundStills = 0;
    };
}
