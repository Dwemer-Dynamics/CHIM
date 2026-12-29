// Tells the player when the plugin cannot reach the CHIM server: the WebSocket fails to connect or
// drops, or HTTP API requests find the server down. The text is shown as an on-screen notice
// and as a system line in chat. Recovery goes to chat only. Changes are shown once: one
// notice when the link goes down and one when it is back. A reminder follows the loading screen of
// a new game or loaded save, and opening the chat checks the connection again and reports it.

#pragma once

#include "net/ApiClient.h"

#include <chrono>
#include <cstdint>
#include <mutex>
#include <optional>
#include <string>

namespace chim {
    // Shared link state for the socket and the API. The on* methods may be called from any thread
    // unless noted; notices are always shown from the game thread through the SKSE task interface.
    class ConnectionNotice {
    public:
        static constexpr auto SOCKET_UNREACHABLE = "CHIM: can't reach the server. Check ApiUrl (Server Address) in the CHIM menu.";
        static constexpr auto SOCKET_LOST = "CHIM: lost connection to the server.";
        static constexpr auto API_UNREACHABLE = "CHIM: the server is not answering. Check ApiUrl (Server Address) in the CHIM menu.";
        static constexpr auto LINK_DISABLED = "CHIM: server address is not valid. Check the CHIM menu.";
        static constexpr auto LINK_RESTORED = "CHIM: connected to the server again.";
        static constexpr auto GAME_NETWORK_BLOCKED = "CHIM: a program inside Skyrim is blocking CHIM's connection. Changing the server address won't help.";
        // Cheap server route used by checkNow() and ServerHandshake; it answers {"status":"ok"} and
        // the server's build fields without the database.
        static constexpr auto HEALTH_PATH = "/api/v1/health";
        // The same text is not shown again within this time, so a check that confirms a notice
        // just shown does not repeat it.
        static constexpr auto REPEAT_WINDOW = std::chrono::seconds(10);
        // A new silent write failure runs the in-game network test again only after this long, so a
        // retrying socket cannot run it back to back.
        static constexpr auto SELF_TEST_INTERVAL = std::chrono::seconds(60);

        // Returns the shared instance. It lives for the whole process.
        static ConnectionNotice& get();

        // Socket thread: a connection to the server opened.
        void onSocketConnected();

        // Socket thread: a connection attempt failed (argWasOpen false) or an open link dropped.
        void onSocketDisconnected(bool argWasOpen, const std::string& argDetail);

        // API worker: a queued request found the server up (true) or down (false). ServerHandshake
        // hears every result too, before the request's own callback runs. argProbeGeneration, when
        // set, is a health probe. argReceiptProbe is true only for a sealed-receipt probe. A receipt
        // probe whose generation is no longer current changes neither side. A reachable probe's
        // success can still clear an outage after another failure moved the generation.
        void onApiResult(const ApiResponse& argResponse, const std::string& argPath, std::optional<std::uint64_t> argProbeGeneration = std::nullopt, bool argReceiptProbe = false);

        // Plugin load: the socket client refused to start (bad URL in chim.ini), so that link stays
        // down for the whole session.
        void onSocketDisabled();

        // Plugin load: the API client refused to start; same handling as onSocketDisabled().
        void onApiDisabled();

        // Game thread: a new game started or a save loaded. The reminder waits for the loading
        // screen to close, because a notice sent behind it is never seen; with no loading screen
        // open it is shown at once.
        void onGameStarted();

        // Game thread: the loading menu closed. Notices are shown from the first one on, and an
        // outage still in progress after a game start is reported again, once.
        void onLoadingFinished();

        // Game thread: the player opened the chat. Reports a known outage at once, wakes the socket
        // so it retries now and asks the server's health route; the answer is reported if the
        // server turns out to be down, and is also given to ServerHandshake.
        void checkNow();

        // Short advice for the title-screen Connection panel when the in-game network test found a
        // block; empty otherwise.
        std::string blockedNotice() const;

    private:
        ConnectionNotice() = default;

        // API worker: the health check finished; onApiResult() already recorded its outcome.
        void onHealthChecked();

        // Starts the in-game network test on its own thread after a silent write failure, unless one
        // is running or ran within SELF_TEST_INTERVAL. stateMutex held.
        void startSelfTestLocked();

        // Shows the reason when the link just went down and the restored notice when every part is
        // back. Called with stateMutex held.
        void updateLocked();

        // Text that explains the current outage, the most specific reason first. stateMutex held.
        std::string reasonLocked() const;

        // Queues argText as an on-screen notice and chat line on the game thread. Does nothing before
        // the first loading screen closed, or when the same text was shown within REPEAT_WINDOW.
        // stateMutex held.
        void showLocked(const std::string& argText);

        // Snapshot only transport facts for the dialog. Chat and logs keep the original short text.
        std::string warningMessage() const;

        mutable std::mutex stateMutex;
        std::string socketDetail;
        std::string apiDetail;
        std::chrono::steady_clock::time_point healthAnsweredAt;
        std::chrono::steady_clock::time_point apiAnsweredAt;
        bool               socketDown = false;
        // True once any socket connection opened, so a later failure reads as "lost".
        bool               socketEverOpen = false;
        bool               socketDisabled = false;
        bool               apiDown = false;
        bool               apiDisabled = false;
        // The in-game network test found a block; cleared when the server is reached again.
        bool               gameNetworkBlocked = false;
        // "function:module.dll" the test found hooking Winsock; empty when it found none.
        std::string        blockingHook;
        bool               selfTestRunning = false;
        std::chrono::steady_clock::time_point selfTestAt;
        // True while a "down" notice is outstanding and no "restored" notice followed it yet.
        bool               downReported = false;
        // True from the first closed loading screen on: the HUD can show notices.
        bool               hudReady = false;
        // A game started and its loading screen has not closed yet.
        bool               reminderDue = false;
        std::string                           lastShownText;
        std::chrono::steady_clock::time_point lastShownAt;
    };
}
