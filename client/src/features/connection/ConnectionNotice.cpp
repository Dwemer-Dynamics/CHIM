// ConnectionNotice implementation. See ConnectionNotice.h.

#include "features/connection/ConnectionNotice.h"
#include "skyrim/GameTask.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "features/connection/ServerHandshake.h"
#include "net/ServerSocket.h"
#include "features/plugins/PluginSync.h"
#include "net/NetworkSelfTest.h"
#include "ui/ChatView.h"

#include <string_view>
#include <system_error>
#include <thread>

namespace chim {
    namespace {
        // Never echo credentials, query strings, fragments or arbitrary path tokens into a screenshot.
        std::string displayAddress(std::string_view argUrl) {
            if (argUrl.empty()) {
                return "(empty)";
            }
            const auto scheme = argUrl.find("://");
            if (scheme == std::string_view::npos || (argUrl.substr(0, scheme) != "http" && argUrl.substr(0, scheme) != "ws" &&
                argUrl.substr(0, scheme) != "https" && argUrl.substr(0, scheme) != "wss")) {
                return "(invalid address hidden)";
            }
            auto rest = argUrl.substr(scheme + 3);
            const auto delimiter = rest.find_first_of("/?#");
            if (delimiter != std::string_view::npos && rest.find('@', delimiter) != std::string_view::npos) {
                return "(ambiguous address hidden)";
            }
            const auto suffix = rest.find_first_of("?#");
            rest = rest.substr(0, suffix);
            const auto slash = rest.find('/');
            auto host = rest.substr(0, slash);
            const auto user = host.rfind('@');
            if (user != std::string_view::npos) {
                host.remove_prefix(user + 1);
            }
            constexpr auto HOST_CHARS = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789.-_:[]";
            if (host.empty() || host.size() > 128 || host.find_first_not_of(HOST_CHARS) != std::string_view::npos) {
                return "(invalid or long address hidden)";
            }
            // Reject malformed user information that could otherwise look like a host and port.
            const auto bracket = host.find(']');
            if (host.starts_with('[')) {
                if (bracket == std::string_view::npos || host.substr(1, bracket - 1).find_first_not_of("0123456789abcdefABCDEF:.") != std::string_view::npos ||
                    (bracket + 1 < host.size() && host[bracket + 1] != ':')) {
                    return "(invalid address hidden)";
                }
            } else if (host.find_first_of("[]") != std::string_view::npos) {
                return "(invalid address hidden)";
            }
            const auto port = host.find(':', host.starts_with('[') ? bracket + 1 : 0);
            if (port != std::string_view::npos && (port == 0 || port + 1 == host.size() ||
                host.find_first_not_of("0123456789", port + 1) != std::string_view::npos)) {
                return "(invalid address hidden)";
            }
            std::string address(argUrl.substr(0, scheme + 3));
            address += host;
            if (slash != std::string_view::npos) {
                const auto path = rest.substr(slash);
                if (path == "/" || path == "/chim" || path == "/chim/" || path == "/ws" || path == "/chim/ws" ||
                    path == "/api/v1" || path == "/chim/api/v1") {
                    address += path;
                } else {
                    address += "/[redacted]";
                }
            }
            if (user != std::string_view::npos || suffix != std::string_view::npos) {
                address += " [redacted]";
            }
            return address;
        }
    }

    ConnectionNotice& ConnectionNotice::get() {
        // Heap allocated and never deleted, like the network clients that report to it.
        static auto* instance = new ConnectionNotice();
        return *instance;
    }

    void ConnectionNotice::onSocketConnected() {
        // An open socket also means the server process is up again, so a stale API failure is
        // cleared too; the next API request will report again if it still fails. The handshake
        // then asks this connection's server which build it runs, outside stateMutex.
        {
            std::lock_guard lock(stateMutex);
            socketDown = false;
            socketEverOpen = true;
            apiDown = false;
            gameNetworkBlocked = false;
            blockingHook.clear();
            updateLocked();
        }
        ServerHandshake::get().onSocketConnected();
    }

    void ConnectionNotice::onSocketDisconnected(bool argWasOpen, const std::string& argDetail) {
        // Repeated failed retries keep the state unchanged, so they show nothing new. The handshake
        // forgets the build of the connection that ended.
        ServerHandshake::get().onSocketDisconnected();
        std::lock_guard lock(stateMutex);
        if (!socketDown || !socketEverOpen) {
            socketDetail = argDetail;
        }
        socketDown = true;
        socketEverOpen = socketEverOpen || argWasOpen;
        if (!argWasOpen && NetworkSelfTest::isSilentWriteFailure(argDetail)) {
            startSelfTestLocked();
        }
        updateLocked();
    }

    void ConnectionNotice::onApiResult(const ApiResponse& argResponse, const std::string& argPath, std::optional<std::uint64_t> argProbeGeneration, bool argReceiptProbe) {
        // Called after every request; only a change of the answer can change what is shown. The
        // handshake hears every result first, outside stateMutex: a failure forgets the server
        // version even while the socket stays open, and the next reached request asks again.
        // A receipt probe from an older generation returns before either side changes. A reachable
        // probe's success does not: the server answered, so the notice can clear.
        const bool reachable = argResponse.connected;
        if (!ServerHandshake::get().onApiResult(reachable, argProbeGeneration, argReceiptProbe)) {
            return;
        }
        std::lock_guard lock(stateMutex);
        if (argPath == HEALTH_PATH) {
            healthAnsweredAt = {};
        }
        if (!reachable) {
            apiDetail = argResponse.status ? "HTTP " + std::to_string(argResponse.status) : argResponse.error;
            healthAnsweredAt = {};
            apiAnsweredAt = {};
        } else if (argResponse.status >= 200 && argResponse.status < 300) {
            apiAnsweredAt = std::chrono::steady_clock::now();
            if (argPath == HEALTH_PATH && argResponse.body.is_object() && argResponse.body.contains("status") &&
                argResponse.body["status"] == "ok") {
                healthAnsweredAt = apiAnsweredAt;
            }
            // The server answered from inside the game, so nothing is blocking it any more.
            if (gameNetworkBlocked) {
                gameNetworkBlocked = false;
                blockingHook.clear();
                updateLocked();
            }
        }
        // The transport counts a failed write as reached, so this check stands apart from apiDown.
        if (NetworkSelfTest::isSilentWriteFailure(argResponse.error)) {
            startSelfTestLocked();
        }
        if (apiDown == !reachable) {
            return;
        }
        apiDown = !reachable;
        updateLocked();
    }

    void ConnectionNotice::onSocketDisabled() {
        // Plugin load, before any game runs: the notice itself waits for the first loading screen.
        std::lock_guard lock(stateMutex);
        socketDisabled = true;
        updateLocked();
    }

    void ConnectionNotice::onApiDisabled() {
        // Same as onSocketDisabled() for the HTTP API.
        std::lock_guard lock(stateMutex);
        apiDisabled = true;
        updateLocked();
    }

    void ConnectionNotice::onGameStarted() {
        // Marks the reminder for onLoadingFinished(). When the loading screen already closed before
        // this message (it can for a new game), it is shown right away instead.
        auto*      ui = RE::UI::GetSingleton();
        const bool loading = ui && ui->IsMenuOpen(RE::LoadingMenu::MENU_NAME);
        {
            std::lock_guard lock(stateMutex);
            reminderDue = true;
        }
        if (!loading) {
            onLoadingFinished();
        }
    }

    void ConnectionNotice::onLoadingFinished() {
        // Loading screens also close at every door; only the first one after a game start reminds.
        std::lock_guard lock(stateMutex);
        hudReady = true;
        if (reminderDue && downReported) {
            showLocked(reasonLocked());
        }
        reminderDue = false;
    }

    void ConnectionNotice::checkNow() {
        // The known state answers at once; the socket retry and the health request refresh it. The
        // health answer goes through onApiResult() first (ApiClient's link handler), then here.
        {
            std::lock_guard lock(stateMutex);
            if (downReported) {
                showLocked(reasonLocked());
            }
        }
        spdlog::info("server_link_check");
        ServerSocket::get().retryNow();
        // The same answer refreshes the handshake, but only if no connect, disconnect or API failure
        // came between this request and its answer.
        const auto generation = ServerHandshake::get().connectionGeneration();
        ApiClient::get().get(HEALTH_PATH, [this, generation](const ApiResponse& argResponse) {
            ServerHandshake::get().onHealthAnswer(generation, argResponse);
            onHealthChecked();
        });
    }

    void ConnectionNotice::onHealthChecked() {
        // A server found down by this check was already shown by updateLocked(), or just before by
        // checkNow(); the repeat window keeps it to one notice.
        std::lock_guard lock(stateMutex);
        if (downReported) {
            showLocked(reasonLocked());
        }
    }

    std::string ConnectionNotice::blockedNotice() const {
        // The panel has room for one sentence; the full advice is in the warning dialog.
        std::lock_guard lock(stateMutex);
        return gameNetworkBlocked ? "A program inside Skyrim is blocking CHIM's connection. Quit game boosters, VPNs and overlays, then check again." :
            std::string();
    }

    void ConnectionNotice::startSelfTestLocked() {
        // The test blocks for up to a few seconds, so it never runs on the caller's thread. This
        // object lives for the whole process, so the detached thread may keep using it.
        const auto now = std::chrono::steady_clock::now();
        if (selfTestRunning || (selfTestAt != std::chrono::steady_clock::time_point{} && now - selfTestAt < SELF_TEST_INTERVAL)) {
            return;
        }
        selfTestRunning = true;
        selfTestAt = now;
        try {
            std::thread([this]() {
                const auto result = NetworkSelfTest::run();
                std::lock_guard lock(stateMutex);
                selfTestRunning = false;
                // A socket that opened meanwhile proves the network works, whatever the test saw.
                const bool blocked = result.blocked() && !(socketEverOpen && !socketDown);
                const bool changed = blocked != gameNetworkBlocked || result.hook != blockingHook;
                gameNetworkBlocked = blocked;
                blockingHook = blocked ? result.hook : std::string();
                if (!changed) {
                    return;
                }
                // An outage already reported keeps its downReported state, so name the new reason here.
                if (gameNetworkBlocked && downReported) {
                    spdlog::warn("server_link_down reason=\"{}\"", reasonLocked());
                    showLocked(reasonLocked());
                    return;
                }
                updateLocked();
            }).detach();
        } catch (const std::system_error& argError) {
            selfTestRunning = false;
            spdlog::error("network_self_test_skipped reason=thread_start_failed code={}", argError.code().value());
        }
    }

    void ConnectionNotice::updateLocked() {
        // downReported changes only here, so each outage gives exactly one "down" and one "restored".
        const bool down = socketDown || apiDown || socketDisabled || apiDisabled || gameNetworkBlocked;
        if (down && !downReported) {
            downReported = true;
            const auto reason = reasonLocked();
            spdlog::warn("server_link_down reason=\"{}\"", reason);
            showLocked(reason);
        } else if (!down && downReported) {
            downReported = false;
            spdlog::info("server_link_restored");
            showLocked(LINK_RESTORED);
        }
    }

    std::string ConnectionNotice::reasonLocked() const {
        // A configuration problem never fixes itself, so it is named before transient failures.
        if (socketDisabled || apiDisabled) {
            return LINK_DISABLED;
        }
        // Retrying or changing the address cannot help while the game itself blocks the connection.
        if (gameNetworkBlocked) {
            return GAME_NETWORK_BLOCKED;
        }
        if (socketDown) {
            return socketEverOpen ? SOCKET_LOST : SOCKET_UNREACHABLE;
        }
        return API_UNREACHABLE;
    }

    std::string ConnectionNotice::warningMessage() const {
        // Read the latest evidence together. A successful request is not necessarily a health check.
        const auto& config = Config::get();
        const auto addresses = "\nServer Address: " + displayAddress(config.apiUrl) + "\nLive Updates Address: " + displayAddress(config.socketUrl);
        std::lock_guard lock(stateMutex);
        if (!downReported) {
            return {};
        }
        const auto now = std::chrono::steady_clock::now();
        const bool recentHealth = healthAnsweredAt != std::chrono::steady_clock::time_point{} && now - healthAnsweredAt < std::chrono::seconds(30);
        const bool recentApi = apiAnsweredAt != std::chrono::steady_clock::time_point{} && now - apiAnsweredAt < std::chrono::seconds(30);
        const bool socketOpen = socketEverOpen && !socketDown && !socketDisabled;
        // The dialog title already names CHIM, so its lead line drops the "CHIM:" prefix that the
        // HUD and chat notices keep.
        std::string headline = reasonLocked();
        if (headline == SOCKET_UNREACHABLE) {
            headline = "Can't reach the CHIM server.";
        } else if (headline == SOCKET_LOST) {
            headline = "Lost connection to the CHIM server.";
        } else if (headline == API_UNREACHABLE) {
            headline = "The CHIM server is not answering.";
        } else if (headline == LINK_DISABLED) {
            headline = "The CHIM server address is not valid.";
        } else if (headline == GAME_NETWORK_BLOCKED) {
            headline = "A program inside Skyrim is blocking CHIM's connection.";
        }
        std::string message = headline + addresses;
        if (gameNetworkBlocked) {
            message += "\nIn-Game Connection Test: Failed";
            if (!blockingHook.empty()) {
                message += "\nBlocked By: " + blockingHook.substr(blockingHook.find(':') + 1);
            }
        }
        if (socketDown && !socketDetail.empty()) {
            message += "\nLive Updates: " + socketDetail;
        }
        if (apiDown && !apiDetail.empty()) {
            message += "\nServer: " + apiDetail;
        }
        if (socketDown && recentApi) {
            message += recentHealth ? "\nThe server health check passed in the last 30 seconds, but live updates failed." : "\nThe server answered in the last 30 seconds, but live updates failed.";
        } else if (apiDown && socketOpen) {
            message += "\nLive updates are connected, but the server did not answer.";
        }
        message += "\n\nLikely causes:";
        if (gameNetworkBlocked && !apiDisabled && !socketDisabled) {
            message += "\n• A pirated copy of Skyrim."
                "\n• A game booster or VPN that routes games. Quit it fully, including from the tray."
                "\n• An overlay or antivirus game protection. Turn it off for Skyrim to test."
                "\n• Changing the Server Address or firewall rules won't fix this.";
        } else if (apiDisabled || socketDisabled) {
            if (apiDisabled) {
                message += "\n• Check the Server Address in the CHIM menu. Use http:// and a valid host.";
            }
            if (socketDisabled) {
                message += "\n• Check the Live Updates Address in the CHIM menu. Use ws:// or http://.";
            }
            message += "\n• A blank Live Updates Address uses the Server Address plus /ws.\n• Restart the game after correcting the address.";
        } else if (socketDown && socketEverOpen) {
            message += recentApi ? "\n• Check the Live Updates Address port and proxy settings." :
                "\n• DwemerDistro may have stopped or restarted during a WSL restart or Compact Distro.";
            message += "\n• The network connection may have dropped.\n• CHIM will reconnect automatically.";
        } else if ((socketDown && recentApi) || (apiDown && socketOpen)) {
            message += "\n• Check the failing address and port in the CHIM menu."
                "\n• Check that the proxy forwards both HTTP and WebSocket traffic."
                "\n• Check firewall and antivirus rules for that port.";
        } else {
            message += "\n• In DwemerDistro, select Start Server and wait until it shows Server is Running."
                "\n• Check the Server Address in the CHIM menu, or ApiUrl in SKSE/Plugins/chim.ini (in MO2 it is in the Overwrite folder)."
                "\n  The default is http://127.0.0.1:8100/chim. Restart the game after editing chim.ini."
                "\n• Check firewall or antivirus rules. For a remote server use its network address instead of 127.0.0.1."
                "\n• If the CHIM server crashed, restart it in DwemerDistro.";
        }
        // Distro logs cannot show a block inside the game, so that warning ends with its causes.
        if (!gameNetworkBlocked) {
            message += "\n\nStill stuck? In DwemerDistro use LOGS > Generate Distro Debugging Logs.";
        }
        return message;
    }

    void ConnectionNotice::showLocked(const std::string& argText) {
        // The dialog and chat history both belong to the current game thread.
        if (!hudReady) {
            return;
        }
        const auto now = std::chrono::steady_clock::now();
        if (argText == lastShownText && now - lastShownAt < REPEAT_WINDOW) {
            return;
        }
        const auto* tasks = SKSE::GetTaskInterface();
        if (!tasks) {
            spdlog::error("server_link_notice_skipped reason=no_task_interface");
            return;
        }
        lastShownText = argText;
        lastShownAt = now;
        spdlog::info("server_link_notice text=\"{}\"", argText);
        // A notice still queued when its game ends is not written into the next game's Recent Context.
        GameTask::add(tasks, [this, argText, epoch = LoadEpoch::current()]() {
            if (epoch == LoadEpoch::current()) {
                if (argText == LINK_RESTORED) {
                    PluginSync::get().setConnectionWarning({});
                } else {
                    PluginSync::get().setConnectionWarning([this]() { return warningMessage(); });
                }
                ChatView::addLine({}, argText, "system");
            }
        });
    }
}
