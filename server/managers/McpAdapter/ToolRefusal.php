<?php

/**
 * A tool call the adapter or the edit API refused; it is reported to the agent as a tool error, never as a success.
 */
declare(strict_types=1);

namespace Chim\Managers\McpAdapter;

use RuntimeException;

final class ToolRefusal extends RuntimeException
{
    /**
     * Keeps the reason and, when a route refused, the HTTP status that route answered.
     */
    public function __construct(string $message, private readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    /**
     * Returns the refusal as the JSON the agent reads.
     *
     * @return array{error: string, status?: int}
     */
    public function toArray(): array
    {
        $refusal = ['error' => $this->getMessage()];
        if ($this->status !== null) {
            $refusal['status'] = $this->status;
        }

        return $refusal;
    }
}
