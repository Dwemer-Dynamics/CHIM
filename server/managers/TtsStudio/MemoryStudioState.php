<?php

declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

/**
 * Holds Studio documents in memory. Tests use it so nothing is written to the database.
 */
final class MemoryStudioState implements StudioStateStore
{
    /** @var array<string, mixed> */
    public array $values = [];

    public function locked(callable $operation): mixed
    {
        return $operation();
    }

    public function read(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function write(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }
}
