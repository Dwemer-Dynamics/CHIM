<?php

/**
 * Filtered by dialogue.reply.text: one line of an NPC's or the narrator's reply, before core shows, voices and stores it.
 *
 * The filter runs once for every line, with the line's text after core cut the reply into lines and took out any
 * stage directions it removes. What withText() sets is the line everywhere: the subtitle, the voice (tts.text still
 * runs on it), the dialogue history, the memories made from it and dialogue.reply.completed. Use it for fast local
 * changes: word lists, censoring or a speech style. It cannot call a model, so translation belongs in a prompt section
 * or fragment that asks the model to answer in that language.
 *
 * A reply is rewritten line by line, never whole: a streamed reply sends its first lines while the model still
 * writes the rest. $index is the line's place in the reply, from 0. A short reply is one line. With inline narration
 * on, a line may hold *stage directions* between asterisks; keep the asterisks so core can still split it.
 *
 * The filter runs while the player waits, once per line, within the usual hook budget; a model call is refused
 * inside it. When a filter throws or returns another type, its change is dropped and the line keeps the text it had
 * before that filter. A filter past the budget keeps its result but counts as a failure toward switching the plugin
 * off. A rewrite that breaks the line's own limits (length, and for short turns words and a single line) is dropped
 * with a warning, and the original line is used. A book read word for word is never rewritten.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\TurnKind;
use InvalidArgumentException;

final class ReplyTextPayload
{
    // The longest line a filter may return, in characters.
    public const MAX_LENGTH = 2000;

    /**
     * @param int|null $npcCharacterId The NPC that speaks the line, when it is registered; null for the narrator.
     * @param string $turnKind One of TurnKind's kinds.
     * @param int $index The line's place in the reply, from 0.
     */
    public function __construct(
        public readonly string $requestId,
        public readonly string $playthroughId,
        public readonly ?int $npcCharacterId,
        public readonly string $text,
        public readonly int $index = 0,
        private readonly string $turnKind = TurnKind::PLAYER,
    ) {
    }

    /**
     * Returns the kind of AI turn this line belongs to (TurnKind).
     */
    public function turnKind(): string
    {
        return $this->turnKind;
    }

    /**
     * Returns a copy with other text for this line.
     *
     * @throws InvalidArgumentException When the text is empty or longer than MAX_LENGTH characters.
     */
    public function withText(string $text): self
    {
        if (trim($text) === '' || mb_strlen($text, 'UTF-8') > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A reply line must hold 1 to ' . self::MAX_LENGTH . ' characters.');
        }

        return new self($this->requestId, $this->playthroughId, $this->npcCharacterId, trim($text), $this->index, $this->turnKind);
    }
}
