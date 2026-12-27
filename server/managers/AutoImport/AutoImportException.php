<?php

/**
 * Carries an HTTP status and stable error code for an automatic Data/CHIM file sync failure.
 */
declare(strict_types=1);

namespace Chim\Managers\AutoImport;

use RuntimeException;

final class AutoImportException extends RuntimeException
{
    /**
     * Records the HTTP status, machine-readable error code and plain message for the client.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
    ) {
        parent::__construct($message);
    }
}
