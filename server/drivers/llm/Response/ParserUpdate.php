<?php

/**
 * Holds the reply fields and text pieces that one piece of model output made available.
 */
declare(strict_types=1);

namespace Chim\Drivers\Llm\Response;

final class ParserUpdate
{
    /**
     * Creates an update with validated fields and decoded text pieces of streamed fields.
     *
     * @param array<string, mixed> $fields
     * @param array<string, string> $fragments
     */
    public function __construct(
        public readonly array $fields = [],
        public readonly array $fragments = [],
    ) {
    }
}
