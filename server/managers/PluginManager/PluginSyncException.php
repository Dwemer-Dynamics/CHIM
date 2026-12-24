<?php

/**
 * A refused sync, upload or install request, with the HTTP status and the wire error code the game acts on.
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager;

use RuntimeException;

final class PluginSyncException extends RuntimeException
{
    /**
     * Keeps the HTTP status, the error code and, for uploads, how many bytes of the file chim holds.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly ?int $received = null,
    ) {
        parent::__construct($message);
    }
}
