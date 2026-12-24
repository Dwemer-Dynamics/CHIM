<?php

/**
 * Reports a network, HTTP, or provider failure while talking to an LLM service.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

use Throwable;

class DriverRequestException extends DriverException
{
    /**
     * Creates the exception with the HTTP status, when the provider returned one.
     */
    public function __construct(
        string $message,
        private readonly ?int $httpStatus = null,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Returns the HTTP status reported by the provider, or null for network failures.
     */
    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
