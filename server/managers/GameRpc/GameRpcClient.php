<?php

/**
 * Calls the game and waits for its answer, through notify-server's internal POST /rpc endpoint.
 *
 * notify-server forwards the call to the DLL over the WebSocket and keeps the
 * HTTP request open until the DLL answers or the time limit passes, so a call
 * here is synchronous. The methods the game knows are listed in
 * bin/notify-server.php (RPC_METHODS).
 */
declare(strict_types=1);

namespace Chim\Managers\GameRpc;

use Closure;
use CurlHandle;
use InvalidArgumentException;

final class GameRpcClient
{
    private const RPC_PATH = '/rpc';
    // Same as notify-server's frame limit: a large inventory can be well over the 64 KB of a notification answer.
    private const MAX_RESPONSE_BYTES = 1048576;
    // Extra time given to curl, so a late game is reported by notify-server's 504 rather than a curl timeout.
    private const TRANSPORT_MARGIN_MS = 1000;
    private const CONNECT_TIMEOUT_MS = 1000;
    // How long callUntil waits for network activity before checking the deadline and cancellation again.
    private const CHECK_INTERVAL_SECONDS = 0.05;

    /**
     * Checks the endpoint URL.
     *
     * @throws InvalidArgumentException When the URL is not an http(s) URL with a host.
     */
    public function __construct(private readonly string $url)
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
            throw new InvalidArgumentException('The notify-server URL must be an http or https URL with a host.');
        }
    }

    /**
     * Creates the client from the application setting "internal_api".
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When the setting is missing.
     */
    public static function fromConfig(array $config): self
    {
        $baseUrl = $config['internal_api'] ?? null;
        if (!is_string($baseUrl) || $baseUrl === '') {
            throw new InvalidArgumentException('internal_api is not set in config/config.inc.php.');
        }

        return new self(rtrim($baseUrl, '/') . self::RPC_PATH);
    }

    /**
     * Calls one game method and returns its result.
     *
     * The call blocks for at most $timeoutMs plus a short margin.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws GameNotConnectedException When the game is not connected, disconnects meanwhile, or is busy.
     * @throws GameTimeoutException When the game does not answer in time.
     * @throws GameCallFailedException When the game answers with an error.
     * @throws GameRpcException When notify-server cannot be reached or answers unexpectedly.
     */
    public function call(string $method, array $params, int $timeoutMs): array
    {
        $body = json_encode(['method' => $method, 'params' => (object) $params, 'timeout_ms' => $timeoutMs], JSON_THROW_ON_ERROR);
        [$status, $answer] = $this->post($body, $timeoutMs + self::TRANSPORT_MARGIN_MS);
        $this->throwUnlessAnswered($method, $timeoutMs, $status, $answer);

        return is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }

    /**
     * Calls one game method once and returns notify-server's whole successful answer.
     *
     * $witness is sent beside the parameters, not inside them. The returned answer keeps
     * broker fields such as the schedule clock's witness next to the game's result.
     * There is no second attempt.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws GameNotConnectedException When the game is not connected, disconnects meanwhile, or is busy.
     * @throws GameTimeoutException When the game does not answer in time.
     * @throws GameCallFailedException When the game answers with an error.
     * @throws GameRpcException When notify-server cannot be reached or answers unexpectedly.
     */
    public function exchange(string $method, array $params, int $timeoutMs, ?string $witness = null): array
    {
        $payload = ['method' => $method, 'params' => (object) $params, 'timeout_ms' => $timeoutMs];
        if ($witness !== null) {
            $payload['witness'] = $witness;
        }
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        [$status, $answer] = $this->post($body, $timeoutMs + self::TRANSPORT_MARGIN_MS);
        $this->throwUnlessAnswered($method, $timeoutMs, $status, $answer);
        if (!is_array($answer['result'] ?? null)) {
            throw new GameRpcException("The game answered {$method} without a result.");
        }

        return $answer;
    }

    /**
     * Calls one game method, giving up at a total deadline or as soon as $cancelWhen returns true.
     *
     * $gameTimeoutMs is sent unchanged as the game's own time limit; $deadlineNs is a value on the
     * hrtime(true) clock and covers this whole method (encoding, connecting, waiting and decoding).
     * Giving up only stops this wait: the game may still do the work, and notify-server keeps the
     * call until the game answers or $gameTimeoutMs passes. An answer arriving after the deadline
     * or the cancellation is rejected, and a success without a result object is an error.
     * Checks happen about every 50 ms; $cancelWhen must return quickly without blocking, as a slow one
     * (or a blocking DNS lookup) delays them.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws InvalidArgumentException When $gameTimeoutMs is below 1.
     * @throws GameCallCancelledException When $cancelWhen returned true first.
     * @throws GameDeadlineExceededException When the deadline passed first.
     * @throws GameNotConnectedException When the game is not connected, disconnects meanwhile, or is busy.
     * @throws GameTimeoutException When the game did not answer within $gameTimeoutMs.
     * @throws GameCallFailedException When the game answers with an error.
     * @throws GameRpcException When notify-server cannot be reached or answers unexpectedly.
     */
    public function callUntil(string $method, array $params, int $gameTimeoutMs, int $deadlineNs, ?Closure $cancelWhen = null): array
    {
        return $this->startUntil($method, $params, $gameTimeoutMs, $deadlineNs, $cancelWhen)();
    }

    /**
     * Sends one game call like callUntil() and returns the function that waits for its answer.
     *
     * The request is sent before this returns, so several calls can wait on the game at once. The
     * returned function then waits, checks and throws exactly as callUntil(), with the same deadline.
     *
     * @param array<string, mixed> $params
     * @return Closure(): array<string, mixed>
     * @throws InvalidArgumentException When $gameTimeoutMs is below 1.
     * @throws GameCallCancelledException When $cancelWhen returned true first.
     * @throws GameDeadlineExceededException When the deadline passed first.
     * @throws GameRpcException When notify-server cannot be reached.
     */
    public function startUntil(string $method, array $params, int $gameTimeoutMs, int $deadlineNs, ?Closure $cancelWhen = null): Closure
    {
        if ($gameTimeoutMs < 1) {
            throw new InvalidArgumentException('The game time limit must be at least 1 ms.');
        }
        $this->stopIfDue($method, $deadlineNs, $cancelWhen);
        $body = json_encode(['method' => $method, 'params' => (object) $params, 'timeout_ms' => $gameTimeoutMs], JSON_THROW_ON_ERROR);
        $this->stopIfDue($method, $deadlineNs, $cancelWhen);
        $post = $this->startPost($body, $method, $deadlineNs, $cancelWhen);

        return function () use ($post, $method, $gameTimeoutMs, $deadlineNs, $cancelWhen): array {
            [$status, $answer] = $post();
            // A late answer is not trusted, even a successful one.
            $this->stopIfDue($method, $deadlineNs, $cancelWhen);
            $this->throwUnlessAnswered($method, $gameTimeoutMs, $status, $answer);
            if (!is_array($answer['result'] ?? null)) {
                throw new GameRpcException("The game answered {$method} without a result.");
            }

            return $answer['result'];
        };
    }

    /**
     * Turns notify-server's and the game's refusals into exceptions; returns when the game answered ok.
     *
     * @param array<string, mixed> $answer
     */
    private function throwUnlessAnswered(string $method, int $timeoutMs, int $status, array $answer): void
    {
        // notify-server reports why the game could not answer; the game reports its own errors with HTTP 200.
        $reason = is_string($answer['error'] ?? null) ? $answer['error'] : 'unknown';
        if ($status === 503) {
            throw new GameNotConnectedException("The game cannot take the call ({$reason}).",
                notForwarded: in_array($reason, ['no_game_client', 'busy'], true));
        }
        if ($status === 504) {
            throw new GameTimeoutException("The game did not answer {$method} within {$timeoutMs} ms.");
        }
        if ($status !== 200 || !is_bool($answer['ok'] ?? null)) {
            // 400 and 409 are refused before the game is asked. 409 is a schedule witness that is no longer current.
            throw new GameRpcException("notify-server answered HTTP {$status} to {$method} ({$reason}).", notForwarded: $status === 400 || $status === 409);
        }
        if ($answer['ok'] === false) {
            $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
            throw new GameCallFailedException(
                is_string($error['code'] ?? null) ? $error['code'] : 'unknown',
                is_string($error['message'] ?? null) ? $error['message'] : ''
            );
        }
    }

    /**
     * Sends the JSON body and returns the HTTP status with the decoded answer (an empty array when it is not JSON).
     *
     * @return array{0: int, 1: array<string, mixed>}
     * @throws GameRpcException When notify-server cannot be reached or the answer is too large.
     */
    private function post(string $body, int $timeoutMs): array
    {
        $response = '';
        $handle = $this->createRequest($body, $response, self::CONNECT_TIMEOUT_MS, $timeoutMs);
        $succeeded = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($succeeded === false) {
            throw new GameRpcException("notify-server could not be reached: {$error}");
        }

        $answer = json_decode($response, true);

        return [$status, is_array($answer) ? $answer : []];
    }

    /**
     * Like post(), but waits in short steps so the deadline and cancellation are checked while the answer is awaited.
     *
     * The request is sent before this returns; the returned function waits for the answer. The time left
     * is also given to curl as its own limit, only as a backstop for the loop. The connection is closed
     * on every path, so notify-server sees the caller go away.
     *
     * @return Closure(): array{0: int, 1: array<string, mixed>}
     * @throws GameRpcException When notify-server cannot be reached, the answer is too large, or the call is due.
     */
    private function startPost(string $body, string $method, int $deadlineNs, ?Closure $cancelWhen): Closure
    {
        $response = '';
        // 1-2 ms past the deadline, as curl's timer can fire slightly early; the loop below ends the call first.
        $leftMs = max(1, intdiv($deadlineNs - hrtime(true), 1000000) + 2);
        $handle = $this->createRequest($body, $response, $leftMs, $leftMs);
        $multiHandle = curl_multi_init();
        curl_multi_add_handle($multiHandle, $handle);
        $close = static function () use ($multiHandle, $handle): void {
            curl_multi_remove_handle($multiHandle, $handle);
            curl_multi_close($multiHandle);
        };
        // Runs the transfer until it ends, or only until the request is sent; true while it still runs.
        $transfer = function (bool $untilSent) use ($multiHandle, $handle, $method, $deadlineNs, $cancelWhen, $body): bool {
            do {
                do {
                    // Checked before every step, so nothing is sent or read once the call became due during setup or a wait.
                    $this->stopIfDue($method, $deadlineNs, $cancelWhen);
                    $multiStatus = curl_multi_exec($multiHandle, $stillRunning);
                } while ($multiStatus === CURLM_CALL_MULTI_PERFORM);
                if ($multiStatus !== CURLM_OK) {
                    $this->stopIfDue($method, $deadlineNs, $cancelWhen);
                    throw new GameRpcException('notify-server could not be reached: ' . curl_multi_strerror($multiStatus));
                }
                if ($untilSent && curl_getinfo($handle, CURLINFO_SIZE_UPLOAD_T) >= strlen($body)) {
                    return $stillRunning > 0;
                }
                if ($stillRunning > 0) {
                    $waitSeconds = min(self::CHECK_INTERVAL_SECONDS, max(0, $deadlineNs - hrtime(true)) / 1e9);
                    // -1 means there was nothing to wait on yet (for example while connecting), so pause instead.
                    if (curl_multi_select($multiHandle, $waitSeconds) === -1) {
                        usleep((int) ($waitSeconds * 1000000));
                    }
                }
            } while ($stillRunning > 0);

            return false;
        };
        try {
            $transfer(true);
        } catch (\Throwable $exception) {
            $close();
            throw $exception;
        }

        return function () use (&$response, $handle, $multiHandle, $method, $deadlineNs, $cancelWhen, $transfer, $close): array {
            try {
                $transfer(false);
                // A transfer that ended once the call was due reports that, whatever curl's own result.
                $this->stopIfDue($method, $deadlineNs, $cancelWhen);
                $message = curl_multi_info_read($multiHandle);
                if ($message === false || $message['result'] !== CURLE_OK) {
                    // curl's only limit is the deadline (kept 1-2 ms past it), so its timeout means the deadline passed.
                    if ($message !== false && $message['result'] === CURLE_OPERATION_TIMEDOUT) {
                        throw new GameDeadlineExceededException("The call to {$method} passed its deadline.");
                    }
                    throw new GameRpcException('notify-server could not be reached: ' . curl_error($handle));
                }
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            } finally {
                $close();
            }

            $answer = json_decode($response, true);

            return [$status, is_array($answer) ? $answer : []];
        };
    }

    /**
     * Prepares a POST of the JSON body whose answer is collected into $response.
     */
    private function createRequest(string $body, string &$response, int $connectTimeoutMs, int $timeoutMs): CurlHandle
    {
        $handle = curl_init($this->url);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            // Collect the answer ourselves so an unexpectedly large reply is cut off.
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
        ]);

        return $handle;
    }

    /**
     * Throws when the caller cancelled the call or its deadline has passed; cancellation is checked first.
     */
    private function stopIfDue(string $method, int $deadlineNs, ?Closure $cancelWhen): void
    {
        if ($cancelWhen !== null && $cancelWhen()) {
            throw new GameCallCancelledException("The call to {$method} was cancelled.");
        }
        if (hrtime(true) >= $deadlineNs) {
            throw new GameDeadlineExceededException("The call to {$method} passed its deadline.");
        }
    }
}
