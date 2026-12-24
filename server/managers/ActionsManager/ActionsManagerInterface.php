<?php

/**
 * Describes the actions an NPC may take, for the dialogue prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

interface ActionsManagerInterface
{
    /**
     * Returns the actions available to an NPC, each as {name, description}.
     *
     * @return array<int, array<string, mixed>>
     */
    public function actionsFor(int $characterId): array;
}
