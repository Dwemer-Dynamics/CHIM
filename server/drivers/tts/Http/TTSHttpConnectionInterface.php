<?php

/**
 * Delivers the reply of one HTTP request to a TTS provider in pieces as it arrives.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Http;

interface TTSHttpConnectionInterface
{
    /**
     * Waits up to the given time for reply data and returns the bytes received since the last read.
     */
    public function read(float $waitSeconds): string;

    /**
     * Returns whether the transfer has ended, successfully or not.
     */
    public function isFinished(): bool;

    /**
     * Moves the transfer forward without waiting and returns whether it has ended; received data stays for read().
     */
    public function poll(): bool;

    /**
     * Returns the HTTP status code, or 0 while the response headers have not arrived.
     */
    public function getStatusCode(): int;

    /**
     * Returns the reply's Content-Type header in lower case, or an empty string when there is none.
     */
    public function getContentType(): string;

    /**
     * Returns a header of the final reply, named without regard to case, or null when it has none.
     *
     * A header sent more than once is returned with its values joined by ", ".
     */
    public function getHeader(string $name): ?string;

    /**
     * Returns the network error that ended the transfer, or null when it ended normally.
     */
    public function getError(): ?string;

    /**
     * Stops the transfer and releases the connection.
     */
    public function close(): void;
}
