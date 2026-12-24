<?php

/**
 * Delivers the reply of one HTTP request in pieces as it arrives.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Http;

interface HttpConnectionInterface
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
     * Returns the HTTP status code, or 0 while the response headers have not arrived.
     */
    public function getStatusCode(): int;

    /**
     * Returns the network error that ended the transfer, or null when it ended normally.
     */
    public function getError(): ?string;

    /**
     * Returns whether the transfer ended because the network layer reached a time limit.
     */
    public function hasTimedOut(): bool;

    /**
     * Stops the transfer and releases the connection.
     */
    public function close(): void;
}
