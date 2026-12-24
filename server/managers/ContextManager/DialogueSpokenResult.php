<?php

/**
 * Holds the HTTP status and JSON body answering one dialogue.spoken report.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

final class DialogueSpokenResult
{
    /**
     * @param array<string, mixed> $body
     */
    public function __construct(public readonly int $status, public readonly array $body)
    {
    }
}
