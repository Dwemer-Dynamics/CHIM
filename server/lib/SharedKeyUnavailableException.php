<?php

/**
 * Says a global API key cannot be listed, bound or used; the message is always the same fixed text.
 */
declare(strict_types=1);

namespace Chim\Lib;

use RuntimeException;

final class SharedKeyUnavailableException extends RuntimeException
{
    public const MESSAGE = 'The global API key is unavailable for this connector.';

    /**
     * Creates the exception with the fixed message, so no detail of the failure can reach a caller or a log.
     */
    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
