<?php

/**
 * Says why a quest definition was rejected, naming the offending field path; nothing is stored or activated.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestAuthoring;

use InvalidArgumentException;

final class QuestDefinitionInvalid extends InvalidArgumentException
{
    /**
     * Creates the rejection for the field at $path, such as "steps[1].trigger.character_id".
     */
    public function __construct(public readonly string $path, string $problem)
    {
        parent::__construct("Quest definition field '{$path}' {$problem}.");
    }
}
