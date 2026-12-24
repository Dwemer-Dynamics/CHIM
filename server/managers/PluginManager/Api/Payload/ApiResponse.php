<?php

/**
 * A JSON answer a plugin gives to an HTTP request: a status code and a JSON object.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class ApiResponse
{
    /**
     * @param array<string, mixed> $body
     * @throws InvalidArgumentException When the status is not an HTTP status code.
     */
    public function __construct(public readonly int $status, public readonly array $body)
    {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException("{$status} is not an HTTP status code.");
        }
    }
}
