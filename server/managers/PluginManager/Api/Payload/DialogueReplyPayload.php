<?php

/**
 * The NPC model's checked answer that a plugin action's execute() receives (ActionCall::$reply), before it is
 * split, voiced and queued.
 *
 * $data holds the answer fields (character, listener, emotion, message,
 * action, extra fields from dialogue.response.schema...). "message" must stay
 * a non-empty text.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api\Payload;

use InvalidArgumentException;

final class DialogueReplyPayload
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(public readonly string $requestId, public readonly array $data)
    {
    }

    /**
     * Returns the words the NPC says.
     */
    public function message(): string
    {
        return (string) ($this->data['message'] ?? '');
    }

    /**
     * Returns a copy with changed answer fields.
     *
     * @param array<string, mixed> $data
     * @throws InvalidArgumentException When the message is missing or empty.
     */
    public function withData(array $data): self
    {
        if (!is_string($data['message'] ?? null) || trim($data['message']) === '') {
            throw new InvalidArgumentException('The reply must keep a non-empty "message".');
        }

        return new self($this->requestId, $data);
    }

    /**
     * Returns a copy where the NPC says other words.
     */
    public function withMessage(string $message): self
    {
        $data = $this->data;
        $data['message'] = $message;

        return $this->withData($data);
    }
}
