<?php

/**
 * Runs one HTTP request to a TTS provider in the background with cURL, so the audio can be read later.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Http;

use Chim\Drivers\Tts\Exception\TTSRequestException;
use CurlHandle;
use CurlMultiHandle;

final class CurlTtsConnection implements TTSHttpConnectionInterface
{
    // Header bytes accepted for one reply, interim responses included; a reply sending more is aborted.
    private const MAX_HEADER_BYTES = 65536;

    private string $buffer = '';
    private int $receivedBytes = 0;
    private int $statusCode = 0;
    private string $contentType = '';
    /** @var array<string, string> Headers of the latest response, by lower case name. */
    private array $headers = [];
    private ?string $lastHeaderName = null;
    private bool $headerBlockOpen = false;
    private int $headerBytes = 0;
    private bool $headerLimitExceeded = false;
    private bool $finished = false;
    private bool $closed = false;
    private bool $sizeLimitExceeded = false;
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
     * Sending the whole request here lets the provider begin producing audio while
     * the caller does other work. Waiting stops at the connect timeout; anything
     * still unsent is completed by later reads.
     *
     * @throws TTSRequestException When cURL cannot start the request.
     */
    public static function start(TTSHttpRequest $request): self
    {
        $handle = curl_init();
        $multiHandle = curl_multi_init();
        $connection = new self($multiHandle, $handle, $request->maxResponseBytes);

        $headerLines = [];
        foreach ($request->getHeaders() as $name => $value) {
            $headerLines[] = "{$name}: {$value}";
        }

        $methodOptions = match ($request->method) {
            'POST' => [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $request->body],
            'DELETE' => [CURLOPT_CUSTOMREQUEST => 'DELETE'],
            default => [CURLOPT_HTTPGET => true],
        };

        curl_setopt_array($handle, $methodOptions + [
            CURLOPT_URL => $request->url,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_PROTOCOLS_STR => 'http,https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($request->connectTimeout * 1000),
            // The idle-time limit is enforced by the driver; cURL only enforces the total limit.
            CURLOPT_TIMEOUT_MS => (int) ceil($request->totalTimeout * 1000),
            CURLOPT_HEADERFUNCTION => $connection->receiveHeader(...),
            CURLOPT_WRITEFUNCTION => $connection->receiveBody(...),
        ]);

        $addResult = curl_multi_add_handle($multiHandle, $handle);
        if ($addResult !== CURLM_OK) {
            $connection->close();
            throw new TTSRequestException('Unable to start the HTTP request: ' . curl_multi_strerror($addResult));
        }

        $deadline = microtime(true) + $request->connectTimeout;
        $bodyLength = strlen($request->body);
        do {
            $connection->transfer(0.05);
        } while (
            !$connection->finished
            && curl_getinfo($handle, CURLINFO_SIZE_UPLOAD_T) < $bodyLength
            && microtime(true) < $deadline
        );

        return $connection;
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
     * Moves the transfer forward without waiting and returns whether it has ended; received data stays for read().
     */
    public function poll(): bool
    {
        if (!$this->finished && !$this->closed) {
            $this->transfer(0);
        }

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
     * Returns the reply's Content-Type header in lower case, or an empty string when there is none.
     */
    public function getContentType(): string
    {
        return $this->contentType;
    }

    /**
     * Returns a header of the final reply, named without regard to case, or null when it has none.
     *
     * A header sent more than once is returned with its values joined by ", ".
     */
    public function getHeader(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * Returns the network error that ended the transfer, or null when it ended normally.
     */
    public function getError(): ?string
    {
        return $this->error;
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

        if ($this->headerLimitExceeded) {
            $this->error = 'The reply headers exceeded the size limit of ' . self::MAX_HEADER_BYTES . ' bytes.';
        } elseif ($this->sizeLimitExceeded) {
            $this->error = "The reply exceeded the size limit of {$this->maxResponseBytes} bytes.";
        } elseif ($resultCode === CURLE_OPERATION_TIMEDOUT) {
            $this->error = 'The request timed out: ' . curl_error($this->handle);
        } elseif ($resultCode !== CURLE_OK) {
            $this->error = curl_strerror($resultCode) . ': ' . curl_error($this->handle);
        }
    }

    /**
     * Captures the HTTP status, content type and headers from the response headers.
     *
     * Each status line starts a new header block, so interim "100 Continue"
     * responses are replaced by the final one. A blank line closes the block,
     * so HTTP trailers sent after the body are ignored. Lines folded onto the
     * next line are joined to their header. The header bytes of a reply are limited.
     */
    private function receiveHeader(CurlHandle $handle, string $headerLine): int
    {
        $this->headerBytes += strlen($headerLine);
        if ($this->headerBytes > self::MAX_HEADER_BYTES) {
            $this->headerLimitExceeded = true;

            // Returning a different length makes cURL abort the transfer.
            return 0;
        }

        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLine, $matches) === 1) {
            $this->statusCode = (int) $matches[1];
            $this->contentType = '';
            $this->headers = [];
            $this->lastHeaderName = null;
            $this->headerBlockOpen = true;
        } elseif (trim($headerLine) === '') {
            $this->headerBlockOpen = false;
            $this->lastHeaderName = null;
        } elseif (!$this->headerBlockOpen) {
            // Trailers and other lines outside a header block are not headers of the reply.
        } elseif (preg_match('#^[ \t]#', $headerLine) === 1 && $this->lastHeaderName !== null) {
            $this->headers[$this->lastHeaderName] .= ' ' . trim($headerLine);
        } elseif (preg_match('#^([!\#$%&\'*+.^_`|~0-9A-Za-z-]+):(.*)$#s', $headerLine, $matches) === 1) {
            $name = strtolower($matches[1]);
            $value = trim($matches[2]);
            $this->headers[$name] = isset($this->headers[$name]) ? "{$this->headers[$name]}, {$value}" : $value;
            $this->lastHeaderName = $name;
            if ($name === 'content-type') {
                $this->contentType = strtolower($value);
            }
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
