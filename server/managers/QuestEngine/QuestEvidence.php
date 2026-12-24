<?php

/**
 * One confirmed dialogue line that may move an AI quest forward: who said it, to or by which NPC, on which load.
 *
 * Only QuestDialogueOrigin creates it, after matching the line against the
 * server's own recorded context event, so the role and the text never come
 * from a model or a plugin.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

final readonly class QuestEvidence
{
    /**
     * Holds the checked line; $characterId is the registered NPC the step's trigger must name.
     */
    public function __construct(
        public string $playthroughId,
        public string $sessionId,
        public string $requestId,
        public int $eventId,
        public int $characterId,
        public string $text,
        public bool $fromPlayer
    ) {
    }

    /**
     * Returns the context event ID as the game receives it: a decimal string, since it is a database bigint.
     */
    public function eventIdString(): string
    {
        return (string) $this->eventId;
    }
}
