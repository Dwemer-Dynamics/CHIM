<?php

/**
 * A small value object the tests pass through filters in place of a real hook payload.
 */
declare(strict_types=1);

namespace Chim\Tests\Plugins\Support;

final class TextPayload
{
    /**
     * Creates the payload.
     */
    public function __construct(public readonly string $text)
    {
    }

    /**
     * Returns a copy with more text at the end.
     */
    public function append(string $text): self
    {
        return new self($this->text . $text);
    }
}
