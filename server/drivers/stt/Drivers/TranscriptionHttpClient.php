<?php

/**
 * Sends one bounded HTTP POST to a speech provider and returns the body of a 200 answer.
 *
 * Shared by the speech-to-text drivers that call their provider directly. The URL
 * is used as given (STTWrapper has already checked it), redirects are not followed,
 * the answer is read up to MAX_RESPONSE_BYTES, and there is exactly one attempt.
 * Nothing sent or received is logged or written to disk.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt\Drivers;

use Chim\Drivers\Stt\Exception\STTException;
use Chim\Drivers\Stt\STTWrapper;
use CURLStringFile;

final class TranscriptionHttpClient
{
    public const CONNECT_TIMEOUT_SECONDS = 3;
    // Largest answer read; a transcript of a few seconds of speech is far smaller.
    public const MAX_RESPONSE_BYTES = 65536;

    /**
     * Posts $body (multipart fields or a raw string) and returns the answer body when the status is 200.
     *
     * The time limit is kept between 1 second and STTWrapper::MAX_TIMEOUT_SECONDS.
     * Errors name only the cURL error number or the HTTP status, never the body,
     * the headers or the audio.
     *
     * @param array<string, string|CURLStringFile>|string $body
     * @param list<string> $headers
     * @throws STTException When the provider cannot be reached, times out, answers too much or answers another status.
     */
    public static function post(string $url, array|string $body, array $headers, int $timeoutSeconds): string
    {
        $timeoutSeconds = max(1, min(STTWrapper::MAX_TIMEOUT_SECONDS, $timeoutSeconds));
        $answer = '';
        $tooLarge = false;
        $handle = curl_init();
        if ($handle === false) {
            throw new STTException('The speech provider could not be reached (cURL could not start).');
        }

        try {
            $optionsSet = curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_PROTOCOLS_STR => 'http,https',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
                CURLOPT_TIMEOUT => $timeoutSeconds,
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$answer, &$tooLarge): int {
                    // Returning less than the chunk length makes cURL abort the transfer.
                    if (strlen($answer) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $tooLarge = true;
                        return 0;
                    }
                    $answer .= $chunk;
                    return strlen($chunk);
                },
            ]);
            // A refused option (for example the protocol limit on an old cURL) must stop the request before it is sent.
            if ($optionsSet === false) {
                throw new STTException('The speech provider could not be reached (cURL options could not be set).');
            }
            $completed = curl_exec($handle);
            $errorNumber = curl_errno($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        } finally {
            // curl_close() does nothing since PHP 8; dropping the last reference frees the handle now.
            unset($handle);
        }

        if ($tooLarge) {
            throw new STTException('The speech provider answered with more than ' . self::MAX_RESPONSE_BYTES . ' bytes.');
        }
        if ($completed === false || $errorNumber !== 0) {
            throw new STTException($errorNumber === CURLE_OPERATION_TIMEDOUT
                ? "The speech provider did not answer within the {$timeoutSeconds} s time limit."
                : 'The speech provider could not be reached (cURL error ' . $errorNumber . ').');
        }
        if ($status !== 200) {
            throw new STTException("The speech provider answered HTTP {$status}.");
        }

        return $answer;
    }
}
