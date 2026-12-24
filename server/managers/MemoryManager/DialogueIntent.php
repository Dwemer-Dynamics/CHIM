<?php

/**
 * Holds what is known about a dialogue line: whether to search memories, whether to offer actions, and its embedding.
 *
 * MiniMe gives the memory answer and the embedding of a player's line. The
 * action answer is set only by the dialogue itself, such as false for a line
 * with no player text. A null answer means no answer (MiniMe is off, timed
 * out or gave an invalid label). Then the dialogue keeps its plain behaviour:
 * memories are searched with full-text search only, and actions are offered.
 */
declare(strict_types=1);

namespace Chim\Managers\MemoryManager;

final class DialogueIntent
{
    /**
     * Keeps the answers; every argument left out means "no answer".
     *
     * @param array<int, float>|null $embedding The player's line as a vector, when MiniMe embedded it.
     */
    public function __construct(
        public readonly ?bool $memoryTrigger = null,
        public readonly ?bool $actionTrigger = null,
        public readonly ?array $embedding = null,
    ) {
    }

    /**
     * Tells whether memories should be searched for this line; only an explicit NO_TRIGGER says no.
     */
    public function searchesMemories(): bool
    {
        return $this->memoryTrigger !== false;
    }

    /**
     * Tells whether the prompt should offer actions; only an explicit NO_TRIGGER says no.
     */
    public function offersActions(): bool
    {
        return $this->actionTrigger !== false;
    }
}
