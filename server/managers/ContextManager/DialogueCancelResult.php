<?php

/**
 * Holds the HTTP status and JSON body answering one dialogue.cancel request.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class DialogueCancelResult
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(public readonly int $status, public readonly array $body)
    {
    }
}
