<?php

/**
 * Thrown by llm()->chat() when every connector route failed or the connector cannot be used.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use RuntimeException;

final class LlmCallFailedException extends RuntimeException
{
}
