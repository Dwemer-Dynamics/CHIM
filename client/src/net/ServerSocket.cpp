// ServerSocket implementation on cpp-httplib's WebSocket client. No TLS backend is compiled in,
// so only plain ws:// (or http:// read as ws://) is supported.

#include "net/ServerSocket.h"

#include "core/Log.h"

#include <httplib.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <string_view>
#include <utility>

namespace chim {
    ServerSocket& ServerSocket::get() {
        // Heap allocated and never deleted, so no destructor joins the worker at process exit.
        static auto* instance = new ServerSocket();
        return *instance;
    }

    bool ServerSocket::start(const std::string& argUrl, MessageHandler argOnMessage, ConnectedHandler argOnConnected, DisconnectedHandler argOnDisconnected) {
        // Apache publishes the socket under an http:// address; the upgrade itself is the same, so
        // only the scheme is rewritten. Secure schemes are refused because TLS is not built in.
        constexpr std::string_view httpScheme = "http://";
        constexpr std::string_view wsScheme = "ws://";
        std::string socketUrl = argUrl;
        if (socketUrl.rfind(httpScheme, 0) == 0) {
            socketUrl = std::string(wsScheme) + socketUrl.substr(httpScheme.size());
        }
        bool valid = socketUrl.rfind(wsScheme, 0) == 0;
        if (valid) {
            // Constructing the client only parses the URL; it throws for unsupported forms.
            try {
                valid = httplib::ws::WebSocketClient(socketUrl).is_valid();
            } catch (const std::exception&) {
                valid = false;
            }
        }
        if (!valid) {
            spdlog::error("socket_disabled reason=socket_url_must_be_plain_ws_or_http transport={}", Log::transport(argUrl));
            return false;
        }

        std::lock_guard lock(mutex);
        if (running) {
            spdlog::warn("socket_start_ignored reason=already_running");
            return false;
        }
        url = socketUrl;
        onMessage = std::move(argOnMessage);
        onConnected = std::move(argOnConnected);
        onDisconnected = std::move(argOnDisconnected);
        try {
            worker = std::thread(&ServerSocket::run, this);
            sender = std::thread(&ServerSocket::runSender, this);
        } catch (const std::system_error& argError) {
            // The reader may already run; it is left alone, and sends stay refused.
            spdlog::error("socket_disabled reason=thread_start_failed code={}", argError.code().value());
            return false;
        }
        running = true;
        spdlog::info("socket_started transport={}", Log::transport(url));
        return true;
    }

    std::string ServerSocket::clientId() const {
        // Copied under the lock, so callers never see a half-written value.
        std::lock_guard lock(mutex);
        return currentClientId;
    }

    void ServerSocket::run() {
        // The WebSocketClient lives only on this thread, so there is exactly one reader. After a
        // failure the delay doubles up to RETRY_MAX, and resets once a connection succeeds. Every way
        // out of an attempt, failed connect or dropped link, is reported to onDisconnected.
        auto     retryDelay = std::chrono::duration_cast<std::chrono::milliseconds>(RETRY_INITIAL);
        unsigned attempt = 0;
        while (true) {
            bool wasOpen = false;
            std::string detail;
            try {
                httplib::ws::WebSocketClient socket(url);
                socket.set_connection_timeout(CONNECT_TIMEOUT);
                socket.set_write_timeout(WRITE_TIMEOUT);
                // The read timeout also bounds the HTTP upgrade, so it stays at the connect bound
                // until the socket is open.
                socket.set_read_timeout(CONNECT_TIMEOUT);
                socket.set_websocket_max_missed_pongs(MAX_MISSED_PONGS);

                ++attempt;
                const auto result = socket.connect();
                if (!result) {
                    // Only the transport's fixed error text or numeric status is safe to display.
                    detail = result.status() > 0 ? "HTTP " + std::to_string(result.status()) : httplib::to_string(result.error());
                    spdlog::warn("socket_connect_failed attempt={} error={} http_status={}", attempt, httplib::to_string(result.error()), result.status());
                } else {
                    spdlog::info("socket_connected attempt={}", attempt);
                    wasOpen = true;
                    retryDelay = RETRY_INITIAL;
                    attempt = 0;
                    socket.set_read_timeout(READ_POLL);
                    // Withdrawn again on every way out of this block, before the client is destroyed.
                    setOpenSocket(&socket);
                    struct OpenSocketGuard {
                        ServerSocket& owner;
                        ~OpenSocketGuard() { owner.setOpenSocket(nullptr); }
                    } openSocketGuard{*this};
                    if (onConnected) {
                        onConnected();
                    }

                    std::string frame;
                    bool        open = true;
                    while (open) {
                        switch (socket.read(frame)) {
                            case httplib::ws::Text:
                                onFrame(frame);
                                break;
                            case httplib::ws::Binary:
                                spdlog::warn("socket_binary_ignored bytes={}", frame.size());
                                break;
                            case httplib::ws::Timeout:
                                // Nothing arrived in this poll; the connection is still open.
                                break;
                            case httplib::ws::Fail:
                            default:
                                open = false;
                                break;
                        }
                    }
                    setClientId({});
                    const auto code = socket.close_status();
                    detail = code == httplib::ws::CloseStatus::Abnormal ? "Closed without a close frame" :
                        code == httplib::ws::CloseStatus::NoStatus ? "Closed without a status code" :
                        "Closed with code " + std::to_string(static_cast<unsigned>(code));
                    spdlog::warn("socket_disconnected");
                }
            } catch (const std::exception& argError) {
                setClientId({});
                spdlog::error("socket_worker_error error={}", argError.what());
            }
            if (onDisconnected) {
                try {
                    onDisconnected(wasOpen, detail);
                } catch (const std::exception& argError) {
                    spdlog::error("socket_disconnect_handler_failed error={}", argError.what());
                }
            }

            spdlog::info("socket_retry_wait delay_ms={}", retryDelay.count());
            {
                // retryNow() cuts the wait short; a request made while connected is dropped here.
                std::unique_lock lock(retryMutex);
                retryRequested = false;
                if (retryWake.wait_for(lock, retryDelay, [this]() { return retryRequested; })) {
                    spdlog::info("socket_retry_requested");
                }
                retryRequested = false;
            }
            retryDelay = (std::min)(retryDelay * 2, std::chrono::duration_cast<std::chrono::milliseconds>(RETRY_MAX));
        }
    }

    void ServerSocket::onFrame(const std::string& argFrame) {
        // Frames that are not JSON are logged and dropped. A handler that throws is logged and does
        // not end the connection.
        const auto message = nlohmann::json::parse(argFrame, nullptr, false);
        const bool textType = message.is_object() && message.contains("type") && message["type"].is_string();
        const auto type = textType ? message["type"].get<std::string>() : std::string();
        spdlog::info("socket_received bytes={} type={} {}", argFrame.size(), Log::shown(type), Log::correlation(message).format());
        if (message.is_discarded() || !message.is_object()) {
            spdlog::warn("socket_frame_ignored reason=not_a_json_object");
            return;
        }
        if (type == "welcome") {
            const auto id = message.contains("client_id") && message["client_id"].is_string() ? message["client_id"].get<std::string>() : std::string();
            setClientId(id);
            spdlog::info("socket_welcome client_id={}", Log::shown(id));
        }
        if (onMessage) {
            try {
                onMessage(message);
            } catch (const std::exception& argError) {
                spdlog::error("socket_handler_failed error={}", argError.what());
            }
        }
    }

    void ServerSocket::setClientId(const std::string& argClientId) {
        // The only writer of currentClientId; readers use clientId().
        std::lock_guard lock(mutex);
        currentClientId = argClientId;
    }

    std::uint64_t ServerSocket::connectionEpoch() const {
        // A copied epoch does not keep the connection alive. The sender checks it at the write.
        return socketEpoch.load();
    }

    bool ServerSocket::withConnection(std::uint64_t argExpectedEpoch, const std::function<bool()>& argAction) {
        // setOpenSocket() changes the epoch only under socketMutex, so holding it orders argAction
        // against every withdrawal and replacement.
        std::lock_guard lock(socketMutex);
        if (argExpectedEpoch == 0 || !openSocket || socketEpoch.load() != argExpectedEpoch) {
            return false;
        }
        return argAction();
    }

    bool ServerSocket::send(nlohmann::json argMessage, std::uint64_t argExpectedEpoch, std::function<bool()> argCanSend) {
        // Only the queue is touched here; serializing and writing happen on the sender thread.
        {
            std::lock_guard lock(mutex);
            if (!running) {
                spdlog::warn("socket_send_refused reason=not_running");
                return false;
            }
        }
        {
            std::lock_guard lock(sendQueueMutex);
            if (sendQueue.size() >= MAX_QUEUED_SENDS) {
                spdlog::warn("socket_send_refused reason=queue_full queued={}", sendQueue.size());
                return false;
            }
            sendQueue.push_back({std::move(argMessage), argExpectedEpoch, std::move(argCanSend)});
        }
        sendQueueReady.notify_one();
        return true;
    }

    void ServerSocket::retryNow() {
        // Only wakes the worker; the attempt itself runs on the socket thread.
        {
            std::lock_guard lock(retryMutex);
            retryRequested = true;
        }
        retryWake.notify_one();
    }

    void ServerSocket::runSender() {
        // One message at a time, in order. A write blocks for at most WRITE_TIMEOUT, and only this
        // thread waits for it. Without a connection the message is dropped: the server forgot the
        // calls of a closed connection anyway.
        while (true) {
            QueuedSend queued;
            {
                std::unique_lock lock(sendQueueMutex);
                sendQueueReady.wait(lock, [this]() { return !sendQueue.empty(); });
                queued = std::move(sendQueue.front());
                sendQueue.pop_front();
            }
            const auto& message = queued.message;
            const auto type = Log::shown(message.is_object() ? message.value("type", std::string()) : std::string());
            const auto ids = Log::correlation(message).format();
            std::string frame;
            try {
                frame = message.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            } catch (const std::exception& argError) {
                spdlog::error("socket_send_failed reason=serialize type={} error={} {}", type, argError.what(), ids);
                continue;
            }

            std::lock_guard lock(socketMutex);
            if (!openSocket) {
                spdlog::warn("socket_send_dropped reason=disconnected type={} bytes={} {}", type, frame.size(), ids);
            } else if (queued.expectedEpoch && queued.expectedEpoch != socketEpoch.load()) {
                spdlog::info("socket_send_dropped reason=connection_changed type={} bytes={} {}", type, frame.size(), ids);
            } else if (queued.canSend && !queued.canSend()) {
                spdlog::info("socket_send_dropped reason=stale_response type={} bytes={} {}", type, frame.size(), ids);
            } else if (!openSocket->send(frame)) {
                spdlog::warn("socket_send_failed reason=write type={} bytes={} {}", type, frame.size(), ids);
            } else {
                spdlog::info("socket_sent type={} bytes={} {}", type, frame.size(), ids);
            }
        }
    }

    void ServerSocket::setOpenSocket(httplib::ws::WebSocketClient* argSocket) {
        // Taking socketMutex also waits for a write in progress to finish before the reader closes.
        std::lock_guard lock(socketMutex);
        ++socketEpoch;
        openSocket = argSocket;
    }
}
