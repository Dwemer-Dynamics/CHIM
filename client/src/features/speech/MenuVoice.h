// Speaks the player's vanilla dialogue-menu choice with the player's AI voice before the NPC answers.
//
// The dialogue menu tells the game which choice was clicked through its TopicClicked callback
// (GameDelegate.call("TopicClicked", [topicIndex]) in the vanilla, VR and common replacement menus).
// MenuVoice wraps DialogueMenu::Accept, where the menu registers that callback, and puts its own
// handler in front of the game's: the click is held while the player's line plays, then handed to
// the game's handler unchanged, so no dialoguemenu.swf replacement is needed.
//
// While a menu is open the visible choices are sent to the server (player-voice/menu-prefetch),
// which voices them in the background. A click asks for the clicked line (player-voice/menu-line)
// and plays it when ready; a line that is not ready within the server's cold wait is skipped and
// the NPC answers at once. Closing the menu stops the player's line, drops a held click and tells
// the server (player-voice/menu-cancel). Every setting lives on the server; the prefetch answer
// says whether the feature is on and how long the NPC waits.
#pragma once

#include <atomic>
#include <chrono>
#include <cstdint>
#include <memory>
#include <mutex>
#include <string>
#include <vector>

namespace chim {
    // Single shared dialogue-menu voice. Menu events and clicks arrive on the game/UI thread; server
    // answers arrive on the API worker; the click gate runs on its own short-lived thread.
    class MenuVoice {
    public:
        // Most choices sent in one prefetch, and the longest choice text in bytes (the server's limits).
        static constexpr std::size_t MAX_LINES = 12;
        static constexpr std::size_t MAX_LINE_BYTES = 300;
        // Longest time a click is ever held, whatever the line's length.
        static constexpr auto MAX_HOLD = std::chrono::seconds(15);
        // How far before the end of the player's line the NPC starts in the overlap mode.
        static constexpr auto OVERLAP = std::chrono::milliseconds(250);

        // Returns the shared instance; it lives for the whole process.
        static MenuVoice& get();

        // Plugin load, before any menu exists: wraps DialogueMenu::Accept on the verified runtime only.
        // Without the wrap the feature stays off and the menu works as before.
        void install();

        // Game thread: the dialogue menu opened (a new conversation) or closed.
        void onMenuOpened();
        void onMenuClosed();

        // Any thread: an actor finished a dialogue line, after which the menu may show new choices.
        void onTopicEnded();

    private:
        // The server's answer to the last prefetch of the current menu.
        struct Settings {
            bool        enabled = false;
            std::string wait = "finish";
            int         coldWaitMs = 1500;
        };

        // A clicked choice whose TopicClicked call is held back while the player's line plays.
        struct HeldClick;

        MenuVoice() = default;

        // Game thread: reads the visible choices and sends them to the server when they changed.
        void sendPrefetch();
        // Runs sendPrefetch on the game thread after argDelay, while the same menu is still open.
        void schedulePrefetch(std::chrono::milliseconds argDelay);

        // UI thread: the wrapped TopicClicked and SkipText callbacks.
        static void topicClicked(const RE::FxDelegateArgs& argArgs);
        static void skipText(const RE::FxDelegateArgs& argArgs);
        // Decides whether a click is held, and starts its gate when it is. False passes the click on.
        bool holdClick(const RE::FxDelegateArgs& argArgs);
        // Gate thread: asks for the clicked line, plays it and releases the click at the right moment.
        void runGate(std::shared_ptr<HeldClick> argClick);
        // Any thread: hands the held click to the game's own handler on the UI thread, once.
        void release(std::shared_ptr<HeldClick> argClick, const char* argReason);

        // Any thread: drops a held click and stops its line, so nothing of it reaches the game.
        void dropHeldClick(const char* argReason);

        std::mutex                   mutex;
        Settings                     settings;
        std::string                  chainId;
        std::uint64_t                menuEpoch = 0;
        std::uint64_t                menuGeneration = 0;
        std::string                  lastPrefetch;
        std::shared_ptr<HeldClick>   heldClick;
        std::atomic<std::uint64_t>   clickGeneration{0};
        std::atomic_bool             installed{false};
    };
}
