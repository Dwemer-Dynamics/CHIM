<?php

/**
 * Reports an invalid request, or a network, HTTP, or provider failure while producing audio.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Exception;

use Throwable;

class TTSRequestException extends TTSException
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
     * Returns the HTTP status reported by the provider, or null when no reply was received.
     */
    public function getHttpStatus(): ?int
    {
        return $this->httpStatus;
    }
}
