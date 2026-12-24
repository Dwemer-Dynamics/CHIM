<?php

/**
 * Thrown by stt()->transcribe() and vision()->describe() when no connector is chosen, it cannot be used or its
 * provider failed.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use RuntimeException;

final class ConnectorCallFailedException extends RuntimeException
{
}
