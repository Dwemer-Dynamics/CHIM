<?php

/**
 * Reports model output that is malformed, truncated, or fails response validation.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Exception;

class ResponseParseException extends DriverException
{
    /**
     * Creates the exception with the individual validation problems that were found.
     *
     * @param array<int, string> $errors
     */
    public function __construct(string $message, private readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /**
     * Returns each validation problem as a readable sentence.
     *
     * @return array<int, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
