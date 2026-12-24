<?php

/**
 * Filtered by dialogue.prompt.messages: the finished messages about to be sent to the dialogue LLM.
 *
 * Each message is ['role' => 'system'|'user'|'assistant', 'content' => string].
 * Prefer dialogue.context.sections for adding data: it keeps the prompt layout.
 * The hook fires on every AI turn; turnKind() says which (TurnKind).
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use Chim\Managers\PluginManager\Api\TurnKind;
use InvalidArgumentException;

final class PromptMessagesPayload
{
    private const ROLES = ['system', 'user', 'assistant'];

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param string $turnKind One of TurnKind's kinds.
     */
    public function __construct(
        public readonly string $requestId,
        public readonly array $messages,
        private readonly string $turnKind = TurnKind::PLAYER,
    ) {
    }

    /**
     * Returns the kind of AI turn these messages are for (TurnKind).
     */
    public function turnKind(): string
    {
        return $this->turnKind;
    }

    /**
     * Returns a copy with other messages.
     *
     * @param list<array{role: string, content: string}> $messages
     * @throws InvalidArgumentException When the list is empty or a message is malformed.
     */
    public function withMessages(array $messages): self
    {
        if ($messages === [] || !array_is_list($messages)) {
            throw new InvalidArgumentException('The prompt needs at least one message.');
        }
        foreach ($messages as $message) {
            if (!is_array($message) || !in_array($message['role'] ?? null, self::ROLES, true) || !is_string($message['content'] ?? null)) {
                throw new InvalidArgumentException('Every message needs a role (system, user or assistant) and a text content.');
            }
        }

        return new self($this->requestId, $messages, $this->turnKind);
    }
}
