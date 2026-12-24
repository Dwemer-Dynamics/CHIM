<?php

/**
 * Reports a request abandoned because the provider sent no reply text before the first-text deadline.
 *
 * LLMFailover raises it only on an attempt that has a backup to switch to, so a
 * slow provider is never cut off when no other connector could answer instead.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

class FirstTextTimeoutException extends DriverTimeoutException
{
}
