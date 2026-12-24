<?php

/**
 * Describes the rumors an NPC has heard that belong in a dialogue prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\RumorManager;

interface RumorManagerInterface
{
    /**
     * Returns the rumors relevant to an NPC at a game moment, each as {text, source}.
     *
     * $knowledgeTags are the NPC's stored Oghma knowledge tags, which decide what has reached it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rumorsFor(int $characterId, int $gamets, ?string $knowledgeTags = null): array;
}
