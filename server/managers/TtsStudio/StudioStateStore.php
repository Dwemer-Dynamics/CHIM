<?php

/**
 * Persists TTS Studio documents in the global configuration table.
 *
 * The keys are owned by Studio and are not ConfigManager settings. Runtime
 * speech does not read them until the voice fallback is taught to.
 */
declare(strict_types=1);

namespace Chim\Managers\TtsStudio;

interface StudioStateStore
{
    public function locked(callable $operation): mixed;

    public function read(string $key): mixed;

    public function write(string $key, mixed $value): void;
}
