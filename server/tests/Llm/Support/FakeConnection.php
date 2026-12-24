<?php

/**
 * Delivers a scripted reply one chunk per read, standing in for a network connection.
 */
declare(strict_types=1);

namespace Chim\Tests\Llm\Support;

use Chim\Drivers\Llm\Http\HttpConnectionInterface;

final class FakeConnection implements HttpConnectionInterface
{
    public int $closeCount = 0;
    public int $readCount = 0;

    /**
     * Creates the connection with the chunks it will deliver.
     *
     * @param array<int, string> $chunks
     */
    public function __construct(
        private array $chunks,
        private readonly int $statusCode,
        private readonly ?string $error,
        private readonly bool $stallAtEnd,
        private readonly bool $timedOut = false,
    ) {
    }

    /**
     * Returns the next chunk, or nothing once the chunks have run out.
     */
    public function read(float $waitSeconds): string
    {
        $this->readCount++;

        return $this->closeCount > 0 ? '' : (array_shift($this->chunks) ?? '');
    }

    /**
     * Ends the transfer once every chunk was delivered, unless the connection is set to stall.
     */
    public function isFinished(): bool
    {
        return $this->closeCount > 0 || ($this->chunks === [] && !$this->stallAtEnd);
    }

    /**
     * Returns the scripted HTTP status.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Returns the scripted network error once the transfer has ended.
     */
    public function getError(): ?string
    {
        return $this->isFinished() ? $this->error : null;
    }

    /**
     * Returns the scripted time-limit flag once the transfer has ended.
     */
    public function hasTimedOut(): bool
    {
        return $this->isFinished() && $this->timedOut;
    }

    /**
     * Counts how often the connection was closed, so tests can check that it is released.
     */
    public function close(): void
    {
        $this->closeCount++;
    }
}
