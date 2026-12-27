// HTTP client for the CHIM server API. Requests are queued and sent in order by one worker
// thread, so callers on the game thread never wait for the network.

#pragma once

#include <chrono>
#include <nlohmann/json.hpp>

#include <condition_variable>
#include <cstddef>
#include <cstdint>
#include <deque>
#include <functional>
#include <mutex>
#include <optional>
#include <stop_token>
#include <string>
#include <string_view>
#include <thread>
#include <utility>
#include <vector>

namespace httplib {
    class Client;
}

namespace chim {
    // Outcome of one request. status is 0 when no HTTP answer arrived (connection or timeout
    // failure); body is null when the answer was not JSON.
    struct ApiResponse {
        int            status = 0;
        nlohmann::json body;
        std::string    error;
        // False when the server is down: the connection was refused or timed out, it was closed
        // before the read timeout ran out, or a proxy answered 502/503/504 because the backend is
        // gone. An answer that is only slow (hits the read timeout) still counts as reached.
        bool           connected = false;
        // True when the request was withdrawn before it was sent, because the game it belonged to
        // was replaced (see LoadEpoch). Nothing reached the server; status is 0 and the link
        // handler is not told.
        bool           withdrawn = false;
        // The answer's ETag header as sent, quotes included; empty when it had none.
        std::string    etag;
    };

    // Single shared client. Requests are sent strictly in the order they were queued, which lets a
    // caller rely on an earlier request (such as the plugin manifest) reaching the server first.
    class ApiClient {
    public:
        // Upper bound on waiting requests, enough for every NPC of a crowded city at once; further posts
        // are refused and logged instead of growing memory.
        static constexpr std::size_t MAX_QUEUED_REQUESTS = 256;
        static constexpr int CONNECT_TIMEOUT_SECONDS = 3;
        static constexpr int READ_TIMEOUT_SECONDS = 10;
        // The worker does not reuse a connection idle for this long. Keep it well under the server's
        // keep-alive time, which is 5 s in Apache by default.
        static constexpr auto MAX_IDLE_CONNECTION = std::chrono::seconds(3);
        // postWav(): whole-request limit (longer than the server's 20 s provider limit) and the largest answer read.
        static constexpr int         UPLOAD_TIMEOUT_SECONDS = 30;
        static constexpr std::size_t MAX_UPLOAD_ANSWER_BYTES = 64 * 1024;

        // Called on the worker thread once the request finished. It must not touch game objects;
        // use the SKSE task interface to get back to the game thread.
        using Callback = std::function<void(const ApiResponse&)>;
        // Called on the worker thread after each request with its result and route. Must
        // return quickly.
        using LinkHandler = std::function<void(const ApiResponse&, const std::string&)>;
        // Called on the worker right before a queued POST body is written, to remove a field that is
        // no longer allowed. It must not touch game objects; if it throws, the request is withdrawn.
        using PrepareBody = std::function<void(nlohmann::json& argBody)>;
        // Extra request headers for postWav(), as name and value pairs.
        using Headers = std::vector<std::pair<std::string, std::string>>;

        // One NPC take. The capture worker only copies PCM. Destruction cancels and joins the upload.
        class SpeechStream {
        public:
            void append(std::string_view argSamples, const Headers& argHeaders);
            ApiResponse finish(std::stop_token argStop);

        private:
            void run(std::stop_token argStop, Headers argHeaders);
            std::mutex                  mutex;
            std::condition_variable_any ready;
            std::string                 pending;
            bool                        released = false;
            bool                        heard = false;
            bool                        attempted = false;
            ApiResponse                 answer;
            std::jthread                worker;  // Destroyed before the state its stop callback uses.
        };

        // Returns the shared client. It lives for the whole process and is never destroyed:
        // SKSE never unloads plugins, and joining a thread during DLL unload is unsafe.
        static ApiClient& get();

        // Validates argBaseUrl (http://host[:port][/path], a trailing /api/v1 is accepted) and starts
        // the worker. argOnLink, when set, learns whether each queued request reached the server.
        // Returns false, and logs why, when the URL is invalid or the client already runs.
        bool start(const std::string& argBaseUrl, LinkHandler argOnLink = nullptr);

        // Queues a JSON POST to argPath, which starts with "/api/v1/". Safe from any thread. Returns
        // false when the client is not running or the queue is full; argCallback is then not called.
        // A non-zero argOriginEpoch ties the request to that LoadEpoch: if a newer epoch starts
        // before the worker takes it, it is withdrawn instead of sent (ApiResponse::withdrawn).
        // argPrepareBody, when set, runs after those checks and immediately before the body is sent.
        bool post(const std::string& argPath, nlohmann::json argBody, Callback argCallback = nullptr, std::uint64_t argOriginEpoch = 0, std::function<bool()> argCanSend = {},
            PrepareBody argPrepareBody = {});

        // Queue a forced profile refresh for the wheel's character and loaded game.
        bool refreshNpcProfile(std::int64_t argCharacter, const std::string& argPlaythrough, const std::string& argSession,
            std::uint64_t argOriginEpoch, Callback argCallback);

        // The in-game Plugins window's calls (server/api/v1/plugins.php). Each is queued like get() and is never
        // withdrawn by a new load. The writes carry X-Chim-Request: plugins with an Origin of the configured server
        // address, so they pass SameOriginRequest from any machine. argId must be a plugin id
        // (^[a-z][a-z0-9]*(-[a-z0-9]+)*$, at most 64 bytes); another id is refused and logged, and argCallback is then
        // not called.
        // GET /api/v1/plugins?fields=summary: every installed plugin, without README, tables or settings.
        bool getPluginSummaries(Callback argCallback);
        // GET /api/v1/plugins/<id>/settings?for=game: the plugin's settings form, without "ingame": false settings.
        bool getPluginSettings(const std::string& argId, Callback argCallback);
        // PATCH /api/v1/plugins/<id>/settings?for=game with only the changed names; null resets one to its default
        // (clears a secret). The body may hold a typed secret, so its ids are never logged.
        bool patchPluginSettings(const std::string& argId, nlohmann::json argChanges, Callback argCallback);
        // POST /api/v1/plugins/<id>/enable, or /disable when argEnabled is false.
        bool setPluginEnabled(const std::string& argId, bool argEnabled, Callback argCallback);

        // Queues a settings update with the same load and send admission checks as POST.
        bool patch(const std::string& argPath, nlohmann::json argBody, Callback argCallback,
            std::uint64_t argOriginEpoch, std::function<bool()> argCanSend);

        // Queues a JSON PUT, which replaces a record, with the same load and send admission checks as POST.
        bool put(const std::string& argPath, nlohmann::json argBody, Callback argCallback,
            std::uint64_t argOriginEpoch, std::function<bool()> argCanSend);

        // Queues a DELETE of argPath without a body, with the same load and send admission checks as POST.
        bool del(const std::string& argPath, Callback argCallback, std::uint64_t argOriginEpoch, std::function<bool()> argCanSend);

        // Queues a GET of argPath, in order with the POSTs, and passes the JSON answer to argCallback.
        // Same return value and argOriginEpoch as post(). argLink, when set, is told instead of the
        // process link handler, so one request can refuse to change shared connection state.
        // argHeaders are sent with this GET only (such as If-None-Match), short and without line breaks.
        bool get(const std::string& argPath, Callback argCallback, std::uint64_t argOriginEpoch = 0, LinkHandler argLink = {}, Headers argHeaders = {});

        // Game thread, right after a new LoadEpoch started: withdraws every queued request of an
        // older epoch, so none of them is sent. Their callbacks run on the worker with withdrawn set.
        // A request the worker already took is on the wire and cannot be recalled.
        void withdrawStale();

        // Downloads argPath (relative to the API base, such as "/cache/audio/x.wav") and returns its
        // bytes, or nothing when the request fails or answers anything but 200. Blocks for up to the
        // timeouts, so call it from a worker thread, never the game thread. It does not use the
        // request queue: a download never delays or reorders the queued POSTs.
        std::optional<std::string> fetch(const std::string& argPath) const;

        // Uploads argWav as an audio/wav POST to argPath and returns the JSON answer. Like fetch(), it
        // blocks (up to UPLOAD_TIMEOUT_SECONDS), so call it from a worker thread, and it does not use
        // the request queue or tell the link handler. argStop cancels it from any thread without
        // waiting: before the body is sent the upload is abandoned, after it the connection is closed.
        // ApiResponse::connected is filled as for queued requests; a cancelled upload answers status 0
        // with error "cancelled" and connected false, which says nothing about the server.
        // argHeaders are sent with the upload exactly as given and never logged; the caller keeps
        // them short and free of line breaks. Without them the request is the same as before.
        ApiResponse postWav(const std::string& argPath, const std::string& argWav, std::stop_token argStop, const Headers& argHeaders = {}) const;

        // Uploads one bounded image without delaying queued game events.
        ApiResponse postJpeg(const std::string& argPath, const std::string& argImage, std::stop_token argStop, const Headers& argHeaders) const;

        // One bounded upload keeps both NPC pictures under the same subject and refresh decision.
        ApiResponse postPortraitPair(const std::string& argHead, const std::string& argBody, std::stop_token argStop, Headers argHeaders) const;

        // Sends a short JSON request independently of the ordered dialogue queue.
        ApiResponse postSpeechTarget(const std::string& argBody, std::stop_token argStop) const;

        // Sends one voice sample (POST /api/v1/tts/voice-sample) outside the ordered queue, so dialogue
        // never waits while the server converts it. Blocks up to VOICE_SAMPLE_TIMEOUT_SECONDS; call it
        // from a worker thread. argStop cancels it as for postWav().
        ApiResponse postVoiceSample(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int VOICE_SAMPLE_TIMEOUT_SECONDS = 30;

        // Sends a vanilla quest decision request (POST /api/v1/quests/vanilla-decide) outside the ordered
        // queue, because the server may wait seconds for its decision model. Blocks up to 8 s; call it
        // from a worker thread. argStop cancels it as for postWav().
        ApiResponse postVanillaDecision(const std::string& argBody, std::stop_token argStop) const;

        // Reports a dispatched vanilla quest run (POST /api/v1/quests/vanilla-ran) outside the ordered queue,
        // so the server's hourly run cap counts it. Blocks up to 5 s; call it from a worker thread.
        ApiResponse postVanillaRan(const std::string& argBody, std::stop_token argStop) const;

        // Sends the chat's Hypnosis or its Undo (POST /api/v1/npc/hypnosis) outside the ordered queue, because
        // the server waits for a model to rewrite the profile (chim bounds that call at 90 s, under this timeout).
        // Blocks up to HYPNOSIS_TIMEOUT_SECONDS; call it
        // from a worker thread. argStop cancels it as for postWav().
        ApiResponse postHypnosis(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int HYPNOSIS_TIMEOUT_SECONDS = 120;

        // One manual narrator update outside the ordered queue. Call on a worker thread.
        ApiResponse postNarratorProfile(const std::string& argBody, std::stop_token argStop) const;

        // The wheel previews or submits a requested diary off the ordered gameplay queue.
        ApiResponse postDiary(bool argSubmit, const std::string& argBody, std::stop_token argStop) const;

        // Reads one bounded WAV section outside the gameplay queue. Only a successful answer sets argAudio.
        ApiResponse postDiaryAudio(const std::string& argBody, std::stop_token argStop, std::string& argAudio, bool& argMore) const;

        // One cancellable model call for an unsaved draft. Only use from a worker.
        ApiResponse postCharacterDraft(const std::string& argBody, std::stop_token argStop) const;

        // Sends one free-text Interact plan request (POST /api/v1/interact/plan) outside the ordered queue, because
        // the server waits for its planner model. Blocks up to INTERACT_PLAN_TIMEOUT_SECONDS; call it from a worker
        // thread. argStop cancels it as for postWav().
        ApiResponse postInteractPlan(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int INTERACT_PLAN_TIMEOUT_SECONDS = 60;

        // Sends one plugin ask (POST /api/v1/plugins/ask, CHIM_API.Ask) outside the ordered queue, because the server
        // waits for a model (a chat call is bounded at 120 s there). Blocks up to PLUGIN_ASK_TIMEOUT_SECONDS; call it
        // from a worker thread. argStop cancels it as for postWav().
        ApiResponse postPluginAsk(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int PLUGIN_ASK_TIMEOUT_SECONDS = 130;

        // Sends one chunk of a plugin file (PUT, application/octet-stream) outside the ordered queue, so
        // dialogue never waits behind an upload. Blocks up to PLUGIN_CHUNK_TIMEOUT_SECONDS; call it from a
        // worker thread. argStop cancels it as for postWav().
        ApiResponse putPluginChunk(const std::string& argPath, const std::string& argBytes, std::stop_token argStop) const;
        static constexpr int PLUGIN_CHUNK_TIMEOUT_SECONDS = 60;

        // Asks the server to install an uploaded plugin (POST without a body) outside the ordered queue. The
        // server runs migrations inside this request, so it blocks up to PLUGIN_INSTALL_TIMEOUT_SECONDS.
        ApiResponse postPluginInstall(const std::string& argPath, std::stop_token argStop) const;
        static constexpr int PLUGIN_INSTALL_TIMEOUT_SECONDS = 120;

        // Reports one plugin problem the game found after the sync (POST /api/v1/plugins/sync/problem)
        // outside the ordered queue. Sent once, never retried. Blocks up to PLUGIN_PROBLEM_TIMEOUT_SECONDS.
        ApiResponse postPluginProblem(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int PLUGIN_PROBLEM_TIMEOUT_SECONDS = 10;

        // Sends the Background Life navmesh graph or its signature check (POST /api/v1/bgl/nav-graph) outside the ordered
        // queue, so dialogue never waits behind its megabyte. Blocks up to NAV_GRAPH_TIMEOUT_SECONDS; call it from a
        // worker thread. argStop cancels it as for postWav().
        ApiResponse postNavGraph(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int NAV_GRAPH_TIMEOUT_SECONDS = 60;

        // Sends the Data/CHIM/ auto-import file hash list (POST /api/v1/imports/sync) outside the ordered queue.
        ApiResponse postAutoImportSync(const std::string& argBody, std::stop_token argStop) const;
        static constexpr int AUTO_IMPORT_SYNC_TIMEOUT_SECONDS = 15;

        // Uploads one Data/CHIM/ CSV or JSON file (POST /api/v1/imports/upload?...) outside the ordered queue.
        ApiResponse postAutoImportFile(const std::string& argPath, const std::string& argBytes, const char* argMime,
            std::stop_token argStop) const;
        static constexpr int AUTO_IMPORT_UPLOAD_TIMEOUT_SECONDS = 60;

    private:
        // Sends argBytes as one POST, or a PUT when argPut is set, on its own connection (see postWav()).
        ApiResponse postBinary(const std::string& argPath, const std::string& argBytes, const char* argMime,
            std::stop_token argStop, const Headers& argHeaders,
            std::chrono::milliseconds argTimeout = std::chrono::seconds(UPLOAD_TIMEOUT_SECONDS),
            std::size_t argMaxAnswer = MAX_UPLOAD_ANSWER_BYTES, bool argPut = false,
            std::string* argAudio = nullptr, bool* argMore = nullptr) const;
        enum class Method { GET, POST, PATCH, PUT, DELETE_ };

        struct Request {
            std::string    path;
            nlohmann::json body;
            Callback       callback;
            Method         method = Method::POST;
            // LoadEpoch the request belongs to; 0 for requests that are never withdrawn.
            std::uint64_t  originEpoch = 0;
            // Optional thread-safe check immediately before sending a request with a shorter lifetime.
            std::function<bool()> canSend;
            // Optional POST body change made after canSend and before the body is written.
            PrepareBody    prepareBody;
            // When set, called instead of the process link handler after this request is sent.
            LinkHandler    linkHandler;
            // Optional request headers, sent with every method.
            Headers        headers;
            // When set, nothing of the body (not even its correlation ids) is logged: it may hold a secret.
            bool           secretBody = false;
        };

        // The correlation ids of argRequest's body for a log line, or none for a secret body.
        static std::string logIds(const Request& argRequest);

        // Adds argRequest to the queue unless the client is stopped or the queue is full.
        bool enqueue(Request argRequest);

        ApiClient() = default;

        // Worker loop: waits for requests and sends them one at a time over one connection, kept while it is in use.
        void run();

        // Sends one request on the worker's argClient and turns the HTTP result into an ApiResponse.
        // A failed request is never sent again.
        ApiResponse send(const Request& argRequest, httplib::Client& argClient) const;

        std::mutex              mutex;
        std::condition_variable wakeUp;
        std::deque<Request>     queue;
        // Under mutex: withdrawn requests whose callbacks the worker still has to run.
        std::deque<Request>     withdrawnRequests;
        std::thread             worker;
        bool                    running = false;
        // Written by start() before the worker exists, then only read by the worker.
        std::string             hostAndPort;
        std::string             pathPrefix;
        LinkHandler             onLink;
    };
}
