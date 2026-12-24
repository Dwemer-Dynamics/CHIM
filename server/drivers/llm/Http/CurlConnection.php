<?php

/**
 * Runs one HTTP request in the background with cURL, so the reply can be read whenever the caller is ready.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Http;

use Chim\Drivers\Llm\Exception\DriverRequestException;
use CurlHandle;
use CurlMultiHandle;

final class CurlConnection implements HttpConnectionInterface
{
    private string $buffer = '';
    private int $receivedBytes = 0;
    private int $statusCode = 0;
    private bool $finished = false;
    private bool $closed = false;
    private bool $sizeLimitExceeded = false;
    private bool $timedOut = false;
    private ?string $error = null;

    /**
     * Creates the connection around prepared cURL handles; use start() to create one.
     */
    private function __construct(
        private readonly CurlMultiHandle $multiHandle,
        private readonly CurlHandle $handle,
        private readonly int $maxResponseBytes,
    ) {
    }

    /**
     * Starts the request and keeps it running until the request body has been sent.
     *
     * Sending the whole request here lets the provider begin generating while the
     * caller does other work. Waiting stops at the connect timeout; anything still
     * unsent is completed by later reads. A request that does not ask to be sent
     * before returning is only started, and later reads connect and send it.
     *
     * @throws DriverRequestException When cURL cannot start the request.
     */
    public static function start(HttpRequest $request): self
    {
        if (!function_exists('curl_init')) {
            throw new DriverRequestException(
                'The PHP cURL extension is not enabled for the current SAPI.'
            );
        }

        $handle = curl_init();
        $multiHandle = curl_multi_init();
        $connection = new self($multiHandle, $handle, $request->maxResponseBytes);

        $headerLines = [];
        foreach ($request->getHeaders() as $name => $value) {
            $headerLines[] = "{$name}: {$value}";
        }

        curl_setopt_array($handle, [
            CURLOPT_URL => $request->url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request->body,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($request->connectTimeout * 1000),
            // The idle-time limit is enforced by the driver, which knows when the
            // caller was busy elsewhere; cURL only enforces the total limit.
            CURLOPT_TIMEOUT_MS => (int) ceil($request->totalTimeout * 1000),
            CURLOPT_HEADERFUNCTION => $connection->receiveHeader(...),
            CURLOPT_WRITEFUNCTION => $connection->receiveBody(...),
        ]);

        $addResult = curl_multi_add_handle($multiHandle, $handle);
        if ($addResult !== CURLM_OK) {
            $connection->close();
            throw new DriverRequestException('Unable to start the HTTP request: ' . curl_multi_strerror($addResult));
        }

        $deadline = microtime(true) + $request->connectTimeout;
        $bodyLength = strlen($request->body);
        do {
            $connection->transfer($request->sendBeforeReturning ? 0.05 : 0);
        } while (
            $request->sendBeforeReturning
            && !$connection->finished
            && curl_getinfo($handle, CURLINFO_SIZE_UPLOAD_T) < $bodyLength
            && microtime(true) < $deadline
        );

        return $connection;
    }

    /** Advance a batch request without waiting or consuming the driver's reply. */
    public function poll(): bool
    {
        if (!$this->finished) {
            $this->transfer(0);
        }

        return $this->finished;
    }

    /**
     * Waits up to the given time for reply data and returns the bytes received since the last read.
     */
    public function read(float $waitSeconds): string
    {
        if (!$this->finished && !$this->closed) {
            $this->transfer(0);
            if ($this->buffer === '' && !$this->finished) {
                $this->transfer($waitSeconds);
            }
        }

        $data = $this->buffer;
        $this->buffer = '';

        return $data;
    }

    /**
     * Returns whether the transfer has ended, successfully or not.
     */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Returns the HTTP status code, or 0 while the response headers have not arrived.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Returns the network error that ended the transfer, or null when it ended normally.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * Returns whether cURL ended the transfer because the connect or total time limit was reached.
     */
    public function hasTimedOut(): bool
    {
        return $this->timedOut;
    }

    /**
     * Stops the transfer and releases both cURL handles.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->finished = true;
        curl_multi_remove_handle($this->multiHandle, $this->handle);
        curl_multi_close($this->multiHandle);
    }

    /**
     * Lets cURL move the transfer forward, waiting up to the given time for network activity.
     */
    private function transfer(float $waitSeconds): void
    {
        if ($waitSeconds > 0) {
            curl_multi_select($this->multiHandle, $waitSeconds);
        }

        $stillRunning = 0;
        do {
            $status = curl_multi_exec($this->multiHandle, $stillRunning);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while (($message = curl_multi_info_read($this->multiHandle)) !== false) {
            if ($message['msg'] === CURLMSG_DONE) {
                $this->recordTransferEnd($message['result']);
            }
        }
    }

    /**
     * Records how the transfer ended, turning cURL result codes into readable errors.
     */
    private function recordTransferEnd(int $resultCode): void
    {
        $this->finished = true;

        if ($this->sizeLimitExceeded) {
            $this->error = "The reply exceeded the size limit of {$this->maxResponseBytes} bytes.";
        } elseif ($resultCode === CURLE_OPERATION_TIMEDOUT) {
            $this->timedOut = true;
            $this->error = 'The request timed out: ' . curl_error($this->handle);
        } elseif ($resultCode !== CURLE_OK) {
            $this->error = curl_strerror($resultCode) . ': ' . curl_error($this->handle);
        }
    }

    /**
     * Captures the HTTP status from the response headers.
     *
     * The last status line wins, so interim "100 Continue" responses are skipped.
     */
    private function receiveHeader(CurlHandle $handle, string $headerLine): int
    {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLine, $matches) === 1) {
            $this->statusCode = (int) $matches[1];
        }

        return strlen($headerLine);
    }

    /**
     * Buffers received reply bytes, aborting the transfer once the size limit would be exceeded.
     */
    private function receiveBody(CurlHandle $handle, string $data): int
    {
        $length = strlen($data);
        if ($this->receivedBytes + $length > $this->maxResponseBytes) {
            $this->sizeLimitExceeded = true;

            // Returning a different length makes cURL abort the transfer.
            return 0;
        }

        $this->receivedBytes += $length;
        $this->buffer .= $data;

        return $length;
    }
}
