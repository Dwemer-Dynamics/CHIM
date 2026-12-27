<?php

/**
 * Relays one bounded push-to-talk request to Deepgram. Only a complete release
 * marker followed by the provider's final summary can produce a dialogue line.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\SpeechWav;
use InvalidArgumentException;

final class DeepgramStream
{
    private const HOST = 'api.deepgram.com';
    private const MAX_REPLY_BYTES = 262144;

    /**
     * Keep the last eight bytes until EOF so an aborted HTTP request never commits.
     * @param resource $input
     */
    public function transcribe($input, string $query, string $key): string
    {
        $deadline = microtime(true) + SpeechWav::MAX_SECONDS + 5;
        // Do not open a billable connection for an empty or truncated first block.
        $tail = '';
        $minimum = (int) (SpeechWav::MIN_SECONDS * SpeechWav::BYTES_PER_SECOND);
        while (strlen($tail) < $minimum) {
            $block = @fread($input, $minimum - strlen($tail));
            if ($block === false || $block === '' || microtime(true) > $deadline) {
                throw new InvalidArgumentException('Incomplete speech stream.');
            }
            $tail .= $block;
        }

        $socket = @stream_socket_client('tls://' . self::HOST . ':443', $errno, $error, 3);
        if ($socket === false) {
            throw new STTException('Cannot connect to live speech.');
        }
        try {
            stream_set_timeout($socket, 3);
            $this->upgrade($socket, $query, $key);
            $this->sendFrame($socket, 2, substr($tail, 0, -8));
            $sent = strlen($tail) - 8;
            $tail = substr($tail, -8);
            while (!feof($input)) {
                $chunk = @fread($input, 8192);
                if ($chunk === false || ($chunk === '' && !feof($input)) || microtime(true) > $deadline) {
                    throw new STTException('Speech upload interrupted.');
                }
                $tail .= $chunk;
                $bytes = (strlen($tail) - 8) & ~1;
                if ($bytes <= 0) {
                    continue;
                }
                $sent += $bytes;
                if ($sent > SpeechWav::MAX_BYTES - SpeechWav::HEADER_BYTES) {
                    throw new InvalidArgumentException('Speech stream too long.');
                }
                $this->sendFrame($socket, 2, substr($tail, 0, $bytes));
                $tail = substr($tail, $bytes);
            }
            if ($tail !== 'END1' . pack('V', $sent) || $sent < $minimum) {
                throw new InvalidArgumentException('Incomplete speech stream.');
            }
            $this->sendFrame($socket, 1, '{"type":"CloseStream"}');

            return $this->finalText($socket);
        } finally {
            fclose($socket);
        }
    }

    /**
     * Upgrade on the fixed TLS host without redirects. Never include credentials or hints in errors.
     * @param resource $socket
     */
    private function upgrade($socket, string $query, string $key): void
    {
        $nonce = base64_encode(random_bytes(16));
        $request = "GET /v1/listen?{$query}&encoding=linear16&sample_rate=16000&channels=1&interim_results=false HTTP/1.1\r\n"
            . 'Host: ' . self::HOST . "\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$nonce}\r\nSec-WebSocket-Version: 13\r\nAuthorization: Token {$key}\r\n\r\n";
        $this->write($socket, $request);
        $headers = '';
        while (!str_ends_with($headers, "\r\n\r\n")) {
            $line = @fgets($socket, 8193);
            if ($line === false || strlen($headers) + strlen($line) > 16384) {
                throw new STTException('Live speech handshake failed.');
            }
            $headers .= $line;
        }
        $accept = base64_encode(sha1($nonce . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (!str_starts_with($headers, 'HTTP/1.1 101 ')
            || !preg_match('/^Sec-WebSocket-Accept:\s*(\S+)/mi', $headers, $match) || $match[1] !== $accept) {
            throw new STTException('Live speech was refused.');
        }
    }

    /**
     * Client frames must use a fresh mask. PCM blocks never exceed 8192 bytes.
     * @param resource $socket
     */
    private function sendFrame($socket, int $opcode, string $payload): void
    {
        $mask = random_bytes(4);
        $length = strlen($payload);
        $header = chr(128 | $opcode) . ($length < 126 ? chr(128 | $length) : chr(254) . pack('n', $length));
        $this->write($socket, $header . $mask . ($payload ^ str_repeat($mask, intdiv($length + 3, 4))));
    }

    /**
     * TLS writes can be short. Stop immediately on a failed transfer.
     * @param resource $socket
     */
    private function write($socket, string $data): void
    {
        while ($data !== '') {
            $written = @fwrite($socket, $data);
            if (!$written) {
                throw new STTException('Live speech write failed.');
            }
            $data = substr($data, $written);
        }
    }

    /**
     * Read exactly one frame component, bounding both the total wait and individual reads.
     * @param resource $socket
     */
    private function read($socket, int $bytes, float $deadline): string
    {
        $data = '';
        while (strlen($data) < $bytes) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new STTException('Live speech timed out.');
            }
            stream_set_timeout($socket, (int) $remaining, (int) ($remaining * 1000000) % 1000000);
            $part = @fread($socket, $bytes - strlen($data));
            if ($part === false || $part === '') {
                throw new STTException('Live speech ended without a summary.');
            }
            $data .= $part;
        }

        return $data;
    }

    /**
     * A pause can yield several final segments. Never publish an interim or a partial set.
     * @param resource $socket
     */
    private function finalText($socket): string
    {
        $deadline = microtime(true) + 4;
        $segments = [];
        $budget = self::MAX_REPLY_BYTES;
        for ($frame = 0; $frame < 128; ++$frame) {
            $header = $this->read($socket, 2, $deadline);
            $type = ord($header[0]);
            $length = ord($header[1]);
            if ($length === 126) {
                $length = unpack('n', $this->read($socket, 2, $deadline))[1];
            } elseif ($length >= 127) {
                throw new STTException('Unsupported live speech frame.');
            }
            $budget -= $length;
            if ($budget < 0 || ($type !== 0x81 && $length > 125) || !in_array($type, [0x81, 0x89, 0x8A], true)) {
                throw new STTException('Unexpected live speech frame.');
            }
            $payload = $this->read($socket, $length, $deadline);
            if ($type === 0x89) {
                $this->sendFrame($socket, 10, $payload);
                continue;
            }
            if ($type === 0x8A) {
                continue;
            }
            $message = json_decode($payload, true, 32);
            if (($message['type'] ?? null) === 'Metadata') {
                return implode(' ', $segments);
            }
            if (($message['type'] ?? null) !== 'Results' || !is_bool($message['is_final'] ?? null)) {
                throw new STTException('Invalid live speech result.');
            }
            if ($message['is_final']) {
                $text = $message['channel']['alternatives'][0]['transcript'] ?? null;
                if (!is_string($text)) {
                    throw new STTException('Missing live transcript.');
                }
                $segments[] = trim($text);
            }
        }
        throw new STTException('Too many live speech results.');
    }
}
