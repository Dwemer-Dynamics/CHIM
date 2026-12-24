<?php

/**
 * Delivers a scripted provider reply one chunk per read, standing in for a network connection.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts\Support;

use Chim\Drivers\Tts\Http\TTSHttpConnectionInterface;

final class FakeTtsConnection implements TTSHttpConnectionInterface
{
    public int $closeCount = 0;
    public int $readCount = 0;

    /**
     * Creates the connection with the chunks it will deliver.
     *
     * @param array<int, string> $chunks
     * @param array<string, string> $headers Reply headers, by name in any case.
     */
    public function __construct(
        private array $chunks,
        private readonly int $statusCode,
        private readonly string $contentType,
        private readonly ?string $error,
        private readonly bool $stallAtEnd,
        private readonly array $headers = [],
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
     * Reports whether the transfer has ended; the scripted chunks stay for read().
     */
    public function poll(): bool
    {
        return $this->isFinished();
    }

    /**
     * Returns the scripted HTTP status.
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Returns the scripted content type.
     */
    public function getContentType(): string
    {
        return $this->contentType;
    }

    /**
     * Returns a scripted header, named without regard to case.
     */
    public function getHeader(string $name): ?string
    {
        return array_change_key_case($this->headers)[strtolower($name)] ?? null;
    }

    /**
     * Returns the scripted network error once the transfer has ended.
     */
    public function getError(): ?string
    {
        return $this->isFinished() ? $this->error : null;
    }

    /**
     * Counts how often the connection was closed, so tests can check that it is released.
     */
    public function close(): void
    {
        $this->closeCount++;
    }
}
