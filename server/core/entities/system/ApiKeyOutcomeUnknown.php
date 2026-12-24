<?php

/**
 * Says a global key link was handed to Core but its outcome is not known: it may have been saved.
 *
 * The client must reload the badge and decide again; the request is never retried automatically.
 */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use RuntimeException;

final class ApiKeyOutcomeUnknown extends RuntimeException
{
    public const MESSAGE = 'unknown_outcome: the link may or may not have been saved. Reload the API key before trying again.';

    /**
     * Creates the exception with its fixed message.
     */
    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}
