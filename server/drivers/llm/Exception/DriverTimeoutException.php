<?php

/**
 * Reports an LLM request that took longer than its configured time limits.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

class DriverTimeoutException extends DriverRequestException
{
}
