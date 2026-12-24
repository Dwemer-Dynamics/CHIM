// Speaks game dialogue lines that have no voice file with the speaking NPC's own CHIM voice.
//
// Mods often ship dialogue as text only: the game shows a subtitle and the NPC's mouth stays still.
// Each response of a game line carries the voice file path the game built for its speaker
// (DialogueResponse::voice); a line is silent when no such file exists, loose or in an archive
// (.fuz, .xwm or .wav), and it has no sound descriptor. Only silent lines are ever sent, so a voiced
// line is never voiced twice.
//
// In the dialogue menu the NPC replies of the visible choices are known before a choice is clicked,
// so the silent ones are sent to the server (npc-voice/silent-prefetch) and made in the background
// while the player reads. When a line begins (TESTopicInfoEvent) the plugin asks for it
// (npc-voice/silent-line) and plays it through SpeakerManager as the NPC's line, with lip sync and no
// subtitle of its own (the game shows the line's subtitle). A line not ready within the server's cold
// wait stays silent. With the server's scope "menu_and_scenes", silent lines said outside the menu
// (scenes, greetings) are voiced too, but only when their audio is ready in time.
//
// While a voiced menu reply plays, MenuVoice holds the player's next choice (the server's
// hold_next_choice) so the two lines never overlap. A skip, a new line from the same NPC, the menu
// closing or a load stops the voiced line. Every setting lives on the server.
#pragma once

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <cstdint>
#include <memory>
#include <mutex>
#include <string>
#include <vector>

namespace chim {
    class SilentLineVoice {
    public:
        // Most lines sent in one prefetch, and the longest line in bytes (the server's limits).
        static constexpr std::size_t MAX_LINES = 12;
        static constexpr std::size_t MAX_LINE_BYTES = 500;
        // Longest time a voiced reply may hold the player's next choice.
        static constexpr auto MAX_CHOICE_HOLD = std::chrono::seconds(15);

        static SilentLineVoice& get();

        // Game thread: the dialogue menu opened (a new conversation) or closed.
        void onMenuOpened();
        void onMenuClosed();

        // Any thread: an actor began or finished a dialogue line (TESTopicInfoEvent).
        void onTopicInfo(RE::FormID argSpeakerId, RE::FormID argInfoId, bool argEnded);

        // UI thread: the player skipped the line being said in the menu; its voice stops too.
        void onSkipText();

        // Any thread: a game was loaded or started; every voiced line stops.
        void onLoadStarted();

        // Any thread: true while a menu reply this class voiced is still playing and the server asked to
        // hold the next choice until it ends.
        bool holdsNextChoice() const;

    private:
        // The server's answer to the last prefetch or line lookup.
        struct Settings {
            bool        known = false;
            bool        enabled = false;
            bool        scenes = false;
            int         coldWaitMs = 1500;
            bool        holdNextChoice = true;
        };

        // A line being voiced, kept so a newer line of the same speaker, a skip or a close stops it.
        struct Active {
            RE::FormID                         speakerId = 0;
            RE::FormID                         infoId = 0;
            bool                               menu = false;
            std::chrono::steady_clock::time_point began;
            std::shared_ptr<std::atomic_bool>  alive;
        };

        SilentLineVoice() = default;

        // Runs scanMenu on the game thread after argDelay, while the same menu is still open.
        void scheduleScan(std::chrono::milliseconds argDelay);
        // Game thread: sends the silent NPC replies of the visible choices when they changed.
        void scanMenu();
        // Game thread: a line began; collects its silent responses and starts voicing them.
        void begin(RE::FormID argSpeakerId, RE::FormID argInfoId);
        // Worker thread: asks for each line until it is ready or the cold wait ran out, then plays it.
        void voice(RE::FormID argSpeakerId, RE::FormID argListenerId, std::vector<std::string> argTexts, bool argMenu,
            std::uint64_t argEpoch, std::string argChain, std::shared_ptr<std::atomic_bool> argAlive);
        // Any thread: stores the settings an answer carries.
        void storeSettings(const nlohmann::json& argAnswer);
        // Any thread: stops voiced lines; argMenuOnly keeps lines said outside the menu.
        void stopActive(bool argMenuOnly, const char* argReason);

        mutable std::mutex mutex;
        Settings           settings;
        std::chrono::steady_clock::time_point settingsReadAt;
        std::string        chainId;
        std::uint64_t      menuEpoch = 0;
        std::uint64_t      menuGeneration = 0;
        std::string        lastPrefetch;
        std::vector<Active> active;
        // Menu replies queued or playing; the next choice is held while this is above 0.
        std::atomic<int> menuLinesPlaying{0};
    };
}
