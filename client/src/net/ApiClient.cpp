// ApiClient implementation. cpp-httplib is used without TLS, so only http:// bases are accepted.

#include "net/ApiClient.h"

#include "core/Config.h"
#include "core/LoadEpoch.h"
#include "core/Log.h"

#include <httplib.h>
#include <spdlog/spdlog.h>

#include <algorithm>
#include <chrono>
#include <cstring>
#include <mutex>
#include <string_view>
#include <utility>

namespace chim {
    namespace {
        // The value of the plugins write routes' X-Chim-Request header (server/api/v1/plugins.php PLUGINS_MARKER).
        constexpr auto PLUGINS_MARKER = "plugins";

        // Whether argId is a plugin id as the server names them: ^[a-z][a-z0-9]*(-[a-z0-9]+)*$, at most 64 bytes.
        // A checked id is safe to put in a request path.
        bool isPluginId(const std::string& argId) {
            if (argId.empty() || argId.size() > 64 || argId.front() < 'a' || argId.front() > 'z' || argId.back() == '-') {
                return false;
            }
            for (std::size_t index = 0; index < argId.size(); ++index) {
                const char letter = argId[index];
                const bool lowerOrDigit = (letter >= 'a' && letter <= 'z') || (letter >= '0' && letter <= '9');
                if (!lowerOrDigit && (letter != '-' || argId[index - 1] == '-')) {
                    return false;
                }
            }
            return true;
        }
    }

    ApiClient& ApiClient::get() {
        // Heap allocated and never deleted, so no destructor joins the worker at process exit.
        static auto* instance = new ApiClient();
        return *instance;
    }

    bool ApiClient::start(const std::string& argBaseUrl, LinkHandler argOnLink) {
        // Splits http://host[:port][/path] into the part httplib connects to and a path prefix
        // that is put in front of every request path.
        constexpr std::string_view scheme = "http://";
        if (argBaseUrl.rfind(scheme, 0) != 0) {
            spdlog::error("api_disabled reason=api_url_must_start_with_http transport={}", Log::transport(argBaseUrl));
            return false;
        }
        const auto rest = argBaseUrl.substr(scheme.size());
        const auto slash = rest.find('/');
        const auto host = rest.substr(0, slash);
        auto       prefix = slash == std::string::npos ? std::string() : rest.substr(slash);
        while (!prefix.empty() && prefix.back() == '/') {
            prefix.pop_back();
        }
        constexpr std::string_view apiSuffix = "/api/v1";
        if (prefix.ends_with(apiSuffix)) {
            prefix.resize(prefix.size() - apiSuffix.size());
        }
        if (host.empty() || host.find_first_of("@?#") != std::string::npos || prefix.find_first_of("?#") != std::string::npos) {
            spdlog::error("api_disabled reason=invalid_api_url transport={}", Log::transport(argBaseUrl));
            return false;
        }

        std::lock_guard lock(mutex);
        if (running) {
            spdlog::warn("api_start_ignored reason=already_running");
            return false;
        }
        hostAndPort = std::string(scheme) + host;
        pathPrefix = prefix;
        onLink = std::move(argOnLink);
        running = true;
        worker = std::thread(&ApiClient::run, this);
        spdlog::info("api_started transport={}", Log::transport(hostAndPort));
        return true;
    }

    bool ApiClient::post(const std::string& argPath, nlohmann::json argBody, Callback argCallback, std::uint64_t argOriginEpoch, std::function<bool()> argCanSend,
        PrepareBody argPrepareBody) {
        // Only queues; the worker does the network work.
        return enqueue({argPath, std::move(argBody), std::move(argCallback), Method::POST, argOriginEpoch, std::move(argCanSend),
            std::move(argPrepareBody)});
    }

    bool ApiClient::refreshNpcProfile(std::int64_t argCharacter, const std::string& argPlaythrough, const std::string& argSession,
        std::uint64_t argOriginEpoch, Callback argCallback) {
        const auto path = "/api/v1/edit/npc/" + std::to_string(argCharacter) + "/biography/dynamic/refresh";
        return enqueue({path, {{"force", true}, {"playthrough_id", argPlaythrough}, {"session_id", argSession}},
            std::move(argCallback), Method::POST, argOriginEpoch, {}, {}, {},
            {{"Origin", hostAndPort}, {"X-Chim-Request", "biography-refresh"}}});
    }

    bool ApiClient::getPluginSummaries(Callback argCallback) {
        return get("/api/v1/plugins?fields=summary", std::move(argCallback));
    }

    bool ApiClient::getPluginSettings(const std::string& argId, Callback argCallback) {
        if (!isPluginId(argId)) {
            spdlog::warn("api_request_refused reason=bad_plugin_id call=getPluginSettings");
            return false;
        }
        return get("/api/v1/plugins/" + argId + "/settings?for=game", std::move(argCallback));
    }

    bool ApiClient::patchPluginSettings(const std::string& argId, nlohmann::json argChanges, Callback argCallback) {
        // The changes may hold a typed secret, so the request is marked and its body never reaches a log line.
        if (!isPluginId(argId) || !argChanges.is_object()) {
            spdlog::warn("api_request_refused reason=bad_plugin_settings call=patchPluginSettings");
            return false;
        }
        Request request{"/api/v1/plugins/" + argId + "/settings?for=game", std::move(argChanges), std::move(argCallback), Method::PATCH};
        request.headers = {{"Origin", hostAndPort}, {"X-Chim-Request", PLUGINS_MARKER}};
        request.secretBody = true;
        return enqueue(std::move(request));
    }

    bool ApiClient::setPluginEnabled(const std::string& argId, bool argEnabled, Callback argCallback) {
        if (!isPluginId(argId)) {
            spdlog::warn("api_request_refused reason=bad_plugin_id call=setPluginEnabled");
            return false;
        }
        const auto path = "/api/v1/plugins/" + argId + (argEnabled ? "/enable" : "/disable");
        return enqueue({path, nlohmann::json::object(), std::move(argCallback), Method::POST, 0, {}, {}, {},
            {{"Origin", hostAndPort}, {"X-Chim-Request", PLUGINS_MARKER}}});
    }

    bool ApiClient::patch(const std::string& argPath, nlohmann::json argBody, Callback argCallback,
        std::uint64_t argOriginEpoch, std::function<bool()> argCanSend) {
        // Use the same FIFO and immediate pre-send admission as the existing methods.
        return enqueue({argPath, std::move(argBody), std::move(argCallback), Method::PATCH, argOriginEpoch, std::move(argCanSend)});
    }

    bool ApiClient::put(const std::string& argPath, nlohmann::json argBody, Callback argCallback,
        std::uint64_t argOriginEpoch, std::function<bool()> argCanSend) {
        // Same FIFO and immediate pre-send admission as PATCH.
        return enqueue({argPath, std::move(argBody), std::move(argCallback), Method::PUT, argOriginEpoch, std::move(argCanSend)});
    }

    bool ApiClient::del(const std::string& argPath, Callback argCallback, std::uint64_t argOriginEpoch, std::function<bool()> argCanSend) {
        // Same FIFO and immediate pre-send admission as PATCH; the request carries no body.
        return enqueue({argPath, nullptr, std::move(argCallback), Method::DELETE_, argOriginEpoch, std::move(argCanSend)});
    }

    bool ApiClient::get(const std::string& argPath, Callback argCallback, std::uint64_t argOriginEpoch, LinkHandler argLink, Headers argHeaders) {
        // Same queue as the POSTs, so a GET never overtakes an earlier request.
        // argLink replaces the process handler for this request only.
        return enqueue({argPath, nullptr, std::move(argCallback), Method::GET, argOriginEpoch, {}, {}, std::move(argLink), std::move(argHeaders)});
    }

    void ApiClient::withdrawStale() {
        // The queue mutex makes taking a request (worker) and withdrawing it (here) one decision:
        // each queued request is either sent or withdrawn, never both.
        const auto current = LoadEpoch::current();
        std::size_t count = 0;
        {
            std::lock_guard lock(mutex);
            for (auto request = queue.begin(); request != queue.end();) {
                if (request->originEpoch != 0 && request->originEpoch != current) {
                    withdrawnRequests.push_back(std::move(*request));
                    request = queue.erase(request);
                    ++count;
                } else {
                    ++request;
                }
            }
        }
        if (count > 0) {
            spdlog::info("api_requests_withdrawn count={} epoch={}", count, current);
            wakeUp.notify_one();
        }
    }

    bool ApiClient::enqueue(Request argRequest) {
        // Bounded: when the server is slow, new requests are refused and logged instead of piling up.
        // Withdrawn requests still hold their callbacks until the worker runs them, so they count too.
        {
            std::lock_guard lock(mutex);
            if (!running) {
                spdlog::warn("api_request_refused reason=not_running path={} {}", argRequest.path, logIds(argRequest));
                return false;
            }
            if (queue.size() + withdrawnRequests.size() >= MAX_QUEUED_REQUESTS) {
                spdlog::warn("api_request_refused reason=queue_full path={} {}", argRequest.path, logIds(argRequest));
                return false;
            }
            queue.push_back(std::move(argRequest));
        }
        wakeUp.notify_one();
        return true;
    }

    void ApiClient::run() {
        // Runs for the whole process. A callback that throws is logged and does not stop the worker.
        // The link handler hears about every request, before its own callback runs.
        // A request of an older LoadEpoch is withdrawn when it is taken, under the same lock that
        // withdrawStale() uses; its callback hears withdrawn and the link handler hears nothing.
        // The worker owns one client for its whole life and keeps its connection open between
        // requests. hostAndPort was set by start() before this thread existed and never changes.
        // httplib checks a kept socket before each request and opens a new one when the server has
        // closed it, honours "Connection: close" and drops the socket after any failed request.
        // That check cannot see a close that is still on its way: a request sent just as the server's
        // keep-alive time runs out (5 s in Apache by default) fails, and the plugin takes the server for
        // down. So a connection idle for MAX_IDLE_CONNECTION is closed here and the request opens a new one.
        // A request's prepareBody runs on this thread after its canSend check, just before send().
        httplib::Client client(hostAndPort);
        client.set_connection_timeout(CONNECT_TIMEOUT_SECONDS, 0);
        client.set_read_timeout(READ_TIMEOUT_SECONDS, 0);
        client.set_write_timeout(READ_TIMEOUT_SECONDS, 0);
        client.set_keep_alive(true);
        auto lastUsed = std::chrono::steady_clock::now();
        while (true) {
            Request request;
            bool    withdrawn = false;
            {
                std::unique_lock lock(mutex);
                wakeUp.wait(lock, [this]() { return !queue.empty() || !withdrawnRequests.empty(); });
                auto& source = withdrawnRequests.empty() ? queue : withdrawnRequests;
                withdrawn = &source == &withdrawnRequests;
                request = std::move(source.front());
                source.pop_front();
                if (!withdrawn && request.originEpoch != 0 && request.originEpoch != LoadEpoch::current()) {
                    withdrawn = true;
                }
            }
            if (!withdrawn && request.canSend && !request.canSend()) {
                withdrawn = true;
            }
            // A body that cannot be made safe is withdrawn rather than sent with the field it should lose.
            if (!withdrawn && request.prepareBody) {
                try {
                    request.prepareBody(request.body);
                } catch (const std::exception& argError) {
                    spdlog::error("api_prepare_body_failed path={} error={} {}", request.path, argError.what(), logIds(request));
                    withdrawn = true;
                }
            }
            if (withdrawn) {
                ApiResponse response;
                response.withdrawn = true;
                response.error = "withdrawn";
                spdlog::info("api_request_withdrawn path={} epoch={} {}", request.path, request.originEpoch, logIds(request));
                if (request.callback) {
                    try {
                        request.callback(response);
                    } catch (const std::exception& argError) {
                        spdlog::error("api_callback_failed path={} error={} {}", request.path, argError.what(), logIds(request));
                    }
                }
                continue;
            }
            if (std::chrono::steady_clock::now() - lastUsed >= MAX_IDLE_CONNECTION) {
                client.stop();
            }
            const auto response = send(request, client);
            lastUsed = std::chrono::steady_clock::now();
            // A request that brings its own handler does not also call the process handler.
            try {
                if (request.linkHandler) {
                    request.linkHandler(response, request.path);
                } else if (onLink) {
                    onLink(response, request.path);
                }
            } catch (const std::exception& argError) {
                spdlog::error("api_link_handler_failed error={}", argError.what());
            }
            if (request.callback) {
                try {
                    request.callback(response);
                } catch (const std::exception& argError) {
                    spdlog::error("api_callback_failed path={} error={} {}", request.path, argError.what(), logIds(request));
                }
            }
        }
    }

    std::string ApiClient::logIds(const Request& argRequest) {
        return argRequest.secretBody ? Log::Correlation{}.format() : Log::correlation(argRequest.body).format();
    }

    ApiResponse ApiClient::send(const Request& argRequest, httplib::Client& argClient) const {
        // Sends once on the worker's kept connection. A failure is reported and never sent again,
        // because the server may already have acted on it. Text that is not valid UTF-8 (some game
        // strings) is replaced rather than failing the request. The response body is parsed as JSON
        // when possible.
        ApiResponse response;
        const auto  path = pathPrefix + argRequest.path;
        const auto  startedAt = std::chrono::steady_clock::now();
        const auto send = [&]() {
            const httplib::Headers headers(argRequest.headers.begin(), argRequest.headers.end());
            if (argRequest.method == Method::GET) {
                return argClient.Get(path, headers);
            }
            if (argRequest.method == Method::DELETE_) {
                return argClient.Delete(path, headers);
            }
            const auto body = argRequest.body.dump(-1, ' ', false, nlohmann::json::error_handler_t::replace);
            if (argRequest.method == Method::PATCH) {
                return argClient.Patch(path, headers, body, "application/json");
            }
            if (argRequest.method == Method::PUT) {
                return argClient.Put(path, headers, body, "application/json");
            }
            return argClient.Post(path, headers, body, "application/json");
        };
        const auto result = send();
        if (!result) {
            response.error = httplib::to_string(result.error());
            // A read that fails before the timeout ran out is a closed connection, not a slow answer.
            const auto error = result.error();
            const bool timedOut = std::chrono::steady_clock::now() - startedAt >= std::chrono::seconds(READ_TIMEOUT_SECONDS);
            response.connected = error != httplib::Error::Connection && error != httplib::Error::ConnectionTimeout && (error != httplib::Error::Read || timedOut);
            spdlog::warn("api_request_failed path={} error={} {}", argRequest.path, response.error, logIds(argRequest));
            return response;
        }
        // Apache answers these itself when the server behind it is not running.
        response.connected = result->status != 502 && result->status != 503 && result->status != 504;
        response.status = result->status;
        response.etag = result->get_header_value("ETag");
        response.body = nlohmann::json::parse(result->body, nullptr, false);
        if (response.body.is_discarded()) {
            response.body = nullptr;
        }
        return response;
    }

    std::optional<std::string> ApiClient::fetch(const std::string& argPath) const {
        // hostAndPort and pathPrefix are written once by start() before any worker runs, so reading
        // them here needs no lock. Each call opens its own connection.
        if (hostAndPort.empty()) {
            spdlog::warn("api_fetch_refused reason=not_running path={}", argPath);
            return std::nullopt;
        }
        httplib::Client client(hostAndPort);
        client.set_connection_timeout(CONNECT_TIMEOUT_SECONDS, 0);
        client.set_read_timeout(READ_TIMEOUT_SECONDS, 0);
        const auto result = client.Get(pathPrefix + argPath);
        if (!result) {
            spdlog::warn("api_fetch_failed path={} error={}", argPath, httplib::to_string(result.error()));
            return std::nullopt;
        }
        if (result->status != 200) {
            spdlog::warn("api_fetch_failed path={} status={}", argPath, result->status);
            return std::nullopt;
        }
        return std::move(result->body);
    }

    void ApiClient::SpeechStream::append(std::string_view argSamples, const Headers& argHeaders) {
        // The recorder bounds the entire take to 30 seconds. Never block it on network I/O.
        std::lock_guard lock(mutex);
        pending.append(argSamples);
        if (attempted) {
            ready.notify_one();
            return;
        }
        // Scan each sample once. Keep taps under 300 ms and silence local as for completed WAVs.
        for (std::size_t i = 0; !heard && i + 1 < argSamples.size(); i += 2) {
            std::int16_t sample;
            std::memcpy(&sample, argSamples.data() + i, sizeof(sample));
            heard = sample >= 200 || sample <= -200;
        }
        if (!heard || pending.size() < 9600) {
            return;
        }
        attempted = true;
        try {
            worker = std::jthread([this, headers = argHeaders](std::stop_token argStop) mutable {
                run(argStop, std::move(headers));
            });
        } catch (const std::system_error&) {
            spdlog::warn("speech_stream_unavailable reason=worker");
        }
    }

    ApiResponse ApiClient::SpeechStream::finish(std::stop_token argStop) {
        // Only a released, accepted recording gets the end marker. All other exits stop the worker.
        if (worker.joinable()) {
            std::stop_callback cancel(argStop, [source = worker.get_stop_source()]() mutable { source.request_stop(); });
            {
                std::lock_guard lock(mutex);
                released = true;
            }
            ready.notify_one();
            worker.join();
            if (!argStop.stop_requested()) {
                spdlog::info("speech_stream_finished status={} wav_fallback={}", answer.status, answer.status == 0);
            }
        }
        return std::move(answer);
    }

    void ApiClient::SpeechStream::run(std::stop_token argStop, Headers argHeaders) {
        // Probe without audio. Old servers and other connectors continue using the completed take.
        try {
            const auto& api = ApiClient::get();
            if (api.hostAndPort.empty() || argStop.stop_requested()) {
                return;
            }
            const auto path = api.pathPrefix + "/api/v1/speech/stream";
            httplib::Client client(api.hostAndPort);
            client.set_connection_timeout(1);
            client.set_read_timeout(1);
            client.set_write_timeout(2);
            client.set_payload_max_length(16384);
            std::stop_callback cancel(argStop, [&client]() { client.stop(); });
            auto probe = client.Get(path);
            if (!probe || probe->status != 200 || probe->get_header_value("X-Chim-Speech") != "pcm16-v1" || argStop.stop_requested()) {
                return;
            }

            // An explicit byte count distinguishes release from a broken or cancelled chunked PUT.
            // A local recognizer may still be finishing a provisional pass when speech resumes.
            // Allow the normal WAV budget so a slow CPU does not trigger a duplicate upload.
            const int finalSeconds = probe->get_header_value("X-Chim-Speech-Mode") == "local" ? UPLOAD_TIMEOUT_SECONDS : 6;
            client.set_read_timeout(finalSeconds);
            client.set_max_timeout(std::chrono::seconds(static_cast<int>(Config::MAX_VOICE_SECONDS) + 2 + finalSeconds));
            std::uint32_t sent = 0;
            const auto send = [&](std::size_t, httplib::DataSink& argSink) {
                std::string chunk;
                bool done = false;
                {
                    std::unique_lock lock(mutex);
                    ready.wait(lock, argStop, [&]() { return released || pending.size() >= 3200; });
                    if (argStop.stop_requested()) {
                        return false;
                    }
                    pending.swap(chunk);
                    done = released;
                }
                sent += static_cast<std::uint32_t>(chunk.size());
                if (done) {
                    chunk.append("END1", 4);
                    chunk.append(reinterpret_cast<const char*>(&sent), sizeof(sent));
                }
                if (!argSink.write(chunk.data(), chunk.size())) {
                    return false;
                }
                if (done) {
                    argSink.done();
                }
                return true;
            };
            const httplib::Headers headers(argHeaders.begin(), argHeaders.end());
            const auto result = client.Put(path, headers, send, "application/octet-stream");
            if (!result || argStop.stop_requested() || result->status >= 500 || result->status == 404) {
                return;
            }
            auto body = nlohmann::json::parse(result->body, nullptr, false);
            if (result->status == 200 && (!body.is_object() || body.value("type", "") != "speech.transcript" ||
                    !body.contains("text") || !body["text"].is_string())) {
                return;
            }
            answer.status = result->status;
            answer.connected = true;
            answer.body = std::move(body);
        } catch (const std::exception&) {
            // The capture worker still owns the complete WAV. Never log audio, headers or text.
            spdlog::warn("speech_stream_unavailable reason=transport");
        }
    }

    ApiResponse ApiClient::postWav(const std::string& argPath, const std::string& argWav, std::stop_token argStop, const Headers& argHeaders) const {
        return postBinary(argPath, argWav, "audio/wav", argStop, argHeaders);
    }

    ApiResponse ApiClient::postJpeg(const std::string& argPath, const std::string& argImage, std::stop_token argStop, const Headers& argHeaders) const {
        return postBinary(argPath, argImage, "image/jpeg", argStop, argHeaders);
    }

    ApiResponse ApiClient::postPortraitPair(const std::string& argHead, const std::string& argBody, std::stop_token argStop, Headers argHeaders) const {
        // Both JPEGs are bounded by the encoder. A length avoids searching compressed pixels for a delimiter.
        const std::string path = "/api/v1/vision/describe";
        argHeaders.emplace_back("X-Chim-Headshot-Bytes", std::to_string(argHead.size()));
        auto result = postBinary(path, argHead + argBody, "application/x-chim-portrait-pair", argStop, argHeaders);
        if ((result.status == 415 || result.status == 413) && !argStop.stop_requested()) {
            // Older servers reject the format or its size before storing anything.
            argHeaders.pop_back();
            return postJpeg(path, argHead, argStop, argHeaders);
        }
        return result;
    }

    ApiResponse ApiClient::postSpeechTarget(const std::string& argBody, std::stop_token argStop) const {
        return postBinary("/api/v1/speech/target", argBody, "application/json", argStop, {}, std::chrono::milliseconds(1800), 1024);
    }

    ApiResponse ApiClient::postVoiceSample(const std::string& argBody, std::stop_token argStop) const {
        // The body holds one game voice file (at most 4 MiB, base64); the server converts it with ffmpeg and answers a short JSON object.
        return postBinary("/api/v1/tts/voice-sample", argBody, "application/json", argStop, {}, std::chrono::seconds(VOICE_SAMPLE_TIMEOUT_SECONDS),
            16 * 1024);
    }

    ApiResponse ApiClient::postVanillaDecision(const std::string& argBody, std::stop_token argStop) const {
        // The server's whole decision is bounded at about 12 s, its model call at 4 s; the answer is small.
        return postBinary("/api/v1/quests/vanilla-decide", argBody, "application/json", argStop, {}, std::chrono::seconds(8), 64 * 1024);
    }

    ApiResponse ApiClient::postVanillaRan(const std::string& argBody, std::stop_token argStop) const {
        // One row update on the server; the answer is a short JSON object.
        return postBinary("/api/v1/quests/vanilla-ran", argBody, "application/json", argStop, {}, std::chrono::seconds(5), 4 * 1024);
    }

    ApiResponse ApiClient::postHypnosis(const std::string& argBody, std::stop_token argStop) const {
        // One profile rewrite by a model; the answer is a short JSON object.
        return postBinary("/api/v1/npc/hypnosis", argBody, "application/json", argStop, {}, std::chrono::seconds(HYPNOSIS_TIMEOUT_SECONDS), 16 * 1024);
    }

    ApiResponse ApiClient::postNarratorProfile(const std::string& argBody, std::stop_token argStop) const {
        // Allow 90 seconds for the model and room for the three escaped profile fields.
        return postBinary("/api/v1/narrator/checkpoint", argBody, "application/json", argStop,
            {{"Origin", hostAndPort}, {"X-Chim-Request", "narrator-profile"}}, std::chrono::seconds(110), 64 * 1024);
    }

    ApiResponse ApiClient::postDiary(bool argSubmit, const std::string& argBody, std::stop_token argStop) const {
        // Use the configured server origin, including its port, for the existing diary routes.
        return postBinary(argSubmit ? "/api/v1/diary/request" : "/api/v1/diary/preview", argBody, "application/json", argStop,
            {{"Origin", hostAndPort}, {"X-Chim-Request", "requested-diary"}}, std::chrono::seconds(argSubmit ? 120 : 15), 256 * 1024);
    }

    ApiResponse ApiClient::postDiaryAudio(const std::string& argBody, std::stop_token argStop, std::string& argAudio, bool& argMore) const {
        // Match the voice preview byte limit and leave room for the provider deadline.
        return postBinary("/api/v1/diary/audio", argBody, "application/json", argStop,
            {{"Origin", hostAndPort}, {"X-Chim-Request", "requested-diary"}}, std::chrono::seconds(60), 8 * 1024 * 1024, false, &argAudio, &argMore);
    }

    ApiResponse ApiClient::postCharacterDraft(const std::string& argBody, std::stop_token argStop) const {
        // Leave time for game approval and the server's 90 second connector deadline.
        return postBinary("/api/v1/edit/npc/creator", argBody, "application/json", argStop, {}, std::chrono::seconds(110), 64 * 1024);
    }

    ApiResponse ApiClient::postInteractPlan(const std::string& argBody, std::stop_token argStop) const {
        // One planner model call on the server; the answer is a short run with at most five steps.
        return postBinary("/api/v1/interact/plan", argBody, "application/json", argStop, {}, std::chrono::seconds(INTERACT_PLAN_TIMEOUT_SECONDS),
            64 * 1024);
    }

    ApiResponse ApiClient::postPluginAsk(const std::string& argBody, std::stop_token argStop) const {
        // One model call on the server; the answer is a short JSON object.
        return postBinary("/api/v1/plugins/ask", argBody, "application/json", argStop, {}, std::chrono::seconds(PLUGIN_ASK_TIMEOUT_SECONDS),
            64 * 1024);
    }

    ApiResponse ApiClient::putPluginChunk(const std::string& argPath, const std::string& argBytes, std::stop_token argStop) const {
        // A chunk is at most 1 MiB; the answer is a short JSON object.
        return postBinary(argPath, argBytes, "application/octet-stream", argStop, {}, std::chrono::seconds(PLUGIN_CHUNK_TIMEOUT_SECONDS),
            64 * 1024, true);
    }

    ApiResponse ApiClient::postPluginInstall(const std::string& argPath, std::stop_token argStop) const {
        // The install answer is one status object.
        return postBinary(argPath, {}, "application/json", argStop, {}, std::chrono::seconds(PLUGIN_INSTALL_TIMEOUT_SECONDS), 64 * 1024);
    }

    ApiResponse ApiClient::postPluginProblem(const std::string& argBody, std::stop_token argStop) const {
        // The answer is one short status object.
        return postBinary("/api/v1/plugins/sync/problem", argBody, "application/json", argStop, {},
            std::chrono::seconds(PLUGIN_PROBLEM_TIMEOUT_SECONDS), 64 * 1024);
    }

    ApiResponse ApiClient::postNavGraph(const std::string& argBody, std::stop_token argStop) const {
        // The graph is about a megabyte of JSON; the answer is one short status object.
        return postBinary("/api/v1/bgl/nav-graph", argBody, "application/json", argStop, {}, std::chrono::seconds(NAV_GRAPH_TIMEOUT_SECONDS),
            16 * 1024);
    }

    ApiResponse ApiClient::postAutoImportSync(const std::string& argBody, std::stop_token argStop) const {
        // Sends the scanned Data/CHIM/ hash list and reads which filenames the server wants uploaded.
        return postBinary("/api/v1/imports/sync", argBody, "application/json", argStop, {},
            std::chrono::seconds(AUTO_IMPORT_SYNC_TIMEOUT_SECONDS), 64 * 1024);
    }

    ApiResponse ApiClient::postAutoImportFile(const std::string& argPath, const std::string& argBytes, const char* argMime,
        std::stop_token argStop) const {
        // Uploads one bounded CSV or JSON file and reads the compact JSON summary answer.
        return postBinary(argPath, argBytes, argMime, argStop, {}, std::chrono::seconds(AUTO_IMPORT_UPLOAD_TIMEOUT_SECONDS), 64 * 1024);
    }

    ApiResponse ApiClient::postBinary(const std::string& argPath, const std::string& argBytes, const char* argMime,
        std::stop_token argStop, const Headers& argHeaders, std::chrono::milliseconds argTimeout, std::size_t argMaxAnswer, bool argPut,
        std::string* argAudio, bool* argMore) const {
        // httplib's stop() waits for its socket lock, which is held while connecting. So a stop that
        // comes before the whole body is written only sets a flag, and the upload progress callback
        // abandons the request; once the body is written the lock is free and stop() closes the
        // socket at once. The client is declared before the stop callback, so it outlives it. The
        // callback runs on the thread that requests the stop (the game thread for push-to-talk): in
        // the pinned httplib (0.61) the socket lock is then held only to mark the request finished,
        // and stop() itself only shuts the socket down, so that thread does not wait on the network.
        ApiResponse response;
        if (hostAndPort.empty()) {
            response.error = "not_running";
            return response;
        }
        httplib::Client client(hostAndPort);
        client.set_connection_timeout(std::min(argTimeout, std::chrono::milliseconds(CONNECT_TIMEOUT_SECONDS * 1000)));
        client.set_read_timeout(argTimeout);
        client.set_write_timeout(argTimeout);
        client.set_max_timeout(argTimeout);
        client.set_payload_max_length(argMaxAnswer);

        std::mutex cancelMutex;
        bool       stopRequested = false;
        bool       bodySent = false;
        std::stop_callback onStop(argStop, [&]() {
            std::lock_guard lock(cancelMutex);
            stopRequested = true;
            if (bodySent) {
                client.stop();
            }
        });
        const auto progress = [&](std::size_t argSent, std::size_t argTotal) {
            std::lock_guard lock(cancelMutex);
            if (stopRequested) {
                return false;
            }
            bodySent = argSent >= argTotal;
            return true;
        };
        const httplib::Headers headers(argHeaders.begin(), argHeaders.end());
        const auto startedAt = std::chrono::steady_clock::now();
        auto result = argPut ? client.Put(pathPrefix + argPath, headers, argBytes.data(), argBytes.size(), argMime, progress)
                                   : client.Post(pathPrefix + argPath, headers, argBytes.data(), argBytes.size(), argMime, progress);

        bool cancelled = false;
        {
            std::lock_guard lock(cancelMutex);
            cancelled = stopRequested;
        }
        if (cancelled) {
            response.error = "cancelled";
            spdlog::info("api_upload_cancelled path={}", argPath);
            return response;
        }
        if (!result) {
            // The same reading of a failure as send(), against this upload's own time limit.
            response.error = httplib::to_string(result.error());
            const auto error = result.error();
            const bool timedOut = std::chrono::steady_clock::now() - startedAt >= argTimeout;
            response.connected = error != httplib::Error::Connection && error != httplib::Error::ConnectionTimeout && (error != httplib::Error::Read || timedOut);
            spdlog::warn("api_upload_failed path={} error={}", argPath, response.error);
            return response;
        }
        response.connected = result->status != 502 && result->status != 503 && result->status != 504;
        response.status = result->status;
        if (argAudio && argMore && result->status == 200) {
            const auto more = result->get_header_value("X-Chim-More");
            if (result->get_header_value("Content-Type") == "audio/wav" && (more == "0" || more == "1")) {
                *argAudio = std::move(result->body);
                *argMore = more == "1";
            } else {
                response.error = "invalid_audio_answer";
            }
            return response;
        }
        response.body = nlohmann::json::parse(result->body, nullptr, false);
        if (response.body.is_discarded()) {
            response.body = nullptr;
        }
        return response;
    }
}
