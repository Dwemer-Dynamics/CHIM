<?php

/**
 * The speaker a pronunciation rule is compared with. Empty fields match no scoped rule.
 */
declare(strict_types=1);

namespace Chim\Lib;

final class PronunciationScope
{
    /**
     * @param list<string> $knowledgeTags Already normalized tags, or raw tags folded again at match time.
     */
    public function __construct(
        public readonly string $npcName = '',
        public readonly string $race = '',
        public readonly array $knowledgeTags = [],
    ) {
    }

    public static function none(): self
    {
        return new self();
    }
}
