<?php

/**
 * Base class for every failure raised by the LLM driver layer.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

use RuntimeException;

class DriverException extends RuntimeException
{
}
