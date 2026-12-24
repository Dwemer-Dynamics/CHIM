// WebSocket connection the CHIM server pushes messages through. One worker thread owns the
// connection: it connects, reads messages, and reconnects with a growing delay when the link drops.
// A second thread writes the messages the plugin sends back, such as answers to game calls.

#pragma once

#include <nlohmann/json.hpp>

#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <mutex>
#include <string>
#include <thread>

namespace httplib::ws {
    class WebSocketClient;
}

namespace chim {
    // Single shared WebSocket client. Received text frames are parsed as JSON and passed to the
    // message handler; everything runs on the socket thread, never on the game thread.
    class ServerSocket {
    public:
        static constexpr auto CONNECT_TIMEOUT = std::chrono::seconds(3);
        static constexpr auto WRITE_TIMEOUT = std::chrono::seconds(3);
        // How long one read waits before checking the connection again.
        static constexpr auto READ_POLL = std::chrono::seconds(1);
        static constexpr auto RETRY_INITIAL = std::chrono::seconds(1);
        static constexpr auto RETRY_MAX = std::chrono::seconds(30);
        static constexpr int MAX_MISSED_PONGS = 2;
        // Messages waiting to be written; further sends are refused instead of growing memory.
        static constexpr std::size_t MAX_QUEUED_SENDS = 64;

        // Called on the socket thread for each JSON message. Must return quickly and must not touch
        // game objects; use the SKSE task interface to reach the game thread.
        using MessageHandler = std::function<void(const nlohmann::json&)>;
        // Called on the socket thread each time a connection is established.
        using ConnectedHandler = std::function<void()>;
        // Called on the socket thread after each failed connection attempt (argWasOpen false) and
        // each time an open connection drops (argWasOpen true). Must return quickly.
        using DisconnectedHandler = std::function<void(bool argWasOpen, const std::string& argDetail)>;

        // Returns the shared client. It lives for the whole process and is never destroyed:
        // SKSE never unloads plugins, and joining a thread during DLL unload is unsafe.
        static ServerSocket& get();

        // Accepts ws://host[:port]/path or http://host[:port]/path (read as ws://, as when Apache
        // proxies the socket under a path) and starts the worker. Returns false, and logs why, when
        // the URL is invalid or the client already runs. Never waits on the network.
        bool start(const std::string& argUrl, MessageHandler argOnMessage, ConnectedHandler argOnConnected, DisconnectedHandler argOnDisconnected);

        // client_id from the server's welcome message on the current connection; empty while
        // disconnected or before the welcome arrives. Safe from any thread.
        std::string clientId() const;

        // Changes whenever the writer's socket is published or withdrawn.
        std::uint64_t connectionEpoch() const;

        // Runs argAction once, on the calling thread, only while argExpectedEpoch is a nonzero epoch whose
        // socket is still published, and returns its result; returns false without calling it otherwise.
        // The socket cannot be withdrawn or replaced until argAction returns. It holds the socket lock, so
        // it may wait for one write (WRITE_TIMEOUT) and must not be called from the game thread or a
        // socket callback. argAction must be short and must not send, touch the network or call this
        // class; any lock it takes must never be held while calling this class.
        bool withConnection(std::uint64_t argExpectedEpoch, const std::function<bool()>& argAction);

        // Queues argMessage to be written as one text frame and returns at once, so it is safe from
        // any thread, the game thread included. Returns false, and logs why, when the client is not
        // running or the queue is full. A message still queued when the link drops is discarded.
        // A nonzero epoch binds the frame to the socket that received its request.
        // The optional write check runs under the socket lock and must be lock-free and nonthrowing.
        bool send(nlohmann::json argMessage, std::uint64_t argExpectedEpoch = 0, std::function<bool()> argCanSend = {});

        // Ends the current wait between connection attempts, so a link that is down is tried again
        // at once (for example when the player opens the chat). Does nothing while connected.
        // Safe from any thread.
        void retryNow();

    private:
        ServerSocket() = default;

        // Worker loop: connect, read until the link fails, wait, and try again, for the whole process.
        void run();

        // Handles one text frame: logs it, keeps the welcome client_id and passes the JSON on.
        void onFrame(const std::string& argFrame);


        // Sets or clears the current client_id under the lock.
        void setClientId(const std::string& argClientId);

        // Sender loop: waits for queued messages and writes them on the current connection.
        void runSender();

        // Publishes the open connection to the sender, or withdraws it (nullptr) before it closes.
        void setOpenSocket(httplib::ws::WebSocketClient* argSocket);

        mutable std::mutex mutex;
        std::string         currentClientId;
        std::thread         worker;
        bool                running = false;
        // Written by start() before the worker exists, then only read by the worker.
        std::string         url;
        MessageHandler      onMessage;
        ConnectedHandler    onConnected;
        DisconnectedHandler onDisconnected;

        // Set by retryNow() and cleared by the worker, guarded by retryMutex.
        std::mutex              retryMutex;
        std::condition_variable retryWake;
        bool                    retryRequested = false;

        // Outgoing messages, guarded by sendQueueMutex and drained by the sender thread.
        std::mutex                 sendQueueMutex;
        std::condition_variable    sendQueueReady;
        struct QueuedSend {
            nlohmann::json message;
            std::uint64_t expectedEpoch = 0;
            std::function<bool()> canSend;
        };
        std::deque<QueuedSend> sendQueue;
        std::thread                sender;
        // The reader's open connection, guarded by socketMutex. The reader withdraws it under the
        // lock before destroying it, so the sender never writes to a closed client.
        std::mutex                    socketMutex;
        httplib::ws::WebSocketClient* openSocket = nullptr;
        std::atomic_uint64_t socketEpoch{0};
    };
}
