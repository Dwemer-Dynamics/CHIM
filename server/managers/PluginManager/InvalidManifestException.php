<?php

/**
 * Raised when a plugin.json cannot be used; lists every problem found, not only the first.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use InvalidArgumentException;

final class InvalidManifestException extends InvalidArgumentException
{
    /**
     * @param list<string> $problems
     */
    public function __construct(public readonly string $directory, public readonly array $problems)
    {
        parent::__construct(basename($directory) . '/plugin.json: ' . implode(' ', $problems));
    }
}
